<?php

namespace App\Agent\Team;

use App\Agent\LLMClient;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

class TeamLeadAgent
{
    public const SERIAL = [
        ['step_no' => 1, 'agent' => 'voc', 'depends_on' => []],
        ['step_no' => 2, 'agent' => 'geo', 'depends_on' => [1]],
    ];

    public const PARALLEL = [
        self::SERIAL[0],
        ['step_no' => 2, 'agent' => 'product', 'depends_on' => []],
        ['step_no' => 3, 'agent' => 'geo', 'depends_on' => [1, 2]],
    ];

    public function __construct(private LLMClient $llm) {}

    public static function initialPlan(): array
    {
        return ['steps' => config('team.planning') ? [['step_no' => 0, 'agent' => 'lead', 'depends_on' => []]] : self::SERIAL];
    }

    public function plan(object $task): array
    {
        $schema = ['type' => 'object', 'required' => ['steps'], 'properties' => [
            'steps' => ['type' => 'array', 'minItems' => 2, 'maxItems' => 3, 'items' => [
                'type' => 'object', 'required' => ['step_no', 'agent', 'depends_on'],
                'properties' => [
                    'step_no' => ['type' => 'integer'],
                    'agent' => ['type' => 'string', 'enum' => ['voc', 'product', 'geo']],
                    'depends_on' => ['type' => 'array', 'items' => ['type' => 'integer']],
                ],
            ]],
        ]];
        try {
            $answer = $this->llm->chatStructured([
                ['role' => 'system', 'content' => file_get_contents(resource_path('prompts/team/lead/plan.md'))],
                ['role' => 'user', 'content' => json_encode(['store' => $task->store_name, 'sku' => $task->sku, 'locale' => $task->locale,
                    'source' => ReviewSource::isUrl($task->reviews) ? 'url' : 'text', 'characters' => mb_strlen($task->reviews)], JSON_THROW_ON_ERROR)],
            ], $schema, config('team.agents.lead.model'));
            $steps = $this->validate($answer['steps'] ?? null);
        } catch (RuntimeException|ConnectionException) {
            $steps = null;
        }

        return ['steps' => $steps ?? self::PARALLEL, 'fallback' => $steps === null];
    }

    private function validate(mixed $steps): ?array
    {
        if (! is_array($steps) || ! array_is_list($steps) || ! in_array(count($steps), [2, 3], true)) {
            return null;
        }
        $agents = [];
        $result = [];
        foreach ($steps as $index => $step) {
            $agent = $step['agent'] ?? null;
            $depends = $step['depends_on'] ?? null;
            $number = $index + 1;
            if (($step['step_no'] ?? null) !== $number || ! in_array($agent, ['voc', 'product', 'geo'], true) || isset($agents[$agent])
                || ! is_array($depends) || ! array_is_list($depends) || count($depends) > $index) {
                return null;
            }
            foreach ($depends as $id) {
                if (! is_int($id) || $id < 1 || $id >= $number) {
                    return null;
                }
            }
            if (count(array_unique($depends)) !== count($depends)) {
                return null;
            }
            if ($agent === 'geo' && ($number !== count($steps) || count($depends) !== $index)) {
                return null;
            }
            $agents[$agent] = true;
            $result[] = ['agent' => $agent, 'step_no' => $number, 'depends_on' => $depends];
        }

        return isset($agents['geo'],$agents['voc']) ? $result : null;
    }
}
