<?php

namespace App\Services;

use App\Agent\Integrations\FeishuClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class QueueAlerts
{
    private const REMINDER_SECONDS = 900;

    private string $store;

    public function __construct(private FeishuClient $client)
    {
        $this->store = config('queue.health.alert_store');
        $this->client = $client->withTokenStore($this->store);
    }

    private function key(string $chat): string
    {
        return 'queues:feishu:'.hash('sha256', config('services.feishu.app_id').'|'.$chat);
    }

    public function deliveryStatus(): array
    {
        $chat = trim((string) config('services.feishu.ops_chat_id'));
        if ($chat === '') {
            return ['status' => 'disabled'];
        }
        if (! preg_match('/^oc_[a-zA-Z0-9_-]+$/D', $chat) || ! config('services.feishu.app_id') || ! config('services.feishu.app_secret')) {
            return ['status' => 'misconfigured'];
        }

        $state = Cache::store($this->store)->get($this->key($chat));
        if (empty($state['attempts'])) {
            return ['status' => $state ? 'confirmed' : 'idle'];
        }

        return [
            'status' => $state['attempts'] >= 3 ? 'failing' : 'pending',
            'attempts' => $state['attempts'],
            'retry_at' => $state['next'],
            'kind' => $state['issues'] ? 'alert' : 'recovery',
        ];
    }

    public function report(array $issues, array $metrics): bool
    {
        try {
            $lock = Cache::store($this->store)->lock('queues:alerts:lock', 2 * (int) config('services.feishu.timeout') + 30);
            if (! $lock->get()) {
                // 调度器与独立巡检可能同时到达，由持锁者投递。
                return true;
            }
            try {
                $this->logChanges($issues, $metrics);
                $chat = trim((string) config('services.feishu.ops_chat_id'));
                if ($chat !== '') {
                    $this->deliver($chat, $issues, $metrics);
                }

                return true;
            } finally {
                $lock->release();
            }
        } catch (Throwable $e) {
            Log::error('Queue health alert processing failed', ['error' => $e::class, 'issues' => $issues]);

            return false;
        }
    }

    private function logChanges(array $issues, array $metrics): void
    {
        $cache = Cache::store($this->store);
        $previous = $cache->get('queues:alert');
        if ($issues && ($previous !== $issues || ! $cache->has('queues:alert:cooldown'))) {
            Log::warning('Queue health degraded', ['issues' => $issues, 'metrics' => $metrics]);
            $this->persist('queues:alert', $issues);
            if (! $cache->put('queues:alert:cooldown', true, self::REMINDER_SECONDS)) {
                throw new RuntimeException('Cannot store alert cooldown.');
            }
        } elseif (! $issues && $previous) {
            Log::info('Queue health recovered');
            $cache->forget('queues:alert');
        }
    }

    private function deliver(string $chat, array $issues, array $metrics): void
    {
        $key = $this->key($chat);
        $state = Cache::store($this->store)->get($key);
        $now = now()->timestamp;
        if (! $issues && ! $state) {
            return;
        }

        $changed = ! $state || $state['issues'] !== $issues;
        if (! $changed && $state['next'] > $now) {
            return;
        }

        // 先持久化 UUID，再请求飞书。故障集合改变或进入恢复阶段时丢弃过时的待发消息。
        if ($changed || ! $state['attempts']) {
            $state = [
                'issues' => $issues,
                'last' => $issues ?: $state['issues'],
                'since' => $issues && empty($state['issues']) ? $now : $state['since'],
                'uuid' => (string) Str::uuid(),
                'attempts' => 0,
                'next' => $now,
            ];
        }
        $state['attempts']++;
        $state['next'] = $now + min(self::REMINDER_SECONDS, 60 * 2 ** min(4, $state['attempts'] - 1));
        $this->persist($key, $state);

        try {
            $this->send($chat, $state['last'], $metrics, ! $issues, $state['since'], $state['uuid'], (bool) config('services.feishu.ops_drill'));
        } catch (Throwable $e) {
            Log::log($state['attempts'] >= 3 ? 'critical' : 'error', 'Queue Feishu delivery deferred', [
                'error' => $e::class, 'attempt' => $state['attempts'], 'retry_at' => $state['next'],
                'recovery' => ! $issues, 'uuid' => $state['uuid'],
            ]);

            return;
        }

        if (! $issues) {
            if (! Cache::store($this->store)->forget($key)) {
                throw new RuntimeException('Cannot clear recovered alert.');
            }

            return;
        }
        $state['attempts'] = 0;
        $state['next'] = $now + self::REMINDER_SECONDS;
        $this->persist($key, $state);
    }

    private function persist(string $key, array $value): void
    {
        if (! Cache::store($this->store)->forever($key, $value)) {
            throw new RuntimeException('Cannot persist alert state.');
        }
    }

    public function drill(bool $recovered, int $since): void
    {
        $this->send(trim((string) config('services.feishu.ops_chat_id')), ['site-clone:backlog'],
            ['site-clone' => $recovered ? 'ready=0 oldest=0s' : 'ready=2 oldest=60s'],
            $recovered, $since, (string) Str::uuid(), true);
    }

    private function send(string $chat, array $issues, array $metrics, bool $recovered, int $since, string $uuid, bool $drill = false): void
    {
        if (! preg_match('/^oc_[a-zA-Z0-9_-]+$/D', $chat) || ! config('services.feishu.app_id') || ! config('services.feishu.app_secret')) {
            throw new RuntimeException('Missing Feishu configuration.');
        }
        $title = ($drill ? '【演练】' : '').($recovered ? '队列已恢复' : '队列告警').' · '.config('app.env');
        $lines = [$drill ? 'Shop AI Agent · 运维演练，无需处置。' : 'Shop AI Agent · 队列巡检'];
        $lines[] = '首次发现 '.now()->setTimestamp($since)->timezone('Asia/Shanghai')->format('Y-m-d H:i:s').' 北京时间';
        $lines[] = $recovered ? '已解除的异常' : '当前异常';
        foreach ($issues as $issue) {
            $lines[] = $this->describe($issue);
        }
        foreach ($metrics as $queue => $metric) {
            $lines[] = $queue.'  '.$metric;
        }
        if (! $drill && ! $recovered) {
            $lines[] = '请检查进程和积压，运行 php artisan ops:queue-health 复核。';
        }
        $card = [
            'header' => ['template' => $recovered ? 'green' : 'red', 'title' => ['tag' => 'plain_text', 'content' => $title]],
            'elements' => [['tag' => 'div', 'text' => ['tag' => 'plain_text', 'content' => implode("\n", $lines)]]],
        ];
        $response = $this->client->sendCard($chat, $card, $uuid);
        $id = $response['data']['message_id'] ?? null;
        if (! is_string($id) || trim($id) === '') {
            throw new RuntimeException('Missing Feishu receipt.');
        }
        Log::info('Queue Feishu delivery confirmed', ['uuid' => $uuid, 'message_id' => $id, 'recovery' => $recovered, 'drill' => $drill]);
    }

    private function describe(string $issue): string
    {
        $reason = match (Str::afterLast($issue, ':')) {
            'scheduler_missing' => '调度器心跳缺失',
            'worker_missing' => '消费者心跳缺失',
            'reservation_timeout' => '任务失联或超时，请核实远端执行结果后再重试',
            'backlog' => '队列积压或等待过久',
            'queue_name_collision' => '队列名称冲突',
            'unsafe_retry_after' => '任务保留期过短',
            'unsupported_configuration' => '队列配置不受支持',
            default => '巡检执行失败',
        };

        return $reason.'（'.$issue.'）';
    }
}
