<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 테스트가 바깥으로 요청을 보내면 실패하게 한다. 필요한 테스트는 Http::fake 로 받는다.
        Http::preventStrayRequests();
    }
}
