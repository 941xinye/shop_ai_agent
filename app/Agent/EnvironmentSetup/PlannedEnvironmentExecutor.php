<?php

namespace App\Agent\EnvironmentSetup;

use App\Models\EnvironmentSetupRun;
use RuntimeException;

class PlannedEnvironmentExecutor
{
    public function __construct(private readonly ScriptExecutor $scripts) {}

    /**
     * @param  array<string, string>|null  $credentials
     * @return array<string, mixed>
     */
    public function execute(EnvironmentSetupRun $run, ?array $credentials): array
    {
        $plan = $run->plan;
        $steps = $plan['steps'] ?? null;

        if (! is_array($steps)) {
            throw new RuntimeException('执行计划缺少步骤');
        }

        $parameters = $plan['parameters'] ?? [];
        $results = [];

        foreach ($steps as $step) {
            $transport = (string) ($step['transport'] ?? '');
            $script = (string) ($step['script'] ?? '');
            $id = (string) ($step['id'] ?? 'step');

            $result = match ($transport) {
                'ssh' => $this->scripts->ssh(array_merge($parameters, $credentials ?? []), $script, 6600),
                'winrm' => $this->scripts->winrm(array_merge($parameters, $credentials ?? []), $script, 6600),
                'local_powershell' => $this->scripts->localPowerShell($script, 6600),
                default => throw new RuntimeException("步骤 {$id} 使用了不支持的传输方式"),
            };

            if (! $result['successful']) {
                $error = $this->redact($result['error'] !== '' ? $result['error'] : $result['output'], $credentials ?? []);

                throw new RuntimeException("步骤 {$id} 执行失败：".mb_substr($error, 0, 1000));
            }

            $results[] = [
                'id' => $id,
                'name' => (string) ($step['name'] ?? $id),
                'output' => mb_substr($this->redact($result['output'], $credentials ?? []), 0, 2000),
            ];
        }

        return ['steps' => $results];
    }

    /**
     * @param  array<string, string>  $credentials
     */
    private function redact(string $text, array $credentials): string
    {
        foreach ($credentials as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, '[REDACTED]', $text);
            }
        }

        return preg_replace('/-----BEGIN [^-]+-----.*?-----END [^-]+-----/s', '[REDACTED]', $text) ?? $text;
    }
}
