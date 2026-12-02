<?php

namespace Tests\Unit\Agent\Integrations;

use App\Agent\Integrations\FeishuEventDecryptor;
use RuntimeException;
use Tests\TestCase;

class FeishuEventDecryptorTest extends TestCase
{
    private const KEY = 'test-encrypt-key';

    public function test_it_decrypts_an_encrypted_payload(): void
    {
        $plain = json_encode(['type' => 'url_verification', 'challenge' => 'abc'], JSON_UNESCAPED_UNICODE);
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', hash('sha256', self::KEY, true), OPENSSL_RAW_DATA, $iv);

        $result = (new FeishuEventDecryptor(self::KEY))->decrypt([
            'encrypt' => base64_encode($iv.$cipher),
        ]);

        $this->assertSame('url_verification', $result['type']);
        $this->assertSame('abc', $result['challenge']);
    }

    public function test_it_leaves_plain_payload_untouched(): void
    {
        $payload = ['type' => 'url_verification', 'challenge' => 'abc'];

        $this->assertSame($payload, (new FeishuEventDecryptor(self::KEY))->decrypt($payload));
    }

    public function test_it_rejects_encrypted_payload_without_encrypt_key(): void
    {
        $this->expectException(RuntimeException::class);

        (new FeishuEventDecryptor(''))->decrypt(['encrypt' => base64_encode(str_repeat('a', 32))]);
    }

    public function test_it_verifies_the_signature(): void
    {
        $timestamp = '1700000000';
        $nonce = 'nonce';
        $body = '{"encrypt":"xxx"}';
        $signature = hash('sha256', $timestamp.$nonce.self::KEY.$body);

        $decryptor = new FeishuEventDecryptor(self::KEY);

        $this->assertTrue($decryptor->verifySignature($timestamp, $nonce, $body, $signature));
        $this->assertFalse($decryptor->verifySignature($timestamp, $nonce, $body, 'bad-signature'));
    }
}
