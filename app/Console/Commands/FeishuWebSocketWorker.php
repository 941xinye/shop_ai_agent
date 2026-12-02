<?php

namespace App\Console\Commands;

use App\Agent\Integrations\FeishuWebSocketResponder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('feishu:websocket-worker')]
#[Description('处理飞书长连接消息事件')]
class FeishuWebSocketWorker extends Command
{
    protected $hidden = true;

    public function handle(FeishuWebSocketResponder $responder): int
    {
        while (($line = fgets(STDIN)) !== false) {
            $response = $responder->respond(rtrim($line, "\r\n"));

            if ($response === null) {
                continue;
            }

            fwrite(STDOUT, $response."\n");
            fflush(STDOUT);
        }

        return self::SUCCESS;
    }
}
