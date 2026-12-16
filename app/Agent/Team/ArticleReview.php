<?php

namespace App\Agent\Team;

use App\Agent\Integrations\StoreRegistry;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class ArticleReview
{
    public function __construct(private ListingReview $reviews, private ListingChange $change, private StoreRegistry $stores) {}

    public function handle(string $command, string $args, array $owner): string
    {
        [$number,$token] = array_pad(preg_split('/\s+/u', trim($args), 2), 2, '');
        $task = DB::table('team_tasks')->where($owner)->where(['task_no' => $number, 'status' => 'succeeded'])->first();
        $site = $task ? $this->reviews->site($task->store_name) : null;
        if (! $site || ! ProductBatch::matchesSite($task, $site) || ! in_array($owner['requester_id'], $site['listing_approvers'], true)
            || $task->store_name !== config('team.wordpress.store') || empty(config('team.wordpress.user')) || empty(config('team.wordpress.password'))) {
            return '请核对任务、发起人审批权限及 WordPress 测试站配置。';
        }
        $query = DB::table('article_reviews')->where('task_id', $task->id);
        $row = $query->first();
        if ($row && $row->status !== 'pending') {
            return $row->status === 'created' ? "WordPress 草稿已创建 #$row->post_id" : '写入已发起，请在后台核对，禁止重复提交。';
        }
        $hash = hash('sha256', $token);
        if ($command === '批准文章' && (! $row || ! hash_equals($row->token_hash, $hash) || now()->gte($row->expires_at))) {
            return '审批码无效或已过期。';
        }
        try {
            $draft = $this->change->draft($task);
            $current = $this->stores->wooCommerceFor($task->store_name)->listingForReview($draft['product']['id']);
            $fields = $this->change->validatedFields($task, $site, $current, $draft);
        } catch (\Throwable) {
            return '商品读取或草稿复核失败，请核对商品与站点配置。';
        }
        $post = ['title' => $fields['name'], 'content' => $fields['description'], 'status' => 'draft'];
        $digest = hash('sha256', ListingReview::siteHash($site).json_encode($post, JSON_THROW_ON_ERROR));
        if ($command === '文章预览') {
            $code = Str::random(24);
            $values = ['digest' => $digest, 'token_hash' => hash('sha256', $code), 'expires_at' => now()->addMinutes(30), 'updated_at' => now()];
            $saved = $row ? $query->where('status', 'pending')->update($values) :
                DB::table('article_reviews')->insertOrIgnore($values + ['task_id' => $task->id, 'status' => 'pending', 'created_at' => now()]);
            if (! $saved) {
                return '审批状态已变化，请重新查询。';
            }

            return "仅创建 WordPress 草稿 · $task->store_name / $task->sku\n".html_entity_decode(strip_tags(str_replace(['</p>', '</h2>', '</li>', '</tr>', '</th>'], "\n", $post['content'])))."\n30 分钟内由本人发送：批准文章 $number $code";
        }
        if ($command !== '批准文章' || ! (clone $query)->where(['status' => 'pending', 'token_hash' => $hash, 'digest' => $digest])->where('expires_at', '>', now())->update(['status' => 'writing', 'updated_at' => now()])) {
            return '内容已变更或审批已失效。';
        }
        try {
            $response = Http::withoutRedirecting()->connectTimeout(4)->timeout(15)->withBasicAuth(config('team.wordpress.user'), config('team.wordpress.password'))
                ->post(rtrim($site['url'], '/').'/wp-json/wp/v2/posts', $post);
            if ($response->status() === 201 && $response->json('status') === 'draft' && is_int($id = $response->json('id')) && $id > 0) {
                $query->update(['status' => 'created', 'post_id' => $id, 'updated_at' => now()]);

                return "WordPress 草稿已创建 #$id";
            }
            if (in_array($response->status(), [401, 403, 404], true)) {
                $query->update(['status' => 'pending', 'expires_at' => now(), 'updated_at' => now()]);

                return 'WordPress 接口或权限异常，修复后重新预览。';
            }
        } catch (ConnectionException) {
            // A lost response may follow a successful insert.
        }

        return '写入结果未知，请人工核对 WordPress 后台，禁止重复提交。';
    }
}
