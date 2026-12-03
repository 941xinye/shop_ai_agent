<?php

namespace Tests\Unit\Agent;

use App\Agent\EnvironmentSetup\EnvironmentSetupAgent;
use Tests\TestCase;

class EnvironmentSetupCredentialMaterialTest extends TestCase
{
    public function test_domain_or_host_like_values_are_not_treated_as_credentials(): void
    {
        foreach ([
            'secret-shop.com',
            'password.example.com',
            'private-key.example.com',
            'secret_shop',
            '密码服务器.example.com',
        ] as $value) {
            $this->assertFalse(
                EnvironmentSetupAgent::containsCredentialMaterial($value),
                "不应把 {$value} 判定为凭证",
            );
        }
    }

    public function test_explicit_credential_assignments_are_detected(): void
    {
        foreach ([
            'password=do-not-save',
            'passwd: abc',
            'secret：abc',
            'private_key = x',
            'private key: x',
            '密码：123456',
            '私钥: abc',
            "-----BEGIN OPENSSH PRIVATE KEY-----\nprivate-material\n-----END OPENSSH PRIVATE KEY-----",
        ] as $value) {
            $this->assertTrue(
                EnvironmentSetupAgent::containsCredentialMaterial($value),
                "应把 {$value} 判定为凭证",
            );
        }
    }
}
