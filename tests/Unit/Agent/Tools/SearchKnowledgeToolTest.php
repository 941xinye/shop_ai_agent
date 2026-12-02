<?php

namespace Tests\Unit\Agent\Tools;

use App\Agent\KnowledgeBase;
use App\Agent\Tools\SearchKnowledgeTool;
use Tests\TestCase;

class SearchKnowledgeToolTest extends TestCase
{
    public function test_it_searches_the_knowledge_base(): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'agent-knowledge-tool-'.uniqid();
        mkdir($directory);
        file_put_contents($directory.'/returns.md', "## 退货期限\n电子产品签收后 30 天内可退。");

        try {
            $tool = new SearchKnowledgeTool(new KnowledgeBase($directory));
            $result = $tool->execute(['query' => '退货期限', 'limit' => 2]);

            $this->assertSame('search_knowledge', $tool->name());
            $this->assertSame('退货期限', $result['query']);
            $this->assertSame(1, $result['count']);
            $this->assertStringContainsString('30 天', $result['results'][0]['content']);
        } finally {
            unlink($directory.'/returns.md');
            rmdir($directory);
        }
    }

    public function test_it_rejects_empty_queries(): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'agent-knowledge-empty-'.uniqid();
        mkdir($directory);

        try {
            $tool = new SearchKnowledgeTool(new KnowledgeBase($directory));

            $this->assertSame(['error' => '请提供检索关键词'], $tool->execute(['query' => ' ']));
        } finally {
            rmdir($directory);
        }
    }
}
