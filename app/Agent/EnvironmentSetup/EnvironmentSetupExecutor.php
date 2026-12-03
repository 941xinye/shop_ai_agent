<?php

namespace App\Agent\EnvironmentSetup;

use App\Models\EnvironmentSetupRun;
use RuntimeException;

class EnvironmentSetupExecutor
{
    public function __construct(private readonly EnvironmentAdapterRegistry $adapters) {}

    /**
     * @param  array<string, string>|null  $credentials
     * @return array<string, mixed>
     */
    public function execute(EnvironmentSetupRun $run, ?array $credentials): array
    {
        $planJson = $run->getRawOriginal('plan_json');

        if (! is_string($planJson) || ! is_string($run->plan_hash)
            || ! hash_equals($run->plan_hash, hash('sha256', $planJson))) {
            throw new RuntimeException('环境执行计划哈希校验失败，请重新生成并确认');
        }

        return $this->adapters->for($run->platform)->execute($run, $credentials);
    }
}
