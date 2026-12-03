<?php

namespace App\Agent\EnvironmentSetup;

/**
 * 删除目标环境服务器上的站点。
 *
 * 当前仅测试环境的 Hyper-V 宝塔虚拟机具备已验证的 SSH 通道；
 * 正式环境凭证执行后即清除，需在服务器面板人工删除。
 */
interface SiteServerRemover
{
    /**
     * 删除指定域名的 Nginx 站点、站点目录与 WordPress 数据库。
     *
     * @throws \RuntimeException 删除失败时抛出，调用方不得移除站点配置
     */
    public function remove(string $domain): void;
}
