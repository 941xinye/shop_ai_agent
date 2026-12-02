<?php

namespace App\Agent;

/**
 * 极简知识库：读取 resources/knowledge/*.md，按 Markdown 二级标题切段，用关键词匹配检索。
 *
 * Phase 3 先不上向量库，把「检索 -> 工具 -> 回答」的链路跑通；
 * 后续升级 Embedding 时，只需要替换 search() 的内部实现，工具层不用改。
 */
class KnowledgeBase
{
    private const MAX_CHUNK_LENGTH = 800;

    /** @var array<int, array{source: string, title: string, content: string}> */
    private array $chunks = [];

    public function __construct(string $path)
    {
        $this->load($path);
    }

    /**
     * 关键词检索：得分 = 命中词在标题和正文中出现的次数。
     *
     * @return array<int, array{source: string, title: string, content: string, score: int}>
     */
    public function search(string $query, int $limit = 3): array
    {
        $terms = $this->terms($query);

        if ($terms === [] || $this->chunks === []) {
            return [];
        }

        $matches = [];

        foreach ($this->chunks as $chunk) {
            $haystack = mb_strtolower($chunk['title']."\n".$chunk['content']);
            $score = 0;

            foreach ($terms as $term) {
                $score += substr_count($haystack, $term);
            }

            if ($score > 0) {
                $matches[] = [...$chunk, 'score' => $score];
            }
        }

        usort($matches, fn (array $left, array $right): int => $right['score'] <=> $left['score']);

        return array_slice($matches, 0, max(1, min(5, $limit)));
    }

    private function load(string $path): void
    {
        foreach (glob(rtrim($path, '/\\').'/*.md') ?: [] as $file) {
            $markdown = file_get_contents($file);

            if ($markdown === false) {
                continue;
            }

            foreach ($this->split($markdown) as $section) {
                $this->chunks[] = [
                    'source' => basename($file),
                    'title' => $section['title'],
                    'content' => $section['content'],
                ];
            }
        }
    }

    /**
     * 按二级标题切段；第一个二级标题之前的文档标题和说明归入「概述」。
     *
     * @return array<int, array{title: string, content: string}>
     */
    private function split(string $markdown): array
    {
        $parts = preg_split('/^##\s+/mu', $markdown) ?: [];
        $sections = [];

        foreach ($parts as $index => $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            if ($index === 0) {
                foreach ($this->splitLongContent($part) as $piece) {
                    $sections[] = ['title' => '概述', 'content' => $piece];
                }

                continue;
            }

            [$title, $content] = array_pad(preg_split('/\R/u', $part, 2), 2, '');

            foreach ($this->splitLongContent(trim($content)) as $piece) {
                $sections[] = ['title' => trim($title), 'content' => $piece];
            }
        }

        return $sections;
    }

    /**
     * 超长段落按空行拆分，避免单个 chunk 撑爆上下文。
     *
     * @return array<int, string>
     */
    private function splitLongContent(string $content): array
    {
        if ($content === '') {
            return [];
        }

        if (mb_strlen($content) <= self::MAX_CHUNK_LENGTH) {
            return [$content];
        }

        $pieces = [];
        $paragraphs = preg_split('/\R{2,}/u', $content) ?: [$content];
        $current = '';

        foreach ($paragraphs as $paragraph) {
            if ($current !== '' && mb_strlen($current) + mb_strlen($paragraph) > self::MAX_CHUNK_LENGTH) {
                $pieces[] = trim($current);
                $current = '';
            }

            $current .= ($current === '' ? '' : "\n\n").$paragraph;
        }

        if (trim($current) !== '') {
            $pieces[] = trim($current);
        }

        return $pieces;
    }

    /**
     * 拆检索词：英文按标点/空白切分，中文额外生成二元组，弥补没有分词器的问题。
     *
     * @return array<int, string>
     */
    private function terms(string $query): array
    {
        $query = mb_strtolower(trim($query));

        if ($query === '') {
            return [];
        }

        $terms = [];

        foreach (preg_split('/[\s,，。？！?！、;；:：\/]+/u', $query, -1, PREG_SPLIT_NO_EMPTY) as $token) {
            $terms[] = $token;

            preg_match_all('/[\x{4e00}-\x{9fa5}]{2,}/u', $token, $matches);

            foreach ($matches[0] as $chinese) {
                $length = mb_strlen($chinese);

                for ($offset = 0; $offset < $length - 1; $offset++) {
                    $terms[] = mb_substr($chinese, $offset, 2);
                }
            }
        }

        return array_values(array_unique(array_filter($terms, fn (string $term): bool => $term !== '')));
    }
}
