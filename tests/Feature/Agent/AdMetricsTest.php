<?php

namespace Tests\Feature\Agent;

use App\Agent\Team\AdMetrics;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdMetricsTest extends TestCase
{
    public function test_read_only_report_handles_zero_denominators_and_priorities(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $disk = Storage::fake('team');
        $header = implode(',', AdMetrics::HEADER)."\n";
        $disk->put('ad.csv', "\xEF\xBB\xBF".$header."A,1000,50,0,10,0,25\nB,0,0,0,0,0,20\nC,1000,50,5,20,100,25\n");
        $this->artisan('team:ads', ['csv' => $disk->path('ad.csv')])->expectsOutputToContain('P0')->expectsOutputToContain('P1')->expectsOutputToContain('P2')->assertSuccessful();
        $metrics = new AdMetrics;
        $result = $metrics->diagnose(explode(',', 'C,1000,50,5,20,100,25'));
        $this->assertEquals(4, $result['break_even_roas']);
        $this->assertEquals(0.25, $result['break_even_acos']);
        $this->assertEquals(0.5, $result['max_cpc']);
        $this->assertEquals(5, $result['roas']);
        $this->assertEquals(0.2, $result['acos']);
        $this->assertNull($metrics->diagnose(explode(',', 'B,0,0,0,0,0,20'))['max_cpc']);
        $this->assertSame('P1', $metrics->diagnose(explode(',', 'A,100,50,1,29,100,29'))['priority']);
        foreach (['A,10,11,0,1,0,20', 'A,10,1,1,-1,10,25', 'A,0,0,0,0,0,0', 'bad'] as $line) {
            $disk->put('bad.csv', $header.$line);
            $this->artisan('team:ads', ['csv' => $disk->path('bad.csv')])->assertFailed();
        }
        Http::assertNothingSent();
    }
}
