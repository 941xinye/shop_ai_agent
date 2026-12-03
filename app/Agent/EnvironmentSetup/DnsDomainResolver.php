<?php

namespace App\Agent\EnvironmentSetup;

/**
 * 基于系统 DNS 的域名解析实现。
 *
 * 同时尝试 DNS A 记录与 gethostbyname，兼容 hosts 文件与内网 DNS；
 * 只返回合法 IPv4 地址，解析失败时返回空数组而不抛出异常。
 */
class DnsDomainResolver implements DomainResolver
{
    public function resolve(string $host): array
    {
        $addresses = [];

        $records = @dns_get_record($host, DNS_A);

        if (is_array($records)) {
            foreach ($records as $record) {
                $ip = (string) ($record['ip'] ?? '');

                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                    $addresses[] = $ip;
                }
            }
        }

        $resolved = gethostbyname($host);

        if ($resolved !== $host && filter_var($resolved, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $addresses[] = $resolved;
        }

        return array_values(array_unique($addresses));
    }
}
