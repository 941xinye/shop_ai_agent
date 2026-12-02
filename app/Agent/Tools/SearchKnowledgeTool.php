<?php

namespace App\Agent\Tools;

use App\Agent\KnowledgeBase;

class SearchKnowledgeTool implements ToolInterface
{
    public function __construct(private KnowledgeBase $knowledge) {}

    public function name(): string
    {
        return 'search_knowledge';
    }

    public function description(): string
    {
        return '搜索跨境电商知识库，返回与问题相关的运费、时效、退货、退款、发票、关税、FAQ 等知识段落。用户询问规则或政策、或业务工具查不到时调用。';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'description' => '检索关键词或问题，如 退货期限、美国运费、关税、修改地址'],
                'limit' => ['type' => 'integer', 'description' => '返回段落数量，默认 3，范围 1-5'],
            ],
            'required' => ['query'],
        ];
    }

    public function execute(array $args): array
    {
        $query = trim((string) ($args['query'] ?? ''));

        if ($query === '') {
            return ['error' => '请提供检索关键词'];
        }

        $limit = (int) ($args['limit'] ?? config('agent.knowledge_limit'));
        $results = $this->knowledge->search($query, $limit);

        $response = [
            'query' => $query,
            'count' => count($results),
            'results' => $results,
        ];

        if ($results === []) {
            $response['message'] = '知识库没有找到相关内容';
        }

        return $response;
    }
}
