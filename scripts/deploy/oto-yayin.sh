#!/usr/bin/env bash
# Kâr&Fiyat otomatik yayın (sunucuda cron ile 2 dakikada bir çalışır).
# GitHub'daki master yeni bir commit'e geçtiyse: kaynağı indirir, paketler ve o sürümün
# scripts/deploy/canli-guncelle.sh betiğiyle yayınlar (yedek → test → deneme → yayın → kontrol → gerekirse geri dönüş).
# Gizli anahtar gerekmez: repo herkese açık, sunucu GitHub'dan yalnızca okur.
set -uo pipefail
REPO="techhane48-source/kar-araci"
BRANCH="master"
DIR="$HOME/karfiyat-yayin"
ROOT="${KARFIYAT_ROOT:-/home/u544161219/domains/covisca.com}"
mkdir -p "$DIR"
exec 9>"$DIR/.kilit"; flock -n 9 || exit 0          # önceki yayın sürüyorsa bekleme

# Bir kerelik temizlik: GitHub Actions için üretilmiş, artık kullanılmayan SSH anahtarı
if [ -f "$HOME/.ssh/github_deploy.pub" ]; then
  grep -vF "$(cat "$HOME/.ssh/github_deploy.pub")" "$HOME/.ssh/authorized_keys" > "$HOME/.ssh/ak.tmp" || true
  cat "$HOME/.ssh/ak.tmp" > "$HOME/.ssh/authorized_keys"; rm -f "$HOME/.ssh/ak.tmp" "$HOME/.ssh/github_deploy" "$HOME/.ssh/github_deploy.pub"
  echo "$(date '+%F %T') kullanılmayan GitHub anahtarı kaldırıldı"
fi

SHA="$(git ls-remote "https://github.com/$REPO.git" "refs/heads/$BRANCH" 2>/dev/null | cut -f1)"
[ -n "$SHA" ] || SHA="$(curl -fsS -m 20 "https://api.github.com/repos/$REPO/commits/$BRANCH" | sed -n 's/^  "sha": "\([0-9a-f]\{40\}\)".*/\1/p' | head -1)"
[ -n "$SHA" ] || exit 0
[ "$SHA" = "$(cat "$DIR/son-denenen" 2>/dev/null)" ] && exit 0
echo "$SHA" > "$DIR/son-denenen"

T="$(mktemp -d "$DIR/kaynak.XXXX")"; trap 'rm -rf "$T"' EXIT
S="${SHA:0:7}"
echo "===== $(date '+%F %T') master $S yayınlanıyor"
curl -fsSL -m 120 "https://codeload.github.com/$REPO/tar.gz/$SHA" -o "$T/src.tgz" || { echo "indirilemedi"; rm -f "$DIR/son-denenen"; exit 1; }
mkdir "$T/src" && tar xzf "$T/src.tgz" -C "$T/src" --strip-components=1
tar czf "$DIR/karfiyat-$S.tar.gz" -C "$T/src" includes public_html scripts
cp "$T/src/scripts/deploy/canli-guncelle.sh" "$DIR/canli-guncelle.sh"
cp "$T/src/scripts/deploy/oto-yayin.sh" "$DIR/oto-yayin.sh.yeni" 2>/dev/null && mv "$DIR/oto-yayin.sh.yeni" "$DIR/oto-yayin.sh"

if bash "$DIR/canli-guncelle.sh" yayinla "$DIR/karfiyat-$S.tar.gz"; then
  SONUC="yayinda"
else
  case "$?" in
    2) SONUC="basarisiz-geri-alindi" ;;
    *) SONUC="basarisiz" ;;
  esac
fi
echo "$SHA" > "$DIR/son-yayinlanan.$SONUC"
# Herkese açık durum dosyası (gizli bilgi içermez): hangi commit yayında, sonuç ne
printf 'commit=%s\nsonuc=%s\nzaman=%s\n' "$SHA" "$SONUC" "$(date '+%F %T %z')" > "$ROOT/public_html/yayin-durumu.txt"
ls -1t "$DIR"/karfiyat-*.tar.gz 2>/dev/null | tail -n +6 | xargs -r rm -f
echo "===== $(date '+%F %T') $S → $SONUC"
