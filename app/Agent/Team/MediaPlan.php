<?php

namespace App\Agent\Team;

use App\Agent\Team\Contracts\ProductBrief;
use DomainException;

final class MediaPlan
{
    public function build(array $brief): array
    {
        ProductBrief::requireReady($brief);
        $name = $brief['product_name'];
        $specs = $brief['spec_table'];
        $points = [$brief['core_selling_point'], ...$brief['secondary_points']];
        $views = [
            ['主图', $name, '正面全貌，纯色背景'],
            ['场景', $brief['usage_scope_confirmed'][0], '仅展示已确认的使用场景'],
            ['细节', $points[0], '实拍细节特写'],
            ['参数', $points[1], '完整轮廓与参数注释'],
            ['包装', $brief['package_content'] ?: $points[2], empty($brief['package_content']) ? '仅展示商品，不推断配件' : '平铺已确认的包装清单'],
            ['对比', $points[3], '同一商品的不同视角，不引入竞品'],
            ['选购', $points[0].' · '.$points[2], '突出选购时要核对的属性'],
            ['规格核对', $points[1].' · '.end($specs), '实物与规格核对，不添加认证章'],
            ['售后', $brief['warranty'] ?: $name, empty($brief['warranty']) ? '商品收尾，不添加承诺' : '展示已核实的售后条款'],
        ];
        $shots = [];
        $srt = '';
        foreach ($views as $i => [$label,$copy,$direction]) {
            $copy = trim(preg_replace('/\s+/u', ' ', $copy));
            if ($copy === '' || mb_strlen($copy) > 90 || str_contains($copy, '-->')) {
                throw new DomainException('素材文案为空、过长或含字幕分隔符，请核对商品资料。');
            }
            $n = $i + 1;
            $shots[] = ['number' => $n, 'role' => $label, 'caption' => $copy, 'start' => $i * 3, 'duration' => 3,
                'prompt' => "$name · $direction · {$copy}。沿用实拍商品的颜色与形状，不添加人物、评价或未经证实的标志。"];
            $srt .= sprintf("%d\n00:00:%02d,000 --> 00:00:%02d,000\n%s\n\n", $n, $i * 3, $n * 3, $copy);
        }

        return ['review_required' => true, 'shots' => $shots, 'subtitles' => $srt,
            'social' => $name.' · '.$brief['usage_scope_confirmed'][0]."\n\n• ".implode("\n• ", array_slice($points, 0, 4))."\n\n".(str_starts_with($brief['locale'], 'zh') ? '你最关注哪一项？' : (str_starts_with($brief['locale'], 'en') ? 'Which detail matters most to you?' : '')),
            'voiceover' => implode("\n", array_column($shots, 'caption'))];
    }
}
