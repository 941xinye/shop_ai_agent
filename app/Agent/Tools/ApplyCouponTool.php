<?php

namespace App\Agent\Tools;

/**
 * 优惠券校验工具 —— 校验优惠券是否有效，并在提供订单金额时计算优惠金额。
 *
 * 不依赖会话上下文（仅实现 ToolInterface）。依次校验：券码存在、未过期、
 * （提供金额时）满减门槛；percent 按比例打折、fixed 取固定值且不超过订单金额。
 * 常量中含一张已过期券（EXPIRED10），用于覆盖过期分支。
 */
class ApplyCouponTool implements ToolInterface
{
    /** 内置优惠券表：code => {type, value, min_amount, expires} */
    private const COUPONS = [
        'WELCOME10' => ['type' => 'percent', 'value' => 10, 'min_amount' => 0, 'expires' => '2027-12-31'],
        'SAVE5' => ['type' => 'fixed', 'value' => 5, 'min_amount' => 30, 'expires' => '2027-06-30'],
        'VIP20' => ['type' => 'percent', 'value' => 20, 'min_amount' => 100, 'expires' => '2027-12-31'],
        'EXPIRED10' => ['type' => 'percent', 'value' => 10, 'min_amount' => 0, 'expires' => '2025-12-31'],
    ];

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'apply_coupon';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return '校验优惠券是否有效，并在提供订单金额时计算优惠金额。用户问优惠券、折扣、促销码时调用。';
    }

    /**
     * {@inheritDoc}
     */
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

    /**
     * 校验优惠券并计算优惠。
     *
     * {@inheritDoc}
     *
     * @param  array<string, mixed>  $args  模型参数，需含 code，可选 order_amount
     * @return array<string, mixed> 校验/计算结果；失败时 valid=false 并带 error
     */
    public function execute(array $args): array
    {
        $code = strtoupper(trim((string) ($args['code'] ?? '')));
        $orderAmount = isset($args['order_amount']) ? (float) $args['order_amount'] : null;
        $coupon = self::COUPONS[$code] ?? null;

        // 券码不存在：返回无效
        if ($coupon === null) {
            return ['valid' => false, 'code' => $code, 'error' => "优惠券 {$code} 不存在"];
        }

        // 已过期：返回无效并标注过期日期
        if (now()->toDateString() > $coupon['expires']) {
            return ['valid' => false, 'code' => $code, 'error' => "优惠券已过期（{$coupon['expires']}）"];
        }

        // 未提供订单金额：只校验有效性，不计算优惠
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

        // 未达满减门槛：返回无效
        if ($orderAmount < $coupon['min_amount']) {
            return [
                'valid' => false,
                'code' => $code,
                'error' => "订单金额需满 {$coupon['min_amount']} 才能使用",
            ];
        }

        // percent 按比例打折；fixed 取固定值，但不超过订单金额（避免负数）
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
