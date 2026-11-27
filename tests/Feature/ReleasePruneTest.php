<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\BotRelease;
use App\Support\ReleasePublisher;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReleasePruneTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 봇 하나에 릴리스를 번호대로 만든다. 번호가 pending 에 있으면 아직 못 보낸 것으로 둔다.
     *
     * @param  list<int>  $numbers
     * @param  list<int>  $pending
     */
    private function releases(string $botId, array $numbers, array $pending = []): void
    {
        foreach ($numbers as $number) {
            $factory = in_array($number, $pending, true) ? BotRelease::factory() : BotRelease::factory()->delivered();
            $factory->create(['bot_id' => $botId, 'number' => $number]);
        }
    }

    /** @return list<int> */
    private function numbersOf(string $botId): array
    {
        return BotRelease::query()->where('bot_id', $botId)->orderBy('number')->pluck('number')->all();
    }

    public function test_pruning_keeps_the_newest_releases_of_each_bot(): void
    {
        $this->releases('b1', [1, 2, 3, 4, 5, 6]);
        $this->releases('b2', [1, 2]);

        $removed = app(ReleasePublisher::class)->prune(3);

        $this->assertSame(3, $removed);
        $this->assertSame([4, 5, 6], $this->numbersOf('b1'));
        $this->assertSame([1, 2], $this->numbersOf('b2'), '남길 수보다 적은 봇은 그대로 둔다');
    }

    public function test_pruning_keeps_releases_that_have_not_been_delivered_yet(): void
    {
        $this->releases('b1', [1, 2, 3, 4, 5], pending: [2]);

        app(ReleasePublisher::class)->prune(2);

        $this->assertSame([2, 4, 5], $this->numbersOf('b1'), '아직 못 보낸 2번은 순서대로 보내야 하므로 남긴다');
    }

    public function test_pruning_never_removes_the_latest_release(): void
    {
        $this->releases('b1', [7, 8, 9]);

        app(ReleasePublisher::class)->prune(0);

        $this->assertSame([9], $this->numbersOf('b1'), '남길 수가 0 이어도 가장 새 것은 남는다');
    }

    public function test_release_numbers_continue_after_pruning(): void
    {
        $bot = Bot::factory()->create(['id' => 'b1']);
        $this->releases('b1', [1, 2, 3, 4]);
        app(ReleasePublisher::class)->prune(1);

        $created = app(ReleasePublisher::class)->sync($bot, 'settings_saved');

        $this->assertSame(5, $created?->number, '지운 뒤에도 번호는 이어진다');
    }

    public function test_the_prune_command_uses_the_configured_number_and_reports_what_it_removed(): void
    {
        config(['services.runtime.keep_releases' => 2]);
        $this->releases('b1', [1, 2, 3, 4]);

        $this->artisan('releases:prune')
            ->expectsOutput('옛 릴리스 2건을 지웠습니다(봇마다 최신 2건과 아직 못 보낸 것은 남김).')
            ->assertSuccessful();

        $this->assertSame([3, 4], $this->numbersOf('b1'));
    }

    public function test_the_prune_command_does_nothing_when_pruning_is_turned_off(): void
    {
        config(['services.runtime.keep_releases' => 0]);
        $this->releases('b1', [1, 2, 3]);

        $this->artisan('releases:prune')->expectsOutput('릴리스 정리가 꺼져 있습니다(RELEASE_KEEP 이 0).')->assertSuccessful();

        $this->assertSame([1, 2, 3], $this->numbersOf('b1'));
    }

    public function test_the_keep_option_overrides_the_configured_number(): void
    {
        config(['services.runtime.keep_releases' => 20]);
        $this->releases('b1', [1, 2, 3]);

        $this->artisan('releases:prune', ['--keep' => 1])->assertSuccessful();

        $this->assertSame([3], $this->numbersOf('b1'));
    }

    public function test_old_releases_are_pruned_once_a_day(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'releases:prune'));

        $this->assertNotNull($event, 'releases:prune 이 스케줄에 없습니다.');
        $this->assertSame('10 4 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
