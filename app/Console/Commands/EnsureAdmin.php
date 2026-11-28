<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

#[Signature('admin:ensure')]
#[Description('환경 값(ADMIN_EMAIL · ADMIN_PASSWORD)의 관리자 계정을 만들거나 맞춘다 — 서비스가 뜰 때 부른다')]
class EnsureAdmin extends Command
{
    /** 운영 환경에서 받는 가장 짧은 비밀번호 */
    private const MIN_PRODUCTION_PASSWORD = 12;

    public function handle(): int
    {
        $email = Str::lower(trim((string) config('admin.email')));
        $password = (string) config('admin.password');
        if ($email === '' || $password === '') {
            $this->warn('관리자 계정 값(ADMIN_EMAIL · ADMIN_PASSWORD)이 없어 계정을 만들지 않았습니다. 이대로는 관리자 페이지에 로그인할 수 없습니다.');

            return self::SUCCESS;
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('ADMIN_EMAIL 이 이메일 모양이 아닙니다.');

            return self::FAILURE;
        }
        if (app()->isProduction() && mb_strlen($password) < self::MIN_PRODUCTION_PASSWORD) {
            $this->error('ADMIN_PASSWORD 는 운영 환경에서 '.self::MIN_PRODUCTION_PASSWORD.'자 이상이어야 합니다.');

            return self::FAILURE;
        }

        $user = User::query()->firstOrNew(['email' => $email]);
        $created = ! $user->exists;
        $user->name = (string) config('admin.name');
        // 환경 값의 비밀번호가 바뀌었을 때만 다시 해시한다 — 그대로면 건드리지 않는다
        if ($created || ! Hash::check($password, (string) $user->password)) {
            $user->password = $password;
        }
        $changed = $user->isDirty();
        $user->save();

        $this->info($created ? "관리자 계정을 만들었습니다: {$email}" : ($changed ? "관리자 계정을 환경 값에 맞췄습니다: {$email}" : "관리자 계정이 그대로입니다: {$email}"));

        return self::SUCCESS;
    }
}
