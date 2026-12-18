<?php

namespace Tests\Feature\Agent;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AgentChatWebTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_agent_page_renders(): void
    {
        $this->get('/agent')->assertOk()->assertSee('Agent 对话观察面板');
    }

    public function test_stream_endpoint_emits_sse_events(): void
    {
        Http::fake(function (Request $request) {
            $data = $request->data();

            if (isset($data['response_format'])) {
                return Http::response([
                    'choices' => [['message' => ['role' => 'assistant', 'content' => '{}']]],
                ]);
            }

            return Http::response($this->sse([
                ['choices' => [['delta' => ['content' => '你好，']]]],
                ['choices' => [['delta' => ['content' => '我是客服']]]],
            ]));
        });

        $response = $this->get('/agent/stream?session=web-session&message=你好');

        $response->assertOk();

        $content = $response->streamedContent();

        $this->assertStringContainsString('event: start', $content);
        $this->assertStringContainsString('event: route', $content);
        $this->assertStringContainsString('event: token', $content);
        $this->assertStringContainsString('我是客服', $content);
        $this->assertStringContainsString('event: done', $content);
        $this->app['session']->invalidate();
        $this->get('/agent/stream?session=web-session&message=hello')->assertNotFound();
    }

    public function test_stream_endpoint_returns_json_when_parameters_are_invalid(): void
    {
        $this->get('/agent/stream?session=web-session')
            ->assertStatus(422)
            ->assertJsonStructure(['message']);
    }

    /**
     * @param  array<int, array<string, mixed>>  $events
     */
    private function sse(array $events): string
    {
        $lines = array_map(fn (array $event): string => 'data: '.json_encode($event), $events);
        $lines[] = 'data: [DONE]';

        return implode("\n\n", $lines)."\n\n";
    }
}
