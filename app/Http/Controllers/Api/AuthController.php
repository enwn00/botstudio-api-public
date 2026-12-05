<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReadsJsonBody;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * 관리자 로그인 — 세션 쿠키로 한다(관리자 페이지와 같은 주소로 들어오므로 쿠키가 그대로 실린다).
 * 요청 위조는 프레임워크의 PreventRequestForgery 가 막는다(같은 출처에서 온 요청이거나 토큰이 맞아야 함).
 */
class AuthController extends Controller
{
    use ReadsJsonBody;

    /** 지금 누구로 들어와 있는지와, 로그인이 필요한 곳인지. 화면이 처음 뜰 때 부른다. */
    public function me(): JsonResponse
    {
        return response()->json(['data' => [
            'user' => $this->userData(Auth::user()),
            // 읽기 전용 데모는 로그인 없이 둘러본다
            'loginRequired' => ! config('demo.read_only'),
        ]]);
    }

    public function login(Request $request): JsonResponse
    {
        $body = $this->jsonBody($request);
        $email = Str::lower(trim($this->textField($body, 'email')));
        $password = $this->textField($body, 'password');
        if ($email === '' || $password === '') {
            $this->failWith('email', ['이메일과 비밀번호를 넣어 주세요.']);
        }

        // 이메일 · 주소마다 센다 — 비밀번호를 하나씩 넣어 보는 것을 늦춘다
        $key = 'admin-login:'.sha1($email.'|'.$request->ip());
        $limit = max(1, (int) config('admin.login_attempts_per_minute'));
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            $seconds = RateLimiter::availableIn($key);

            return response()->json(['message' => "로그인을 여러 번 틀렸습니다. {$seconds}초 뒤에 다시 해 주세요."], 429)->header('Retry-After', (string) $seconds);
        }

        if (! Auth::attempt(['email' => $email, 'password' => $password])) {
            RateLimiter::hit($key, 60);
            // 어느 쪽이 틀렸는지는 알리지 않는다 — 있는 계정인지 떠볼 수 없게
            $this->failWith('email', ['이메일 또는 비밀번호가 맞지 않습니다.']);
        }

        RateLimiter::clear($key);
        // 로그인 전의 세션 번호를 그대로 쓰지 않는다(세션 고정 막기)
        $request->session()->regenerate();

        return response()->json(['data' => ['user' => $this->userData(Auth::user())]]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['data' => ['user' => null]]);
    }

    /** @return array{name: string, email: string}|null */
    private function userData(?User $user): ?array
    {
        return $user === null ? null : ['name' => $user->name, 'email' => $user->email];
    }
}
