<?php

namespace Tests\Feature\Agent;

use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ListingScoreTest extends TestCase
{
    public function test_scoring_requires_complete_reviews_and_includes_failed_samples(): void
    {
        $disk = Storage::fake('local');
        $disk->put('sample.jsonl', '{"id":"1","status":"passed","name":"充电器"}'."\n".'{"id":"2","status":"failed"}'."\n".'{"id":"3","status":"passed"}');
        $this->artisan('team:listing-score sample.jsonl --template')->assertSuccessful();
        $header = "id,decision,factual_error,missing_point,minutes\n";
        $this->assertSame($header."1,,,,\n3,,,,\n", $disk->get('sample.csv'));
        $this->artisan('team:listing-score sample.jsonl')->assertFailed();
        $disk->put('sample.csv', $header."1,accept,0,0,0\n1,edit,1,0,5\n");
        $this->artisan('team:listing-score sample.jsonl')->assertFailed();
        $disk->put('sample.csv', $header."1,accept,0,0,0\n3,edit,1,1,5\n");
        $this->artisan('team:listing-score sample.jsonl --template')->assertFailed();
        $this->artisan('team:listing-score sample.jsonl')
            ->expectsOutput('samples=3 failed=1 reviewed=2 accepted=1 adoption=33.33% factual_errors=1 missing_points=1 avg_minutes=2.50')
            ->assertSuccessful();
        $disk->put('sample.csv', "\xEF\xBB\xBF".str_replace('id,', '"id",', $header)."1,accept,0,0,0\n3,edit,1,1,5\n");
        $this->artisan('team:listing-score sample.jsonl')->assertSuccessful();
    }
}
