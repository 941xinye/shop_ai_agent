<?php

namespace App\Console\Commands;

use App\Agent\Integrations\FeishuWebSocketResponder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('feishu:websocket-worker')]
#[Description('处理飞书长连接消息事件')]
/**
 * 飞书长连接消息处理 worker（由 FeishuListen 拉起的子进程）。
 *
 * 隐藏命令，不直接对外暴露。从 stdin 逐行读取 sidecar 转发的事件 JSON，
 * 交给 FeishuWebSocketResponder 处理，再把响应（若有）逐行写回 stdout。
 */
class FeishuWebSocketWorker extends Command
{
    protected $hidden = true;

    /**
     * 逐行读取 stdin 事件并处理输出。
     *
     * @param  FeishuWebSocketResponder  $responder  事件响应处理器
     * @return int stdin 到达 EOF 时返回 self::SUCCESS
     */
    public function handle(FeishuWebSocketResponder $responder): int
    {
        while (($line = fgets(STDIN)) !== false) {
            $response = $responder->respond(rtrim($line, "\r\n"));

            // 返回 null 表示该事件无需回复（如已在队列异步处理），跳过输出
            if ($response === null) {
                continue;
            }

            fwrite(STDOUT, $response."\n");
            fflush(STDOUT);
        }

        return self::SUCCESS;
    }
}
