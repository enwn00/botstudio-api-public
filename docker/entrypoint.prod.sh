#!/bin/sh
# 설계 서비스 운영 시작: 환경 값 확인 → 마이그레이션 → 처음 데이터(비어 있을 때만) → 설정 · 경로 캐시 → 릴리스 전달
# 개발용(entrypoint.sh)과 달리 .env 파일을 만들거나 고치지 않는다 — 값은 컨테이너 환경에서만 받는다.
set -e
cd /var/www/html
rm -f /tmp/backend-ready

for key in APP_KEY DB_PASSWORD INTERNAL_SECRET; do
  if [ -z "$(printenv "$key" || true)" ]; then
    echo "[api] $key 가 비어 있습니다. 운영 환경 값 파일을 확인하세요." >&2
    exit 1
  fi
done
if [ "${APP_DEBUG:-false}" = "true" ] || [ "${APP_ENV:-production}" != "production" ]; then
  echo "[api] 운영 이미지는 APP_ENV=production · APP_DEBUG=false 로만 띄웁니다." >&2
  exit 1
fi

# 웹 요청을 처리하는 사용자(www-data)로 실행해, 만든 파일의 주인이 어긋나지 않게 한다.
# 운영 이미지는 처음부터 www-data 로 뜨므로 그대로 실행하고, root 로 띄웠을 때만 사용자를 바꾼다
run() { if [ "$(id -u)" = 0 ]; then runuser -u www-data -- "$@"; else "$@"; fi; }

if [ "${DEMO_READ_ONLY:-false}" = "true" ]; then
  # 읽기 전용 데모 인스턴스 — 같은 DB 를 보기만 한다. DB 를 바꾸는 시작 준비는 본래 인스턴스(api)가 하므로 여기서는 하지 않는다
  echo "[api] 읽기 전용 데모로 뜹니다(마이그레이션 · 예시 데이터 · 릴리스 전달은 건너뜁니다)."
  run php artisan config:cache
  run php artisan route:cache
else
  run php artisan migrate --force --no-interaction
  if [ "${SEED_DEMO:-true}" = "true" ]; then
    # 봇이 하나도 없을 때만 예시 봇을 넣는다(이미 있으면 건너뛴다)
    run php artisan db:seed --class=PrototypeSeeder --force --no-interaction
  fi
  run php artisan config:cache
  run php artisan route:cache
  # 관리자 계정을 환경 값(ADMIN_EMAIL · ADMIN_PASSWORD)으로 만들거나 맞춘다. 값이 없으면 만들지 않는다(로그인할 수 없다)
  run php artisan admin:ensure --no-interaction
  # 릴리스가 없는 봇은 만들고, 못 보낸 릴리스를 대화 실행 서비스에 보낸다(아직 안 떠 있으면 스케줄러가 1분 뒤 다시 보낸다)
  run php artisan releases:deliver --sync --no-interaction || true
fi

touch /tmp/backend-ready
exec "$@"
