<?php

namespace App\Agent\Tools;

class ApplyCouponTool implements ToolInterface
{
    private const COUPONS = [
        'WELCOME10' => ['type' => 'percent', 'value' => 10, 'min_amount' => 0, 'expires' => '2027-12-31'],
        'SAVE5' => ['type' => 'fixed', 'value' => 5, 'min_amount' => 30, 'expires' => '2027-06-30'],
        'VIP20' => ['type' => 'percent', 'value' => 20, 'min_amount' => 100, 'expires' => '2027-12-31'],
        'EXPIRED10' => ['type' => 'percent', 'value' => 10, 'min_amount' => 0, 'expires' => '2025-12-31'],
    ];

    public function name(): string
    {
        return 'apply_coupon';
    }

    public function description(): string
    {
        return '校验优惠券是否有效，并在提供订单金额时计算优惠金额。用户问优惠券、折扣、促销码时调用。';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'code' => ['type' => 'string', 'description' => '优惠券码，如 WELCOME10'],
                'order_amount' => ['type' => 'number', 'description' => '订单金额，单位美元；提供后可计算优惠，不提供则只校验有效性'],
            ],
            'required' => ['code'],
        ];
    }

    public function execute(array $args): array
    {
        $code = strtoupper(trim((string) ($args['code'] ?? '')));
        $orderAmount = isset($args['order_amount']) ? (float) $args['order_amount'] : null;
        $coupon = self::COUPONS[$code] ?? null;

        if ($coupon === null) {
            return ['valid' => false, 'code' => $code, 'error' => "优惠券 {$code} 不存在"];
        }

        if (now()->toDateString() > $coupon['expires']) {
            return ['valid' => false, 'code' => $code, 'error' => "优惠券已过期（{$coupon['expires']}）"];
        }

        if ($orderAmount === null) {
            return [
                'valid' => true,
                'code' => $code,
                'type' => $coupon['type'],
                'value' => $coupon['value'],
                'min_amount' => $coupon['min_amount'],
                'note' => '未提供订单金额，仅校验有效性',
            ];
        }

        if ($orderAmount < $coupon['min_amount']) {
            return [
                'valid' => false,
                'code' => $code,
                'error' => "订单金额需满 {$coupon['min_amount']} 才能使用",
            ];
        }

        $discount = $coupon['type'] === 'percent'
            ? round($orderAmount * $coupon['value'] / 100, 2)
            : min($coupon['value'], $orderAmount);

        return [
            'valid' => true,
            'code' => $code,
            'type' => $coupon['type'],
            'value' => $coupon['value'],
            'order_amount' => $orderAmount,
            'discount' => $discount,
            'final_amount' => round($orderAmount - $discount, 2),
            'currency' => 'USD',
        ];
    }
}
