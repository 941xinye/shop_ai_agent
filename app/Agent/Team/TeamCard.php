<?php

namespace App\Agent\Team;

use App\Agent\Integrations\FeishuClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class TeamCard
{
    public function __construct(private FeishuClient $client) {}

    public function deliver(int $id, ?string $replyTo = null): void
    {
        Cache::lock("team-card:$id", 65)->block(5, function () use ($id, $replyTo) {
            $task = DB::table('team_tasks')->find($id);
            if (! $task) {
                return;
            }
            $card = $this->build($task);
            if ($replyTo !== null) {
                $this->client->replyCard($replyTo, $card);

                return;
            }
            if ($task->card_message_id) {
                try {
                    $this->client->updateCard($task->card_message_id, $card);

                    return;
                } catch (Throwable $e) {
                    report($e);
                    $response = $this->client->sendCard($task->chat_id, $card);
                }
            } else {
                $response = $this->client->replyCard($task->message_id, $card);
            }
            $message = $response['data']['message_id'] ?? null;
            if (is_string($message) && $message !== '') {
                DB::table('team_tasks')->where('id', $id)->update(['card_message_id' => $message]);
            }
        });
    }

    private function build(object $task): array
    {
        $labels = ['pending' => '排队中', 'running' => '执行中', 'succeeded' => '已完成', 'cancelled' => '已取消', 'failed' => '失败'];
        $names = ['lead' => '任务规划', 'product' => '读取商品', 'voc' => '评论分析', 'geo' => '生成草稿'];
        $steps = DB::table('team_subtasks')->where('task_id', $task->id)->orderBy('step_no')->get();
        $details = [];
        $lines = [];
        foreach ($steps as $step) {
            $deps = json_decode($step->depends_on, true);
            $prefix = $step->step_no ? $step->step_no.'. ' : '';
            $lines[] = $prefix.$names[$step->agent].' · '.$labels[$step->status].($deps ? '（依赖步骤 '.implode('、', $deps).'）' : '');
            $data = json_decode($step->output_json ?? '{}', true);
            if (isset($data['metrics'])) {
                $details[] = ReviewStats::summary($data['metrics']);
            }
            foreach ($data['issues'] ?? [] as $item) {
                $details[] = $item['pain'].' — 「'.$item['quote'].'」';
            }
            if (isset($data['draft'])) {
                foreach ($data['titles'] ?? [] as $index => $candidate) {
                    $details[] = '标题 '.($index + 1).'（'.mb_strlen($candidate).' 字符）'.$candidate;
                }
                if (! empty($data['brief']['missing_fields'])) {
                    $details[] = '简报缺项，暂不可供下游使用：'.implode('、', $data['brief']['missing_fields']);
                }
                if (isset($data['compliance_scan'])) {
                    $details[] = '标题 '.mb_strlen($data['title']).' 字符 · 基础扫描'.$data['compliance_scan']['result'].'，需人工审核';
                }
                $details[] = "草稿 · 待人工审核，未发布\n".$data['draft'];
            }
        }
        $sections = ["{$task->store_name} / {$task->sku}\n{$task->task_no}", implode("\n", $lines)];
        if ($task->error) {
            $sections[] = $task->error;
        }
        if ($task->status === 'succeeded') {
            $sections[] = "请核对引文和商品参数。\n服务器产物：storage/app/team/{$task->task_no}/";
        } elseif (in_array($task->status, ['running', 'pending'], true)) {
            $sections[] = "任务状态 {$task->task_no}\n取消任务 {$task->task_no}";
        }
        $elements = [];
        foreach (array_merge($sections, $details) as $section) {
            foreach (mb_str_split($section, 1500) as $text) {
                $elements[] = ['tag' => 'div', 'text' => ['tag' => 'plain_text', 'content' => $text]];
            }
        }

        return ['config' => ['wide_screen_mode' => true, 'update_multi' => true],
            'header' => ['template' => match ($task->status) {
                'succeeded' => 'green','failed' => 'red','cancelled' => 'grey',default => 'blue'
            },
                'title' => ['tag' => 'plain_text', 'content' => '内容矩阵 · '.$labels[$task->status]]],
            'elements' => $elements];
    }
}
