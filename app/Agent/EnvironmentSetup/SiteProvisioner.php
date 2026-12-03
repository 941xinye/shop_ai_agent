<?php

namespace App\Agent\EnvironmentSetup;

/**
 * 在目标环境服务器上创建可访问的站点。
 *
 * 创建成功后调用方才会写入站点配置；失败时必须抛出异常，
 * 由调用方把建站任务置为失败并保留配置不变。
 */
interface SiteProvisioner
{
    /**
     * 创建指定域名的站点目录、数据库与 Nginx 配置并重载 Nginx。
     * 同时把站点后台管理员设置为站点标识，密码统一重置。
     *
     * @throws \RuntimeException 站点创建失败时抛出
     */
    public function provision(string $domain, string $siteName): void;
}
