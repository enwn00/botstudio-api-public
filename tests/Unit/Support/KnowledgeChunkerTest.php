<?php

namespace Tests\Unit\Support;

use App\Support\KnowledgeChunker;
use PHPUnit\Framework\TestCase;

class KnowledgeChunkerTest extends TestCase
{
    public function test_each_heading_becomes_a_chunk_with_the_heading_path(): void
    {
        $markdown = "# 환불 규정\n\n## 제2조 취소 수수료\n24시간 전까지는 무료입니다.\n\n### 예외\n천재지변이면 전액 돌려드립니다.\n\n## 제3조 환불 방법\n결제한 수단으로 돌려드립니다.";

        $chunks = KnowledgeChunker::chunks('refund', '환불 규정', $markdown);

        $this->assertSame(['환불 규정 › 제2조 취소 수수료', '환불 규정 › 제2조 취소 수수료 › 예외', '환불 규정 › 제3조 환불 방법'], array_column($chunks, 'heading'));
        $this->assertSame(['refund#1', 'refund#2', 'refund#3'], array_column($chunks, 'id'));
        $this->assertSame('천재지변이면 전액 돌려드립니다.', $chunks[1]['text']);
    }

    public function test_text_before_any_heading_belongs_to_the_document_title(): void
    {
        $chunks = KnowledgeChunker::chunks('guide', '이용 안내', "모든 지점에 적용됩니다.\n\n## 주차\n2시간 무료입니다.");

        $this->assertSame('이용 안내', $chunks[0]['heading']);
        $this->assertSame('이용 안내 › 주차', $chunks[1]['heading']);
    }

    public function test_headings_without_text_are_skipped(): void
    {
        $chunks = KnowledgeChunker::chunks('d', '문서', "## 빈 제목\n\n## 내용 있는 제목\n본문");

        $this->assertCount(1, $chunks);
        $this->assertSame('문서 › 내용 있는 제목', $chunks[0]['heading']);
    }

    public function test_long_sections_are_split_within_the_size_limit_without_losing_text(): void
    {
        $sentence = '이 문장은 조각 나누기를 시험하려고 같은 말을 여러 번 되풀이하는 긴 단락의 한 문장입니다. ';
        $long = str_repeat($sentence, 40);

        $chunks = KnowledgeChunker::chunks('d', '문서', "## 긴 절\n".$long);

        $this->assertGreaterThan(1, count($chunks));
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(KnowledgeChunker::MAX_CHARS, mb_strlen($chunk['text']));
            $this->assertSame('문서 › 긴 절', $chunk['heading']);
        }
        $this->assertSame(preg_replace('/\s+/u', '', $long), preg_replace('/\s+/u', '', implode('', array_column($chunks, 'text'))));
    }

    public function test_the_same_input_gives_the_same_hash_and_a_changed_heading_changes_it(): void
    {
        $a = KnowledgeChunker::chunks('d', '문서', "## 주차\n2시간 무료");
        $b = KnowledgeChunker::chunks('d', '문서', "## 주차\n2시간 무료");
        $c = KnowledgeChunker::chunks('d', '문서', "## 주차 안내\n2시간 무료");

        $this->assertSame($a[0]['hash'], $b[0]['hash']);
        $this->assertNotSame($a[0]['hash'], $c[0]['hash']);
    }
}
