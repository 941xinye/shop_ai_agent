<?php

namespace Tests\Unit\Agent;

use App\Agent\Team\Compliance\ComplianceGuard;
use App\Agent\Team\ListingDraft;
use App\Agent\Team\ListingLint;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Team\Listing;

class ListingLintTest extends TestCase
{
    public function test_missing_or_duplicate_title_is_rejected(): void
    {
        $draft = Listing::draft('Watch', 'office');
        $draft['titles'][1] = 'WATCH!';
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('REPEATED_OR_EMPTY_VALUE');
        ListingDraft::validate($draft, $this->brief());
    }

    private function brief(): array
    {
        return ['product_name' => 'Watch', 'spec_table' => ['Weight — 50g'], 'core_selling_point' => 'Weight — 50g',
            'secondary_points' => [], 'forbidden_words' => ['禁用词'], 'authorized_brands' => ['Allowed'],
            'monitored_brands' => ['Allowed', 'Restricted'], 'usage_scope_confirmed' => ['office'], 'monitored_scenes' => ['office', 'diving']];
    }

    public function test_policy_covers_alternative_titles_keywords_and_undeclared_references(): void
    {
        $draft = Listing::draft('Watch', 'office');
        $draft['titles'][2] = 'Restricted Watch';
        $draft['keywords']['secondary'] = ['diving', '禁用词'];
        $draft['short_description'] = '<script>test</script>';
        [, $check] = ListingDraft::validate($draft, $this->brief());
        foreach (['BRAND_UNAUTHORIZED', 'SCENE_DROPPED', 'FORBIDDEN_WORD', 'INVALID_DRAFT'] as $code) {
            $this->assertContains($code, $check['errors']);
        }
    }

    public function test_out_of_scope_and_unapproved_declarations_are_rejected(): void
    {
        $draft = Listing::draft('Watch', 'office');
        $draft['brands'] = ['Unknown'];
        $draft['scenes'] = ['underwater'];
        [, $check] = ListingDraft::validate($draft, $this->brief());
        $this->assertContains('BRAND_UNAUTHORIZED', $check['errors']);
        $this->assertContains('SCENE_DROPPED', $check['errors']);
    }

    public function test_other_titles_must_pass_numeric_checks_and_markup_is_escaped(): void
    {
        $draft = Listing::draft('Watch', 'office');
        $html = ListingDraft::html($draft, $this->brief() + ['warranty' => '<img src=x>']);
        $this->assertStringNotContainsString('<img', $html);
        $draft['titles'][1] = 'Watch 900g';
        $this->expectException(\DomainException::class);
        ListingDraft::validate($draft, $this->brief());
    }

    public function test_promotions_emoji_keyword_coverage_and_repetition(): void
    {
        $result = ListingLint::check('SALE 🎁 guide guide guide', 'Watch');
        foreach (['TITLE_FORMAT', 'CORE_KEYWORD_MISSING', 'REPEAT_WORD', 'MOVE_TO_DESCRIPTION'] as $code) {
            $this->assertContains($code, $result['errors']);
        }
        $this->assertSame([], ListingLint::check('Watch 选购指南', 'Watch')['errors']);
    }

    public function test_site_specific_words_and_claims_are_checked_case_insensitively(): void
    {
        $result = ComplianceGuard::scan('Best Watch GUARANTEED，限量联名', ['限量联名']);
        $this->assertContains('FORBIDDEN_WORD', $result['errors']);
        $this->assertContains('ABSOLUTE_CLAIM', $result['errors']);
    }
}
