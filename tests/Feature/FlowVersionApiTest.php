<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\Flow;
use App\Models\FlowPublish;
use Database\Seeders\PrototypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 공개 판 — 판마다 그래프를 남기고, 이전 판을 초안으로 되돌린다(운영 버전은 그대로) */
class FlowVersionApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['ok' => true])]);
        $this->seed(PrototypeSeeder::class);
    }

    /** @return object{nodes: list<object>, edges: list<object>} */
    private function graphWithTitle(string $title): object
    {
        $graph = Flow::where('bot_id', 'b1')->where('flow_key', 'f_refund')->firstOrFail()->graph;
        $graph = json_decode(json_encode($graph));
        foreach ($graph->nodes as $node) {
            if ($node->type === 'message') {
                $node->title = $title;
                break;
            }
        }

        return $graph;
    }

    public function test_versions_list_newest_first_and_only_the_live_one_of_the_seed_has_a_graph(): void
    {
        $rows = $this->getJson('/api/v1/bots/b1/flows/f_change/versions')->assertOk()->json('data');

        $this->assertSame(4, $rows[0]['ver']);
        $this->assertTrue($rows[0]['live']);
        $this->assertTrue($rows[0]['hasGraph']);
        // 처음 데이터의 옛 판은 그래프 없이 이력만 있다
        $old = collect($rows)->firstWhere('live', false);
        $this->assertNotNull($old);
        $this->assertFalse($old['hasGraph']);
        $this->getJson("/api/v1/bots/b1/flows/f_change/versions/{$old['ver']}")->assertStatus(422)->assertJsonPath('errors.version.0', fn ($m) => str_contains($m, '견주거나 되돌릴 수 없습니다'));
        $this->getJson('/api/v1/bots/b1/flows/f_change/versions/99')->assertNotFound();
    }

    public function test_publishing_keeps_the_graph_of_each_version_and_an_old_one_can_be_restored_as_the_draft(): void
    {
        $live = Flow::where('bot_id', 'b1')->where('flow_key', 'f_refund')->firstOrFail()->live_version;
        $this->postJson('/api/v1/bots/b1/flows/f_refund/publish', ['graph' => $this->graphWithTitle('첫째 판'), 'memo' => '첫째'])->assertOk();
        $this->postJson('/api/v1/bots/b1/flows/f_refund/publish', ['graph' => $this->graphWithTitle('둘째 판'), 'memo' => '둘째'])->assertOk();
        $first = $live + 1;

        $shown = $this->getJson("/api/v1/bots/b1/flows/f_refund/versions/{$first}")->assertOk()->json('data.graph');
        $this->assertContains('첫째 판', array_column($shown['nodes'], 'title'));

        $restored = $this->postJson("/api/v1/bots/b1/flows/f_refund/versions/{$first}/restore")->assertOk();
        $this->assertContains('첫째 판', array_column($restored->json('data.graph.nodes'), 'title'));
        // 운영 버전은 그대로 둘째 판이다 — 되돌린 초안은 다시 공개해야 나간다
        $this->assertSame($first + 1, $restored->json('data.live.ver'));
        $this->assertContains('둘째 판', array_column($restored->json('data.live.graph.nodes'), 'title'));
    }

    public function test_each_version_keeps_its_customer_name_and_live_shows_the_published_one(): void
    {
        $url = '/api/v1/bots/b1/flows/f_refund';
        $live = Flow::where('bot_id', 'b1')->where('flow_key', 'f_refund')->firstOrFail()->live_version;
        $this->assertNull($this->getJson("{$url}/versions/{$live}")->assertOk()->json('data.customerName'), '고객용 이름이 없는 판은 null');

        $this->putJson($url, ['customerName' => '환불 문의'])->assertOk();
        $this->postJson("{$url}/publish", ['memo' => '첫째'])->assertOk();
        // 고객용 이름만 바꾼 초안 — 운영 값은 공개한 판 그대로라 「초안」으로 갈린다
        $draft = $this->putJson($url, ['customerName' => '환불 신청'])->assertOk()->json('data');
        $this->assertSame(['환불 신청', '환불 문의'], [$draft['customerName'], $draft['live']['customerName']]);
        $this->postJson("{$url}/publish", ['memo' => '둘째'])->assertOk()->assertJsonPath('data.flow.live.customerName', '환불 신청');

        $this->assertSame('환불 문의', $this->getJson("{$url}/versions/".($live + 1))->assertOk()->json('data.customerName'));
        $this->assertSame('환불 신청', $this->getJson("{$url}/versions/".($live + 2))->assertOk()->json('data.customerName'));
        $this->assertSame('환불 문의', FlowPublish::where('flow_key', 'f_refund')->where('version', $live + 1)->value('customer_name'));
    }

    public function test_restore_brings_back_the_customer_name_of_that_version_and_keeps_the_draft_one_for_old_versions(): void
    {
        $url = '/api/v1/bots/b1/flows/f_refund';
        $live = Flow::where('bot_id', 'b1')->where('flow_key', 'f_refund')->firstOrFail()->live_version;
        $this->postJson("{$url}/publish", ['graph' => $this->graphWithTitle('첫째 판'), 'memo' => '첫째'])->assertOk();
        $this->putJson($url, ['customerName' => '환불 문의'])->assertOk();
        $this->postJson("{$url}/publish", ['memo' => '둘째'])->assertOk();
        $this->putJson($url, ['customerName' => '환불 신청'])->assertOk();
        $this->postJson("{$url}/publish", ['memo' => '셋째'])->assertOk();

        // 둘째 판으로 — 고객용 이름도 그 판의 값. 운영 값은 그대로
        $restored = $this->postJson("{$url}/versions/".($live + 2).'/restore')->assertOk()->json('data');
        $this->assertSame(['환불 문의', '환불 신청'], [$restored['customerName'], $restored['live']['customerName']]);
        // 고객용 이름이 남지 않은 첫째 판 — 그래프만 돌리고 초안의 고객용 이름은 그대로
        $restored = $this->postJson("{$url}/versions/".($live + 1).'/restore')->assertOk()->json('data');
        $this->assertContains('첫째 판', array_column($restored['graph']['nodes'], 'title'));
        $this->assertSame('환불 문의', $restored['customerName']);
    }

    public function test_restore_is_blocked_in_the_read_only_demo(): void
    {
        config(['demo.read_only' => true]);
        $this->postJson('/api/v1/bots/b1/flows/f_change/versions/4/restore')->assertForbidden();
        $this->assertNotNull(Bot::find('b1'));
    }
}
