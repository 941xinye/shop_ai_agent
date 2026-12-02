<?php

namespace App\Agent\Integrations;

use JsonException;
use RuntimeException;

/**
 * 飞书事件订阅的签名校验与解密。
 *
 * 飞书加密规则（官方文档）：
 *   - AES Key = SHA256(Encrypt Key) 的原始二进制（32 字节）
 *   - 密文 = base64( IV[16 字节] + AES-256-CBC(明文) )
 *
 * 签名规则：SHA256(timestamp + nonce + Encrypt Key + rawBody)。
 */
class FeishuEventDecryptor
{
    private readonly string $encryptKey;

    public function __construct(?string $encryptKey = null)
    {
        $this->encryptKey = (string) ($encryptKey ?? config('services.feishu.encrypt_key', ''));
    }

    public function hasEncryptKey(): bool
    {
        return $this->encryptKey !== '';
    }

    /**
     * 如果 payload 是 {"encrypt": "..."} 形式则解密，否则原样返回。
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function decrypt(array $payload): array
    {
        $encrypted = $payload['encrypt'] ?? null;

        if (! is_string($encrypted) || $encrypted === '') {
            return $payload;
        }

        if ($this->encryptKey === '') {
            throw new RuntimeException('收到加密事件，但未配置 FEISHU_ENCRYPT_KEY');
        }

        $raw = base64_decode($encrypted, true);

        if ($raw === false || strlen($raw) <= 16) {
            throw new RuntimeException('飞书加密事件数据无效');
        }

        $key = hash('sha256', $this->encryptKey, true);
        $iv = substr($raw, 0, 16);
        $cipher = substr($raw, 16);

        // 官方不同 SDK 对填充的处理不一致，先按 PKCS#7（OpenSSL 默认）解，再退回 NoPadding + 去零
        $plain = openssl_decrypt($cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);

        if ($plain === false) {
            $plain = openssl_decrypt($cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
            $plain = $plain === false ? '' : rtrim($plain, "\0");
        }

        try {
            $decoded = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('飞书加密事件解密失败：'.$e->getMessage());
        }

        if (! is_array($decoded)) {
            throw new RuntimeException('飞书加密事件解密后不是 JSON 对象');
        }

        return $decoded;
    }

    /**
     * 校验请求签名；未配置 Encrypt Key 时跳过。
     */
    public function verifySignature(string $timestamp, string $nonce, string $rawBody, string $signature): bool
    {
        if (! $this->hasEncryptKey()) {
            return true;
        }

        $expected = hash('sha256', $timestamp.$nonce.$this->encryptKey.$rawBody);

        return hash_equals($expected, $signature);
    }
}
