<?php

namespace Tests\Unit\Agent;

use App\Agent\KnowledgeBase;
use Tests\TestCase;

class KnowledgeBaseTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'agent-knowledge-'.uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*.md') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }

        parent::tearDown();
    }

    public function test_it_splits_documents_by_heading_and_matches_chinese_keywords(): void
    {
        file_put_contents(
            $this->directory.'/returns.md',
            "# 售后\n\n## 退货期限\n电子产品签收后 30 天内可退。\n\n## 退款流程\n仓库签收后 3-5 个工作日退款。",
        );
        file_put_contents(
            $this->directory.'/shipping.md',
            "# 物流\n\n## 美国运费\n美国基础运费 5 美元，每公斤 3 美元。",
        );

        $knowledge = new KnowledgeBase($this->directory);
        $results = $knowledge->search('退货期限', 3);

        $this->assertNotEmpty($results);
        $this->assertSame('退货期限', $results[0]['title']);
        $this->assertSame('returns.md', $results[0]['source']);
        $this->assertStringContainsString('30 天', $results[0]['content']);
    }

    public function test_it_returns_empty_when_nothing_matches(): void
    {
        file_put_contents(
            $this->directory.'/returns.md',
            "## 退货期限\n电子产品签收后 30 天内可退。",
        );

        $knowledge = new KnowledgeBase($this->directory);

        $this->assertSame([], $knowledge->search('火星殖民计划'));
    }

    public function test_it_respects_the_result_limit(): void
    {
        file_put_contents(
            $this->directory.'/faq.md',
            "## 付款方式\n支持信用卡和 PayPal。\n\n## 退款方式\n支持原路退款。\n\n## 发票方式\n支持电子发票。",
        );

        $knowledge = new KnowledgeBase($this->directory);

        $this->assertCount(1, $knowledge->search('方式', 1));
    }
}
