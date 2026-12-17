<?php

namespace App\Agent\Team;

use App\Agent\Integrations\FeishuClient;
use App\Agent\Integrations\StoreRegistry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ContentTasks
{
    public function __construct(private StoreRegistry $stores, private FeishuClient $client) {}

    public function handleText(string $text, string $session, string $chat, string $user, string $message): bool
    {
        if (! preg_match('/^(文章预览|批准文章|文章状态|待核对文章|核对文章|内容矩阵|补充评论|任务状态|取消任务|商品体检|批量草稿|批次状态|取消批次|任务中心|任务详情|重试任务)(?:\s+(.+))?$/us', trim($text), $matches)) {
            return false;
        }
        $args = $matches[2] ?? '';
        $owner = ['session_id' => $session, 'chat_id' => $chat, 'requester_id' => $user];
        if ($chat === '' || in_array($user, ['', 'unknown'], true)) {
            $reply = '缺少发起人或会话信息。';
        } elseif (in_array($matches[1], ['文章预览', '批准文章', '文章状态', '待核对文章', '核对文章'], true)) {
            $reply = app(ArticleReview::class)->handle($matches[1], $args, $owner);
        } elseif (in_array($matches[1], ['任务中心', '任务详情', '重试任务'], true)) {
            $reply = (new TaskCenter($this->stores))->handle($matches[1], $args, $owner, $message);
        } elseif (in_array($matches[1], ['商品体检', '批量草稿', '批次状态', '取消批次'], true)) {
            $batch = new ProductBatch($this->stores);
            $reply = match ($matches[1]) {
                '取消批次' => $batch->cancel($args, $owner, $this),
                '批次状态' => $batch->status($args, $owner),
                default => $batch->create($matches[1], $args, $owner, $message),
            };
        } elseif ($matches[1] === '补充评论') {
            $reply = $this->supplement($args, $owner, $message);
        } elseif ($matches[1] === '内容矩阵') {
            $reply = $this->create($args, $session, $chat, $user, $message);
        } else {
            $task = DB::table('team_tasks')->where(['task_no' => $args, 'session_id' => $session, 'requester_id' => $user, 'chat_id' => $chat])->first();
            if (! $task) {
                $reply = '未找到当前会话中由你发起的任务。';
            } else {
                if (config('team.cards')) {
                    DB::transaction(function () use ($task, $matches, $message) {
                        if ($matches[1] === '取消任务') {
                            $this->stop($task->id);
                        }
                        ContentDelivery::queueCard($task->id, $message, $matches[1] === '任务状态');
                    });

                    return true;
                }
                if ($matches[1] === '取消任务') {
                    $this->stop($task->id);
                }
                $reply = $this->summary($task->id);
            }
        }
        if ($reply !== null) {
            $this->client->replyText($message, $reply);
        }

        return true;
    }

    private function supplement(string $args, array $owner, string $message): ?string
    {
        [$number, $extra] = array_pad(preg_split('/\s+/u', trim($args), 2), 2, '');
        if ($extra === '' || mb_strlen($extra) > 8000 || preg_match('~^\h*https?://\S+\h*$~im', $extra)) {
            return '用法：补充评论 <任务号>，换行粘贴新增评论，每行一条，请勿单独粘贴链接。';
        }
        $task = DB::table('team_tasks')->where($owner)->where('task_no', $number)->whereNull('batch_no')->first();
        if (! $task) {
            return '未找到当前会话中由你发起的单商品内容任务。';
        }
        if (! in_array($task->status, ['succeeded', 'failed', 'cancelled'], true)) {
            return '原任务正在处理，请等待任务结束后再补充。';
        }
        if (! $task->input_site_hash || ! ProductBatch::matchesSite($task, $this->stores->find($task->store_name))) {
            return '原站点绑定不可用，请重新发送内容矩阵。';
        }
        $original = $task->reviews;
        if (ReviewSource::isUrl($original)) {
            $json = DB::table('team_subtasks')->where(['task_id' => $task->id, 'agent' => 'voc', 'status' => 'succeeded'])->value('output_json');
            $original = implode("\n", array_column(json_decode($json ?? '{}', true)['reviews'] ?? [], 'text'));
        }
        $before = ReviewStats::normalize($original);
        $rows = ReviewStats::normalize($original."\n".ReviewSource::redactLinks($extra), 201);
        if (count($rows) <= count($before)) {
            return '没有新增有效评论，重复内容已忽略，未创建任务。';
        }
        $reviews = implode("\n", array_column($rows, 'text'));
        if (count($rows) > 200 || mb_strlen($reviews) > 8000) {
            return '合并后超过 200 条或 8000 字，请精简后重新发送内容矩阵。';
        }

        return $this->enqueue($task->store_name, $task->sku, $reviews, $owner, $message, $task->task_no);
    }

    private function create(string $args, string $session, string $chat, string $user, string $message): ?string
    {
        [$store,$sku,$reviews] = array_pad(preg_split('/\s+/u', $args, 3), 3, '');
        $site = $this->stores->find($store);
        if (ReviewSource::isUrl($reviews) && (! filter_var($reviews, FILTER_VALIDATE_URL) || parse_url($reviews, PHP_URL_USER) !== null || mb_strlen($reviews) > 2048)) {
            return '请提供一条有效的公开评论页链接。';
        }
        if (($site['driver'] ?? null) !== 'woocommerce' || $sku === '' || mb_strlen($sku) > 128 || trim($reviews) === '' || mb_strlen($reviews) > 8000) {
            return '用法：内容矩阵 <WooCommerce 站点标识> <SKU>，换行粘贴评论，每行一条，1～200 条，最多 8000 字。也可提供一个公开评论页 URL。';
        }
        if (! ReviewSource::isUrl($reviews)) {
            $rows = ReviewStats::normalize(ReviewSource::redactLinks($reviews), 201);
            if (! $rows || count($rows) > 200) {
                return '请提供 1～200 条有效评论，每行一条。';
            }
        }

        return $this->enqueue($store, $sku, $reviews, ['session_id' => $session, 'chat_id' => $chat, 'requester_id' => $user], $message);
    }

    private function enqueue(string $store, string $sku, string $reviews, array $owner, string $message, ?string $parent = null): ?string
    {
        $site = $this->stores->find($store);
        $number = 'T'.Str::ulid();
        try {
            DB::transaction(function () use ($number, $message, $owner, $store, $sku, $reviews, $site, $parent) {
                $id = DB::table('team_tasks')->insertGetId($owner + [
                    'task_no' => $number, 'message_id' => $message,
                    'supplement_of' => $parent,
                    'store_name' => $store, 'locale' => $site['locale'] ?? 'en', 'sku' => $sku,
                    'input_site_hash' => ! empty($site['url']) ? ListingReview::siteHash($site) : null,
                    'reviews' => ReviewStats::redact(ReviewSource::redactLinks($reviews)),
                    'fetch_url' => ReviewSource::isUrl($reviews) ? Crypt::encryptString(explode('#', trim($reviews), 2)[0]) : null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                TeamTaskBus::install($id, TeamLeadAgent::initialPlan());
                if (config('team.cards')) {
                    ContentDelivery::queueCard($id, $message);
                }
                TeamTaskBus::dispatchReadySubtasks($id);
            });
        } catch (UniqueConstraintViolationException $e) {
            $existing = DB::table('team_tasks')->where($owner)->where('message_id', $message)->first();
            if (! $existing) {
                throw $e;
            }

            return config('team.cards') ? null : $this->summary($existing->id);
        }

        return config('team.cards') ? null : "任务 {$number} 已创建。将分析评论并生成商品草稿。输入「任务状态 {$number}」查看结果。";
    }

    public function summary(int $id): string
    {
        $task = DB::table('team_tasks')->find($id);
        $steps = DB::table('team_subtasks')->where('task_id', $id)->orderBy('step_no')->get();
        $lines = ["任务 {$task->task_no} · {$task->status}"];
        if ($task->batch_no) {
            $lines[] = "$task->batch_no · $task->store_name / $task->sku";
        }
        $voc = null;
        foreach ($steps as $step) {
            $lines[] = strtoupper($step->agent).' · '.$step->status;
            $output = json_decode($step->output_json ?? '{}', true);
            if (isset($output['health'])) {
                $lines[] = ProductHealth::summary($output['health']);
            }
            if (isset($output['metrics'])) {
                $lines[] = ReviewStats::summary($output['metrics']);
                $voc = $output;
                $lines[] = ReviewStats::evidenceSummary($output);
            }
            foreach ($output['issues'] ?? [] as $issue) {
                $lines[] = $issue['pain'].' — 「'.$issue['quote'].'」';
            }
            if (isset($output['draft'])) {
                foreach ($output['titles'] ?? [] as $index => $candidate) {
                    $lines[] = '标题 '.($index + 1).'（'.mb_strlen($candidate).' 字符）'.$candidate;
                }
                $lines[] = "待人工核对，未发布\n".$output['draft'];
            }
        }

        if ($hint = ReviewStats::guidance($task, $voc)) {
            $lines[] = $hint;
        }

        return implode("\n", $lines).($task->error ? "\n".$task->error : '');
    }

    public function stop(int $id, ?string $error = null, ?string $agent = null, ?string $token = null): bool
    {
        return DB::transaction(function () use ($id, $error, $agent, $token) {
            $task = DB::table('team_tasks')->lockForUpdate()->find($id);
            if (! $task || ! in_array($task->status, ['pending', 'running'], true)) {
                return false;
            }
            $steps = DB::table('team_subtasks')->where('task_id', $id);
            $running = (clone $steps)->where('status', 'running');
            if ($error && (! $token || ! (clone $running)->where('agent', $agent)->where('run_token', $token)->exists())) {
                return false;
            }
            $end = ['finished_at' => now(), 'updated_at' => now()];
            $changed = DB::table('team_tasks')->where('id', $id)->whereIn('status', ['pending', 'running'])->update($end + ['status' => $error ? 'failed' : 'cancelled', 'error' => $error, 'fetch_url' => null]);
            if (! $changed) {
                return false;
            }
            if ($error) {
                (clone $running)->where('agent', $agent)->update($end + ['status' => 'failed']);
            }
            $running->update($end + ['status' => 'cancelled']);
            $steps->where('status', 'pending')->update($end + ['status' => 'cancelled']);
            if ($error) {
                ContentDelivery::queueNotification($id, $agent);
            }

            return true;
        });
    }
}
