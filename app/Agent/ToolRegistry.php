<?php

namespace App\Agent;

use App\Agent\Tools\ToolInterface;

class ToolRegistry
{
    /** @var array<string, ToolInterface> */
    private array $tools = [];

    public function __construct(array $tools = [])
    {
        foreach ($tools as $tool) {
            $this->register($tool);
        }
    }

    public function register(ToolInterface $tool): void
    {
        $this->tools[$tool->name()] = $tool;
    }

    /**
     * 按名称复制一份子集，供专职 Agent 只暴露自己需要的工具。
     *
     * @param  array<int, string>  $names
     */
    public function only(array $names): self
    {
        $selected = [];

        foreach ($names as $name) {
            if (isset($this->tools[$name])) {
                $selected[$name] = $this->tools[$name];
            }
        }

        return new self(array_values($selected));
    }

    public function definitions(): array
    {
        return array_values(array_map(
            fn (ToolInterface $tool): array => [
                'type' => 'function',
                'function' => [
                    'name' => $tool->name(),
                    'description' => $tool->description(),
                    'parameters' => $tool->parameters(),
                ],
            ],
            $this->tools,
        ));
    }

    public function execute(string $name, array $args): array
    {
        $tool = $this->tools[$name] ?? null;

        return $tool
            ? $tool->execute($args)
            : ['error' => "未知工具：{$name}"];
    }
}
