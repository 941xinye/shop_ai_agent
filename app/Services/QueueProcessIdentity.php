<?php

namespace App\Services;

use Illuminate\Container\Attributes\Singleton;
use RuntimeException;
use Symfony\Component\Process\Process;

#[Singleton]
class QueueProcessIdentity
{
    private ?string $current = null;

    public function current(): string
    {
        return $this->current ??= $this->read([getmypid()])[getmypid()]
            ?? throw new RuntimeException('Cannot identify queue worker.');
    }

    /** @return array<int, string> */
    public function read(array $pids): array
    {
        $identities = [];
        if (PHP_OS_FAMILY === 'Linux') {
            $boot = trim((string) file_get_contents('/proc/sys/kernel/random/boot_id'));
            if ($boot === '') {
                throw new RuntimeException('Cannot identify system boot.');
            }
            foreach ($pids as $pid) {
                // 进程名可能含空格和括号。最后一个右括号之后从第 3 字段开始，第 22 字段为启动时钟计数。
                $stat = @file_get_contents('/proc/'.(int) $pid.'/stat');
                if ($stat === false) {
                    continue;
                }
                $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));
                if (isset($fields[19]) && ! in_array($fields[0], ['Z', 'X'], true)) {
                    $identities[$pid] = $boot.':'.$fields[19];
                }
            }

            return $identities;
        }

        $command = PHP_OS_FAMILY === 'Windows'
            ? ['powershell.exe', '-NoProfile', '-NonInteractive', '-Command',
                'Get-Process -Name php -ErrorAction SilentlyContinue | ForEach-Object { if ($_.StartTime) { "{0} {1}" -f $_.Id, $_.StartTime.ToUniversalTime().Ticks } }']
            : ['ps', '-axo', 'pid=,lstart='];
        $output = (new Process($command))->setTimeout(8)->mustRun()->getOutput();
        foreach (explode("\n", $output) as $row) {
            if (preg_match('/^(\d+)\s+(.+)$/', trim($row), $match)) {
                $identities[(int) $match[1]] = $match[2];
            }
        }
        if (! isset($identities[getmypid()])) {
            throw new RuntimeException('Cannot inspect PHP worker processes.');
        }

        return $identities;
    }
}
