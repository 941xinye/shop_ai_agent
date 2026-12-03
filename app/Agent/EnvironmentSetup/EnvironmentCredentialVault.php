<?php

namespace App\Agent\EnvironmentSetup;

use App\Models\EnvironmentSetupRun;
use DateTimeInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * 环境搭建凭证只经一次性 HTTPS 表单进入，数据库中仅保存短期密文。
 */
class EnvironmentCredentialVault
{
    public function issueForm(EnvironmentSetupRun $run, ?DateTimeInterface $expiresAt = null): string
    {
        $token = Str::random(64);

        $run->forceFill([
            'credential_form_token_hash' => hash('sha256', $token),
            'credential_form_expires_at' => $expiresAt ?? now()->addMinutes(10),
        ])->save();

        return $token;
    }

    public function formIsValid(EnvironmentSetupRun $run, string $token): bool
    {
        return $run->status === 'collecting'
            && $run->wizard_step === 'credentials'
            && $run->credential_form_expires_at !== null
            && ! $run->credential_form_expires_at->isPast()
            && is_string($run->credential_form_token_hash)
            && hash_equals($run->credential_form_token_hash, hash('sha256', $token));
    }

    /**
     * 原子消费一次性表单令牌并保存密文；明文不会进入聊天或日志。
     *
     * @param  array<string, string>  $credentials
     */
    public function acceptForm(EnvironmentSetupRun $run, string $token, array $credentials): bool
    {
        return DB::transaction(function () use ($run, $token, $credentials): bool {
            $locked = EnvironmentSetupRun::query()->lockForUpdate()->find($run->getKey());

            if ($locked === null
                || $locked->credential_form_expires_at === null
                || $locked->credential_form_expires_at->isPast()
                || ! is_string($locked->credential_form_token_hash)
                || ! hash_equals($locked->credential_form_token_hash, hash('sha256', $token))) {
                return false;
            }

            $json = json_encode($credentials, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $locked->forceFill([
                'credential_payload' => Crypt::encryptString($json),
                'credential_expires_at' => now()->addMinutes(15),
                'credential_received_at' => now(),
                'credential_form_token_hash' => null,
                'credential_form_expires_at' => null,
            ])->save();

            return true;
        });
    }

    /**
     * 无论解密是否成功都清除密文，避免执行失败后长期残留。
     *
     * @return array<string, string>|null
     */
    public function consume(EnvironmentSetupRun $run): ?array
    {
        return DB::transaction(function () use ($run): ?array {
            $locked = EnvironmentSetupRun::query()->lockForUpdate()->find($run->getKey());

            if ($locked === null || ! is_string($locked->credential_payload)) {
                return null;
            }

            $credentials = null;

            try {
                if ($locked->credential_expires_at === null || ! $locked->credential_expires_at->isPast()) {
                    $decoded = json_decode(Crypt::decryptString($locked->credential_payload), true, 512, JSON_THROW_ON_ERROR);
                    $credentials = is_array($decoded) ? $decoded : null;
                }
            } catch (Throwable) {
                $credentials = null;
            } finally {
                $locked->forceFill([
                    'credential_payload' => null,
                    'credential_expires_at' => null,
                    'credential_received_at' => null,
                ])->save();
            }

            return $credentials;
        });
    }

    public function purgeExpired(): int
    {
        $runs = EnvironmentSetupRun::query()
            ->where(function ($query): void {
                $query->whereNotNull('credential_payload')
                    ->where('credential_expires_at', '<=', now());
            })
            ->orWhere(function ($query): void {
                $query->whereNotNull('credential_form_token_hash')
                    ->where('credential_form_expires_at', '<=', now());
            })
            ->get();

        foreach ($runs as $run) {
            $this->purge($run);

            if (in_array($run->status, ['collecting', 'awaiting_confirmation'], true)) {
                $run->forceFill([
                    'status' => 'failed',
                    'wizard_step' => null,
                    'last_error' => '凭证或确认已过期，请重新发起。',
                    'finished_at' => now(),
                    'confirmation_token_hash' => null,
                    'confirmation_expires_at' => null,
                ])->save();
            }
        }

        return $runs->count();
    }

    public function purge(EnvironmentSetupRun $run): void
    {
        $run->forceFill([
            'credential_payload' => null,
            'credential_expires_at' => null,
            'credential_received_at' => null,
            'credential_form_token_hash' => null,
            'credential_form_expires_at' => null,
        ])->save();
    }
}
