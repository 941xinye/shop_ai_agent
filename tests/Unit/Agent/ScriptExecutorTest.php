<?php

namespace Tests\Unit\Agent;

use App\Agent\EnvironmentSetup\ProcessRunner;
use App\Agent\EnvironmentSetup\ScriptExecutor;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

class ScriptExecutorTest extends TestCase
{
    public function test_ssh_uses_private_key_via_stdin_script_and_strict_host_key_validation(): void
    {
        $temporaryFiles = [];
        $runner = new class($temporaryFiles) implements ProcessRunner
        {
            public array $command = [];

            public string $input = '';

            public function __construct(private array &$temporaryFiles) {}

            public function run(array $command, string $input = '', int $timeout = 300): array
            {
                $this->command = $command;
                $this->input = $input;

                foreach ($command as $argument) {
                    if (str_starts_with($argument, 'UserKnownHostsFile=')) {
                        $this->temporaryFiles[] = substr($argument, strlen('UserKnownHostsFile='));
                    }
                }
                foreach ($command as $index => $argument) {
                    if ($argument === '-i') {
                        $this->temporaryFiles[] = $command[$index + 1];
                    }
                }
                foreach ($this->temporaryFiles as $path) {
                    Assert::assertFileExists($path);
                }

                return ['successful' => true, 'output' => 'ok', 'error' => ''];
            }
        };
        $executor = new ScriptExecutor($runner);

        $result = $executor->ssh([
            'host' => 'server.example.com',
            'port' => 22,
            'username' => 'deploy',
            'private_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nsecret\n-----END OPENSSH PRIVATE KEY-----",
            'host_public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFakeKeyForValidationOnly',
        ], 'printf healthy');

        $this->assertTrue($result['successful']);
        $this->assertSame('printf healthy', $runner->input);
        $this->assertContains('StrictHostKeyChecking=yes', $runner->command);
        $this->assertContains('BatchMode=yes', $runner->command);
        $this->assertContains('IdentitiesOnly=yes', $runner->command);
        $this->assertStringNotContainsString('secret', implode(' ', $runner->command));

        foreach ($temporaryFiles as $path) {
            $this->assertFileDoesNotExist($path);
        }
    }

    public function test_winrm_uses_https_certificate_validation_and_never_puts_password_in_arguments(): void
    {
        $runner = new class implements ProcessRunner
        {
            public array $command = [];

            public string $input = '';

            public function run(array $command, string $input = '', int $timeout = 300): array
            {
                $this->command = $command;
                $this->input = $input;

                return ['successful' => true, 'output' => 'ok', 'error' => ''];
            }
        };
        $executor = new ScriptExecutor($runner);

        $executor->winrm([
            'host' => 'server.example.com',
            'port' => 5986,
            'username' => 'Deployer',
            'password' => 'very-secret-password',
        ], 'Write-Output healthy');

        $arguments = implode(' ', $runner->command);
        $this->assertStringContainsString('-UseSSL', $arguments);
        $this->assertStringNotContainsString('SkipCACheck', $arguments);
        $this->assertStringNotContainsString('SkipCNCheck', $arguments);
        $this->assertStringNotContainsString('very-secret-password', $arguments);
        $this->assertStringNotContainsString('Write-Output healthy', $arguments);

        $input = json_decode($runner->input, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('very-secret-password', $input['password']);
        $this->assertSame('Write-Output healthy', $input['script']);
    }
}
