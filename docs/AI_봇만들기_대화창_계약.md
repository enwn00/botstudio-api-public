# AI 봇 만들기 대화 창 — 서버 계약(AIB-D, AIB-11 ~ 15)

화면(관리자 앱)이 부르는 설계 서비스(api) 경로와, api 가 대화 실행 서비스(runtime)에 넘기는 내부 경로의 모양이다.
화면은 api 만 부른다. 관리자 로그인 · CSRF 는 다른 관리자 API 와 같다.

## 1. 흐름 한눈에

```
[자료 넣기] ──▶ POST …/ai-builder/materials   (자료마다 한 번, 지식 문서 초안이 됨)
[보내기]   ──▶ POST …/ai-builder/runs          (문장 + 자료 문서 키)
                 running(planning) ─ 에이전트가 읽고 show_plan ─▶ waiting(confirm)  ← 계획 카드
[이대로 만들기] ▶ POST …/runs/{id}/confirm      ─▶ running(building) ─▶ ended(done) + 끝 보고
[고쳐 줘]      ▶ POST …/runs/{id}/messages     ─▶ running(planning) ─▶ waiting(confirm) (계획 다시)
[멈추기]       ▶ POST …/runs/{id}/stop         ─▶ ended(cancelled) (저장한 초안은 남음)
진행 보기      ◀ GET  …/runs/{id}?after={seq}  (돌 동안 1~2초마다)
```

- **확인 전 쓰기 막기(AIB-12)**: `phase` 가 `planning` 인 동안 쓰기 도구(save_entities · save_intents · save_flow · save_knowledge · save_evals)는 거절된다.
  두 겹으로 막는다. runtime 이 대화 상태(`phase`)로 도구를 거절하고, api 도 실행 토큰에 확인 표시(`confirmed_at`)가 없으면 도구 경로의 쓰기를 409 로 거절한다.
  읽기(read_bot · read_doc · classify · test_chat · run_evals)는 확인 전에도 된다.
- 공개 · 학습 도구는 없다. 끝 보고에는 기존 화면으로 가는 링크만 있다.
- 한 봇에 `running` 인 실행은 하나. `waiting` 인 실행이 있을 때 새로 시작하면 그 실행은 `ended(cancelled)` 로 닫힌다.

## 2. 관리자 → api 경로

뿌리: `/api/v1/bots/{bot}/ai-builder`. 실패는 다른 API 와 같이 `{message, errors?}`.

### 2.1 `POST /materials` — 자료 넣기(AIB-11)

4-K 의 지식 문서 경로(올리기 · URL 받기 · 글 넣기)를 그대로 써서 **지식 문서 초안**을 만든다(공개하지 않음).

| 보내는 것 | 모양 |
|---|---|
| 파일 | `multipart/form-data`, 칸 `file` (4-K 올리기와 같은 형식 · 크기 제한) |
| URL | JSON `{"type":"url","url":"https://…"}` (4-K URL 받기와 같은 허용 규칙) |
| 붙여 넣은 글 | JSON `{"type":"text","title":"환불 규정","body":"…"}` (title 1~80자, body 는 지식 문서 본문 상한까지 — 문서 넣기와 같은 규칙) |

응답 201:
```json
{ "data": { "docKey": "k94xzhgxd", "title": "환불 규정", "source": "file|url|text", "chunks": 3, "truncated": false } }
```
에러: 422(형식 · 크기 · 허용되지 않은 주소), 502(URL 을 받지 못함).

### 2.2 `POST /runs` — 시작

```json
{ "prompt": "환불 문의 받는 봇 만들어 줘", "materials": ["k94xzhgxd"] }
```
- `prompt` 1~2000자, `materials` 는 이 봇의 지식 문서 키 0~10개(없으면 생략).
- 에이전트에게는 문장과 함께 「자료 문서: 키 · 제목」 목록만 간다. 글은 `read_doc` 도구로 읽는다.

응답 202:
```json
{ "data": { "id": "f860…(32자)", "mode": "claude|mock", "modeLabel": "흉내(시험용, 모델을 부르지 않음)",
            "limits": { "maxTokensPerCall": 16000, "maxToolRounds": 40, "maxTotalTokens": 300000 } } }
```
에러: 422(문장 · 자료 키 · 준비 안 된 모드), 409(이 봇에서 이미 도는 실행), 503(runtime 이 닿지 않음).

### 2.3 `GET /runs/{id}?after={seq}` — 진행 보기(AIB-13)

`after` 를 주면 그보다 뒤의 진행 줄만 온다(없으면 전부). 돌 동안(`status=running`) 1~2초마다 부르면 된다.

```json
{ "data": {
  "id": "…", "botId": "…", "mode": "mock",
  "status": "running | waiting | ended",
  "phase": "planning | building",
  "waitingFor": "confirm | reply | null",
  "plan": { "summary": "…", "items": [{ "kind": "intent|entity|scenario|doc|eval", "name": "…" }],
            "counts": { "intent": 2, "entity": 1, "scenario": 1, "doc": 1, "eval": 3 } } ,
  "usage": { "input": 0, "output": 0, "cacheRead": 0, "cacheWrite": 0, "total": 0 },
  "limits": { "maxTokensPerCall": 16000, "maxToolRounds": 40, "maxTotalTokens": 300000 },
  "events": [ /* 2.4 */ ],
  "lastSeq": 12,
  "stop": null,
  "report": null
} }
```
- `plan` 은 계획이 나오기 전 `null`. `stop` 은 `ended` 일 때만 `{reason, message, category?, status?}`(AIB-B 의 멈춤 까닭 그대로).
- `report` 는 만들기 차례가 끝나면 채워지고, 그 실행은 `ended` + `stop.reason=done` 으로 닫힌다(2.5). 더 고칠 것은 새 실행(2.2)으로 보낸다. 예전에 `waiting(reply)` + 끝 보고로 남은 기록도 `ended(done)` 으로 읽힌다.
- 다른 봇의 실행 id 는 404.

### 2.4 진행 줄(events)

모든 줄에 `seq`(1부터 늘어나는 수) · `at`(ISO 시각) · `type` 이 있다.

| type | 더 있는 칸 | 화면에서 |
|---|---|---|
| `user` | `kind: prompt|revise|reply|confirm`, `text`, `materials: [{docKey,title}]` | 관리자 말풍선 |
| `assistant` | `text` | 에이전트 말풍선(차례마다 글이 있을 때만) |
| `plan` | `plan`(2.3 과 같은 모양) | 계획 카드 — [이대로 만들기] · [고쳐 줘] |
| `tool` | `tool`, `ok: bool`, `line` | 진행 한 줄. 예: 「인텐트 2개 저장」, 「평가 3문장 중 2 맞음」, 거절이면 `ok=false` 와 까닭 |
| `waiting` | `for: confirm|reply` | 입력 창을 연다 |
| `report` | `report`(2.5) | 끝 보고 카드 |
| `stopped` | `stop`, `saved: bool`(멈추기 전까지 저장한 초안이 있는가, 옛 기록에는 없음) | `stop.message`. 「이미 저장한 초안은 남아 있습니다」는 `saved` 가 참일 때만 붙인다 |

### 2.5 끝 보고(AIB-15)

```json
{
  "flows": [{ "key": "ai_refund_request", "name": "환불 접수", "live": false, "liveVersion": null, "link": "/b/{bot}/flows/ai_refund_request?versions=1" }],
  "docs":  [{ "key": "k94xzhgxd", "title": "환불 규정", "live": false, "link": "/b/{bot}/knowledge" }],
  "intents": { "added": ["환불 요청"], "extended": [] },
  "entities": ["order_no"],
  "evals": { "total": 3, "correct": 2, "rate": 67, "wrong": [{ "q": "…", "expect": "…", "got": "…" }] },
  "unresolved": ["평가 「환불 처리 언제 돼요」가 「문서 · 환불 규정」으로 감", "save_flow: …(거절 까닭)"],
  "notSaved": ["시나리오 「환불 접수」"],
  "summary": "초안을 만들었습니다: 인텐트 「환불 요청」, 엔터티 「order_no」, …\n저장 못 함: 시나리오 「환불 접수」.\n에이전트의 마지막 글",
  "usage": { "input": 0, "output": 0, "cacheRead": 0, "cacheWrite": 0, "total": 0 }
}
```
- `flows[].link` 는 흐름 편집기에서 판 비교 창(4-V)을 여는 주소다(`versions=1` 을 화면이 읽어 판 비교 창을 연다). 공개도 거기서 한다.
- `evals` 는 이 실행의 마지막 run_evals 결과(부르지 않았으면 `null`).
- `unresolved` 는 틀린 평가 문장과 끝내 거절된 도구 줄.
- `flows[].liveVersion` 은 그 시나리오의 운영 판 번호(공개 전이면 `null`). 이 실행은 자기가 만든 시나리오만 고칠 수 있어, 실행 중에 관리자가 공개한 경우에만 숫자가 온다.
- `notSaved` 는 저장이 끝내 거절된 것의 이름(엔터티 · 인텐트 · 시나리오 · 지식 문서 · 평가 문장 수).
- `summary` 첫 줄은 계획이 아니라 실제로 저장된 것이다. 멈춘 실행이면 「멈추기 전까지 저장한 초안: …」. 저장 못 한 것이 있으면 다음 줄에 「저장 못 함: …」, 그 뒤에 에이전트의 마지막 글이 붙는다.

### 2.6 `POST /runs/{id}/confirm` — 이대로 만들기(AIB-12)

본문 없음. 계획이 있고 아직 확인 전(`status=waiting`, `phase=planning`, `plan` 있음)일 때만 받는다. 실행 토큰에 확인 표시를 하고 runtime 에 이어 가기를 맡긴다. 202 `{data: RunView}`.
409: 확인할 계획이 없음(도는 중 · 이미 확인함 · 끝남).

### 2.7 `POST /runs/{id}/messages` — 고쳐 줘 · 이어 말하기

```json
{ "text": "인텐트에 배송 문의도 넣어 줘", "materials": ["…"] }
```
`status=waiting` 일 때만. 확인 전(`phase=planning`)이면 「고쳐 줘」(계획을 다시 세움), 만들기 중(`phase=building`) 에이전트가 물어 기다리면 이어 말하기. 끝 보고를 낸 실행은 닫혀 있어 409 다. 말은 단계를 바꾸지 않는다 — 단계를 바꾸는 것은 확인(2.6)뿐이다. 202 `{data: RunView}`(`events` 는 비어 있을 수 있으니 이어서 2.3 을 읽는다). 422: 빈 말 · 없는 자료 키. 409: 도는 중 · 끝남.

### 2.8 `POST /runs/{id}/stop` — 멈추기(AIB-14)

도는 중이면 지금 차례가 끝난 뒤 멈추고, 기다리는 중이면 바로 닫는다. 어느 쪽이든 결과는 `ended` + `stop.reason=cancelled`. 저장한 초안은 남는다. 200 `{data:{stopping:true}}`.

### 2.9 `GET /runs` — 이 봇의 최근 실행

창을 다시 열 때 이어 볼 실행을 찾는다. 200 `{data:[{id, status, waitingFor, prompt, createdAt, updatedAt}]}`(최근 20개, 시각은 ms).

### 2.10 `GET /api/v1/ai-builder/settings` — 모드 · 키 · 한도(봇 밖 경로)

창을 열 때 지금 쓸 모드와 새 실행의 한도를 읽는다. `PUT` 으로 키 · 모드를 바꿔도 같은 모양이 온다.

```json
{ "data": {
  "mode": "auto | claude | ollama | mock",
  "effective": "claude | ollama | mock | null",
  "effectiveLabel": "…", "note": "…",
  "key": { "saved": true, "last4": "abcd", "savedAt": "…", "unreadable": false },
  "ollama": { "on": false, "model": null },
  "limits": { "maxTokensPerCall": 16000, "maxToolRounds": 40, "maxTotalTokens": 300000 }
} }
```
- `limits` 는 새 실행에 붙는 한도로, 2.2 · 2.3 의 `limits` 와 같은 값이다(runtime `GET /internal/ai-builder/status` 에서 읽음). runtime 에 닿지 않으면 `null`.
- 키 원문은 어디에도 오지 않는다.

## 3. api → runtime 내부 경로(화면은 부르지 않음)

`X-Internal-Secret` 은 지금과 같고, Claude 모드일 때만 키를 `X-AI-Key` 머리로 싣는다. 실행 토큰은 runtime 메모리에만 둔다.

| 경로 | 본문 | 응답 |
|---|---|---|
| `POST /internal/ai-builder/runs` | `{botId, prompt, mode, materials:[{docKey,title}], agent:{url,token}}` | 202 `{id}` · 409 도는 중 |
| `POST /internal/ai-builder/runs/:id/continue` | `{kind: confirm|message, text, materials:[{docKey,title}], agent:{url,token}}` — 모드는 시작할 때의 것 | 202 RunView · 409 기다리는 중이 아님 · 확인할 계획 없음 |
| `GET /internal/ai-builder/runs/:id?after=` | — | RunView(2.3) |
| `POST /internal/ai-builder/runs/:id/stop` | — | `{stopping}` |
| `GET /internal/ai-builder/bots/:botId/runs` | — | 2.9 의 목록 |
| `GET /internal/ai-builder/status` | — | `{ollama:{on,model}, key:{received,last4}, limits}` — `limits` 는 2.10 의 값 |

- 토큰은 실행이 돌 때만 산다. api 는 시작 · 이어 가기마다 토큰을 새로 발급해 넘기고(`made` · `confirmed_at` 은 이어받음), 도는 중이 아닌 실행을 읽으면 회수한다.
- 기다리는 실행은 메모리에 남지 않는다. 이어 가기는 저장된 대화(messages)에 관리자 말을 붙여 다시 돈다.

## 4. 에이전트 도구 경로에 더해지는 것

- `GET /api/v1/ai-agent/bots/{bot}/knowledge/{docKey}` — 자료 문서 읽기(`read_doc`). 읽기라 확인 전에도 된다.
- 쓰기 경로(`POST entities · intents · flows · knowledge · evals`, `PUT flows/* · knowledge/*`)는 토큰에 `confirmed_at` 이 없으면 409 「관리자가 계획을 확인하기 전에는 초안을 쓸 수 없습니다.」
