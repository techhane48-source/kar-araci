#!/usr/bin/env bash
# Bir kez çalıştırılır: oto-yayin.sh'ı kurar ve 2 dakikada bir çalışacak cron görevini ekler.
set -euo pipefail
DIR="$HOME/karfiyat-yayin"; mkdir -p "$DIR"
cp "$(dirname "$0")/oto-yayin.sh" "$DIR/oto-yayin.sh"
command -v flock >/dev/null || { echo "flock yok"; exit 1; }
command -v git >/dev/null || echo "(git yok, GitHub API kullanılacak)"
LINE="*/2 * * * * bash $DIR/oto-yayin.sh >> $DIR/oto.log 2>&1"
if command -v crontab >/dev/null; then
  ( crontab -l 2>/dev/null | grep -v 'oto-yayin.sh' ; echo "$LINE" ) | crontab -
  echo "Cron görevi:"; crontab -l | grep oto-yayin
else
  echo "crontab komutu yok (Hostinger paylaşımlı): hPanel → Gelişmiş → Cron İşleri'ne şu komutu 2 dakikada bir ekleyin:"
  echo "  bash $DIR/oto-yayin.sh >> $DIR/oto.log 2>&1"
fi
# GitHub Actions için üretilen anahtar artık gerekmiyor: kaldır
if [ -f ~/.ssh/github_deploy.pub ]; then
  grep -vF "$(cat ~/.ssh/github_deploy.pub)" ~/.ssh/authorized_keys > ~/.ssh/ak.tmp || true
  cat ~/.ssh/ak.tmp > ~/.ssh/authorized_keys; rm -f ~/.ssh/ak.tmp ~/.ssh/github_deploy ~/.ssh/github_deploy.pub
  echo "Kullanılmayan GitHub anahtarı kaldırıldı"
fi
echo "İlk çalıştırma:"; bash "$DIR/oto-yayin.sh"
