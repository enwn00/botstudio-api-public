<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\Flow;
use App\Models\FlowPublish;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * demo:catch-up — 「처음 데이터로 되돌리기」(봇을 모두 지움) 없이, 이미 있는 예시 봇에 처음 데이터의 새 시나리오 · 인텐트만 더한다.
 */
class DemoCatchUpTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_adds_only_missing_scenarios_and_intents_and_leaves_everything_else(): void
    {
        $this->app['env'] = 'local';
        $this->seed(PrototypeSeeder::class);
        // 처음 데이터가 「지점 둘러보기」를 갖기 전의 DB 를 흉내 낸다 + 관리자가 고친 것 · 다른 봇
        $bot = Bot::findOrFail('b1');
        Flow::where('bot_id', 'b1')->where('flow_key', 'f_branches')->delete();
        FlowPublish::where('flow_name', '지점 둘러보기')->delete();
        $bot->intents = array_values(array_filter($bot->intents, fn (array $i): bool => $i['name'] !== '지점 안내'));
        $bot->save();
        Flow::where('bot_id', 'b1')->where('flow_key', 'f_booking')->update(['name' => '회의실 예약(고침)']);
        $other = Flow::factory()->create();

        $this->artisan('demo:catch-up')->assertSuccessful();

        $bot->refresh();
        $this->assertSame(1, collect($bot->intents)->where('name', '지점 안내')->count());
        $tour = Flow::where('bot_id', 'b1')->where('flow_key', 'f_branches')->firstOrFail();
        $this->assertSame(1, $tour->live_version);
        $this->assertSame('회의실 예약(고침)', Flow::where('bot_id', 'b1')->where('flow_key', 'f_booking')->value('name'), '있는 시나리오는 고치지 않는다');
        $this->assertTrue(Flow::whereKey($other->id)->exists(), '다른 봇은 그대로');
        $this->assertSame(1, FlowPublish::where('flow_name', '지점 둘러보기')->count());

        // 두 번 돌려도 더하지 않는다
        $this->artisan('demo:catch-up')->expectsOutputToContain('더할 것이 없습니다')->assertSuccessful();
        $this->assertSame(1, Flow::where('bot_id', 'b1')->where('flow_key', 'f_branches')->count());
    }

    public function test_it_updates_changed_seed_nodes_only_while_they_are_still_the_old_seed(): void
    {
        $this->app['env'] = 'local';
        $this->seed(PrototypeSeeder::class);
        // 처음 데이터가 쿠폰 폼에 지역 · 지점(API) 항목을 갖고 끝 노드 맺음말을 비우기 전의 DB 를 흉내 낸다 — 「입주 상담 신청」 끝 노드는 관리자가 고친 것
        $old = function (Flow $flow, string $nodeId, callable $change): void {
            foreach (['graph', 'live_graph'] as $column) {
                $graph = $flow->{$column};
                foreach ($graph->nodes as $node) {
                    if ($node->id === $nodeId) {
                        $change($node->cfg);
                    }
                }
                $flow->{$column} = $graph;
            }
            $flow->save();
        };
        $coupon = Flow::where('bot_id', 'b1')->where('flow_key', 'f_coupon')->firstOrFail();
        $old($coupon, 'nc2', function (object $cfg): void {
            $cfg->fields = [$cfg->fields[0], (object) ['key' => 'coupon_branch', 'label' => '쓸 지점', 'type' => 'select', 'required' => true, 'choices' => [(object) ['value' => 'GN', 'label' => '강남점']]]];
        });
        $old($coupon->refresh(), 'nc4', fn (object $cfg) => $cfg->text = '더 궁금한 점이 있으면 편하게 물어보세요.');
        $moveIn = Flow::where('bot_id', 'b1')->where('flow_key', 'f_move_in')->firstOrFail();
        $old($moveIn, 'nm4', fn (object $cfg) => $cfg->text = '관리자가 고친 맺음말');

        $this->artisan('demo:catch-up')->expectsOutputToContain('쿠폰 등록 ›')->assertSuccessful();

        $coupon->refresh();
        foreach (['graph', 'live_graph'] as $column) {
            $nodes = collect($coupon->{$column}->nodes)->keyBy('id');
            $this->assertSame(['coupon_code', 'coupon_region', 'coupon_branch'], array_column($nodes['nc2']->cfg->fields, 'key'), $column);
            $this->assertSame('sample_branches', $nodes['nc2']->cfg->fields[2]->source->tool, $column);
            $this->assertSame('', $nodes['nc4']->cfg->text, $column);
        }
        $this->assertSame('관리자가 고친 맺음말', collect($moveIn->refresh()->graph->nodes)->firstWhere('id', 'nm4')->cfg->text, '고친 노드는 덮어쓰지 않는다');
        $this->artisan('demo:catch-up')->expectsOutputToContain('더할 것이 없습니다')->assertSuccessful();
    }

    public function test_it_refuses_outside_local(): void
    {
        $this->app['env'] = 'production';
        $this->artisan('demo:catch-up')->assertFailed();
    }
}
