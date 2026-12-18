#!/bin/sh
set -eu
umask 077
# Both env files are generated together: they share the database credentials.
if [ ! -e backend/.env ] && [ ! -e .env ]; then
  secret=$(openssl rand -hex 32)
  access=$(openssl rand -hex 16)
  db=$(openssl rand -hex 24)
  sed -e "s/^APP_SECRET=.*/APP_SECRET=$secret/" -e "s/^ORACUL_ACCESS_PASSWORD=.*/ORACUL_ACCESS_PASSWORD=$access/" backend/.env.example >backend/.env
  printf 'DATABASE_URL=mysql://%s@db:3306/oracul?charset=utf8mb4\n' "oracul:$db" >>backend/.env
  printf 'MYSQL_RANDOM_ROOT_PASSWORD=yes\nMYSQL_DATABASE=oracul\nMYSQL_USER=oracul\nMYSQL_PASSWORD=%s\n' "$db" >.env
elif [ ! -e backend/.env ] || [ ! -e .env ]; then
  echo 'backend/.env and .env are created together by this script. Restore the missing one, or remove both and the database volume to start over.' >&2
  exit 1
fi
docker compose up -d --build --wait
echo 'Open http://localhost:8788 and use ORACUL_ACCESS_PASSWORD from backend/.env.'
