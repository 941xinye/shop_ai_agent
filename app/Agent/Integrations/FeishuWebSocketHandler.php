<?php

namespace App\Agent\Integrations;

use InvalidArgumentException;

class FeishuWebSocketHandler
{
    public function __construct(private readonly FeishuBot $bot) {}

    /**
     * 将 Node SDK 的扁平事件还原为现有机器人使用的 v2 载荷。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    public function handle(array $data): ?array
    {
        $eventType = (string) ($data['event_type'] ?? '');

        if (! in_array($eventType, ['im.message.receive_v1', 'card.action.trigger'], true)) {
            throw new InvalidArgumentException("Unsupported Feishu event type [{$eventType}].");
        }

        $headerKeys = array_flip([
            'event_id',
            'event_type',
            'token',
            'create_time',
            'tenant_key',
            'app_id',
        ]);

        $payload = [
            'schema' => '2.0',
            'header' => array_intersect_key($data, $headerKeys),
            'event' => array_diff_key($data, $headerKeys),
        ];

        if ($eventType === 'im.message.receive_v1') {
            $this->bot->handleIncomingOrFail($payload);

            return null;
        }

        return $this->bot->handleCardAction($payload);
    }
}
