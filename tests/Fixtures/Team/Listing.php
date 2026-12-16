<?php

namespace Tests\Fixtures\Team;

final class Listing
{
    public static function draft(string $title, string $body): array
    {
        return [
            'titles' => [$title, 'Watch 材质指南', 'Watch 重量说明'],
            'short_description' => 'Watch 商品概述',
            'body' => $body,
            'keywords' => ['primary' => ['Watch'], 'secondary' => ['表盘'], 'long_tail' => ['Watch 选购建议']],
            'brands' => [], 'scenes' => [],
        ];
    }
}
