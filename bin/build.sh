#!/bin/sh
# Crea dist/lu3g-transfer.zip (cartella lu3g-transfer/ all'interno), il pacchetto che WordPress installa e aggiorna.
# Installa prima la libreria SFTP (phpseclib) con composer, senza le dipendenze di sviluppo.
# Esclude i file che servono solo allo sviluppo (git, script, automazioni).
set -e
cd "$(dirname "$0")/.."
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --quiet
# se composer ha dovuto clonare da git, le cartelle .git non vanno nel pacchetto
find vendor -name .git -type d -prune -exec rm -rf {} +
rm -rf dist && mkdir -p dist/lu3g-transfer
cp -R lu3g-transfer.php readme.txt includes assets vendor dist/lu3g-transfer/
(cd dist && zip -rq lu3g-transfer.zip lu3g-transfer -x '*.DS_Store')
rm -rf dist/lu3g-transfer
echo "dist/lu3g-transfer.zip"
