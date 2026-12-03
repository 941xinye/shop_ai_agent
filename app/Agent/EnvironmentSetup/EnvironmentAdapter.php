<?php

namespace App\Agent\EnvironmentSetup;

use App\Models\EnvironmentSetupRun;

interface EnvironmentAdapter
{
    /** @return array{state: string, details: array<string, mixed>} */
    public function inspect(EnvironmentSetupRun $run): array;

    /** @return array<string, mixed> */
    public function plan(EnvironmentSetupRun $run): array;

    /**
     * @param  array<string, string>|null  $credentials
     * @return array<string, mixed>
     */
    public function execute(EnvironmentSetupRun $run, ?array $credentials): array;
}
