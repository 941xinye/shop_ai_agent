<?php

namespace Tests\Unit\Agent;

use App\Agent\Team\ReviewStats;
use PHPUnit\Framework\TestCase;

class ReviewStatsTest extends TestCase
{
    public function test_common_negated_phrases_are_not_counted_as_complaints(): void
    {
        $rows = ReviewStats::normalize("Not too expensive\n不算太重");
        $this->assertSame(0, ReviewStats::compute($rows)['issue_count']);
    }

    public function test_semantic_labels_must_reference_evidence_and_cannot_inflate_totals(): void
    {
        $rows = ReviewStats::normalize("没有教我如何组装\n太贵");
        $item = ['review_id' => 1, 'quote' => '如何组装', 'category' => '说明书', 'fixable' => true];
        $labels = [$item, $item, ['review_id' => 2, 'quote' => '太贵', 'category' => '价格 / 价值', 'fixable' => false],
            ['review_id' => 2, 'quote' => '并不存在', 'category' => '包装', 'fixable' => true]];
        $metrics = ReviewStats::compute(ReviewStats::attribute($rows, $labels));
        $this->assertSame(2, $metrics['issue_count']);
        $this->assertSame(0.5, $metrics['fixable_rate']);
        $this->assertArrayNotHasKey('包装', $metrics['categories']);
        $labels[] = ['fixable' => false] + $item;
        $this->assertNull(ReviewStats::compute(ReviewStats::attribute($rows, $labels))['fixable_rate']);
    }

    public function test_metrics_use_only_distinct_evidence_and_explicit_ratings(): void
    {
        $rows = ReviewStats::normalize("1/5 太贵 太贵\n1/5 太贵 太贵\n5 星：好用\n包装破损，太贵\n");
        $metrics = ReviewStats::compute($rows);
        $this->assertSame(3, $metrics['review_count']);
        $this->assertSame(2, $metrics['rated_count']);
        $this->assertEquals(3, $metrics['average_rating']);
        $this->assertEquals(0.5, $metrics['negative_rate']);
        $this->assertSame(2, $metrics['categories']['价格 / 价值']['count']);
        $this->assertSame([1, 3], $metrics['categories']['价格 / 价值']['review_ids']);
        $this->assertSame(1, $metrics['categories']['包装']['count']);
        $this->assertNull($metrics['fixable_rate']);
        $this->assertContains('[LOW_SAMPLE]', $metrics['flags']);
    }

    public function test_no_rating_is_not_a_zero_star_rating(): void
    {
        $rows = ReviewStats::normalize("5g light\n1/50 scale\n太重");
        $metrics = ReviewStats::compute($rows);
        $this->assertSame(0, $metrics['rated_count']);
        $this->assertNull($metrics['average_rating']);
        $this->assertNull($metrics['negative_rate']);
    }

    public function test_labeled_contact_details_are_removed_without_losing_review_text(): void
    {
        $clean = ReviewStats::redact("姓名：张三，太重。邮箱 hi@example.org\n订单号: AB-12345 包装破损 +1 (415) 555-0123\n地址：某市某路123号，物流慢");
        foreach (['张三', 'example.org', 'AB-12345', '555', '某路'] as $private) {
            $this->assertStringNotContainsString($private, $clean);
        }
        $this->assertStringContainsString('包装破损', $clean);
        $this->assertSame(3, count(explode("\n", $clean)));
    }
}
