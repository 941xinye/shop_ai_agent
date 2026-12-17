<?php

namespace App\Agent\Team;

use App\Agent\Integrations\StoreRegistry;
use App\Jobs\ReconcileArticle;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ArticleReview
{
    private const DENIED = '请核对任务、发起人审批权限及 WordPress 测试站配置。';

    public function __construct(
        private ListingReview $reviews,
        private ListingChange $change,
        private StoreRegistry $stores,
        private WordPressDrafts $wordpress,
    ) {}

    private function site(object $task): ?array
    {
        $site = $this->reviews->site($task->store_name);
        if (! $site || ! ProductBatch::matchesSite($task, $site) || ! in_array($task->requester_id, $site['listing_approvers'], true)
            || $task->store_name !== config('team.wordpress.store') || empty(config('team.wordpress.user')) || empty(config('team.wordpress.password'))) {
            return null;
        }

        return $site;
    }

    public function handle(string $command, string $args, array $owner): string
    {
        if ($command === '待核对文章') {
            return $this->outstanding($owner, $args);
        }
        [$number, $token] = array_pad(preg_split('/\s+/u', trim($args), 2), 2, '');
        $task = DB::table('team_tasks')->where($owner)->where(['task_no' => $number, 'status' => 'succeeded'])->first();
        if (! $task) {
            return self::DENIED;
        }
        $actor = $task->requester_id;
        $row = DB::table('article_reviews')->where('task_id', $task->id)->first();
        if (! ($site = $this->site($task))) {
            if ($row && in_array($command, ['批准文章', '核对文章'], true)) {
                $this->audit($row, 'access_denied', $actor);
            }

            return self::DENIED;
        }
        if ($command === '文章状态') {
            return self::summary($number, $row);
        }
        if ($command === '核对文章') {
            if ($token !== '' && ! preg_match('/^[1-9][0-9]{0,17}$/D', $token)) {
                return '用法：核对文章 <任务号> [WordPress 草稿数字 ID]';
            }
            if ($row && $row->status === 'writing' && now()->subMinutes(5)->gte($row->updated_at)) {
                $this->transition($row, 'stalled', 'system', ['status' => 'uncertain']);
                $row = DB::table('article_reviews')->where('task_id', $task->id)->first();
            }

            return $row?->status === 'uncertain'
                ? $this->reconcile($task, $site, $row, $actor, $token === '' ? null : (int) $token)
                : self::summary($number, $row);
        }
        if ($row && $row->status !== 'pending') {
            $this->audit($row, 'duplicate_blocked', $actor);

            return self::summary($number, $row);
        }
        $hash = hash('sha256', $token);
        if ($command === '批准文章' && (! $row || ! hash_equals($row->token_hash, $hash) || now()->gte($row->expires_at))) {
            if ($row) {
                $this->audit($row, 'invalid_approval', $actor);
            }

            return '审批码无效或已过期。';
        }
        try {
            $draft = $this->change->draft($task);
            $current = $this->stores->wooCommerceFor($task->store_name)->listingForReview($draft['product']['id']);
            $fields = $this->change->validatedFields($task, $site, $current, $draft);
        } catch (\Throwable) {
            if ($row) {
                $this->audit($row, 'validation_failed', $actor);
            }

            return '商品读取或草稿复核失败，请核对商品与站点配置。';
        }
        $post = ['title' => $fields['name'], 'content' => $fields['description'], 'status' => 'draft'];
        $digest = WordPressDrafts::digest($site, $post);
        if ($command === '文章预览') {
            $code = Str::random(24);
            $values = ['digest' => $digest, 'token_hash' => hash('sha256', $code), 'expires_at' => now()->addMinutes(30), 'updated_at' => now()];
            $saved = DB::transaction(function () use ($task, $actor, $row, $values) {
                $query = DB::table('article_reviews')->where('task_id', $task->id);
                $ok = $row ? (clone $query)->where('status', 'pending')->where('token_hash', $row->token_hash)->update($values) :
                    $query->insertOrIgnore($values + ['task_id' => $task->id, 'status' => 'pending', 'created_at' => now()]);
                if ($ok) {
                    $this->audit($query->first(), $row ? 'preview_renewed' : 'previewed', $actor);
                }

                return $ok;
            });
            if (! $saved) {
                return '审批状态已变化，请重新查询。';
            }

            return "仅创建 WordPress 草稿 · $task->store_name / $task->sku\n".html_entity_decode(strip_tags(str_replace(['</p>', '</h2>', '</li>', '</tr>', '</th>'], "\n", $post['content'])))."\n30 分钟内由本人发送：批准文章 $number $code";
        }

        $slug = 'shop-'.Str::uuid();
        if ($command !== '批准文章' || ! $row) {
            return '请先预览文章。';
        }
        if (! hash_equals($row->digest, $digest)
            || ! $this->transition($row, 'approved', $actor, ['status' => 'writing', 'draft_slug' => $slug])) {
            $this->audit($row, 'approval_blocked', $actor);

            return '内容已变更或审批已失效。';
        }
        [$event, $id] = $this->wordpress->create($site, $post, $slug);
        if (str_starts_with($event, 'rejected_')) {
            $this->transition($row, $event, 'system', ['status' => 'pending', 'expires_at' => now()]);

            return 'WordPress 接口或权限异常，修复后重新预览。';
        }

        return $this->finish($task, $site, $row, 'system', $event, $id);
    }

    public static function summary(string $number, ?object $row): string
    {
        return match ($row?->status) {
            'created' => "WordPress 草稿已创建 #$row->post_id",
            'writing' => "写入中，禁止重复提交。超过 5 分钟可发送「核对文章 {$number}」。",
            'uncertain' => "写入结果未知，禁止重复提交。请发送「核对文章 {$number}」。",
            'pending' => now()->gte($row->expires_at) ? '审批已失效，请重新预览。' : '待本人批准文章。',
            default => "尚未申请，发送「文章预览 {$number}」。",
        };
    }

    private function outstanding(array $owner, string $page): string
    {
        $page = $page === '' ? '1' : $page;
        if (! preg_match('/^[1-9][0-9]{0,4}$/D', $page)) {
            return '用法：待核对文章 [页码]';
        }
        $tasks = DB::table('team_tasks')->where($owner)->where('status', 'succeeded')
            ->where('store_name', config('team.wordpress.store'))
            ->whereIn('id', DB::table('article_reviews')->select('task_id')->whereIn('status', ['writing', 'uncertain']))
            ->orderByDesc('id')->offset(((int) $page - 1) * 10)->limit(11)->get();
        $lines = [];
        foreach ($tasks->take(10) as $task) {
            if ($this->site($task)) {
                $lines[] = "$task->store_name / $task->sku · 核对文章 $task->task_no";
            }
        }
        if ($tasks->count() > 10) {
            $lines[] = '下一页：待核对文章 '.((int) $page + 1);
        }

        return $lines ? implode("\n", $lines) : '当前会话本页没有可核对的文章。';
    }

    public function recover(?int $taskId = null): void
    {
        $rows = DB::table('article_reviews')->whereIn('status', ['writing', 'uncertain'])->whereNull('checked_at')
            ->when($taskId, fn ($query) => $query->where('task_id', $taskId))
            ->where('updated_at', '<=', now()->subMinutes(5))->orderBy('updated_at')->limit(3)->get();
        foreach ($rows as $row) {
            if ($row->status === 'writing' && ! $this->transition($row, 'stalled', 'system', ['status' => 'uncertain'])) {
                continue;
            }
            $task = DB::table('team_tasks')->find($row->task_id);
            if ($task && $task->status === 'succeeded' && ($site = $this->site($task))) {
                $this->reconcile($task, $site, $row, 'system', null);
            } else {
                $this->transition($row, 'site_unavailable', 'system', ['checked_at' => now()]);
            }
        }
    }

    private function reconcile(object $task, array $site, object $row, string $actor, ?int $id): string
    {
        [$event, $postId] = $this->wordpress->find($site, $row, $id);

        return $this->finish($task, $site, $row, $actor, $event, $postId);
    }

    private function finish(object $task, array $site, object $row, string $actor, string $event, ?int $id): string
    {
        $changes = ['status' => 'uncertain'];
        if ($row->status === 'uncertain') {
            $changes['checked_at'] = now();
        }
        if ($id && DB::table('article_reviews as a')->join('team_tasks as t', 't.id', '=', 'a.task_id')
            ->where('t.store_name', $task->store_name)->where('a.post_id', $id)->where('a.task_id', '!=', $task->id)->exists()) {
            $event = 'already_bound';
            $id = null;
        }
        if ($id) {
            $key = hash('sha256', ListingReview::siteHash($site).'|'.$id);
            try {
                $saved = $this->transition($row, $event, $actor, ['status' => 'created', 'post_id' => $id, 'remote_key' => $key] + $changes);

                return $saved ? self::summary($task->task_no, $row) : '状态已变化，请查询文章状态。';
            } catch (UniqueConstraintViolationException) {
                $event = 'already_bound';
            }
        }
        if (! $this->transition($row, $event, $actor, $changes)) {
            return '状态已变化，请查询文章状态。';
        }

        return match ($event) {
            'needs_id' => "历史任务无标识，请核对后台后发送「核对文章 $task->task_no 草稿数字ID」。",
            'not_found' => '未找到对应草稿，请核对后台，禁止重复提交。',
            'ambiguous', 'mismatch', 'already_bound' => '草稿不唯一、内容不匹配或已关联其他任务，请人工检查，禁止重复提交。',
            'lookup_failed' => '读取失败，请检查 WordPress 权限与连接后重新核对，禁止重复提交。',
            default => self::summary($task->task_no, $row),
        };
    }

    private function transition(object $row, string $event, string $actor, array $changes): bool
    {
        return DB::transaction(function () use ($row, $event, $actor, $changes) {
            $current = DB::table('article_reviews')->where('task_id', $row->task_id)->lockForUpdate()->first();
            if (! $current || $current->status !== $row->status || $current->token_hash !== $row->token_hash
                || $current->digest !== $row->digest || ($event === 'approved' && now()->gte($current->expires_at))) {
                return false;
            }
            $changes['updated_at'] = now();
            DB::table('article_reviews')->where('task_id', $row->task_id)->update($changes);
            $next = (object) ($changes + (array) $current);
            $this->audit($next, $event, $actor);
            if ($event === 'approved' && config('queue.default') === 'database') {
                // Persist a watchdog before POST, including on Windows without a scheduler.
                ReconcileArticle::dispatch($row->task_id)->onQueue(config('team.queue'))->delay(now()->addMinutes(6))->beforeCommit();
            }
            foreach ($changes as $key => $value) {
                $row->$key = $value;
            }

            return true;
        });
    }

    private function audit(object $row, string $event, string $actor): void
    {
        DB::table('article_review_events')->insert([
            'task_id' => $row->task_id, 'actor' => $actor, 'status' => $row->status,
            'event' => $event, 'digest' => $row->digest, 'post_id' => $row->post_id, 'created_at' => now(),
        ]);
    }
}
