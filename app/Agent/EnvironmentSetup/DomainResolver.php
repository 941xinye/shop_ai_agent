<?php

namespace App\Agent\EnvironmentSetup;

/**
 * 解析站点域名对应的 IPv4 地址。
 *
 * 一键建站要求新域名已经指向目标测试环境，因此解析实现与业务校验分离，
 * 测试中可替换为固定返回值的替身，避免依赖真实 DNS。
 */
interface DomainResolver
{
    /**
     * @return array<int, string> 解析到的 IPv4 地址列表，无法解析时返回空数组
     */
    public function resolve(string $host): array;
}
