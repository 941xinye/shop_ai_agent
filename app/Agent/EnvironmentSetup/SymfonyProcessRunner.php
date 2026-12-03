<?php

namespace App\Agent\EnvironmentSetup;

use Symfony\Component\Process\Process;

class SymfonyProcessRunner implements ProcessRunner
{
    public function run(array $command, string $input = '', int $timeout = 300): array
    {
        $process = new Process($command, null, null, $input, $timeout);
        $process->run();

        return [
            'successful' => $process->isSuccessful(),
            'output' => $process->getOutput(),
            'error' => $process->getErrorOutput(),
        ];
    }
}
