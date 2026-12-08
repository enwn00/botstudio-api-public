<?php

namespace App\Support;

use App\Models\Bot;
use App\Models\BotRelease;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 릴리스를 만들고 대화 실행 서비스에 보낸다.
 * 먼저 저장하고 나서 보내므로, 실행 서비스가 응답하지 않아도 관리자의 저장은 실패하지 않는다.
 */
final class ReleasePublisher
{
    /**
     * 봇에서 「고객에게 나가는 내용」이 마지막 릴리스와 달라졌으면 새 릴리스를 만든다. 그리고 이 봇의 못 보낸 릴리스를 보낸다.
     * 초안 저장처럼 나가는 내용을 바꾸지 않는 변경에서는 릴리스가 생기지 않는다.
     */
    public function sync(Bot $bot, string $reason): ?BotRelease
    {
        $bot = $bot->fresh(['flows']);
        $content = ReleaseSnapshot::content($bot);
        $hash = ReleaseSnapshot::hash($content);

        $created = DB::transaction(function () use ($bot, $reason, $content, $hash): ?BotRelease {
            // 번호 · 해시만 읽는다 — 스냅샷(큰 JSON)을 든 채 정렬하면 MySQL 이 「Out of sort memory」로 실패한다
            $last = BotRelease::query()->where('bot_id', $bot->id)->orderByDesc('number')->lockForUpdate()->first(['id', 'number', 'content_hash']);
            if ($last !== null && $last->content_hash === $hash) {
                return null;
            }
            $number = ($last->number ?? 0) + 1;

            return BotRelease::create([
                'bot_id' => $bot->id,
                'number' => $number,
                'reason' => $reason,
                'content_hash' => $hash,
                'snapshot' => ReleaseSnapshot::build($bot, $number, $reason, $content),
            ]);
        });

        $this->deliverPending($bot->id);

        return $created?->fresh();
    }

    /**
     * 못 보낸 릴리스를 번호 순서대로 보낸다. 하나가 실패하면 그 봇의 나머지는 다음 기회에 보낸다.
     *
     * @return int 이번에 전달한 릴리스 수
     */
    public function deliverPending(?string $botId = null): int
    {
        $delivered = 0;
        $failedBots = [];
        // 순서는 id · 봇 · 번호만 들고 정한다(스냅샷을 든 채 정렬하지 않게). 스냅샷은 보낼 때 한 줄씩 읽는다
        $pending = BotRelease::query()->pending()->when($botId !== null, fn ($query) => $query->where('bot_id', $botId))->orderBy('bot_id')->orderBy('number')->get(['id', 'bot_id']);
        foreach ($pending as $row) {
            if (isset($failedBots[$row->bot_id])) {
                continue;
            }
            // 그 사이 지워졌거나 다른 요청이 이미 보낸 것은 건너뛴다
            $release = BotRelease::query()->pending()->find($row->id);
            if ($release === null) {
                continue;
            }
            if ($this->deliver($release)) {
                $delivered++;
            } else {
                $failedBots[$release->bot_id] = true;
            }
        }

        return $delivered;
    }

    /**
     * 설계 서비스에 더는 없는 봇을 실행 서비스에서 내린다(그 봇의 릴리스도 지운다). 지운 봇이 고객에게 계속 나가지 않게 한다.
     * 실행 서비스가 가진 봇 목록과 견줘서 하므로, 이번에 실패해도 다음에 부를 때 다시 맞춰진다.
     * 봇이 하나도 없을 때는 아무것도 하지 않는다(처음 데이터를 넣기 전이나 장애 때 전부 내리는 일을 막는다).
     *
     * @return list<string> 이번에 내린 봇
     */
    public function withdrawRemoved(): array
    {
        $existing = Bot::query()->pluck('id')->all();
        $url = rtrim((string) config('services.runtime.url'), '/');
        if ($existing === [] || $url === '') {
            return [];
        }
        // 지운 봇의 못 보낸 릴리스가 나중에 다시 나가지 않게 한다
        BotRelease::query()->whereNotIn('bot_id', $existing)->delete();

        $withdrawn = [];
        try {
            $held = $this->runtime()->get("{$url}/internal/bots");
            foreach ($held->successful() ? (array) $held->json('bots', []) : [] as $bot) {
                $botId = (string) ($bot['id'] ?? '');
                if ($botId !== '' && ! in_array($botId, $existing, true) && $this->runtime()->delete("{$url}/internal/bots/{$botId}")->successful()) {
                    $withdrawn[] = $botId;
                }
            }
        } catch (ConnectionException $exception) {
            Log::warning('지운 봇을 대화 실행 서비스에서 내리지 못했습니다. 다음 전달 때 다시 맞춥니다.', ['error' => $exception->getMessage()]);
        }

        return $withdrawn;
    }

    /**
     * 전달이 끝난 옛 릴리스를 지운다. 봇마다 번호가 큰 것부터 keep 건은 남기고, 아직 못 보낸 것도 남긴다(순서대로 보내야 하므로).
     * 가장 새 릴리스는 늘 남는다 — 다음 릴리스의 번호와 「내용이 달라졌는가」를 거기서 잇는다.
     *
     * @return int 지운 릴리스 수
     */
    public function prune(int $keep): int
    {
        $keep = max(1, $keep);
        $removed = 0;
        foreach (BotRelease::query()->distinct()->pluck('bot_id') as $botId) {
            // 남길 가장 작은 번호(번호가 큰 것부터 keep 번째). 릴리스가 keep 건 이하면 지울 것이 없다
            $oldestKept = BotRelease::query()->where('bot_id', $botId)->orderByDesc('number')->skip($keep - 1)->take(1)->value('number');
            if ($oldestKept === null) {
                continue;
            }
            $removed += BotRelease::query()->where('bot_id', $botId)->where('number', '<', $oldestKept)->whereNotNull('delivered_at')->delete();
        }

        return $removed;
    }

    /**
     * 관리자 화면에 보여 줄 상태.
     *
     * @return array{number: ?int, deliveredAt: string, pending: int, error: string}
     */
    public function status(string $botId): array
    {
        $latest = BotRelease::query()->where('bot_id', $botId)->orderByDesc('number')->first(['id', 'number', 'delivered_at']);
        $lastError = BotRelease::query()->pending()->where('bot_id', $botId)->orderBy('number')->value('last_error');

        return [
            'number' => $latest?->number,
            'deliveredAt' => DisplayTime::short($latest?->delivered_at),
            'pending' => BotRelease::query()->pending()->where('bot_id', $botId)->count(),
            'error' => (string) ($lastError ?? ''),
        ];
    }

    /** 릴리스 하나를 실행 서비스의 내부 API 로 보낸다. 같은 릴리스를 여러 번 보내도 결과가 같아서 다시 보내도 된다. */
    private function deliver(BotRelease $release): bool
    {
        $url = rtrim((string) config('services.runtime.url'), '/');
        if ($url === '') {
            $release->update(['last_error' => '대화 실행 서비스의 주소(RUNTIME_URL)가 설정되지 않았습니다.']);

            return false;
        }

        try {
            $response = $this->runtime()
                ->withBody(json_encode($release->snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'application/json')
                ->put("{$url}/internal/bots/{$release->bot_id}/releases/{$release->number}");
        } catch (ConnectionException $exception) {
            // 관리자 화면에는 사람이 읽을 문장만 남기고, 기술 오류 원문은 로그에 둔다
            Log::warning('릴리스를 대화 실행 서비스에 보내지 못했습니다.', ['bot' => $release->bot_id, 'release' => $release->number, 'error' => $exception->getMessage()]);

            return $this->failed($release, '대화 실행 서비스가 응답하지 않습니다. 서비스가 떠 있는지 확인한 뒤 다시 보내 주세요.');
        }

        if (! $response->successful()) {
            $detail = implode(' / ', (array) $response->json('errors', [])) ?: (string) $response->json('message', '');

            return $this->failed($release, trim("대화 실행 서비스가 받지 않았습니다({$response->status()}). {$detail}"));
        }

        $release->update(['delivered_at' => now(), 'attempts' => $release->attempts + 1, 'last_error' => null]);

        return true;
    }

    /** 실행 서비스의 내부 API 를 부르는 요청 — 나눠 가진 비밀을 싣고, 오래 기다리지 않는다. */
    private function runtime(): PendingRequest
    {
        return app(RuntimeClient::class)->request();
    }

    private function failed(BotRelease $release, string $error): bool
    {
        $release->update(['attempts' => $release->attempts + 1, 'last_error' => mb_substr($error, 0, 300)]);

        return false;
    }
}
