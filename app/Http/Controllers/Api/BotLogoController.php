<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReadsJsonBody;
use App\Http\Controllers\Controller;
use App\Http\Resources\BotResource;
use App\Models\Bot;
use App\Models\BotLogo;
use App\Support\BotLogoImage;
use App\Support\ReleasePublisher;
use App\Support\SaveRevision;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * 봇 로고 — 챗봇 모양(스킨)에 둔다. 올리기 · 지우기는 스킨 저장과 같은 판(settingsBaseRev)으로 충돌을 막고,
 * 바뀌면 릴리스가 새로 생겨 채팅 화면에 나간다.
 */
class BotLogoController extends Controller
{
    use ReadsJsonBody;

    /** 관리자 화면에서 보는 로고 그림 */
    public function show(Bot $bot): Response
    {
        $logo = $bot->logo;
        abort_if($logo === null, 404, '로고가 없습니다.');

        return response((string) base64_decode($logo->data, true), 200, [
            'Content-Type' => $logo->type,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /** 올리기(바꾸기) — multipart file, 고르면 settingsBaseRev */
    public function store(Request $request, Bot $bot, ReleasePublisher $releases): BotResource
    {
        $this->guard($request->input('settingsBaseRev'), $bot);
        $request->validate(['file' => ['required', 'file']], [
            'file.required' => '올릴 로고 그림을 골라 주세요.',
            'file.file' => '그림을 올리지 못했습니다. 크기가 너무 크면 줄여 주세요.',
        ]);
        /** @var UploadedFile $file */
        $file = $request->file('file');
        $bytes = (string) file_get_contents($file->getRealPath());
        $meta = BotLogoImage::inspect($bytes);
        if (is_string($meta)) {
            $this->failWith('file', [$meta]);
        }
        DB::transaction(function () use ($bot, $bytes, $meta): void {
            BotLogo::updateOrCreate(['bot_id' => $bot->id], ['type' => $meta['type'], 'hash' => $meta['hash'], 'data' => base64_encode($bytes)]);
            $settings = $bot->settings ?? [];
            $settings['skin'] = [...(is_array($settings['skin'] ?? null) ? $settings['skin'] : []), 'logo' => $meta];
            $bot->settings = $settings;
            $bot->save();
        });
        $releases->sync($bot, 'logo_saved');

        return new BotResource($bot->fresh());
    }

    /** 지우기 — 봇 얼굴 + 봇 이름으로 돌아간다. 고르면 settingsBaseRev(JSON 본문이나 주소의 ?settingsBaseRev=) */
    public function destroy(Request $request, Bot $bot, ReleasePublisher $releases): BotResource
    {
        $this->guard($request->input('settingsBaseRev'), $bot);
        if (BotLogoImage::metaOf($bot->settings) !== null || $bot->logo !== null) {
            DB::transaction(function () use ($bot): void {
                $bot->logo()->delete();
                $settings = $bot->settings ?? [];
                if (is_array($settings['skin'] ?? null)) {
                    unset($settings['skin']['logo']);
                }
                $bot->settings = $settings;
                $bot->save();
            });
            $releases->sync($bot, 'logo_deleted');
        }

        return new BotResource($bot->fresh());
    }

    private function guard(mixed $baseRev, Bot $bot): void
    {
        SaveRevision::guard((object) ['baseRev' => $baseRev], BotResource::settingsRevOf($bot));
    }
}
