<?php

namespace App\Agent\EnvironmentSetup;

use App\Models\EnvironmentSetupRun;
use InvalidArgumentException;

class TemplateEnvironmentAdapter implements EnvironmentAdapter
{
    public function __construct(
        private readonly string $platform,
        private readonly EnvironmentPlanFactory $plans,
        private readonly PlannedEnvironmentExecutor $executor,
    ) {}

    public function inspect(EnvironmentSetupRun $run): array
    {
        return ['state' => 'missing', 'details' => ['message' => '正式环境按已确认模板初始化']];
    }

    public function plan(EnvironmentSetupRun $run): array
    {
        if ($run->platform !== $this->platform) {
            throw new InvalidArgumentException('平台适配器与任务不匹配');
        }

        return $this->plans->make($run);
    }

    public function execute(EnvironmentSetupRun $run, ?array $credentials): array
    {
        return $this->executor->execute($run, $credentials);
    }
}
