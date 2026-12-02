<?php

namespace App\Agent\Integrations;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class FeishuWebSocketResponder
{
    public function __construct(private readonly FeishuWebSocketHandler $events) {}

    public function respond(string $line): ?string
    {
        if (trim($line) === '') {
            return null;
        }

        $id = null;

        try {
            $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

            if (! is_array($request)) {
                throw new RuntimeException('IPC request must be a JSON object.');
            }

            $id = $request['id'] ?? null;
            $data = $request['data'] ?? null;

            if ((! is_string($id) && ! is_int($id)) || ! is_array($data)) {
                throw new RuntimeException('IPC request requires an id and object data.');
            }

            $response = ['id' => $id, 'ok' => true, 'result' => $this->events->handle($data)];
        } catch (Throwable $e) {
            Log::channel('agent')->error('feishu_websocket_event_failed', [
                'error' => $e->getMessage(),
            ]);

            if ($id === null) {
                return null;
            }

            $response = ['id' => $id, 'ok' => false, 'error' => $e->getMessage()];
        }

        return json_encode($response, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
