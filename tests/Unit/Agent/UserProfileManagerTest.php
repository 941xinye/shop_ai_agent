<?php

namespace Tests\Unit\Agent;

use App\Agent\UserProfileManager;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class UserProfileManagerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_merge_keeps_identity_and_accumulates_unique_facts(): void
    {
        $profiles = new UserProfileManager;

        $profiles->merge('s1', [
            'name' => '张三',
            'vip_level' => null,
            'preferences' => ['包邮'],
            'facts' => ['订单 A1001'],
        ]);
        $profiles->merge('s1', [
            'name' => null,
            'vip_level' => 'V2',
            'preferences' => ['包邮', '英文沟通'],
            'facts' => ['订单 A1001', '常买耳机'],
        ]);

        $this->assertSame([
            'name' => '张三',
            'vip_level' => 'V2',
            'preferences' => ['包邮', '英文沟通'],
            'facts' => ['订单 A1001', '常买耳机'],
        ], $profiles->get('s1'));
    }

    public function test_empty_profile_is_not_cached_and_reset_clears_it(): void
    {
        $profiles = new UserProfileManager;

        $profiles->merge('s2', ['name' => null, 'vip_level' => null, 'preferences' => [], 'facts' => []]);
        $this->assertSame([], $profiles->get('s2'));

        $profiles->merge('s2', ['name' => '李四', 'vip_level' => null, 'preferences' => [], 'facts' => []]);
        $profiles->reset('s2');
        $this->assertSame([], $profiles->get('s2'));
    }

    public function test_malformed_fields_from_model_are_ignored(): void
    {
        $profiles = new UserProfileManager;

        $profiles->merge('s3', [
            'name' => ['不是字符串'],
            'vip_level' => 123,
            'preferences' => '包邮',
            'facts' => [1, '订单 A1001'],
        ]);

        $this->assertSame([
            'name' => null,
            'vip_level' => null,
            'preferences' => [],
            'facts' => ['订单 A1001'],
        ], $profiles->get('s3'));
    }

    public function test_to_prompt_renders_only_known_fields(): void
    {
        $manager = new UserProfileManager;

        $prompt = $manager->toPrompt([
            'name' => '张三',
            'vip_level' => 'V2',
            'preferences' => ['包邮'],
            'facts' => ['订单 A1001'],
        ]);

        $this->assertStringContainsString('称呼=张三', $prompt);
        $this->assertStringContainsString('会员等级=V2', $prompt);
        $this->assertStringContainsString('偏好=包邮', $prompt);
        $this->assertStringContainsString('已确认事实=订单 A1001', $prompt);
        $this->assertSame('', $manager->toPrompt([]));
    }
}
