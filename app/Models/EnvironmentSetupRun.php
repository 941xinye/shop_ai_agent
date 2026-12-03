<?php

namespace App\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EnvironmentSetupRun extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'result' => 'array',
            'confirmation_expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'credential_expires_at' => 'datetime',
            'credential_form_expires_at' => 'datetime',
            'credential_received_at' => 'datetime',
            'queued_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * 持久化计划原文，并单独记录其 SHA-256，避免 JSON 重编码改变哈希。
     *
     * @param  array<string, mixed>  $plan
     */
    public function storePlan(array $plan): void
    {
        $json = json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $this->forceFill([
            'plan_json' => $json,
            'plan_hash' => hash('sha256', $json),
        ])->save();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPlanAttribute(): ?array
    {
        if (! is_string($this->attributes['plan_json'] ?? null)) {
            return null;
        }

        $plan = json_decode($this->attributes['plan_json'], true);

        return is_array($plan) ? $plan : null;
    }

    public function prepareConfirmation(string $token, DateTimeInterface $expiresAt): void
    {
        $this->forceFill([
            'status' => 'awaiting_confirmation',
            'confirmation_token_hash' => hash('sha256', $token),
            'confirmation_expires_at' => $expiresAt,
            'confirmed_at' => null,
        ])->save();
    }

    /**
     * 在数据库行锁内完成校验和消费，确保卡片重试不会重复入队。
     */
    public function confirm(string $token, string $userId): bool
    {
        return DB::transaction(function () use ($token, $userId): bool {
            $run = self::query()->lockForUpdate()->find($this->getKey());

            if ($run === null
                || $run->status !== 'awaiting_confirmation'
                || $run->user_id !== $userId
                || $run->confirmation_expires_at === null
                || $run->confirmation_expires_at->isPast()
                || ! is_string($run->confirmation_token_hash)
                || ! hash_equals($run->confirmation_token_hash, hash('sha256', $token))) {
                return false;
            }

            $run->forceFill([
                'status' => 'queued',
                'confirmation_token_hash' => null,
                'confirmation_expires_at' => null,
                'confirmed_at' => now(),
                'queued_at' => now(),
            ])->save();

            $this->setRawAttributes($run->getAttributes());
            $this->syncOriginal();

            return true;
        });
    }
}
