<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\BotRelease;
use App\Support\BotLogoImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** 봇 로고 — 올리기 · 바꾸기 · 지우기, 받는 그림 검사, 저장 충돌, 릴리스로 나가기 */
class BotLogoApiTest extends TestCase
{
    use RefreshDatabase;

    /** 머리만 있는 PNG — 그림 크기 검사는 머리(IHDR)만 읽는다 */
    private static function png(int $width = 64, int $height = 64, int $padTo = 0): string
    {
        $ihdr = 'IHDR'.pack('NN', $width, $height)."\x08\x06\x00\x00\x00";
        $bytes = "\x89PNG\r\n\x1a\n".pack('N', 13).$ihdr.pack('N', crc32($ihdr));

        return $padTo > strlen($bytes) ? $bytes.str_repeat("\0", $padTo - strlen($bytes)) : $bytes;
    }

    /** 머리만 있는 JPEG(SOI · SOF0) */
    private static function jpeg(int $width = 40, int $height = 30): string
    {
        return "\xFF\xD8\xFF\xC0\x00\x11\x08".pack('nn', $height, $width)."\x03\x01\x22\x00\x02\x11\x01\x03\x11\x01\xFF\xD9";
    }

    private function upload(Bot $bot, string $name, string $bytes, array $extra = []): TestResponse
    {
        return $this->post("/api/v1/bots/{$bot->id}/logo", ['file' => UploadedFile::fake()->createWithContent($name, $bytes), ...$extra], ['Accept' => 'application/json']);
    }

    private function snapshotSkin(Bot $bot): object
    {
        return BotRelease::query()->where('bot_id', $bot->id)->orderByDesc('number')->firstOrFail()->snapshot->skin;
    }

    public function test_a_logo_is_uploaded_shown_and_sent_out_in_the_release(): void
    {
        $bot = Bot::factory()->create();
        $png = self::png(120, 60);
        $hash = substr(hash('sha256', $png), 0, 16);

        $this->upload($bot, 'logo.png', $png)->assertOk()
            ->assertJsonPath('data.settings.skin.logo.type', 'image/png')
            ->assertJsonPath('data.settings.skin.logo.width', 120)
            ->assertJsonPath('data.settings.skin.logo.height', 60)
            ->assertJsonPath('data.settings.skin.logo.hash', $hash)
            ->assertJsonPath('data.settings.skin.logo.url', "/api/v1/bots/{$bot->id}/logo?v={$hash}")
            ->assertJsonPath('data.settings.skin.brand', '#0A78C2');

        $shown = $this->get("/api/v1/bots/{$bot->id}/logo")->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($png, $shown->getContent());

        $skin = $this->snapshotSkin($bot);
        $this->assertSame('image/png', $skin->logo->type);
        $this->assertSame(base64_encode($png), $skin->logo->data);

        // 바꾸기 — jpg 도 받는다
        $this->upload($bot, 'logo.jpg', self::jpeg())->assertOk()->assertJsonPath('data.settings.skin.logo.type', 'image/jpeg')->assertJsonPath('data.settings.skin.logo.width', 40);
        $this->assertSame('image/jpeg', $this->snapshotSkin($bot)->logo->type);
    }

    public function test_only_small_png_jpg_webp_pictures_are_taken(): void
    {
        $bot = Bot::factory()->create();
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"><script>alert(1)</script></svg>';

        $this->upload($bot, 'logo.svg', $svg)->assertUnprocessable()->assertJsonPath('errors.file.0', '로고는 png · jpg · webp 그림만 올릴 수 있습니다(SVG 는 받지 않습니다).');
        // 이름만 .png 인 SVG 도 그림 머리로 가린다
        $this->upload($bot, 'logo.png', $svg)->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload($bot, 'logo.gif', "GIF89a\x40\x00\x40\x00")->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload($bot, 'big.png', self::png(64, 64, BotLogoImage::MAX_KB * 1024 + 1))->assertUnprocessable()->assertJsonPath('errors.file.0', '로고는 256KB 까지 올릴 수 있습니다. 크기를 줄여 주세요.');
        $this->upload($bot, 'wide.png', self::png(2000, 100))->assertUnprocessable()->assertJsonPath('errors.file.0', '로고는 가로 · 세로 16~1024픽셀이어야 합니다(이 그림은 2000×100).');
        $this->upload($bot, 'tiny.png', self::png(8, 8))->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->post("/api/v1/bots/{$bot->id}/logo", [], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonPath('errors.file.0', '올릴 로고 그림을 골라 주세요.');

        $this->assertNull($bot->fresh()->settings);
        $this->assertSame(0, BotRelease::query()->count());
    }

    public function test_saving_the_skin_keeps_the_logo_and_a_sent_logo_is_ignored(): void
    {
        $bot = Bot::factory()->create();
        $this->upload($bot, 'logo.png', self::png())->assertOk();
        $hash = $bot->fresh()->settings['skin']['logo']['hash'];

        // 관리자가 받은 스킨을 고쳐 그대로 돌려보내도(로고 url 포함), 따로 꾸민 로고를 보내도 서버의 로고가 남는다
        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['skin' => ['brand' => '#0F7B5F', 'logo' => ['hash' => 'x', 'type' => 'image/svg+xml', 'data' => 'PHN2Zz4=']]]])->assertOk()
            ->assertJsonPath('data.settings.skin.brand', '#0F7B5F')
            ->assertJsonPath('data.settings.skin.logo.hash', $hash)
            ->assertJsonPath('data.settings.skin.logo.type', 'image/png');
        $this->assertSame(base64_encode(self::png()), $this->snapshotSkin($bot)->logo->data);

        // 스킨 없이 인트로만 저장해도 로고는 남는다
        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['intro' => ['use' => false]]])->assertOk()->assertJsonPath('data.settings.skin.logo.hash', $hash);
    }

    public function test_deleting_the_logo_goes_back_to_the_bot_face(): void
    {
        $bot = Bot::factory()->create();
        $this->upload($bot, 'logo.png', self::png())->assertOk();

        $this->deleteJson("/api/v1/bots/{$bot->id}/logo")->assertOk()->assertJsonMissingPath('data.settings.skin.logo');
        $this->get("/api/v1/bots/{$bot->id}/logo")->assertNotFound();
        $this->assertObjectNotHasProperty('logo', $this->snapshotSkin($bot));
        $count = BotRelease::query()->count();
        // 없는 로고를 지워도 그대로(릴리스가 늘지 않는다)
        $this->deleteJson("/api/v1/bots/{$bot->id}/logo")->assertOk();
        $this->assertSame($count, BotRelease::query()->count());
    }

    public function test_the_settings_revision_guards_against_overwriting(): void
    {
        $bot = Bot::factory()->create();
        $old = $this->getJson('/api/v1/bots')->json('data.0.settingsRev');

        $rev = $this->upload($bot, 'logo.png', self::png(), ['settingsBaseRev' => $old])->assertOk()->json('data.settingsRev');
        $this->assertNotSame($old, $rev);
        // 그 사이 로고가 바뀐 줄 모르고 옛 판으로 저장 · 올리기 · 지우기를 하면 막는다
        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['skin' => ['brand' => '#000000']], 'settingsBaseRev' => $old])->assertStatus(409);
        $this->upload($bot, 'logo.jpg', self::jpeg(), ['settingsBaseRev' => $old])->assertStatus(409)->assertJsonPath('code', 'conflict');
        $this->deleteJson("/api/v1/bots/{$bot->id}/logo", ['settingsBaseRev' => $old])->assertStatus(409);
        $this->deleteJson("/api/v1/bots/{$bot->id}/logo", ['settingsBaseRev' => $rev])->assertOk();
    }

    public function test_bots_without_a_logo_stay_as_they_are(): void
    {
        $bot = Bot::factory()->create();
        $this->getJson('/api/v1/bots')->assertOk()->assertJsonMissingPath('data.0.settings.skin.logo');
        $this->patchJson("/api/v1/bots/{$bot->id}", ['settings' => ['skin' => ['brand' => '#0F7B5F']]])->assertOk();
        $this->assertSame(['skin' => ['brand' => '#0F7B5F']], $bot->fresh()->settings);
        $this->assertObjectNotHasProperty('logo', $this->snapshotSkin($bot));
    }

    public function test_uploading_is_blocked_in_the_read_only_demo(): void
    {
        config(['demo.read_only' => true]);
        $bot = Bot::factory()->create();
        $this->upload($bot, 'logo.png', self::png())->assertForbidden();
    }
}
