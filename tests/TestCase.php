<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /** 로그인하지 않은 채로 부르는 테스트(로그인 자체를 보는 테스트)는 false 로 둔다 */
    protected bool $signedIn = true;

    protected function setUp(): void
    {
        parent::setUp();

        // 테스트가 바깥으로 요청을 보내면 실패하게 한다. 필요한 테스트는 Http::fake 로 받는다.
        Http::preventStrayRequests();

        // 관리자 API 는 로그인해야 쓴다. 기능 테스트는 로그인한 관리자로 부른다(계정을 DB 에 넣지 않고 가드에만 올린다)
        if ($this->signedIn) {
            $this->actingAs((new User)->forceFill(['id' => 1, 'name' => '테스트 관리자', 'email' => 'tester@example.test']));
        }
    }
}
