<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class ReleaseScheduleTest extends TestCase
{
    private function deliverEvent(): ?Event
    {
        return collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'releases:deliver'));
    }

    public function test_waiting_releases_are_redelivered_every_minute(): void
    {
        $event = $this->deliverEvent();

        $this->assertNotNull($event, 'releases:deliver 가 스케줄에 없습니다.');
        $this->assertSame('* * * * *', $event->expression);
    }

    public function test_redelivery_does_not_start_while_the_previous_run_is_still_going(): void
    {
        $this->assertTrue($this->deliverEvent()?->withoutOverlapping);
    }
}
