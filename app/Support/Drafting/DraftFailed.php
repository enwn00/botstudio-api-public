<?php

namespace App\Support\Drafting;

/** 초안을 만들지 못했다 — 관리자에게 보일 문장과, 그때까지의 기록 */
final class DraftFailed extends \RuntimeException
{
    /** @param  list<array{0: string, 1: string}>  $log */
    public function __construct(string $message, public readonly array $log = [])
    {
        parent::__construct($message);
    }
}
