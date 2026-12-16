<?php

namespace Tests\Unit\Agent;

use App\Agent\Team\SpecConsistency;
use DomainException;
use PHPUnit\Framework\TestCase;

class SpecConsistencyTest extends TestCase
{
    public function test_converts_decimal_units_and_thousands_without_crossing_dimensions(): void
    {
        $specs = ['重量 — 50g', '尺寸 — 1,200 mm', '电量 — 5000mAh'];
        SpecConsistency::verify('Watch 2 重量 0.05 kg，长 1.2m，容量 5Ah。', $specs, 'Watch 2');
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('50W');
        SpecConsistency::verify('功率 50W', $specs, 'Watch 2');
    }

    public function test_title_numbers_must_match_too(): void
    {
        $this->expectException(DomainException::class);
        SpecConsistency::verify("Watch 20\n50g", ['Weight — 50g'], 'Watch 2');
    }

    public function test_a_width_measurement_cannot_be_used_as_length(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('长度');
        SpecConsistency::verify('长度为 20cm', ['长度 — 10cm', '宽度 — 20cm'], 'Desk');
    }
}
