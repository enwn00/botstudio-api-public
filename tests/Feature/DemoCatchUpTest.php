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

    public function test_it_registers_missing_seed_variables_and_keeps_existing_ones(): void
    {
        $this->app['env'] = 'local';
        $this->seed(PrototypeSeeder::class);
        // 처음 데이터가 입주 상담 변수를 등록하기 전의 DB 를 흉내 낸다 + 관리자가 설명을 고친 변수
        $bot = Bot::findOrFail('b1');
        $bot->contexts = array_values(array_map(
            fn (array $c): array => $c['name'] === 'member_type' ? [...$c, 'desc' => '회원 유형(고침)'] : $c,
            array_filter($bot->contexts, fn (array $c): bool => ! in_array($c['name'], ['company', 'space_label'], true)),
        ));
        $bot->save();

        $this->artisan('demo:catch-up')->expectsOutputToContain('변수 2개 등록')->assertSuccessful();

        $names = array_column($bot->fresh()->contexts, 'name');
        $this->assertContains('company', $names);
        $this->assertContains('space_label', $names);
        $this->assertSame(count(array_unique($names)), count($names), '같은 이름을 두 번 넣지 않는다');
        $this->assertSame('회원 유형(고침)', collect($bot->fresh()->contexts)->firstWhere('name', 'member_type')['desc'], '있는 변수는 고치지 않는다');
        $this->artisan('demo:catch-up')->expectsOutputToContain('더할 것이 없습니다')->assertSuccessful();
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

    public function test_it_adds_the_seed_step_check_while_the_step_still_has_none(): void
    {
        $this->app['env'] = 'local';
        $this->seed(PrototypeSeeder::class);
        // 「입주 상담 신청」 2단계에 단계 검증을 넣기 전의 DB
        $moveIn = Flow::where('bot_id', 'b1')->where('flow_key', 'f_move_in')->firstOrFail();
        foreach (['graph', 'live_graph'] as $column) {
            $graph = $moveIn->{$column};
            foreach ($graph->nodes as $node) {
                if ($node->id === 'nm2') {
                    unset($node->cfg->steps[1]->check);
                }
            }
            $moveIn->{$column} = $graph;
        }
        $moveIn->save();

        $this->artisan('demo:catch-up')->expectsOutputToContain('입주 상담 신청 ›')->assertSuccessful();
        foreach (['graph', 'live_graph'] as $column) {
            $step = collect($moveIn->refresh()->{$column}->nodes)->firstWhere('id', 'nm2')->cfg->steps[1];
            $this->assertSame('sample_company', $step->check->tool, $column);
        }
        $this->artisan('demo:catch-up')->expectsOutputToContain('더할 것이 없습니다')->assertSuccessful();
    }

    public function test_it_reroutes_changed_seed_edges_only_while_they_still_point_to_the_old_node(): void
    {
        $this->app['env'] = 'local';
        $this->seed(PrototypeSeeder::class);
        // 처음 데이터가 「지점 둘러보기」 버튼의 「그 외」를 끝(nb6)으로 보내던 때의 DB 를 흉내 낸다
        $tour = Flow::where('bot_id', 'b1')->where('flow_key', 'f_branches')->firstOrFail();
        foreach (['graph', 'live_graph'] as $column) {
            $graph = $tour->{$column};
            $graph->nodes = array_values(array_filter($graph->nodes, fn (object $n): bool => $n->id !== 'nb7'));
            $graph->edges = array_values(array_filter($graph->edges, fn (object $e): bool => $e->id !== 'eb8'));
            collect($graph->edges)->firstWhere('id', 'eb7')->to = 'nb6';
            $tour->{$column} = $graph;
        }
        $tour->save();

        $this->artisan('demo:catch-up')->expectsOutputToContain('지점 둘러보기 › 그 외')->assertSuccessful();

        $tour->refresh();
        foreach (['graph', 'live_graph'] as $column) {
            $edges = collect($tour->{$column}->edges)->keyBy('id');
            $this->assertSame('nb7', $edges['eb7']->to, $column);
            $this->assertSame(['nb7', '다음', 'nb4'], [$edges['eb8']->from, $edges['eb8']->port, $edges['eb8']->to], $column);
            $this->assertSame(1, collect($tour->{$column}->nodes)->where('id', 'nb7')->count(), $column);
        }
        $this->artisan('demo:catch-up')->expectsOutputToContain('더할 것이 없습니다')->assertSuccessful();

        // 관리자가 「그 외」를 다른 곳으로 이었으면 그대로 둔다
        $graph = $tour->graph;
        collect($graph->edges)->firstWhere('id', 'eb7')->to = 'nb5';
        $tour->graph = $graph;
        $tour->save();
        $this->artisan('demo:catch-up')->expectsOutputToContain('더할 것이 없습니다')->assertSuccessful();
        $this->assertSame('nb5', collect($tour->refresh()->graph->edges)->firstWhere('id', 'eb7')->to);
    }

    public function test_it_updates_old_no_answer_texts_to_the_single_shape(): void
    {
        $this->app['env'] = 'local';
        $this->seed(PrototypeSeeder::class);
        // 1-3 에서 근거 없을 때의 말을 맞추기 전의 DB — 폴백 「잘 이해하지 못했어요」, 지점 둘러보기 「그 외」 안내는 옛 문구
        $setText = function (string $flowKey, string $nodeId, string $text): Flow {
            $flow = Flow::where('bot_id', 'b1')->where('flow_key', $flowKey)->firstOrFail();
            foreach (['graph', 'live_graph'] as $column) {
                $graph = $flow->{$column};
                collect($graph->nodes)->firstWhere('id', $nodeId)->cfg->text = $text;
                $flow->{$column} = $graph;
            }
            $flow->save();

            return $flow;
        };
        $fallback = $setText('f_fallback', 'n4v', '잘 이해하지 못했어요. 「상담사」라고 하시면 연결해 드려요.');
        $tour = $setText('f_branches', 'nb7', '관리자가 고친 안내');

        $this->artisan('demo:catch-up')->expectsOutputToContain('못 알아들었을 때 ›')->assertSuccessful();

        foreach (['graph', 'live_graph'] as $column) {
            $this->assertStringStartsWith('죄송해요, 그 부분은 제가 정확히 안내해 드리기 어려워요.', collect($fallback->refresh()->{$column}->nodes)->firstWhere('id', 'n4v')->cfg->text, $column);
        }
        $this->assertSame('관리자가 고친 안내', collect($tour->refresh()->graph->nodes)->firstWhere('id', 'nb7')->cfg->text, '고친 노드는 덮어쓰지 않는다');
    }

    public function test_it_refuses_outside_local(): void
    {
        $this->app['env'] = 'production';
        $this->artisan('demo:catch-up')->assertFailed();
    }
}
