#!/bin/sh
set -eu
mkdir -p var/data var/tts-cache && chown -R www-data:www-data var
php -r 'if(strlen(trim(getenv("APP_SECRET")))<32 || (getenv("ORACUL_AUTH_MODE")==="local" && strlen(trim(getenv("ORACUL_ACCESS_PASSWORD")))<12)) {fwrite(STDERR,"Run sh setup.sh or configure strong secrets first.\n");exit(1);}'
su -s /bin/sh www-data -c 'php bin/console oracul:migrate'
su -s /bin/sh www-data -c 'while true; do php bin/console oracul:tick; sleep 5; done' &
exec apache2-foreground
