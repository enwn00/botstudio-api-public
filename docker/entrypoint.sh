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
for key in APP_ENV APP_DEBUG APP_URL DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD RUNTIME_URL INTERNAL_SECRET; do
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
# 관리자 계정을 환경 값(ADMIN_EMAIL · ADMIN_PASSWORD)으로 만들거나 맞춘다
php artisan admin:ensure --no-interaction
# 릴리스가 없는 봇은 만들고, 못 보낸 릴리스를 대화 실행 서비스에 보낸다(아직 안 떠 있으면 다음 저장 때 다시 보낸다)
php artisan releases:deliver --sync --no-interaction || true

touch /tmp/backend-ready
exec "$@"
