<?php

namespace App\Agent\Integrations;

use InvalidArgumentException;

/**
 * 飞书长连接（Node SDK）事件适配层。
 *
 * Node sidecar 上报的是扁平事件，本类将其重组为现有 FeishuBot 所使用的
 * v2 schema 载荷（schema/header/event），再按事件类型分发：
 * - im.message.receive_v1 交由 FeishuBot 消费（异步入队，返回 null 不回包）
 * - card.action.trigger 走卡片动作处理并返回响应数据（由 Supervisor 回包）
 */
class FeishuWebSocketHandler
{
    /**
     * @param  FeishuBot  $bot  实际处理消息与卡片动作的机器人
     */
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
