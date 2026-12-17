<?php

namespace App\Agent\Team;

final class ReviewStats
{
    // Labels indicate phrase matches, not an inferred sentiment or a causal conclusion.
    private const SIGNALS = [
        '质量 / 耐用' => '质量差|不耐用|断裂|太重|坏了|\b(?:broken|broke|flimsy|too heavy|poor quality)\b',
        '尺寸 / 适配' => '太大|太小|太厚|尺寸不符|不合身|磨手|\b(?:too small|too large|too tight|wrong size)\b',
        '兼容性' => '不兼容|无法连接|\b(?:incompatible|not compatible)\b',
        '物流' => '物流慢|配送慢|延迟送达|\b(?:late delivery|slow shipping|arrived late)\b',
        '包装' => '包装破损|包装差|\b(?:poor packaging|damaged (?:box|packaging))\b',
        '说明书' => '说明书不清|没有说明书|\b(?:unclear instructions|no manual)\b',
        '缺件' => '缺件|少发|缺配件|\bmissing (?:parts|pieces|accessories)\b',
        '虚假宣传' => '描述不符|虚假宣传|\b(?:misleading|not as described)\b',
        '价格 / 价值' => '太贵|不值|价格高|\b(?:too expensive|overpriced|poor value)\b',
        '售后' => '售后差|拒绝退款|\b(?:poor service|no refund)\b',
    ];

    public static function redact(string $text): string
    {
        return preg_replace([
            '/[\w.+-]+@[\w.-]+\.[a-z]{2,}/iu',
            '/(?:订单号|订单编号|\border(?:\h*(?:id|number|no\.?))?)\h*[:：#]?\h*(?=[\w-]*\d)[\w-]{4,}/iu',
            '/(?:姓名|收件人|地址|\b(?:name|address))\h*[:：]\h*[^,，;；。|\r\n]+/iu',
            '/(?<!\d)(?:\+?\d[\h().-]*){8,14}\d(?!\d)/u',
        ], '[REDACTED]', $text);
    }

    public static function normalize(string $text, int $limit = 200): array
    {
        $rows = [];
        $seen = [];
        foreach (preg_split('/\R/u', self::redact($text)) as $line) {
            $line = trim(preg_replace('/\h+/u', ' ', $line));
            $key = mb_strtolower($line);
            if (isset($seen[$key]) || ! preg_match('/[\pL\pN]/u', str_replace('[REDACTED]', '', $line))) {
                continue;
            }
            $seen[$key] = true;
            $rating = null;
            if (preg_match('/^(?:(?:评分|rating)\h*[:：]?\h*)?([1-5])\h*(?:\/\h*5(?![\d.])|星|stars?\b)/iu', $line, $match)) {
                $rating = (int) $match[1];
            }
            $rows[] = ['review_id' => count($rows) + 1, 'text' => $line, 'rating' => $rating];
            if (count($rows) >= $limit) {
                break;
            }
        }

        return $rows;
    }

    public static function attributionSchema(): array
    {
        return ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['review_id', 'quote', 'category', 'fixable'], 'properties' => [
            'review_id' => ['type' => 'integer', 'minimum' => 1],
            'quote' => ['type' => 'string', 'maxLength' => 160],
            'category' => ['type' => 'string', 'enum' => array_keys(self::SIGNALS)],
            'fixable' => ['type' => ['boolean', 'null']],
        ]]];
    }

    public static function attribute(array $rows, mixed $annotations): array
    {
        foreach (is_array($annotations) ? $annotations : [] as $annotation) {
            $id = $annotation['review_id'] ?? null;
            $category = $annotation['category'] ?? null;
            $quote = $annotation['quote'] ?? null;
            $decision = $annotation['fixable'] ?? null;
            if (! is_int($id) || $id < 1 || ! isset($rows[$id - 1]) || ! is_string($category) || ! isset(self::SIGNALS[$category])
                || ! is_string($quote) || mb_strlen($quote) > 160 || mb_strlen(preg_replace('/[^\pL\pN]/u', '', str_replace('[REDACTED]', '', $quote))) < 2
                || ! str_contains($rows[$id - 1]['text'], $quote) || ($decision !== null && ! is_bool($decision))) {
                continue;
            }
            $index = $id - 1;
            if (isset($rows[$index]['attributions'][$category])) {
                if (($rows[$index]['fixable'][$category] ?? null) !== $decision) {
                    $rows[$index]['fixable'][$category] = null;
                }

                continue;
            }
            $rows[$index]['attributions'][$category] = $quote;
            $rows[$index]['fixable'][$category] = $decision;
        }

        return $rows;
    }

    public static function compute(array $rows): array
    {
        $distribution = array_fill(1, 5, 0);
        $groups = [];
        $terms = [];
        $issues = 0;
        $fixable = 0;
        $assessed = 0;
        foreach ($rows as $row) {
            $phraseText = preg_replace('/\b(?:not|never)\s+(?:too (?:expensive|heavy|small|large|tight)|overpriced|broken|flimsy)\b|(?:并不|不是|不算)(?:太贵|太重|太厚|太大|太小|太慢)/iu', ' ', $row['text']);
            if (is_int($row['rating']) && isset($distribution[$row['rating']])) {
                $distribution[$row['rating']]++;
            }
            foreach (self::SIGNALS as $category => $pattern) {
                $quote = $row['attributions'][$category] ?? null;
                if (! preg_match_all('~'.$pattern.'~iu', $phraseText, $matches) && ! $quote) {
                    continue;
                }
                $groups[$category][] = $row['review_id'];
                foreach (array_unique(array_map('mb_strtolower', $matches[0])) as $term) {
                    $terms[$term] = ($terms[$term] ?? 0) + 1;
                }
                $issues++;
                $decision = $row['fixable'][$category] ?? null;
                if (is_bool($decision)) {
                    $assessed++;
                    $fixable += (int) $decision;
                }
            }
        }
        $count = count($rows);
        $rated = array_sum($distribution);
        $sum = 0;
        foreach ($distribution as $stars => $votes) {
            $sum += $stars * $votes;
        }
        uasort($groups, fn ($a, $b) => count($b) <=> count($a));
        arsort($terms);

        return [
            'review_count' => $count, 'rated_count' => $rated, 'rating_distribution' => $distribution,
            'average_rating' => $rated ? round($sum / $rated, 2) : null,
            'negative_rate' => $rated ? round(($distribution[1] + $distribution[2]) / $rated, 4) : null,
            'categories' => array_map(fn ($ids) => ['count' => count($ids), 'share' => round(count($ids) / $count, 4), 'review_ids' => $ids], $groups),
            'top_keywords' => array_slice($terms, 0, 10, true),
            'issue_count' => $issues, 'fixability_assessed' => $assessed,
            'fixable_rate' => $issues && $issues === $assessed ? round($fixable / $issues, 4) : null,
            'flags' => $count < 20 ? ['[LOW_SAMPLE]'] : [],
        ];
    }

    public static function summary(array $metrics): string
    {
        $average = $metrics['average_rating'] ?? '暂无';
        $rate = $metrics['negative_rate'] === null ? '暂无' : round($metrics['negative_rate'] * 100, 2).'%';

        return trim("评论 {$metrics['review_count']} 条，含评分 {$metrics['rated_count']} 条，均分 {$average}，差评率 {$rate} ".implode(' ', $metrics['flags']));
    }

    public static function evidenceSummary(array $result): string
    {
        $count = count($result['issues']);

        return $count ? "已核对 {$count} 个问题及对应原文。" : '没有提取到明确问题，草稿仅依据商品资料。';
    }

    public static function guidance(object $task, ?array $voc): string
    {
        if ($task->batch_no) {
            return '';
        }
        $lines = [];
        if ($task->supplement_of ?? null) {
            $lines[] = "补充自 {$task->supplement_of}";
        }
        if (in_array($task->status, ['succeeded', 'failed', 'cancelled'], true) && count($voc['issues'] ?? []) < 3) {
            $lines[] = "如有更多反馈，发送「补充评论 {$task->task_no}」并换行粘贴新评论。将新建任务，可能产生模型费用。";
        }

        return implode("\n", $lines);
    }

    public static function report(array $result): string
    {
        $metrics = $result['metrics'];
        $fixable = $metrics['fixable_rate'] === null ? '未完整评估' : round(100 * $metrics['fixable_rate'], 2).'%';
        $lines = ['# 评论分析', self::summary($metrics), "可修复率估计：{$fixable}，已评估 {$metrics['fixability_assessed']} / {$metrics['issue_count']} 个问题。", '## 问题归因（短语与原文证据）'];
        foreach (array_slice($metrics['categories'], 0, 5, true) as $category => $group) {
            $lines[] = $category.' · '.$group['count'].' 条（'.round($group['share'] * 100, 2).'%），评论 #'.implode('、#', $group['review_ids']);
        }
        if (! $metrics['categories']) {
            $lines[] = '没有匹配到已配置的问题短语。';
        }
        $lines[] = '## 原文证据';
        $lines[] = self::evidenceSummary($result);
        foreach ($result['issues'] as $issue) {
            $lines[] = "评论 #{$issue['review_id']} · {$issue['pain']}\n\n> {$issue['quote']}";
        }
        $lines[] = '来源：'.($result['source'] ?? '粘贴文本');
        $lines[] = '## 数据限制';
        $lines[] = '一条评论可匹配多个类别。仅统计明确标注的评分，1～2 星计为差评。样本不足 20 条时仅供参考。';
        $lines[] = '合规扫描结果：不适用（内部报告）。';

        return implode("\n\n", $lines);
    }
}
