<?php

namespace Tests\Feature;

use App\Models\AiBuilderSetting;
use App\Support\AiBuilderMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** AI 봇 만들기 — Claude 키 넣기 · 지우기와 모드. 키는 DB · 응답 · 로그에 원문으로 남지 않는다 */
class AiBuilderSettingsApiTest extends TestCase
{
    use RefreshDatabase;

    /** 시험용 예시 키(실제 키가 아니다) */
    private const KEY = 'sk-ant-example-0000000000000000000000-abcd';

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = storage_path('logs/ai-builder-test-'.getmypid().'.log');
        @unlink($this->log);
        config(['logging.default' => 'single', 'logging.channels.single.path' => $this->log, 'logging.channels.single.level' => 'debug']);
    }

    protected function tearDown(): void
    {
        @unlink($this->log);
        parent::tearDown();
    }

    private const LIMITS = ['maxTokensPerCall' => 16000, 'maxToolRounds' => 40, 'maxTotalTokens' => 300000];

    /** @param array<string, mixed>|null $limits */
    private function runtimeAt(bool $ollamaOn, ?array $limits = self::LIMITS): void
    {
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => 'example-secret']);
        Http::fake(['runtime.test/internal/ai-builder/status' => Http::response(['ollama' => ['on' => $ollamaOn, 'model' => 'qwen3:8b'], 'limits' => $limits])]);
    }

    public function test_settings_show_the_run_limits_from_the_runtime(): void
    {
        $this->runtimeAt(true);
        $this->getJson('/api/v1/ai-builder/settings')->assertOk()->assertJsonPath('data.limits', self::LIMITS);
    }

    public function test_limits_in_a_wrong_shape_are_not_passed_on(): void
    {
        $this->runtimeAt(true, ['maxTokensPerCall' => '16000', 'maxToolRounds' => 40, 'maxTotalTokens' => 300000]);
        $this->getJson('/api/v1/ai-builder/settings')->assertOk()->assertJsonPath('data.limits', null);
    }

    public function test_limits_are_null_when_the_runtime_is_out_of_reach(): void
    {
        config(['services.runtime.url' => 'http://runtime.test', 'services.runtime.secret' => 'example-secret']);
        Http::fake(['runtime.test/*' => Http::response('', 503)]);
        $this->getJson('/api/v1/ai-builder/settings')->assertOk()
            ->assertJsonPath('data.limits', null)
            ->assertJsonPath('data.ollama.on', false);
    }

    public function test_a_key_is_stored_encrypted_and_only_its_last_four_go_out(): void
    {
        $saved = $this->putJson('/api/v1/ai-builder/settings', ['key' => '  '.self::KEY.' '])->assertOk()
            ->assertJsonPath('data.key.saved', true)
            ->assertJsonPath('data.key.last4', 'abcd')
            ->assertJsonPath('data.effective', 'claude');
        $this->assertStringNotContainsString(self::KEY, (string) $saved->getContent());

        // DB 에는 암호문만 — 원문도, 원문의 가운데 조각도 없다
        $raw = (string) DB::table('ai_builder_settings')->value('anthropic_key');
        $this->assertStringNotContainsString(self::KEY, $raw);
        $this->assertStringNotContainsString('example-0000', $raw);
        $this->assertSame(self::KEY, AiBuilderMode::key(AiBuilderSetting::current()));

        $shown = $this->getJson('/api/v1/ai-builder/settings')->assertOk()->assertJsonPath('data.key.last4', 'abcd');
        $this->assertStringNotContainsString(self::KEY, (string) $shown->getContent());
        $this->assertArrayNotHasKey('anthropic_key', AiBuilderSetting::current()->toArray());

        // 로그에는 저장했다는 줄과 끝 4자리만
        $log = (string) file_get_contents($this->log);
        $this->assertStringContainsString('AI 봇 만들기 키를 저장했습니다.', $log);
        $this->assertStringContainsString('"last4":"abcd"', $log);
        $this->assertStringNotContainsString(self::KEY, $log);
    }

    public function test_wrong_keys_are_refused_without_echoing_them(): void
    {
        $wrong = 'sk-ant-has space-0000000000000000';
        $response = $this->putJson('/api/v1/ai-builder/settings', ['key' => $wrong])->assertUnprocessable()
            ->assertJsonPath('errors.key.0', '키의 모양이 맞지 않습니다. 앞뒤 빈칸 없이 키 전체를 붙여 넣어 주세요.');
        $this->assertStringNotContainsString($wrong, (string) $response->getContent());
        $this->putJson('/api/v1/ai-builder/settings', ['key' => 'AIza-not-a-claude-key-000000'])->assertUnprocessable()
            ->assertJsonPath('errors.key.0', 'Claude API 키는 sk-ant- 로 시작합니다. Claude 콘솔에서 만든 키를 넣어 주세요.');
        $this->putJson('/api/v1/ai-builder/settings', ['key' => ''])->assertUnprocessable()->assertJsonPath('errors.key.0', 'Claude API 키를 넣어 주세요.');
        $this->putJson('/api/v1/ai-builder/settings', ['mode' => 'gpt'])->assertUnprocessable()->assertJsonValidationErrors('mode');

        $this->assertNull(DB::table('ai_builder_settings')->value('anthropic_key'));
        $this->assertStringNotContainsString($wrong, (string) @file_get_contents($this->log));
    }

    public function test_deleting_the_key_goes_back_to_another_mode(): void
    {
        $this->putJson('/api/v1/ai-builder/settings', ['key' => self::KEY])->assertOk();

        $this->deleteJson('/api/v1/ai-builder/key')->assertOk()
            ->assertJsonPath('data.key.saved', false)
            ->assertJsonPath('data.key.last4', null)
            ->assertJsonPath('data.effective', 'mock');
        $this->assertNull(DB::table('ai_builder_settings')->value('anthropic_key'));
        $this->assertStringContainsString('AI 봇 만들기 키를 지웠습니다.', (string) file_get_contents($this->log));
    }

    /** @return array<string, array{string, bool, bool, ?string}> */
    public static function modes(): array
    {
        return [
            '자동 · 키 있음' => ['auto', true, true, 'claude'],
            '자동 · 키 없음 · Ollama 켜짐' => ['auto', false, true, 'ollama'],
            '자동 · 키 없음 · Ollama 꺼짐' => ['auto', false, false, 'mock'],
            'Claude · 키 없음' => ['claude', false, true, null],
            'Ollama · 꺼짐' => ['ollama', true, false, null],
            'Ollama · 켜짐(키가 있어도)' => ['ollama', true, true, 'ollama'],
            '흉내(키가 있어도)' => ['mock', true, true, 'mock'],
        ];
    }

    #[DataProvider('modes')]
    public function test_the_mode_is_picked_from_the_choice_the_key_and_ollama(string $mode, bool $hasKey, bool $ollamaOn, ?string $expected): void
    {
        $this->runtimeAt($ollamaOn);
        if ($hasKey) {
            $this->putJson('/api/v1/ai-builder/settings', ['key' => self::KEY])->assertOk();
        }

        $response = $this->putJson('/api/v1/ai-builder/settings', ['mode' => $mode])->assertOk()
            ->assertJsonPath('data.mode', $mode)
            ->assertJsonPath('data.effective', $expected)
            ->assertJsonPath('data.ollama.on', $ollamaOn);
        if ($expected === null) {
            $this->assertNotSame('', $response->json('data.note'));
            $response->assertJsonPath('data.effectiveLabel', '쓸 수 없음');
        }
        // runtime 에 상태를 물을 때 키는 싣지 않는다
        Http::assertSent(fn (ClientRequest $r): bool => ! $r->hasHeader(AiBuilderMode::KEY_HEADER));
    }

    public function test_the_key_goes_to_the_runtime_only_in_its_header_and_only_for_claude(): void
    {
        $this->putJson('/api/v1/ai-builder/settings', ['key' => self::KEY])->assertOk();
        $setting = AiBuilderSetting::current();

        $this->assertSame([AiBuilderMode::KEY_HEADER => self::KEY], AiBuilderMode::runtimeHeaders('claude', $setting));
        $this->assertSame([], AiBuilderMode::runtimeHeaders('ollama', $setting));
        $this->assertSame([], AiBuilderMode::runtimeHeaders('mock', $setting));
    }

    public function test_a_key_that_can_no_longer_be_decrypted_is_treated_as_missing(): void
    {
        $this->putJson('/api/v1/ai-builder/settings', ['key' => self::KEY])->assertOk();
        DB::table('ai_builder_settings')->update(['anthropic_key' => 'not-a-valid-ciphertext']);

        $this->getJson('/api/v1/ai-builder/settings')->assertOk()
            ->assertJsonPath('data.key.saved', false)
            ->assertJsonPath('data.key.unreadable', true)
            ->assertJsonPath('data.effective', 'mock');
    }

    public function test_settings_are_read_only_in_the_demo(): void
    {
        config(['demo.read_only' => true]);
        $this->putJson('/api/v1/ai-builder/settings', ['key' => self::KEY])->assertForbidden();
        $this->getJson('/api/v1/ai-builder/settings')->assertOk();
    }

    public function test_settings_need_an_admin_login(): void
    {
        Auth::logout();
        $this->getJson('/api/v1/ai-builder/settings')->assertUnauthorized();
        $this->putJson('/api/v1/ai-builder/settings', ['key' => self::KEY])->assertUnauthorized();
        $this->assertNull(DB::table('ai_builder_settings')->value('anthropic_key'));
    }
}
