#!/bin/sh
# backend 컨테이너 시작 준비: 의존성 → .env → 키 → 마이그레이션 → 시안 데이터(비어 있을 때만)
set -e
cd /var/www/html
rm -f /tmp/backend-ready

if [ ! -f artisan ]; then
  echo "[backend] Laravel 프로젝트가 없습니다. README 의 처음 설치 순서를 따르세요." >&2
  exec "$@"
fi

if [ ! -f vendor/autoload.php ]; then
  composer install --no-interaction --prefer-dist
fi

if [ ! -f .env ]; then
  cp .env.example .env
fi

# 컨테이너 환경 값으로 .env 의 DB·URL 줄을 맞춘다(주석 처리된 줄도 살린다).
for key in APP_ENV APP_DEBUG APP_URL DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD; do
  value=$(printenv "$key" || true)
  [ -n "$value" ] || continue
  if grep -qE "^#? ?$key=" .env; then
    sed -i -E "s|^#? ?$key=.*|$key=$value|" .env
  else
    echo "$key=$value" >> .env
  fi
done

if ! grep -q '^APP_KEY=base64' .env; then
  php artisan key:generate --force --no-interaction
fi

php artisan migrate --force --no-interaction
php artisan db:seed --class=PrototypeSeeder --force --no-interaction

touch /tmp/backend-ready
exec "$@"
