<?php

namespace App\Agent\Tools;

interface ToolInterface
{
    public function name(): string;

    public function description(): string;

    public function parameters(): array;

    public function execute(array $args): array;
}
