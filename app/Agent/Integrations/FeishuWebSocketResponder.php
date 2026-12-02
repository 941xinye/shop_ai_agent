<?php

namespace App\Agent\Integrations;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * 飞书长连接 WebSocket 的 IPC 回包器。
 *
 * 子进程通过标准输入逐行接收 JSON 请求 {id, data}，交给 FeishuWebSocketHandler 处理，
 * 再把结果封装成统一回包 {id, ok, result}（失败为 {id, ok, false, error}）写回标准输出。
 * 回包必须携带原请求 id，调用方据此匹配请求与响应。
 */
class FeishuWebSocketResponder
{
    /**
     * @param  FeishuWebSocketHandler  $events  实际处理飞书事件的处理器
     */
    public function __construct(private readonly FeishuWebSocketHandler $events) {}

    /**
     * 处理一行 IPC 请求并返回回包 JSON。
     *
     * - 空行（心跳/保活）直接返回 null，不产生回包；
     * - 正常请求回包结构：{"id": <id>, "ok": true, "result": <handler 返回值>}；
     * - 处理失败时：若能拿到 id 则回 {"id": <id>, "ok": false, "error": "<msg>"}，
     *   若连 id 都解析不到则返回 null（无法路由回包，避免污染对端）。
     *
     * @param  string  $line  标准输入读到的一行原始文本
     * @return string|null 回包 JSON 字符串；空行或无 id 的错误返回 null
     */
    public function respond(string $line): ?string
    {
        // 空行视为心跳，不回包
        if (trim($line) === '') {
            return null;
        }

        // 先置空：解析失败时据此判断是否还能构造带回包 id 的错误响应
        $id = null;

        try {
            // JSON_THROW_ON_ERROR：解析失败直接抛异常，走下面的错误回包分支
            $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

            if (! is_array($request)) {
                throw new RuntimeException('IPC request must be a JSON object.');
            }

            $id = $request['id'] ?? null;
            $data = $request['data'] ?? null;

            // id 必须是字符串或整数，data 必须是对象（数组），否则视为非法请求
            if ((! is_string($id) && ! is_int($id)) || ! is_array($data)) {
                throw new RuntimeException('IPC request requires an id and object data.');
            }

            // 成功回包：透传原 id + ok + handler 处理结果
            $response = ['id' => $id, 'ok' => true, 'result' => $this->events->handle($data)];
        } catch (Throwable $e) {
            Log::channel('agent')->error('feishu_websocket_event_failed', [
                'error' => $e->getMessage(),
            ]);

            // 拿不到 id 时无法把错误关联到具体请求，静默丢弃不回包
            if ($id === null) {
                return null;
            }

            // 错误回包：携带原 id，便于对端匹配失败响应
            $response = ['id' => $id, 'ok' => false, 'error' => $e->getMessage()];
        }

        return json_encode($response, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
