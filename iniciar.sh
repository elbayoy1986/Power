#!/bin/sh
# Power POS en Mac o Linux: ./iniciar.sh   (./iniciar.sh red = tambien desde celulares del mismo WiFi)
cd "$(dirname "$0")" || exit 1
PHP=$(command -v php || true)
for p in /Applications/XAMPP/xamppfiles/bin/php /opt/lampp/bin/php; do [ -z "$PHP" ] && [ -x "$p" ] && PHP=$p; done
[ -n "$PHP" ] || { echo "No encontre PHP. Instale XAMPP: https://www.apachefriends.org/es/download.html"; exit 1; }
"$PHP" local/preparar.php "$1" || exit 1
DIR=127.0.0.1; [ "$1" = red ] && DIR=0.0.0.0
(sleep 1; open http://127.0.0.1:8080 || xdg-open http://127.0.0.1:8080) >/dev/null 2>&1 &
exec "$PHP" -S "$DIR:8080" -t public
