<?php

namespace App\Agent\EnvironmentSetup;

/**
 * 维护一键建站的默认模板站。
 *
 * 默认模板站在未显式选择模板站时使用；设置成功后由服务器上的
 * 模板站标记持久化，后续建站直接复用该站点。
 */
interface SiteTemplateSetter
{
    /**
     * 将指定域名的站点设为默认模板站。
     *
     * @throws \RuntimeException 设置失败时抛出
     */
    public function setDefault(string $domain): void;
}
