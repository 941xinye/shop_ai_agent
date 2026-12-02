<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Webhook 事件日志 —— 幂等处理 + 调试追踪。
     *
     * 核心设计：
     * - event_id（Shopify 的 X-Shopify-Webhook-Id / WooCommerce 无内置 ID，我们用 hash 兜底）唯一索引
     * - processed 标记是否已进队列，避免重试时重复派发
     * - payload_json 保留原始 body，方便排查
     */
    public function up(): void
    {
        Schema::create('store_webhook_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('store_name', 32)->comment('站点名，如 us / jp');
            $table->string('provider', 32)->comment('驱动：shopify / woocommerce');
            $table->string('topic', 64)->comment('事件类型，如 orders/create');
            $table->string('event_id', 128)->unique()->comment('事件唯一 ID，用于幂等');
            $table->unsignedTinyInteger('verified')->default(0)->comment('签名校验是否通过');
            $table->unsignedTinyInteger('processed')->default(0)->comment('是否已派发队列');
            $table->longText('payload_json')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('received_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_webhook_logs');
    }
};
