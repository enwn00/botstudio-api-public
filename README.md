# botstudio-api

[![CI](https://github.com/enwn00/botstudio-api-public/actions/workflows/test.yml/badge.svg?branch=main)](https://github.com/enwn00/botstudio-api-public/actions/workflows/test.yml)

> **전체에서 맡는 일**
> - 봇 스튜디오(시나리오 + 문서 답 챗봇을 만드는 도구)에서 **설계 서비스**를 맡습니다 — 관리자가 만드는 봇 · 시나리오 · 지식 문서의 초안을 저장하고 검사합니다.
> - 관리자가 공개하면 공개한 것만 묶은 **릴리스**를 만들어 대화 실행 서비스(`botstudio-runtime`)로 보냅니다.
> - 고객과 직접 대화하지 않고, 실행 서비스의 DB 도 읽지 않습니다.
>
> 전체 구조 · 띄우는 법 · 잰 값은 [botstudio-docker README](https://github.com/enwn00/botstudio-docker-public#readme)에 있습니다.

봇 스튜디오의 설계 서비스입니다. 봇 · 시나리오 · 인텐트 · 엔터티 · 스킨을 저장하고, 검사와 공개(버전)를 맡습니다. 관리자 페이지가 부릅니다.
고객과의 대화는 이 서비스가 아니라 대화 실행 서비스(`botstudio-runtime`)가 합니다. 이 서비스는 고객에게 나가야 하는 내용을 릴리스로 묶어 그쪽에 넘깁니다.

- Laravel 13 · PHP 8.5 · MySQL
- 함께 띄우는 법은 `botstudio-docker` 저장소의 README 를 봅니다. PHP 는 호스트에 설치하지 않고 컨테이너 안에서 씁니다.

## API

### `/api/v1` — 초안 · 공개 · 설정 (관리자 페이지가 부른다)

| 메서드 | 경로 | 내용 |
|---|---|---|
| GET | `/health` | PHP · Laravel · DB 버전 |
| GET | `/auth/me` | 지금 누구로 들어와 있는지(`user`)와 로그인이 필요한 곳인지(`loginRequired` — 읽기 전용 데모는 `false`). 로그인 없이 부른다 |
| POST | `/auth/login` | `email` · `password` 로 로그인 — 세션 쿠키. 틀리면 어느 쪽이 틀렸는지 알리지 않고 422, 1분에 5번 넘게 틀리면 429(`Retry-After`) |
| POST | `/auth/logout` | 로그아웃 — 세션을 버린다 |
| GET | `/bots` | 봇 목록(흐름 · 공개 이력 · 설정 포함) |
| POST | `/bots` | 봇 만들기 |
| PATCH | `/bots/{bot}` | 이름 · 설명 · 채널 · 인텐트(예시 문장 · 슬롯 · 간편 답변) · 엔터티 · 추론 기준(`nlu`) · 변수 · 평가 세트 · `settings`(스킨 · 인트로) |
| POST | `/bots/{bot}/train` | 학습 — 예시 문장을 모두 추론에 쓰도록 표시하고 학습 시각을 남김 |
| GET | `/bots/{bot}/release` | 마지막 릴리스 번호와, 대화 실행 서비스에 반영됐는지(못 보낸 수 · 이유) |
| POST | `/bots/{bot}/release/deliver` | 못 보낸 릴리스 다시 보내기 |
| POST | `/bots/{bot}/flows` | 흐름 만들기 |
| PUT | `/bots/{bot}/flows/{flowKey}` | 초안 저장 — 운영 버전은 그대로 |
| DELETE | `/bots/{bot}/flows/{flowKey}` | 흐름 지우기(기본 흐름은 422) |
| POST | `/bots/{bot}/flows/{flowKey}/publish` | 공개 — 검사 후 운영 버전 +1, 이력 추가. 막는 것: 구조 오류, 없는 인텐트 · 이미 공개된 시나리오와 같은 시작 인텐트, 없는 도구 · 빈 필수 입력, 공개 전이거나 꺼진 시나리오로 넘어가기, 공개 안 된 모듈 · 돌고 도는 호출, 없거나 공개 전인 문서를 찾는 문서 검색 노드 |
| GET | `/bots/{bot}/knowledge` | 지식 문서 목록(초안 · 공개본 · 조각 수) |
| POST | `/bots/{bot}/knowledge` | 문서 만들기(초안) — `id`(없으면 만듦) · `title` · `body`(마크다운) |
| POST | `/bots/{bot}/knowledge/upload` | `.md` · `.txt` 파일(UTF-8, 200KB 까지)을 초안으로. 제목은 맨 위 `#` 제목, 없으면 파일 이름 |
| PUT | `/bots/{bot}/knowledge/{docKey}` | 초안 저장 — 공개본은 그대로 |
| POST | `/bots/{bot}/knowledge/{docKey}/publish` | 공개 — 공개본 +1, 릴리스가 새로 생김 |
| DELETE | `/bots/{bot}/knowledge/{docKey}` | 지우기 — 공개된 시나리오의 문서 검색 노드가 찾고 있으면 422 |
| GET | `/bots/{bot}/knowledge/{docKey}/chunks` | 초안을 나눈 조각 미리보기 |
| POST | `/bots/{bot}/preview/sessions` · `/preview/sessions/{id}/input` | 테스트 탭 — 초안 스냅샷을 만들어 대화 실행 서비스의 미리보기로 넘긴다(릴리스와 상관없음). 읽기 전용 데모에서는 「바깥 가져오기 끔」(`fetch: false`)을 붙여 넘긴다 — 저장하지 않은 웹 콘텐츠 주소 · 이미지 주소를 서버가 가져오지 않는다 |
| POST | `/bots/{bot}/preview/node` | 노드 하나의 미리보기(목록 설정 창) — 저장하기 전의 노드 설정과 시험 값으로 고객에게 보일 메시지. 읽기 전용 데모에서는 403 |
| POST | `/bots/{bot}/preview/tool` | 등록 도구 시험 호출(목록 설정 창) — 저장된 봇 설정의 도구를 시험 값으로 부른다. 읽기 전용 데모에서는 403 |
| POST | `/bots/{bot}/preview/options` | API 선택지 시험 호출(입력 폼 설정 창) — 저장하기 전의 항목 설정 `field`(`source` 포함)와 도구 입력마다의 시험 값 `inputs` 로 꺼낸 보기 앞 10개 · 개수 · 상태. 도구는 저장된 봇 설정에서 읽는다. 읽기 전용 데모에서는 「바깥 가져오기 끔」을 붙여 예시 API 도구만 부른다 |
| POST | `/bots/{bot}/preview/classify` | 문장들을 어디로 보낼지(의도 테스트 · 평가 세트 · 빠른 메뉴 확인) |
| POST | `/bots/{bot}/preview/knowledge` | 검색 시험 — 초안 지식으로 찾은 조각 · 점수와 만든 답 |
| POST | `/bots/{bot}/ai/draft` | 말로 만들기 — `prompt` · `tools` 로 Claude 가 그래프를 만들고 공개 검사로 본 뒤 돌려준다(저장하지 않음, 막히면 오류를 넣어 최대 2번 다시). 키(`ANTHROPIC_API_KEY`)가 없으면 503. 실제 키로 부르는 것은 보류(사용자 지시로 비공개 유지) |
| GET | `/bots/{bot}/conversations` · `/bots/{bot}/conversations/{sessionId}` | 대화 기록 — 고객과 실제로 나눈 대화의 목록과, 대화 하나의 메시지 · 실행 기록. 대화 실행 서비스에서 읽어 온다(다른 봇의 대화는 404). 읽기 전용 데모에서는 403 |
| GET | `/bots/{bot}/conversations/stats?days=7` | 최근 며칠의 대화를 결과별로 센 것과 못 알아들은 말(가려서, 많이 나온 순). 읽기 전용 데모에서는 403 |
| GET | `/metrics` | 대화 턴 지표 — 대화 실행 서비스의 `/internal/metrics` 를 그대로 넘김(아래 「지표 API」). 읽기 전용 데모에서는 403 |
| GET | `/demo/reset` | 되돌리면 다시 넣을 예시 봇 · 그대로 남는 봇(`APP_ENV=local` 에서만) |
| POST | `/demo/reset` | 처음 데이터로 되돌리기 — 예시 봇만 다시 넣고 다른 봇은 남김(`APP_ENV=local` 에서만) |

### 지표 API — `GET /api/v1/metrics` (3-9)

관리자가 로그인한 뒤 부르면, 설계 서비스가 내부 비밀(`X-Internal-Secret`)을 붙여 대화 실행 서비스의 `GET /internal/metrics` 를 읽고 받은 JSON 을 고치지 않고 `{"data": …}` 로 감싸 돌려준다. 안에는 최근 창(`window`) · 서비스를 띄운 뒤 누적(`total`) · 나누기 결과별(`byRoute`) · 턴 안 단계별 시간(`byStage`, p50 · p95)이 있다. 모양과 실제 값은 docker 저장소 `docs/로그_지표.md`. 대화 실행 서비스 주소는 설정값 `RUNTIME_URL`(`services.runtime.url`)이다. 로그인하지 않으면 401, 주소가 비었거나 대화 실행 서비스가 응답하지 않으면 503 과 짧은 안내 문장, 내부 비밀이 틀리거나 서비스가 오류를 내면 502, 읽기 전용 데모에서는 runtime 을 부르지 않고 403. 시험: `tests/Feature/MetricsApiTest.php`.

## 구조

```
app/Http/Controllers/Api/    Health · Bot · Flow · Release · Demo · Metrics
app/Http/Resources/          BotResource · FlowResource
app/Models/                  Bot · Flow · FlowPublish · BotRelease
app/Console/Commands/        DeliverReleases(`releases:deliver`) · PruneReleases(`releases:prune`)
routes/console.php           스케줄 — 1분마다 `releases:deliver`, 하루에 한 번 `releases:prune`(겹쳐 돌리지 않음)
app/Support/                 ReleaseSnapshot(공개 스냅샷 만들기) · ReleasePublisher(릴리스 저장 · 실행 서비스로 보내기)
                             GraphValidator(그래프 · 모듈 호출 검사) · ListRules(목록 노드의 상한 · 틀 · CSS 저장 규칙 — 대화 실행 서비스의 list.ts 와 같다) · BotNlu(인텐트 · 엔터티 · 추론 기준의 모양과 검사, 학습)
                             BotSettings(스킨 · 인트로 기본값과 검사) · DisplayTime
database/migrations/         bots · flows · flow_publishes · bots.settings · bots.entities · bots.nlu · bot_releases
database/seeders/            PrototypeSeeder + data/prototype-seed.json
tests/Feature/               HTTP 로 부르는 테스트 — Flow · Nlu · Module · PublishCheck · Release · Settings · ReleaseSchedule
tests/Unit/Support/          HTTP · DB 없이 보는 검사 규칙 — GraphValidator · ListRules · BotNlu · BotSettings
docker/                      개발용 이미지(php-fpm) · entrypoint
.github/workflows/           CI — pint 와 테스트
```

- 잘못된 요청은 422 와 `errors` 를 돌려주고, 화면은 그 문장을 그대로 보여 줍니다.
- **로그인** — `/health` 와 `/auth/*` 말고는 로그인해야 쓴다(`RequireAdminLogin`, 아니면 401). 세션 쿠키 방식이고, 요청 위조는 프레임워크의 `PreventRequestForgery` 가 막는다(같은 출처에서 온 요청이거나 `X-XSRF-TOKEN` 이 맞아야 함, 아니면 419). 읽기 전용 데모는 로그인 없이 보기만 된다.
- **관리자 계정** — 서비스가 뜰 때 `php artisan admin:ensure` 가 환경 값(`ADMIN_EMAIL` · `ADMIN_PASSWORD` · `ADMIN_NAME`)으로 만들거나 맞춘다. 값이 없으면 만들지 않는다. 비밀번호는 해시해 두고, 운영 환경에서는 12자 이상이어야 한다. 화면에서 가입하는 기능은 없다.
- 새 예시 문장이 「학습됨」인지는 보낸 값이 아니라 서버가 정합니다(`BotNlu::normalizeIntents`). 학습은 `/train` 으로만 됩니다.
- 공개할 때 서버가 다시 보는 것: 시작 인텐트, API 도구, 넘어갈 시나리오, 모듈 호출(없는 모듈 · 공개 안 된 모듈 · 돌고 도는 호출), 모듈의 종료 노드.
- 그래프 JSON 의 빈 객체(`{}`)가 배열로 바뀌지 않게 모델 캐스트는 `object` 를 쓰고, 본문은 `ReadsJsonBody` 로 읽습니다.

## 릴리스 — 대화 실행 서비스로 넘기는 것

고객에게 나가는 내용(공개된 시나리오 · 학습된 예시 · 엔터티 · 추론 기준 · 스킨 · 인트로)이 바뀌면 봇의 릴리스 번호를 올리고 그 한 벌을 `bot_releases` 에 저장한 다음, 대화 실행 서비스(`botstudio-runtime`)의 내부 API 로 보냅니다.

- 저장이 끝날 때마다 내용을 마지막 릴리스와 견줘, 다를 때만 새 릴리스를 만듭니다. 초안 저장으로는 릴리스가 생기지 않습니다.
- 먼저 저장하고 나서 보냅니다. 실행 서비스가 응답하지 않아도 관리자의 저장은 실패하지 않고, 못 보낸 것은 다음 저장 · [다시 보내기] · 시작할 때 · `releases:deliver` 로 다시 보냅니다.
- `releases:deliver` 는 스케줄로 **1분마다** 돕니다(`routes/console.php`). compose 의 `api-scheduler` 컨테이너가 `php artisan schedule:work` 로 돌립니다. 그래서 실행 서비스가 멈췄다 다시 뜨면 1분 안에 밀린 릴리스가 갑니다.
- 릴리스는 내용이 바뀔 때마다 한 벌씩 늘어납니다. `releases:prune` 이 하루에 한 번(04:10) 전달이 끝난 옛 것을 지우고, 봇마다 최신 `RELEASE_KEEP` 건(기본 20)과 아직 못 보낸 것은 남깁니다. 가장 새 릴리스는 늘 남아서 번호가 이어집니다.
- 보낼 주소와 비밀은 환경 값입니다: `RUNTIME_URL`, `INTERNAL_SECRET`. 주소가 비어 있으면 저장만 하고 보내지 않습니다.
- 계약과 순서는 `botstudio-docker/docs/설계_MSA_전환.md` 에 있습니다. 예전의 챗봇용 API(`/api/chat/v1`)는 챗봇 페이지가 실행 서비스로 옮겨 가면서 없앴습니다.

## 명령

```bash
docker compose exec api php artisan test --compact
docker compose exec api vendor/bin/pint --format agent
docker compose exec api php artisan route:list --path=api
docker compose exec api php artisan releases:deliver            # 못 보낸 릴리스 다시 보내기, 지운 봇을 실행 서비스에서 내리기
docker compose exec api php artisan releases:prune --keep=20    # 전달이 끝난 옛 릴리스 지우기(봇마다 최신 20건은 남김)
docker compose exec api php artisan releases:deliver --latest   # 실행 서비스의 저장소를 비웠을 때: 봇마다 마지막 릴리스를 다시 보낸다
docker compose exec api php artisan schedule:list               # 스케줄 확인
docker compose logs -f api-scheduler                            # 스케줄이 도는 기록
```

## 아직 없는 것

- 권한 구분(지금은 관리자 계정 하나뿐입니다), 화면에서 계정 만들기 · 비밀번호 바꾸기
- 대화 실행과 추론(인텐트 고르기 · 엔터티 뽑기) — 이 서비스가 아니라 `botstudio-runtime` 이 맡습니다. 여기는 데이터와 학습 표시, 릴리스 전달까지입니다. 관리자 테스트 탭은 아직 화면 쪽 엔진 사본으로 돕니다
- 통계 · 대화 로그(시안 v2 에 있는 것)
