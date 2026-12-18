#!/bin/sh
set -eu
umask 077
if [ ! -e backend/.env ]; then
  secret=$(openssl rand -hex 32)
  password=$(openssl rand -hex 16)
  sed -e "s/^APP_SECRET=.*/APP_SECRET=$secret/" -e "s/^ORACUL_ACCESS_PASSWORD=.*/ORACUL_ACCESS_PASSWORD=$password/" backend/.env.example >backend/.env
fi
if [ ! -e .env ]; then
  db=$(openssl rand -hex 24)
  printf 'DB_PASSWORD=%s\n' "$db" >.env
fi
docker compose up -d --build --wait
echo 'Open http://localhost:8788 and use ORACUL_ACCESS_PASSWORD from backend/.env.'
