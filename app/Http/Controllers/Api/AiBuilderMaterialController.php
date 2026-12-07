<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ReadsJsonBody;
use App\Http\Controllers\Controller;
use App\Models\Bot;
use App\Support\KnowledgeImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * AI 봇 만들기 자료 넣기(AIB-11) — 파일 · URL · 붙여 넣은 글을 지식 문서 넣기(4-K)와 같은 길로 초안 문서로 만든다.
 * 에이전트에게는 글이 아니라 문서 키만 넘긴다(시작 · 이어 가기의 materials). 공개하지 않는다.
 */
class AiBuilderMaterialController extends Controller
{
    use ReadsJsonBody;

    public function store(Request $request, Bot $bot, KnowledgeController $docs, KnowledgeImporter $importer): JsonResponse
    {
        if ($request->hasFile('file') || str_starts_with((string) $request->header('Content-Type'), 'multipart/')) {
            [$source, $response] = ['file', $docs->upload($request, $bot, $importer)];
        } else {
            $type = $this->textField($this->jsonBody($request), 'type');
            [$source, $response] = match ($type) {
                'url' => ['url', $docs->importUrl($request, $bot, $importer)],
                'text' => ['text', $docs->store($request, $bot)],
                default => $this->failWith('type', ['자료는 파일 · url · text 가운데 하나로 보내 주세요.']),
            };
        }
        $got = $response->getData(true);

        return response()->json(['data' => [
            'docKey' => (string) ($got['data']['id'] ?? ''),
            'title' => (string) ($got['data']['title'] ?? ''),
            'source' => $source,
            'chunks' => (int) ($got['data']['chunks'] ?? 0),
            'truncated' => (bool) ($got['meta']['truncated'] ?? false),
        ]], 201);
    }
}
