<?php

namespace App\Agent\Team;

use App\Agent\Team\Compliance\ComplianceGuard;
use App\Agent\Team\Contracts\ProductBrief;
use DomainException;

final class ProductHealth
{
    public static function inspect(ContentWriter $writer, object $task, array $site): array
    {
        $raw = $writer->currentProduct($task);
        $title = ListingLint::check($raw['name'], $raw['name']);
        $warnings = array_merge($title['errors'], $title['warnings']);
        foreach (['image_url' => '缺少主图', 'short_description' => '缺少短描述', 'description_text' => '缺少详情'] as $key => $warning) {
            if (trim($raw[$key] ?? '') === '') {
                $warnings[] = $warning;
            }
        }
        if ($raw['stock_status'] === 'outofstock') {
            $warnings[] = '缺货';
        }
        if ($raw['price'] <= 0) {
            $warnings[] = '请核对售价';
        }
        $copy = $raw['short_description']."\n".$raw['description_text'];
        $terms = $site['forbidden_words'] ?? [];
        $scan = ComplianceGuard::scan($copy, is_array($terms) ? $terms : []);
        if ($scan['errors']) {
            $warnings[] = '现有描述需复核 '.implode(', ', $scan['errors']);
        }
        $product = null;
        $blockers = [];
        try {
            $product = $writer->snapshot($task, $raw);
            $warnings = array_merge($warnings, SpecConsistency::titleWarnings($product['name'], $product['specs']));
            $brief = ProductBrief::build($product, $site, [], $task->locale);
            ComplianceGuard::verifyFacts($brief);
            if ($brief['missing_fields']) {
                $warnings[] = '审批前需补齐 '.implode(', ', $brief['missing_fields']);
            }
        } catch (DomainException $e) {
            $blockers[] = $e->getMessage();
        }

        return ['sku' => $task->sku, 'store' => $task->store_name, 'product' => $product, 'health' => compact('blockers', 'warnings')];
    }

    public static function summary(array $health): string
    {
        $result = $health['blockers'] ? '暂不能生成草稿 '.implode('、', $health['blockers']) : '商品事实检查通过';

        return $result.($health['warnings'] ? ' · '.implode('、', $health['warnings']) : '');
    }

    public static function verifiedProduct(?array $report): array
    {
        if (($report['health']['blockers'] ?? null) !== [] || empty($report['product'])) {
            throw new DomainException($report['health']['blockers'][0] ?? '缺少体检结果，请重新提交。');
        }

        return $report['product'];
    }
}
