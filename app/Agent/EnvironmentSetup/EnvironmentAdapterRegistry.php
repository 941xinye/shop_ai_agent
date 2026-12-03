<?php

namespace App\Agent\EnvironmentSetup;

use InvalidArgumentException;

class EnvironmentAdapterRegistry
{
    /** @param  array<string, EnvironmentAdapter>  $adapters */
    public function __construct(private readonly array $adapters) {}

    public function for(string $platform): EnvironmentAdapter
    {
        return $this->adapters[$platform]
            ?? throw new InvalidArgumentException("不支持的环境平台：{$platform}");
    }
}
