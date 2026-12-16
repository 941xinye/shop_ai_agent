<?php

namespace App\Agent\Team;

use App\Agent\Team\Compliance\ComplianceGuard;
use App\Agent\Team\Contracts\ProductBrief;
use DomainException;
use Illuminate\Support\Facades\DB;

final class ListingChange
{
    public function __construct(private ContentWriter $writer) {}

    public function draft(object $task): array
    {
        $json = DB::table('team_subtasks')->where(['task_id' => $task->id, 'agent' => 'geo', 'status' => 'succeeded'])->value('output_json');
        $draft = json_decode($json ?? '', true);
        if (! isset($draft['product']['id'], $draft['selected_title'], $draft['description_html'], $draft['short_description'])
            || ! ctype_digit((string) $draft['product']['id'])) {
            throw new DomainException('未找到带商品 ID 的已完成草稿，请核对任务号或重新生成。');
        }

        return $draft;
    }

    public function checkProduct(object $task, array $draft, array $current): array
    {
        $product = $this->writer->snapshot($task, $current);
        foreach ($product as $key => $value) {
            if (($draft['product'][$key] ?? null) !== $value || $current['sku'] !== $task->sku) {
                throw new DomainException('商品标识、名称、链接或公开参数已变化，请重新生成草稿。');
            }
        }

        return $product;
    }

    public function prepare(object $task, array $site, array $current, array $draft): array
    {
        $after = $this->validatedFields($task, $site, $current, $draft);
        if ($after === $current['fields']) {
            throw new DomainException('无可写入差异或包含短代码。');
        }

        return ['id' => $draft['product']['id'], 'version' => $current['version'], 'before' => $current['fields'], 'after' => $after];
    }

    public function validatedFields(object $task, array $site, array $current, array $draft): array
    {
        $product = $this->checkProduct($task, $draft, $current['product']);
        ProductBrief::requireReady($draft['brief'] ?? []);
        $brief = ProductBrief::build($product, $site, [], $task->locale);
        ProductBrief::requireReady($brief);
        ComplianceGuard::verifyFacts($brief);
        [$listing, $lint] = ListingDraft::validate($draft, $brief);
        if ($lint['errors'] || $listing['titles'][0] !== $draft['selected_title']
            || ListingDraft::html($listing, $brief) !== $draft['description_html']) {
            throw new DomainException('草稿未通过复核。');
        }
        $after = ['name' => $listing['titles'][0], 'short_description' => $listing['short_description'], 'description' => $draft['description_html']];
        if (preg_match('/\[[a-zA-Z_][^\]]*\]/u', implode("\n", $after))) {
            throw new DomainException('无可写入差异或包含短代码。');
        }

        return $after;
    }
}
