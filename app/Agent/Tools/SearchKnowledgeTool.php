<?php

namespace App\Agent\Tools;

use App\Agent\KnowledgeBase;

/**
 * 知识库搜索工具 —— 在跨境电商知识库中检索与问题相关的知识段落。
 *
 * 不依赖会话上下文（仅实现 ToolInterface）。命中数为 0 时会附加 message 提示；
 * limit 缺省时读取 config('agent.knowledge_limit')。
 */
class SearchKnowledgeTool implements ToolInterface
{
    /**
     * @param  KnowledgeBase  $knowledge  知识库检索服务
     */
    public function __construct(private KnowledgeBase $knowledge) {}

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'search_knowledge';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return '搜索跨境电商知识库，返回与问题相关的运费、时效、退货、退款、发票、关税、FAQ 等知识段落。用户询问规则或政策、或业务工具查不到时调用。';
    }

    /**
     * {@inheritDoc}
     */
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

    /**
     * 检索知识库。
     *
     * {@inheritDoc}
     *
     * @param  array<string, mixed>  $args  模型参数，需含 query，可选 limit
     * @return array<string, mixed> 含 query/count/results 的检索结果，无命中时附加 message
     */
    public function execute(array $args): array
    {
        $query = trim((string) ($args['query'] ?? ''));

        // 缺少检索关键词：返回参数错误提示
        if ($query === '') {
            return ['error' => '请提供检索关键词'];
        }

        // limit 缺省时取配置默认值
        $limit = (int) ($args['limit'] ?? config('agent.knowledge_limit'));
        $results = $this->knowledge->search($query, $limit);

        $response = [
            'query' => $query,
            'count' => count($results),
            'results' => $results,
        ];

        // 无命中：附加提示信息
        if ($results === []) {
            $response['message'] = '知识库没有找到相关内容';
        }

        return $response;
    }
}
