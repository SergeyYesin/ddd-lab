#!/usr/bin/env bash
set -euo pipefail

cp -n .env.example .env
touch database/database.sqlite

docker compose stop queue scheduler
docker compose up --build --remove-orphans -d app redis
docker compose exec -T app composer install
docker compose exec -T app php artisan migrate:fresh --seed
docker compose up -d queue scheduler
