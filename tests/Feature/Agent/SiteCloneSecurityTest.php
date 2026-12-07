<?php

namespace Tests\Feature\Agent;

use App\Agent\SiteClone\CloneSanitizer;
use App\Agent\SiteClone\SafeUrlFetcher;
use App\Agent\SiteClone\SiteCloneException;
use App\Models\SiteCloneRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class SiteCloneSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_url_normalization_rejects_unsafe_forms(): void
    {
        $fetcher = $this->fetcher();

        $this->assertSame('https://example.com/shop', $fetcher->normalizeUrl('Example.COM/shop'));
        $this->assertSame('https://example.com/shop?a=1', $fetcher->normalizeUrl('/shop?a=1', 'https://example.com/base'));

        foreach (['ftp://example.com/', 'http://user:pass@example.com/', 'https://example.com:8443/', "https://example.com/\x01"] as $url) {
            try {
                $fetcher->normalizeUrl($url);
                $this->fail('应拒绝：'.$url);
            } catch (SiteCloneException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_private_loopback_and_mapped_addresses_are_rejected(): void
    {
        foreach ([['127.0.0.1'], ['10.0.0.5'], ['169.254.1.1'], ['::1'], ['::ffff:192.168.1.10'], ['2002:7f00:1::1']] as $ips) {
            $fetcher = new SafeUrlFetcher(
                resolver: static fn (string $host): array => $ips,
                transport: static fn (array $request): array => ['status' => 200, 'headers' => [], 'body' => 'ok'],
            );

            try {
                $fetcher->fetch('https://example.com/');
                $this->fail('应拒绝私网：'.implode(',', $ips));
            } catch (SiteCloneException $e) {
                $this->assertSame('private_host', $e->reason);
            }
        }
    }

    public function test_every_dns_answer_is_checked_to_prevent_rebinding(): void
    {
        $fetcher = new SafeUrlFetcher(
            resolver: static fn (string $host): array => ['93.184.216.34', '192.168.1.1'],
            transport: static fn (array $request): array => ['status' => 200, 'headers' => [], 'body' => 'ok'],
        );

        $this->expectException(SiteCloneException::class);
        $this->expectExceptionMessage('私网');
        $fetcher->fetch('https://example.com/');
    }

    public function test_redirect_to_private_host_is_rejected_each_hop(): void
    {
        $fetcher = new SafeUrlFetcher(
            resolver: static fn (string $host): array => $host === 'example.com' ? ['93.184.216.34'] : ['127.0.0.1'],
            transport: static function (array $request): array {
                if (str_contains((string) $request['url'], 'example.com')) {
                    return ['status' => 302, 'headers' => ['location' => 'http://127.0.0.1/secret'], 'body' => ''];
                }

                return ['status' => 200, 'headers' => [], 'body' => 'secret'];
            },
        );

        try {
            $fetcher->fetch('https://example.com/');
            $this->fail('重定向到私网必须被拒绝');
        } catch (SiteCloneException $e) {
            $this->assertSame('private_host', $e->reason);
        }
    }

    public function test_redirect_limit_and_byte_limit_are_enforced(): void
    {
        $redirects = new SafeUrlFetcher(
            resolver: static fn (string $host): array => ['93.184.216.34'],
            transport: static fn (array $request): array => [
                'status' => 302,
                'headers' => ['location' => 'https://example.com/'.md5((string) $request['url'])],
                'body' => '',
            ],
        );

        try {
            $redirects->fetch('https://example.com/');
            $this->fail('应限制重定向次数');
        } catch (SiteCloneException $e) {
            $this->assertSame('too_many_redirects', $e->reason);
        }

        $large = new SafeUrlFetcher(
            resolver: static fn (string $host): array => ['93.184.216.34'],
            transport: static fn (array $request): array => ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => str_repeat('a', 2048)],
        );

        try {
            $large->fetch('https://example.com/', 128);
            $this->fail('应限制响应大小');
        } catch (SiteCloneException $e) {
            $this->assertSame('too_large', $e->reason);
        }
    }

    public function test_sanitizer_removes_scripts_events_and_dangerous_urls(): void
    {
        $sanitizer = new CloneSanitizer();
        $html = <<<'HTML'
<div><script>alert(1)</script><svg onload="alert(2)"></svg>
<a href="javascript:alert(3)" onclick="x()">bad</a>
<a href="https://example.com/safe">safe</a>
<img src="data:text/html;base64,QQ==" onerror="x()">
<form action="/steal"><input name="card"></form></div>
HTML;

        $clean = $sanitizer->html($html);

        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('<svg', $clean);
        $this->assertStringNotContainsString('onerror', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringNotContainsString('<form', $clean);
        $this->assertStringContainsString('https://example.com/safe', $clean);

        $css = $sanitizer->css('@import url(https://evil.test/a.css); .a{background:url(javascript:alert(1));behavior:url(x.htc);} .b{background:url(https://cdn.example.com/a.png);}');

        $this->assertStringNotContainsString('@import', $css);
        $this->assertStringNotContainsString('javascript:', $css);
        $this->assertStringNotContainsString('behavior:', $css);
        $this->assertStringContainsString('https://cdn.example.com/a.png', $css);
    }

    public function test_download_requires_signature_and_rejects_expired_artifacts(): void
    {
        Storage::fake('local');
        URL::forceScheme('https');

        Storage::disk('local')->put('site-clone/run-1/site-clone.zip', 'zip-bytes');

        $run = SiteCloneRun::create([
            'uuid' => '11111111-1111-4111-8111-111111111111',
            'session_id' => 's',
            'user_id' => 'ou_user',
            'chat_id' => 'c',
            'environment' => 'test',
            'status' => 'succeeded',
            'artifact_path' => 'site-clone/run-1/site-clone.zip',
            'artifact_expires_at' => now()->addHour(),
        ]);

        $signed = URL::temporarySignedRoute('site-clone.download', now()->addMinutes(10), ['run' => $run->uuid]);

        $this->get(preg_replace('/^https:/', 'http:', $signed))->assertStatus(400);
        $signedResponse = $this->get($signed);
        $this->assertSame(200, $signedResponse->getStatusCode());

        $this->get(URL::temporarySignedRoute('site-clone.download', now()->addMinutes(10), ['run' => $run->uuid]).'&x=1')->assertStatus(403);

        $run->forceFill(['artifact_expires_at' => now()->subMinute()])->save();
        $this->get(URL::temporarySignedRoute('site-clone.download', now()->addMinutes(10), ['run' => $run->uuid]))->assertStatus(410);
    }

    private function fetcher(): SafeUrlFetcher
    {
        return new SafeUrlFetcher(
            resolver: static fn (string $host): array => ['93.184.216.34'],
            transport: static fn (array $request): array => ['status' => 200, 'headers' => [], 'body' => 'ok'],
        );
    }
}
