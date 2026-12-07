<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    protected bool $signedIn = false;

    private const PASSWORD = 'correct-horse-battery';

    private function admin(): User
    {
        return User::factory()->create(['email' => 'admin@example.test', 'name' => '관리자', 'password' => self::PASSWORD]);
    }

    public function test_a_database_failure_during_login_never_shows_the_raw_error_even_in_debug(): void
    {
        config(['app.debug' => true]);
        DB::beforeExecuting(function (string $query): void {
            throw new QueryException('mysql', 'select * from sessions where id = ?', ['abc123session'], new PDOException('SQLSTATE[HY000] [2002] Connection refused (Host: mysql)'));
        });

        $response = $this->postJson('/api/v1/auth/login', ['email' => 'admin@example.test', 'password' => self::PASSWORD]);
        $response->assertStatus(503)->assertExactJson(['message' => '데이터베이스에 잠시 닿지 않습니다. 잠시 뒤 다시 해 주세요.']);
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $this->assertStringNotContainsString('abc123session', $response->getContent());
    }

    public function test_any_other_failure_in_auth_answers_without_its_message(): void
    {
        config(['app.debug' => true]);
        RateLimiter::shouldReceive('tooManyAttempts')->andThrow(new RuntimeException('secret internal detail'));

        $response = $this->postJson('/api/v1/auth/login', ['email' => 'admin@example.test', 'password' => self::PASSWORD]);
        $response->assertStatus(500)->assertExactJson(['message' => '로그인을 처리하지 못했습니다. 잠시 뒤 다시 해 주세요.']);
    }

    public function test_admin_api_requires_login(): void
    {
        $this->getJson('/api/v1/bots')->assertUnauthorized()->assertExactJson(['message' => '로그인이 필요합니다.']);
        $this->postJson('/api/v1/bots', ['name' => '새 봇'])->assertUnauthorized();
        $this->postJson('/api/v1/demo/reset')->assertUnauthorized();
    }

    public function test_health_and_me_are_open_without_login(): void
    {
        $this->getJson('/api/v1/health')->assertOk();
        $this->getJson('/api/v1/auth/me')->assertOk()->assertExactJson(['data' => ['user' => null, 'loginRequired' => true]]);
    }

    public function test_login_opens_the_admin_api_and_logout_closes_it(): void
    {
        $this->admin();

        $login = $this->postJson('/api/v1/auth/login', ['email' => 'Admin@Example.test', 'password' => self::PASSWORD]);

        $login->assertOk()->assertExactJson(['data' => ['user' => ['name' => '관리자', 'email' => 'admin@example.test']]]);
        $this->getJson('/api/v1/auth/me')->assertJsonPath('data.user.email', 'admin@example.test');
        $this->getJson('/api/v1/bots')->assertOk();

        $this->postJson('/api/v1/auth/logout')->assertOk()->assertJsonPath('data.user', null);
        $this->getJson('/api/v1/bots')->assertUnauthorized();
    }

    public function test_wrong_password_and_unknown_email_get_the_same_answer(): void
    {
        $this->admin();

        $wrongPassword = $this->postJson('/api/v1/auth/login', ['email' => 'admin@example.test', 'password' => 'not-the-password']);
        $unknownEmail = $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => self::PASSWORD]);

        $wrongPassword->assertUnprocessable()->assertJsonPath('message', '이메일 또는 비밀번호가 맞지 않습니다.');
        $this->assertSame($wrongPassword->json(), $unknownEmail->json());
        $this->getJson('/api/v1/bots')->assertUnauthorized();
    }

    public function test_empty_login_is_rejected(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => '', 'password' => ''])
            ->assertUnprocessable()->assertJsonPath('message', '이메일과 비밀번호를 넣어 주세요.');
    }

    public function test_repeated_wrong_logins_are_slowed_down(): void
    {
        $this->admin();
        config(['admin.login_attempts_per_minute' => 3]);

        foreach (range(1, 3) as $ignored) {
            $this->postJson('/api/v1/auth/login', ['email' => 'admin@example.test', 'password' => 'wrong'])->assertUnprocessable();
        }
        $blocked = $this->postJson('/api/v1/auth/login', ['email' => 'admin@example.test', 'password' => self::PASSWORD]);

        $blocked->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertStringContainsString('초 뒤에 다시 해 주세요', $blocked->json('message'));
        $this->getJson('/api/v1/bots')->assertUnauthorized();
    }

    public function test_read_only_demo_is_browsable_without_login(): void
    {
        config(['demo.read_only' => true]);

        $this->getJson('/api/v1/auth/me')->assertExactJson(['data' => ['user' => null, 'loginRequired' => false]]);
        $this->getJson('/api/v1/bots')->assertOk();
        $this->postJson('/api/v1/bots', ['name' => '새 봇'])->assertForbidden();
    }

    public function test_ensure_admin_creates_the_account_from_config_and_keeps_it_in_sync(): void
    {
        config(['admin.email' => 'Owner@Example.test', 'admin.password' => self::PASSWORD, 'admin.name' => '운영자']);

        $this->artisan('admin:ensure')->expectsOutputToContain('관리자 계정을 만들었습니다')->assertSuccessful();
        $this->artisan('admin:ensure')->expectsOutputToContain('그대로입니다')->assertSuccessful();

        $this->assertSame(1, User::query()->count());
        $this->assertNotSame(self::PASSWORD, User::query()->firstOrFail()->password, '비밀번호는 해시해 둔다');
        $this->postJson('/api/v1/auth/login', ['email' => 'owner@example.test', 'password' => self::PASSWORD])->assertOk();

        config(['admin.password' => 'another-long-password']);
        $this->artisan('admin:ensure')->expectsOutputToContain('환경 값에 맞췄습니다')->assertSuccessful();
        $this->postJson('/api/v1/auth/logout');
        $this->postJson('/api/v1/auth/login', ['email' => 'owner@example.test', 'password' => self::PASSWORD])->assertUnprocessable();
    }

    public function test_ensure_admin_does_nothing_without_values(): void
    {
        config(['admin.email' => null, 'admin.password' => null]);

        $this->artisan('admin:ensure')->expectsOutputToContain('계정을 만들지 않았습니다')->assertSuccessful();

        $this->assertSame(0, User::query()->count());
    }
}
