<?php

namespace App\Agent\EnvironmentSetup;

interface ProcessRunner
{
    /**
     * @param  array<int, string>  $command
     * @return array{successful: bool, output: string, error: string}
     */
    public function run(array $command, string $input = '', int $timeout = 300): array;
}
