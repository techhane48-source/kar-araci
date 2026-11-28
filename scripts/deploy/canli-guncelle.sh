#!/usr/bin/env bash
# Kâr&Fiyat canlı güncelleme (Hostinger, SSH üzerinden sunucuda çalışır)
#
#   bash canli-guncelle.sh incele  <surum.tar.gz>   # hiçbir şeyi değiştirmez: yapı, sürüm farkı, veritabanı sayıları
#   bash canli-guncelle.sh yayinla <surum.tar.gz>   # yedek → test → canlı veritabanı kopyasında deneme → yayın → kontrol → hata olursa geri dönüş
#   bash canli-guncelle.sh geri-al <yedek-klasoru>  # bir yedeğe elle geri dönüş
#
# Korunanlar: data/ (app.sqlite: üyeler, mağaza bağlantıları, ürün maliyetleri; .enc-key: şifreleme anahtarı),
# includes/config.php (canlıdaki ayarlar), public_html/.htaccess (yalnız eksik satır eklenir).
set -euo pipefail

ROOT="${KARFIYAT_ROOT:-/home/u544161219/domains/covisca.com}"
SITE="${KARFIYAT_URL:-https://covisca.com}"
BACKUPS="${KARFIYAT_BACKUPS:-$HOME/karfiyat-yedekler}"
PHP="${PHP:-php}"
CMD="${1:-}"; ARG="${2:-}"
TS="$(date +%Y%m%d-%H%M%S)"
SELF="$(cd "$(dirname "$0")" && pwd)/$(basename "$0")"

say()  { printf '\n== %s\n' "$*"; }
die()  { printf '\n!! %s\n' "$*" >&2; exit 1; }

db_stats() { # $1 = veritabanı yolu → satır sayıları ve maliyet toplamı (karşılaştırma için tek satır)
  KARFIYAT_DB_STAT="$1" "$PHP" -r '
    $p = new PDO("sqlite:" . getenv("KARFIYAT_DB_STAT")); $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $t = $p->query("SELECT name FROM sqlite_master WHERE type=\"table\"")->fetchAll(PDO::FETCH_COLUMN);
    $o = [];
    foreach (["users", "integrations", "products", "orders", "settlements", "payments"] as $n)
      if (in_array($n, $t, true)) $o[] = $n . "=" . $p->query("SELECT COUNT(*) FROM $n")->fetchColumn();
    if (in_array("products", $t, true)) $o[] = "maliyet_toplam=" . round((float)$p->query("SELECT COALESCE(SUM(cost),0) FROM products")->fetchColumn(), 2);
    if (in_array("integrations", $t, true))
      $o[] = "baglanti_ozet=" . substr(md5(implode("|", $p->query("SELECT id || \":\" || api_key || \":\" || api_secret FROM integrations ORDER BY id")->fetchAll(PDO::FETCH_COLUMN))), 0, 12);
    echo implode(" ", $o), "\n";'
}

backup_db() { # $1 kaynak, $2 hedef — SQLite çevrimiçi yedek (kilitli yazmaları bekler)
  SRC="$1" DST="$2" "$PHP" -r '
    $src = getenv("SRC"); $dst = getenv("DST");
    if (class_exists("SQLite3")) { $a = new SQLite3($src); $b = new SQLite3($dst); if (!$a->backup($b)) exit(1); $b->close(); $a->close(); }
    else { $p = new PDO("sqlite:" . $src); $p->exec("VACUUM INTO " . $p->quote($dst)); }'
}

http_code() { local c; c="$(curl -s -o /dev/null -m 20 -w '%{http_code}' "$@" 2>/dev/null || true)"; echo "${c:-000}"; }

check_layout() {
  [ -d "$ROOT/public_html" ] || die "$ROOT/public_html yok"
  [ -d "$ROOT/includes" ]    || die "$ROOT/includes yok (uygulama bu klasörde kurulu değil mi?)"
  [ -f "$ROOT/data/app.sqlite" ] || die "$ROOT/data/app.sqlite yok"
}

STAGE=""; TRY=""
cleanup() { [ -n "$STAGE" ] && rm -rf "$STAGE"; [ -n "$TRY" ] && rm -f "$TRY"; true; }
trap cleanup EXIT

unpack_release() { # $1 tar.gz → $STAGE
  STAGE="$ROOT/.surum-$TS"
  mkdir -p "$STAGE"
  tar xzf "$1" -C "$STAGE"
  [ -f "$STAGE/includes/functions.php" ] && [ -f "$STAGE/public_html/index.php" ] || die "sürüm paketi eksik"
}

case "$CMD" in
incele)
  [ -f "$ARG" ] || die "kullanım: $0 incele <surum.tar.gz>"
  check_layout
  say "Sunucu"; "$PHP" -v | head -1; "$PHP" -m | grep -i -E '^(pdo_sqlite|sqlite3|curl|openssl|zip|dom|simplexml|mbstring)$' | tr '\n' ' '; echo
  say "Kök: $ROOT"; ls -la "$ROOT"
  say "data/"; ls -la "$ROOT/data"
  say "Canlı veritabanı"; db_stats "$ROOT/data/app.sqlite"
  unpack_release "$ARG"
  say "Değişecek dosyalar (canlı → yeni)"
  for d in includes public_html scripts; do
    (cd "$STAGE" && find "$d" -type f) | while read -r f; do
      if [ ! -f "$ROOT/$f" ]; then echo "  + $f"; elif ! cmp -s "$STAGE/$f" "$ROOT/$f"; then echo "  ~ $f"; fi
    done
  done
  say "Yalnız canlıda olan dosyalar (dokunulmaz)"
  for d in includes public_html; do (cd "$ROOT" && find "$d" -type f -not -path 'public_html/.well-known/*') | while read -r f; do [ -f "$STAGE/$f" ] || echo "  = $f"; done; done | head -60
  LIVEONLY="$(for d in includes public_html; do (cd "$ROOT" && find "$d" -type f -name '*.php') | while read -r f; do [ -f "$STAGE/$f" ] || echo "$f"; done; done | wc -l)"
  [ "$LIVEONLY" -gt 0 ] && echo "   UYARI: canlıda bu pakette olmayan $LIVEONLY PHP dosyası var — paket canlıdaki sürümden eski/farklı olabilir"
  say "config.php farkı (canlıdaki korunur)"; diff "$ROOT/includes/config.php" "$STAGE/includes/config.php" || true
  say "public_html/.htaccess farkı"; diff "$ROOT/public_html/.htaccess" "$STAGE/public_html/.htaccess" || true
  say "Zamanlanmış görevler"; crontab -l 2>/dev/null || echo "(crontab okunamadı — hPanel Cron Jobs'tan bakılmalı)"
  rm -rf "$STAGE"
  ;;

yayinla)
  [ -f "$ARG" ] || die "kullanım: $0 yayinla <surum.tar.gz>"
  check_layout
  BK="$BACKUPS/$TS"; mkdir -p "$BK"; chmod 700 "$BACKUPS" "$BK"

  say "1/7 Yedek → $BK"
  tar czf "$BK/kod.tar.gz" -C "$ROOT" includes public_html $( [ -d "$ROOT/scripts" ] && echo scripts )
  backup_db "$ROOT/data/app.sqlite" "$BK/app.sqlite"
  cp -p "$ROOT/data/.enc-key" "$BK/.enc-key" 2>/dev/null || echo "   (data/.enc-key yok — mağaza bağlantısı hiç kurulmamış olabilir)"
  BEFORE="$(db_stats "$ROOT/data/app.sqlite")"; echo "$BEFORE" > "$BK/once.txt"
  [ "$(db_stats "$BK/app.sqlite")" = "$BEFORE" ] || die "yedek veritabanı canlıyla aynı değil, durduruldu"
  echo "   veritabanı: $BEFORE"; ls -la "$BK"

  say "2/7 Paket açılıyor ve sözdizimi kontrolü"
  unpack_release "$ARG"
  MISSING="$(for d in includes public_html; do (cd "$ROOT" && find "$d" -type f -name '*.php') | while read -r f; do [ -f "$STAGE/$f" ] || echo "$f"; done; done)"
  if [ -n "$MISSING" ] && [ "${ZORLA:-0}" != 1 ]; then
    printf '%s\n' "$MISSING" | head -20 | sed 's/^/   canlıda var, pakette yok: /'
    die "paket canlıdaki sürümün bazı dosyalarını içermiyor (eski/farklı dal?) — canlıya dokunulmadı"
  fi
  find "$STAGE" -name '*.php' -print0 | xargs -0 -n1 "$PHP" -l >/dev/null || die "PHP sözdizimi hatası"

  say "3/7 Testler (geçici veritabanıyla)"
  TFAIL=""
  for t in "$STAGE"/scripts/test-*.php; do
    [ -f "$t" ] || continue
    n="$(basename "$t" .php)"
    case "$n" in test-akislar|test-backup-restore|test-toplu-analiz|test-release-preflight) continue;; esac   # HTTP sunucusu / alt süreç / ortam gerektirenler (GitHub Actions'ta çalışır)
    if out="$(cd "$STAGE" && KARFIYAT_DB="$BK/test-$n.sqlite" timeout 120 "$PHP" "scripts/$n.php" 2>&1)"; then
      echo "   ✓ $n: $(printf '%s' "$out" | tail -1)"
    else
      echo "   ✗ $n"; printf '%s\n' "$out" | grep -E '✗|FAIL|Fatal|Error|Warning' | head -5 | sed 's/^/       /'; printf '%s\n' "$out" | tail -4 | sed 's/^/       | /'; TFAIL="$TFAIL $n"
    fi
    rm -f "$BK/test-$n.sqlite"
  done
  [ -z "$TFAIL" ] || die "testler başarısız:$TFAIL — canlıya dokunulmadı"

  say "4/7 Canlı veritabanının kopyasında yeni sürüm denemesi (göçler + sayfalar)"
  TRY="$BK/deneme.sqlite"; cp "$BK/app.sqlite" "$TRY"
  STAGE="$STAGE" KARFIYAT_DB="$TRY" "$PHP" -r 'define("DB_PATH", getenv("KARFIYAT_DB")); require getenv("STAGE") . "/includes/functions.php"; db();
    if (DB_PATH !== getenv("KARFIYAT_DB")) { fwrite(STDERR, "DB_PATH kopyaya yönlenmedi\n"); exit(1); }
    echo "   göçler tamam\n";' 2>&1 | grep -v "already defined" || die "yeni sürüm canlı veritabanı kopyasında çalışmadı"
  AFTER_TRY="$(db_stats "$TRY")"
  [ "$AFTER_TRY" = "$BEFORE" ] || die "göçlerden sonra veriler değişti: $AFTER_TRY"
  echo "   veriler aynı: $AFTER_TRY"

  say "5/7 Yayın"
  # Canlı ayarlar korunur
  cp -p "$ROOT/includes/config.php" "$STAGE/includes/config.php"
  if [ -f "$ROOT/public_html/.htaccess" ]; then
    cp -p "$ROOT/public_html/.htaccess" "$BK/htaccess.canli"
    NEWHT="$STAGE/public_html/.htaccess"; cp -p "$ROOT/public_html/.htaccess" "$NEWHT.canli"
    grep -q 'HTTP_AUTHORIZATION' "$NEWHT.canli" || printf '\n# Chrome eklentisi API anahtarı\nSetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1\n' >> "$NEWHT.canli"
    mv "$NEWHT.canli" "$NEWHT"
  fi
  mkdir -p "$ROOT/data/uploads"; chmod 700 "$ROOT/data/uploads"
  for d in includes public_html scripts; do mkdir -p "$ROOT/$d"; (cd "$STAGE/$d" && tar cf - .) | (cd "$ROOT/$d" && tar xf -); done
  echo "   kod kopyalandı"

  say "6/7 Kontrol"
  FAIL=""
  LIVE="$(db_stats "$ROOT/data/app.sqlite")"; [ "$LIVE" = "$BEFORE" ] || FAIL="$FAIL veritabani($LIVE)"
  ROOT="$ROOT" "$PHP" -r 'require getenv("ROOT") . "/includes/functions.php"; db(); echo "   uygulama yüklendi\n";' || FAIL="$FAIL uygulama"
  for path in / /giris.php; do
    c="$(http_code "$SITE$path")"; echo "   $path → $c"; case "$c" in 200|301|302) ;; *) FAIL="$FAIL $path=$c";; esac
  done
  # Tüm sayfalar: oturumsuz istek yönlendirme/uyarı dönebilir ama sunucu hatası (5xx) ya da yanıtsızlık olmamalı
  BAD=0; N=0
  for f in "$ROOT"/public_html/*.php; do
    case "$(basename "$f")" in cikis.php|*tetik*|iyzico-callback.php|api-*.php) continue;; esac   # yan etkili uçlar taranmaz
    p="/$(basename "$f")"; c="$(http_code "$SITE$p")"; N=$((N+1))
    case "$c" in 5*|000) echo "   $p → $c"; FAIL="$FAIL $p=$c"; BAD=$((BAD+1));; esac
  done
  echo "   $N sayfa tarandı, $BAD sunucu hatası"
  if [ -f "$ROOT/public_html/api-eklenti.php" ]; then
    c="$(http_code -X POST "$SITE/api-eklenti.php" -d '{}')"; echo "   /api-eklenti.php (anahtarsız) → $c"; [ "$c" = 401 ] || FAIL="$FAIL api=$c"
  fi
  ERRLOG=""; for f in "$ROOT/public_html/error_log" "$ROOT/logs/error_log"; do [ -f "$f" ] && ERRLOG="$f"; done
  if [ -n "$ERRLOG" ]; then
    NEWERR="$(find "$ERRLOG" -newer "$BK/once.txt" >/dev/null 2>&1 && tail -n 50 "$ERRLOG" | grep -E "PHP (Fatal|Parse)" | tail -5 || true)"
    [ -n "$NEWERR" ] && { echo "$NEWERR"; FAIL="$FAIL php_hata"; }
  fi

  if [ -n "$FAIL" ]; then
    say "7/7 HATA:$FAIL → önceki sürüme dönülüyor"
    bash "$SELF" geri-al "$BK"
    exit 2
  fi
  echo "$TS" > "$BK/yayinlandi.txt"
  say "7/7 Yayında. Yedek: $BK"
  ls -1dt "$BACKUPS"/*/ | tail -n +11 | xargs -r rm -rf   # son 10 yedek tutulur
  ;;

geri-al)
  BK="${ARG%/}"; [ -f "$BK/kod.tar.gz" ] || die "kullanım: $0 geri-al <yedek-klasoru>"
  say "Kod geri yükleniyor ← $BK"
  tmp="$ROOT/.geri-$TS"; mkdir -p "$tmp"; tar xzf "$BK/kod.tar.gz" -C "$tmp"
  for d in includes public_html scripts; do
    [ -d "$tmp/$d" ] || continue
    # yeni sürümün eklediği dosyalar kaldırılır, eskiler geri yazılır (kullanıcı yüklemeleri data/ altında, etkilenmez)
    (cd "$ROOT/$d" && find . -type f) | while read -r f; do [ -f "$tmp/$d/$f" ] || rm -f "$ROOT/$d/$f"; done
    (cd "$tmp/$d" && tar cf - .) | (cd "$ROOT/$d" && tar xf -)
  done
  rm -rf "$tmp"
  NOW="$(db_stats "$ROOT/data/app.sqlite")"; WAS="$(cat "$BK/once.txt" 2>/dev/null || true)"
  if [ -n "$WAS" ] && [ "$NOW" != "$WAS" ]; then
    echo "   veritabanı farklı ($NOW) → yedekten geri yükleniyor"
    cp -p "$ROOT/data/app.sqlite" "$BK/app.sqlite.hatali-$TS"
    backup_db "$BK/app.sqlite" "$ROOT/data/app.sqlite"
  fi
  [ -f "$BK/.enc-key" ] && ! cmp -s "$BK/.enc-key" "$ROOT/data/.enc-key" && cp -p "$BK/.enc-key" "$ROOT/data/.enc-key"
  for path in / /giris.php; do echo "   $path → $(http_code "$SITE$path")"; done
  say "Önceki sürüme dönüldü"
  ;;

*)
  sed -n '2,12p' "$0"; exit 1;;
esac
