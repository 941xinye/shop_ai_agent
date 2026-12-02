<?php

namespace App\Console\Commands;

use App\Agent\CustomerServiceAgent;
use Illuminate\Console\Command;
use Throwable;

class AgentChat extends Command
{
    protected $signature = 'agent:chat';

    protected $description = '与最小工具调用 Agent 对话（输入 exit 退出）';

    public function handle(): int
    {
        $agent = new CustomerServiceAgent();

        $this->info('输入问题，exit 退出。试试：A1001 到哪了？电子品类能退吗？');

        while (true) {
            // 不用 $this->ask()：Symfony 提问时会临时切换进程代码页，
            // 项目路径含中文（电商AGENTS）时会导致随后 include 失败。
            $this->output->write('你: ');
            $line = fgets(STDIN);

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

            try {
                $answer = $agent->chat($input, function (string $name, string $arguments, array $result): void {
                    $this->line(sprintf(
                        '  <fg=gray>[tool] %s(%s) -> %s</>',
                        $name,
                        $arguments,
                        json_encode($result, JSON_UNESCAPED_UNICODE),
                    ));
                });
            } catch (Throwable $e) {
                $this->error('调用失败：'.$e->getMessage());

                continue;
            }

            $this->line('助手: '.$answer);
        }

        return self::SUCCESS;
    }
}
