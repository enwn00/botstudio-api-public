<?php

return [

    /*
    | 관리자 계정 — 서비스가 뜰 때 `php artisan admin:ensure` 가 이 값으로 계정을 만들거나 맞춘다.
    | 값이 비어 있으면 계정을 만들지 않는다(로그인할 수 없다). 비밀번호는 저장할 때 해시한다.
    */
    'name' => env('ADMIN_NAME', '관리자'),
    'email' => env('ADMIN_EMAIL'),
    'password' => env('ADMIN_PASSWORD'),

    /*
    | 로그인을 1분에 몇 번까지 틀릴 수 있는지(이메일 · 주소마다). 넘으면 잠깐 막는다.
    */
    'login_attempts_per_minute' => (int) env('ADMIN_LOGIN_ATTEMPTS', 5),

];
