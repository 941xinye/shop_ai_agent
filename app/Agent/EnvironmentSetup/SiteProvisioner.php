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
     * 传入模板域名时使用该站点作为模板；未传入时按默认模板站处理，
     * 无可用站点模板时实现方需从头安装站点并登记为模板站，返回值
     * 说明本次是否新建了模板站，供调用方在结果消息中提示。
     *
     * @return array{template_created: bool, template_domain: string}
     *
     * @throws \RuntimeException 站点创建失败时抛出
     */
    public function provision(string $domain, string $siteName, ?string $templateDomain = null): array;
}
