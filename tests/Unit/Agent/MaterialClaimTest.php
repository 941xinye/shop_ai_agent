<?php

namespace Tests\Unit\Agent;

use App\Agent\Team\Compliance\ComplianceGuard;
use PHPUnit\Framework\TestCase;

class MaterialClaimTest extends TestCase
{
    public function test_source_composition_is_not_a_marketing_promise(): void
    {
        $field = 'Material — 100% Cotton';
        $this->assertSame([], ComplianceGuard::scan("Shirt\n$field\nColor — White", [], true)['errors']);
        $this->assertContains('FORBIDDEN_WORD', ComplianceGuard::scan($field, ['Cotton'], true)['errors']);
        $this->assertContains('ABSOLUTE_CLAIM', ComplianceGuard::scan($field, [])['errors']);
        foreach (["$field guaranteed", "$field\n100% comfort", 'Material — 100% safe'] as $text) {
            $this->assertContains('ABSOLUTE_CLAIM', ComplianceGuard::scan($text, [], true)['errors']);
        }
    }
}
