<?php

namespace Tests\Unit\Agent;

use App\Agent\ToolRegistry;
use App\Agent\Tools\ToolInterface;
use Tests\TestCase;

class ToolRegistryTest extends TestCase
{
    public function test_it_exports_definitions_and_executes_registered_tools(): void
    {
        if (! interface_exists(ToolInterface::class) || ! class_exists(ToolRegistry::class)) {
            $this->fail('ToolInterface 或 ToolRegistry 尚未实现。');
        }

        $tool = new class implements ToolInterface
        {
            public function name(): string
            {
                return 'echo_message';
            }

            public function description(): string
            {
                return '原样返回消息';
            }

            public function parameters(): array
            {
                return [
                    'type' => 'object',
                    'properties' => ['message' => ['type' => 'string']],
                    'required' => ['message'],
                ];
            }

            public function execute(array $args): array
            {
                return ['message' => $args['message']];
            }
        };

        $registry = new ToolRegistry;
        $registry->register($tool);

        $this->assertSame([[
            'type' => 'function',
            'function' => [
                'name' => 'echo_message',
                'description' => '原样返回消息',
                'parameters' => $tool->parameters(),
            ],
        ]], $registry->definitions());
        $this->assertSame(['message' => '你好'], $registry->execute('echo_message', ['message' => '你好']));
        $this->assertSame(['error' => '未知工具：missing'], $registry->execute('missing', []));
    }

    public function test_only_returns_a_named_subset_and_ignores_unknown_names(): void
    {
        $registry = app(ToolRegistry::class);

        $names = array_column(
            array_column($registry->only(['query_order', 'search_knowledge', 'missing'])->definitions(), 'function'),
            'name',
        );

        $this->assertSame(['query_order', 'search_knowledge'], $names);
    }

    public function test_application_registers_all_business_tools(): void
    {
        if (! class_exists(ToolRegistry::class)) {
            $this->fail('ToolRegistry 尚未实现。');
        }

        $names = array_column(array_column(app(ToolRegistry::class)->definitions(), 'function'), 'name');
        sort($names);

        $this->assertSame([
            'apply_coupon',
            'calculate_shipping',
            'check_inventory',
            'get_product_details',
            'get_return_policy',
            'list_stores',
            'query_logistics',
            'query_order',
            'search_knowledge',
            'search_product',
            'switch_store',
        ], $names);
    }
}
