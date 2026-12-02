<?php

namespace App\Console\Commands;

use App\Agent\CustomerServiceAgent;
use App\Agent\SessionManager;
use App\Agent\UserProfileManager;
use Illuminate\Console\Command;
use Throwable;

class AgentChat extends Command
{
    protected $signature = 'agent:chat
                            {--session=default : 会话 ID，不同用户使用不同 ID}
                            {--reset : 清空当前会话的历史消息}
                            {--stream : 流式输出，边生成边显示}';

    protected $description = '与最小工具调用 Agent 对话（输入 exit 退出）';

    public function handle(CustomerServiceAgent $agent, SessionManager $sessions, UserProfileManager $profiles): int
    {
        $sessionId = (string) $this->option('session');

        if ($this->option('reset')) {
            $sessions->reset($sessionId);
            $profiles->reset($sessionId);
            $this->info("已清空会话 [{$sessionId}]。");
        }

        $this->info("当前会话：{$sessionId}");

        $this->info('输入问题，exit 退出。试试：A1001 到哪了？有蓝牙耳机吗？寄到美国 1.5 公斤运费多少？WELCOME10 能用吗？');

        while (true) {
            $this->output->write('你: ');
            flush();

            $line = $this->readLine();

            if ($line === false) {          // EOF / Ctrl+D
                $this->newLine();
                break;
            }

            $input = trim($line);

            if ($input === '') {
                continue;
            }

            if (in_array(strtolower($input), ['exit', 'quit'], true)) {
                break;
            }

            $this->line('  [处理中...]');
            flush();

            $start = microtime(true);

            $onToolCall = function (string $name, string $arguments, array $result): void {
                $this->line(sprintf(
                    '  [tool] %s(%s) -> %s',
                    $name,
                    $arguments,
                    json_encode($result, JSON_UNESCAPED_UNICODE),
                ));
            };

            try {
                if ($this->option('stream')) {
                    // 边生成边输出：先打印前缀，工具调用后重新起一行继续流式输出
                    $this->output->write('助手: ');

                    $agent->chatStream($sessionId, $input, function (string $chunk): void {
                        $this->output->write($chunk);
                        flush();
                    }, function (string $name, string $arguments, array $result) use ($onToolCall): void {
                        $this->newLine();
                        $onToolCall($name, $arguments, $result);
                        $this->output->write('助手: ');
                    });

                    $this->newLine();
                } else {
                    $answer = $agent->chat($sessionId, $input, $onToolCall);
                    $this->line('助手: '.$answer);
                }
            } catch (Throwable $e) {
                $this->newLine();
                $this->error('调用失败：'.$e->getMessage());

                continue;
            }

            $elapsed = round(microtime(true) - $start, 1);
            $this->line(sprintf('  (耗时 %.1fs)', $elapsed));
        }

        return self::SUCCESS;
    }

    /**
     * 读取一行输入，兼容 Windows 控制台中文。
     *
     * Windows 控制台代码页 65001 (UTF-8) 下，PHP 的 fgets(STDIN) 会把
     * 中文字符读成 null 字节。先切到 GBK (936) 读取，再转回 UTF-8。
     */
    private function readLine(): string|false
    {
        // 管道模式（非交互式）直接读，不受代码页问题影响
        if (stream_isatty(STDIN) === false) {
            return fgets(STDIN);
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            return fgets(STDIN);
        }

        // Windows 交互式：切到 GBK 代码页读取
        $prevCp = sapi_windows_cp_get('input');
        sapi_windows_cp_set(936);

        $line = fgets(STDIN);

        // 恢复原代码页
        sapi_windows_cp_set($prevCp);

        if ($line === false) {
            return false;
        }

        // 如果当前代码页是 UTF-8 (65001)，把读到的 GBK 转成 UTF-8
        if ($prevCp === 65001) {
            $line = mb_convert_encoding($line, 'UTF-8', 'GBK');
        }

        return $line;
    }
}
