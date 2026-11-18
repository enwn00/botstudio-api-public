# botstudio-api

봇 스튜디오의 서버입니다. 봇과 시나리오를 저장하고, 공개(버전)와 검사를 맡습니다. 관리자 페이지와 챗봇 페이지가 이 서버만 부릅니다.

- Laravel 13 · PHP 8.5 · MySQL
- 함께 띄우는 법은 `botstudio-docker` 저장소의 README 를 봅니다. PHP 는 호스트에 설치하지 않고 컨테이너 안에서 씁니다.

## API

### 관리자용 `/api/v1` — 초안 · 공개 · 설정

| 메서드 | 경로 | 내용 |
|---|---|---|
| GET | `/health` | PHP · Laravel · DB 버전 |
| GET | `/bots` | 봇 목록(흐름 · 공개 이력 · 설정 포함) |
| POST | `/bots` | 봇 만들기 |
| PATCH | `/bots/{bot}` | 이름 · 설명 · 채널 · 인텐트(예시 문장 · 슬롯 · 간편 답변) · 엔터티 · 추론 기준(`nlu`) · 변수 · 평가 세트 · `settings`(스킨 · 인트로) |
| POST | `/bots/{bot}/train` | 학습 — 예시 문장을 모두 추론에 쓰도록 표시하고 학습 시각을 남김 |
| POST | `/bots/{bot}/flows` | 흐름 만들기 |
| PUT | `/bots/{bot}/flows/{flowKey}` | 초안 저장 — 운영 버전은 그대로 |
| DELETE | `/bots/{bot}/flows/{flowKey}` | 흐름 지우기(기본 흐름은 422) |
| POST | `/bots/{bot}/flows/{flowKey}/publish` | 공개 — 검사 후 운영 버전 +1, 이력 추가 |
| POST | `/demo/reset` | 처음 데이터로 되돌리기(`APP_ENV=local` 에서만) |

### 챗봇용 `/api/chat/v1` — 공개된 것만 읽기

| 메서드 | 경로 | 내용 |
|---|---|---|
| GET | `/bots` | 대화할 수 있는 봇(공개된 흐름이 하나라도 있는 봇) |
| GET | `/bots/{bot}` | 그 봇의 스킨 · 인트로 · 인텐트(**학습된 예시만**) · 엔터티 · 추론 기준과, 켜져 있고 공개한 흐름(모듈은 공개만 되어 있으면)의 **운영 그래프** |

초안 그래프, 학습 전 예시, 평가 세트, 공개 이력, 변수 목록은 챗봇용 응답에 넣지 않습니다.

## 구조

```
app/Http/Controllers/Api/    관리자용 (Health · Bot · Flow · Demo)
app/Http/Controllers/Chat/   챗봇용 (Bot)
app/Http/Resources/          BotResource · FlowResource(관리자용) · ChatBotResource(챗봇용)
app/Models/                  Bot · Flow · FlowPublish
app/Support/                 GraphValidator(그래프 · 모듈 호출 검사) · BotNlu(인텐트 · 엔터티 · 추론 기준의 모양과 검사, 학습)
                             BotSettings(스킨 · 인트로 기본값과 검사) · DisplayTime
database/migrations/         bots · flows · flow_publishes · bots.settings · bots.entities · bots.nlu
database/seeders/            PrototypeSeeder + data/prototype-seed.json
tests/Feature/               FlowApiTest · ChatApiTest · NluApiTest · ModuleApiTest
docker/                      개발용 이미지(php-fpm) · entrypoint
```

- 잘못된 요청은 422 와 `errors` 를 돌려주고, 화면은 그 문장을 그대로 보여 줍니다.
- 새 예시 문장이 「학습됨」인지는 보낸 값이 아니라 서버가 정합니다(`BotNlu::normalizeIntents`). 학습은 `/train` 으로만 됩니다.
- 공개할 때 서버가 다시 보는 것: 시작 인텐트, API 도구, 넘어갈 시나리오, 모듈 호출(없는 모듈 · 공개 안 된 모듈 · 돌고 도는 호출), 모듈의 종료 노드.
- 그래프 JSON 의 빈 객체(`{}`)가 배열로 바뀌지 않게 모델 캐스트는 `object` 를 쓰고, 본문은 `ReadsJsonBody` 로 읽습니다.

## 명령

```bash
docker compose exec api php artisan test --compact
docker compose exec api vendor/bin/pint --format agent
docker compose exec api php artisan route:list --path=api
```

## 아직 없는 것

- 로그인 · 권한(지금은 누구나 관리자용 API 를 부를 수 있습니다 — 로컬 전용)
- 대화 실행(지금은 화면 쪽에서 실행). 서버로 옮기는 것이 다음 큰 일입니다
- 추론(인텐트 고르기 · 엔터티 뽑기) — 데이터와 학습 표시는 서버에 있지만 계산은 아직 화면 쪽 엔진이 합니다
- 통계 · 대화 로그(시안 v2 에 있는 것)
