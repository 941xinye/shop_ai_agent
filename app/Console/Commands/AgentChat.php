<?php

namespace App\Console\Commands;

use App\Agent\CustomerServiceAgent;
use App\Agent\PlannerAgent;
use App\Agent\ServiceDesk;
use App\Agent\SessionManager;
use App\Agent\UserProfileManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * 交互式命令行 Agent 对话入口。
 *
 * 支持 react / planner / router 三种运行模式，通过 --session 区分会话，
 * --stream 启用流式输出，--reset 清空会话历史。输入 exit/quit 或 EOF 退出。
 */
class AgentChat extends Command
{
    protected $signature = 'agent:chat
                            {--session=default : 会话 ID，不同用户使用不同 ID}
                            {--reset : 清空当前会话的历史消息}
                            {--stream : 流式输出，边生成边显示}
                            {--mode=react : 运行模式：react / planner / router}';

    protected $description = '与工具调用 Agent 对话（输入 exit 退出）';

    /**
     * 命令入口：校验运行模式与会话参数后进入交互式对话循环。
     *
     * @param  CustomerServiceAgent  $agent  react 模式的客服 Agent
     * @param  PlannerAgent  $planner  planner 模式的规划 Agent
     * @param  ServiceDesk  $desk  router 模式的路由服务台
     * @param  SessionManager  $sessions  react 模式会话管理
     * @param  UserProfileManager  $profiles  react 模式用户画像管理
     * @return int 正常退出返回 self::SUCCESS；未知模式返回 self::FAILURE
     */
    public function handle(
        CustomerServiceAgent $agent,
        PlannerAgent $planner,
        ServiceDesk $desk,
        SessionManager $sessions,
        UserProfileManager $profiles,
    ): int {
        $sessionId = (string) $this->option('session');
        $mode = (string) $this->option('mode');

        // 模式参数校验失败：打印错误并以非零状态退出，不进入对话循环
        if (! in_array($mode, ['react', 'planner', 'router'], true)) {
            $this->error("未知模式：{$mode}，可选 react / planner / router。");

            return self::FAILURE;
        }

        // --reset：按当前模式清空对应的会话/画像存储（planner 无持久会话）
        if ($this->option('reset')) {
            if ($mode === 'router') {
                $desk->reset($sessionId);
                $this->info("已清空会话 [{$sessionId}]。");
            } elseif ($mode === 'react') {
                $sessions->reset($sessionId);
                $profiles->reset($sessionId);
                $this->info("已清空会话 [{$sessionId}]。");
            } else {
                $this->warn('planner 模式没有持久会话，无需清空。');
            }
        }

        $this->info("当前会话：{$sessionId}（模式：{$mode}）");

        $hints = [
            'react' => '试试：A1001 到哪了？有蓝牙耳机吗？寄到美国 1.5 公斤运费多少？退货政策是什么？',
            'planner' => '试试：帮我对比蓝牙耳机和 LED 台灯的价格、库存和退货政策，并算一下寄到美国 1 公斤的运费。',
            'router' => '试试：A1001 到哪了？/ 有蓝牙耳机吗？/ 统计一下订单和物流情况。/ 我要投诉，转人工。',
        ];

        $this->info($hints[$mode]);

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
                if ($mode === 'planner') {
                    $run = $planner->execute(
                        $input,
                        function (array $plan): void {
                            $this->line('  [计划]');

                            foreach ($plan as $index => $step) {
                                $this->line(sprintf('    %d. %s', $index + 1, $step['title']));
                            }
                        },
                        function (int $index, array $step, string $result): void {
                            $this->line(sprintf('  [步骤 %d] %s -> %s', $index + 1, $step['title'], $result));
                        },
                        $onToolCall,
                    );

                    $this->line('助手: '.$run['answer']);
                } elseif ($mode === 'router') {
                    $streaming = (bool) $this->option('stream');
                    $answerStarted = false;

                    $onToken = function (string $chunk) use (&$answerStarted): void {
                        if (! $answerStarted) {
                            $this->output->write('助手: ');
                            $answerStarted = true;
                        }

                        $this->output->write($chunk);
                        flush();
                    };

                    $onStreamToolCall = function (string $name, string $arguments, array $result) use ($onToolCall, &$answerStarted): void {
                        $this->newLine();
                        $onToolCall($name, $arguments, $result);
                        $answerStarted = false;
                    };

                    $result = $desk->handle(
                        $sessionId,
                        $input,
                        $streaming ? $onToken : null,
                        $streaming ? $onStreamToolCall : $onToolCall,
                        function (array $route): void {
                            $this->line(sprintf(
                                '  [路由] %s（%s） 情绪=%s',
                                $route['agent'],
                                $route['reason'],
                                $route['sentiment'],
                            ));
                        },
                        function (array $route): void {
                            $this->line(sprintf('  [转人工] 已记录，原因：%s', $route['reason']));
                        },
                    );

                    if ($streaming) {
                        if ($answerStarted) {
                            $this->newLine();
                        } else {
                            $this->line('助手: '.$result['answer']);
                        }
                    } else {
                        $this->line('助手: '.$result['answer']);
                    }
                } elseif ($this->option('stream')) {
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
                // 单轮调用失败不退出循环，打印错误后继续读取下一条输入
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
