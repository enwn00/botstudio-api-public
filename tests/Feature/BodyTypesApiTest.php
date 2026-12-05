<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Drafting\DraftModel;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 본문의 글자 칸에 배열 · 객체를 보내면 500 이 아니라 422 와 짧은 문장이 온다(3-10).
 * 전에는 (string) 으로 바로 바꿔 PHP 오류(Array to string conversion 등)가 500 으로 나갔다. 글자 칸을 읽는 자리마다 하나씩 본다.
 */
class BodyTypesApiTest extends TestCase
{
    use RefreshDatabase;

    /** 로그인은 로그인 없이 닿는 곳이라 로그인하지 않은 채로 본다. 관리자 경로는 시험 안에서 로그인한다 */
    protected bool $signedIn = false;

    /** @return array<string, array{string, string, string, array<string, mixed>, bool}> [메서드, 경로, 칸, 함께 보낼 값, 로그인 필요] */
    public static function textFields(): array
    {
        $graph = ['nodes' => [], 'edges' => []];

        return [
            '로그인 email' => ['POST', '/api/v1/auth/login', 'email', ['password' => 'x'], false],
            '로그인 password' => ['POST', '/api/v1/auth/login', 'password', ['email' => 'admin@example.test'], false],
            '말로 만들기 prompt' => ['POST', '/api/v1/bots/b1/ai/draft', 'prompt', [], true],
            '봇 만들기 name' => ['POST', '/api/v1/bots', 'name', [], true],
            '봇 만들기 desc' => ['POST', '/api/v1/bots', 'desc', ['name' => '새 봇'], true],
            '봇 고치기 name' => ['PATCH', '/api/v1/bots/b1', 'name', [], true],
            '봇 고치기 desc' => ['PATCH', '/api/v1/bots/b1', 'desc', [], true],
            '시나리오 만들기 id' => ['POST', '/api/v1/bots/b1/flows', 'id', ['name' => '새 시나리오', 'graph' => $graph], true],
            '시나리오 만들기 name' => ['POST', '/api/v1/bots/b1/flows', 'name', ['id' => 'f_new', 'graph' => $graph], true],
            '시나리오 고치기 name' => ['PUT', '/api/v1/bots/b1/flows/f_branches', 'name', [], true],
            '시나리오 공개 memo' => ['POST', '/api/v1/bots/b1/flows/f_branches/publish', 'memo', [], true],
        ];
    }

    /** @param array<string, mixed> $rest */
    #[DataProvider('textFields')]
    public function test_an_array_or_object_in_a_text_field_is_refused_with_422_not_500(string $method, string $uri, string $field, array $rest, bool $admin): void
    {
        $this->seed(PrototypeSeeder::class);
        if ($admin) {
            $this->actingAs((new User)->forceFill(['id' => 1, 'name' => '테스트 관리자', 'email' => 'tester@example.test']));
        }
        // 말로 만들기는 모델 키가 없으면 본문을 읽기 전에 503 이다. 본문에서 막혀야 하므로 부르면 안 되는 가짜 모델을 둔다
        $this->app->instance(DraftModel::class, new class implements DraftModel
        {
            public function complete(string $system, string $prompt, array $schema): array
            {
                throw new \LogicException('본문 형식에서 막혀야 모델을 부르지 않는다');
            }
        });

        foreach (['배열' => ['a', 'b'], '객체' => ['a' => 1]] as $kind => $value) {
            $this->json($method, $uri, [...$rest, $field => $value])
                ->assertStatus(422)
                ->assertJsonPath("errors.{$field}.0", "{$field} 값은 글자로 넣어 주세요.");
        }
    }
}
