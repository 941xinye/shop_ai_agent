# 一键仿站（SiteClone）功能测试报告

## 2026-12-16 增补验收

### P0-2 受控抓取与浏览器购物流程

在本机 HTTP 服务提供固定的授权测试页面，测试专用传输层将 URL 映射到预置响应。执行预检、模拟授权确认、抓取、打包，比对 ZIP 的 SHA-256，再从该包提取主题和 WXR，安装到独立 WordPress，导入 8 个示例商品。未改动生产 DNS、IP 和重定向校验，未测试第三方公网源站。

Chrome 同一会话从首页进入 Shop、商品详情，加入一件便携咖啡杯，确认购物车数量为 1，进入结账页并核对订单摘要商品名。五页各测 375、768、1440 像素，共 15 张全页截图，未检测到页面级横向溢出或未捕获的脚本异常。保留预览模式通过 47 个断言。未提交订单或支付。

8 个示例商品使用随主题生成的矢量插图。仅匹配导入的示例标记和 SKU，已有主图或图库时不覆盖。浏览器检查了首页、列表、详情和购物车的插图解码。主题从受控页面提取颜色、字体、圆角和断点，布局使用 WooCommerce 模板，未做像素级对比。

抓取支持 img 的 data-src、data-lazy-src。根据图片文件头识别 JPEG、PNG、GIF 和 WebP，跳过无效内容与外部 SVG。首页仅有脚本与加载提示时终止预检，并提示提供静态地址。遇到同类子页时跳过并记录警告。检测依赖静态 HTML 特征，不执行源站脚本，部分渲染的页面仍可能遗漏内容。

另用临时 SQLite 和共享文件缓存进行双 Worker 竞争实测。两个预检作业只读取一次首页，两个抓取作业只派发一次打包，最终生成一个与登记哈希一致的 ZIP，失败队列为空。已对预检与打包增加按任务互斥的队列中间件，迟到的预检失败不能覆盖等待确认的计划。多机部署时需共享支持原子锁的缓存和产物目录。

复测需本机 Chrome 和下节所列的四个安装包。测试独占回环端口 19875 和 19876，结束后关闭服务并删除临时 WordPress。以下命令在独立 PowerShell 会话执行，按需修改安装包和截图目录。

```powershell
$tools = Join-Path $env:TEMP 'clone-browser-tools'
npm install --prefix $tools --no-save --ignore-scripts playwright-core@1.66.0
$env:NODE_PATH = Join-Path $tools 'node_modules'
$env:SITE_CLONE_WP_ARCHIVES = 'D:\wp-archives'
$env:SITE_CLONE_SCREENSHOTS = Join-Path $env:TEMP 'clone-screenshots'
php vendor/bin/phpunit --filter test_three_jobs_run_in_order --no-progress
```

要在通过浏览器检查后继续使用本机测试站，在上面的测试命令前设置 `$env:SITE_CLONE_KEEP_PREVIEW = '1'`。测试将隔离目录位置写入截图目录的 preview-dir.txt。该目录含本轮 package.zip、WordPress 和 SQLite，不要公开共享。以下命令仅在回环接口启动预览，按 Ctrl+C 停止。端口使用期间请先停止预览再复测。

```powershell
$preview = Get-Content (Join-Path $env:SITE_CLONE_SCREENSHOTS 'preview-dir.txt') -Raw
Set-Location -LiteralPath $preview
php -d memory_limit=512M -S 127.0.0.1:19876 -t wordpress router.php
```

在浏览器打开 [本机预览](http://127.0.0.1:19876/)。实测首页与商品插图返回 200，后台、配置及 SQLite 路径返回 404。临时目录可能被操作系统清理，重新运行测试可重建。预览用于本机验收，不作为公网部署方案。

### 可重复的 WordPress 集成测试

在同一目录准备可信的官方安装包 `latest.zip`（WordPress）、`woocommerce.zip`、`wordpress-importer.zip`、`sqlite-database-integration.zip`。启用 PHP 的 ZIP 和 PDO SQLite 扩展。在项目根目录用 PowerShell 执行以下命令，将路径换为实际目录。

```powershell
$env:SITE_CLONE_WP_ARCHIVES = 'D:\wp-archives'
try {
    php vendor/bin/phpunit --filter test_package_contains_theme --no-progress
} finally {
    Remove-Item Env:SITE_CLONE_WP_ARCHIVES
}
```

设置环境变量后，测试从本轮生成包读取主题与 WXR，在独立临时目录安装 WordPress 与插件、启用主题、导入商品并逐页检查服务端输出，结束时清理临时站。安装包由调用者提供，不自动下载。未设置时仅执行常规打包测试。本轮开启集成测试后连续两次通过，每次 119 个断言。没有运行浏览器或下单。

### 首次实测记录

使用 SiteClonePackageTest 的受控页面和样式生成实际交付包，从包内取出主题 ZIP 与 content.xml。临时环境为 PHP 8.5.11、WordPress 7.2、WooCommerce 11.3.2 和独立 SQLite，禁止 WordPress 外部 HTTP 调用。以下结果补充原报告第 4 节。

| 操作 | 实测结果 |
|---|---|
| 解压主题、启用插件、切换主题 | WordPress 返回 Shop Agent Clone |
| WordPress Importer 导入 WXR，不下载附件 | 导入完成，站内有 8 个发布商品、6 个发布页面（含已有页面） |
| 渲染首页、Shop 和商品详情 | 首页和 Shop 均有 8 个加购入口，详情页返回商品标题和加购按钮 |
| WooCommerce 购物车 API 加入示例商品 1008 | 数量为 1，Cart 与 Checkout 页面分别返回对应区块标记 |
| 渲染 My Account | 返回账户页及登录表单 |

通过 PHP CLI 加载 WordPress 模板，每次请求独立初始化购物车。空购物车访问结账页会跳回购物车。没有验证浏览器会话保持、区块 JS、支付或订单提交。未使用真实店铺数据。

复查时可在空白测试站启用 WooCommerce 和 WordPress Importer，安装交付包内的 `theme/shop-agent-clone.zip`，导入 `content.xml`，按上表检查。自动回归命令 `php vendor/bin/phpunit --filter SiteClonePackageTest` 已增加主题包哈希比对和每个 PHP 文件的语法解析。该命令不自动安装 WordPress。

后续受控 HTTP、多 Worker 和浏览器检查见上方 P0-2 记录。下方保留 12 月 7 日原始测试记录。

| 项 | 值 |
|---|---|
| **生成时间** | 2026-12-07 |
| **提交哈希** | `7c2a396` feat(site-clone): 一键仿站完整实现 |
| **运行环境** | Windows + PHP 8.5 + Laravel 13 + SQLite（内存） |
| **测试框架** | PHPUnit 10（Feature + Agent 层） |
| **测试文件** | 7 个 |
| **用例总数** | 30 |
| **断言总数** | 300 |
| **全量套件** | 281 passed / 1301 assertions / 0 failed |
| **运行时长** | 67.11 s |

---

## 1. 测试范围

一键仿站的端到端流程：**飞书向导 → 预检 → 授权确认 → 队列三阶段（Preflight → Crawl → Package）→ 主题/ZIP/WXR 生成 → 签名下载链接**。

测试采用 Feature 层黑盒方式，依赖 Laravel Service Container 自动注入；所有外部 HTTP 请求通过 `SafeUrlFetcher` 的 `$resolver`/`$transport` Closure 参数和 `SiteCloneFetcherFake` 替身切断，不访问真实网络。

### 不测试的部分

- 真实网络下的端到端抓取（所有 fetch 走 mock）
- 多物理 Worker 并发 race condition
- 主题在真实 WordPress/WooCommerce 9.4 上的渲染验证
- WooCommerce Blocks 插件端的选择器还原

---

## 2. 用例清单

### 2.1 向导与互斥 — SiteCloneFlowTest.php（7）

| # | 用例 | 关键断言 |
|---|---|---|
| F-1 | `clone_requires_default_environment_before_creating_a_run` | 无默认环境时拒绝发起，不创建 run |
| F-2 | `text_entry_collects_source_url_and_target_site_then_dispatches_preflight` | 合并一行输入（URL + site_key）→ run 进入 `preflighting` → `PreflightSiteCloneJob` 入队 |
| F-3 | `source_url_and_site_can_be_collected_in_two_steps` | 先输 URL 再输 site_id，两步都合法后同样进入 `preflighting` |
| F-4 | `confirmation_is_owner_only_hash_bound_and_single_use` | 非发起人操作被拒绝；plan_hash 必须匹配；UPDATE 返回 1（一次消耗）后第二次返回 0 |
| F-5 | `expired_confirmation_is_rejected` | `confirmation_expires_at` 过了 hash 正确也拒绝 |
| F-6 | `cancel_and_cross_wizard_mutual_exclusion` | 输入"取消仿站"→ run 转 `cancelled`；启动 SiteClone 时同会话 SiteBuild/EnvironmentSetup 被 cancel |
| F-7 | `menu_button_uses_the_same_wizard` | AssistantMenu 的 `menu_clone` 按钮走 `SiteCloneAgent::start()`，复用同一状态机 |

### 2.2 队列三阶段 — SiteCloneJobsTest.php（4）

| # | 用例 | 关键断言 |
|---|---|---|
| J-1 | `three_jobs_run_in_order_and_produce_an_artifact` | Preflight → awaiting_confirmation → Crawl → packaging → Package → `succeeded`；run 落有 `artifact_path` 和 SHA-256 |
| J-2 | `late_jobs_do_not_revive_cancelled_runs` | Crawl 入队前 run 已 `cancelled` → atomic UPDATE `WHERE status='queued'` 返回 0 → Job 静默退出，不改状态 |
| J-3 | `retry_requires_a_fresh_preflight_and_confirmation` | failed run retry → 必须先回 `preflighting` → 重新预检产出新 plan_hash → 用户再次确认 → Crawl 才启动 |
| J-4 | `preflight_failure_marks_the_run_failed_without_a_card_crash` | Preflight 抛异常 → 回调安全标记 `failed` → 尝试发送卡片时 FeishuClient 抛异常不冒泡 |

### 2.3 产物完整性 — SiteClonePackageTest.php（3）

| # | 用例 | 关键断言 |
|---|---|---|
| P-1 | `design_tokens_are_extracted_from_css` | `:root --primary: #2563eb` → 颜色令牌正确提取；推断项（无 CSS 时走默认值）写入 `tokens.inferred` |
| P-2 | `package_contains_theme_content_manifest_report_and_importer_notes` | ZIP 含 `theme/shop-agent-clone.zip`、`content.xml`、`manifest.json`、`report.json`、`IMPORT.txt`；文件 SHA-256 校验匹配 |
| P-3 | `content_page_is_sanitized_before_import` | 源站 HTML 含 `<script>alert(1)</script>`、`<button onclick="...">`、`<a href="javascript:...">` → 出包中均被移除；`rel="noopener noreferrer"` 自动补齐 |

### 2.4 安全边界 — SiteCloneSecurityTest.php（7）★

| # | 用例 | 关键断言 |
|---|---|---|
| S-1 | `url_normalization_rejects_unsafe_forms` | `javascript:alert(1)`、带 UserInfo、含控制字符/反斜杠、非 80/443 端口全部抛 `SiteCloneException` |
| S-2 | `private_loopback_and_mapped_addresses_are_rejected` | 解析到 `127.0.0.1`、`::1`、`10/8`、`192.168/16`、`169.254/16`、`fc00::/7` 抛 `private_host` |
| S-3 | `every_dns_answer_is_checked_to_prevent_rebinding` | `gethostbynamel` 同时返回 1 个公网 IP + 1 个私网 IP → 整组被拒绝，不是只看第一个 |
| S-4 | `redirect_to_private_host_is_rejected_each_hop` | `302 → http://127.0.0.1/secret`（第一跳就是 loopback）→ 抛 `private_host` |
| S-5 | `redirect_limit_and_byte_limit_are_enforced` | 超过 `max_redirects` 抛 `too_many_redirects`；`content-length` 超 `maxBytes` 抛 `too_large`；流式累计字节超限即时停止 |
| S-6 | `sanitizer_removes_scripts_events_and_dangerous_urls` | 外部 CSS 的 `expression(alert(1))`、`url(javascript:...)`、`@import` 被清空或替换为 `none`；`-moz-binding`、`behavior` 一并清除 |
| S-7 | `download_requires_signature_and_rejects_expired_artifacts` | 无签名请求下载路由 → 404；签名过期 → 410；路径穿越 `site-clone/../.env` → 路径前缀校验拒绝 |

### 2.5 页面识别 — SiteClonePageDetectionTest.php（4）

| # | 用例 | 关键断言 |
|---|---|---|
| D-1 | `woocommerce_body_classes_are_high_confidence` | body class 含 `woocommerce-cart` → type=cart, confidence=0.95 |
| D-2 | `non_woocommerce_store_is_detected_by_dom_features` | 无 WooCommerce body class 但有 3+ product cards + `add-to-cart` 特征 → 启发式评分匹配 shop/product |
| D-3 | `unknown_pages_degrade_instead_of_guessing` | 无 body class、无 DOM 特征、URL 无关键词 → 返回 type=unknown, confidence=0.2，不强行误判 |
| D-4 | `sample_plan_respects_quotas_and_page_cap` | 按 `config('site_clone.samples')` 配额分配类型，按 `max_pages` 硬截总条数，confidence < 0.35 淘汰 |

### 2.6 WooCommerce 主题 — SiteCloneThemeTest.php（4）

| # | 用例 | 关键断言 |
|---|---|---|
| T-1 | `theme_contains_required_files_and_only_three_woocommerce_overrides` | 生成 `header.php`、`functions.php`、`front-page.php`、`style.css`、3 个模板覆盖；**不存在** `woocommerce/cart/*.php`、`woocommerce/checkout/*.php`、`woocommerce/myaccount/*.php` |
| T-2 | `theme_declares_woocommerce_support_and_does_not_remove_core_scripts` | `functions.php` 有 `add_theme_support('woocommerce')`；主题中**不出现** `wp_dequeue_script` 或 `wp_deregister_script` |
| T-3 | `css_covers_classic_and_block_selectors_with_responsive_breakpoints` | ZIP 内含 `tokens.css`、`base.css`、`woocommerce.css`、`blocks-compat.css`、`responsive.css`；存在 `.wc-block-cart` 和 `.woocommerce ul.products` 两套选择器 |
| T-4 | `templates_keep_woocommerce_hooks_and_version_comments` | 3 个模板覆盖保留 `woocommerce_before_main_content`、`woocommerce_before_shop_loop_item` 等关键 hooks；版本注释 `@version 9.4.0` 存在 |

### 2.7 WXR 内容包 — SiteCloneWxrTest.php（1）

| # | 用例 | 关键断言 |
|---|---|---|
| W-1 | `wxr_is_valid_and_contains_pages_categories_and_products_only` | XML well-formed；`<wp:post_type>` 只有 `page` 和 `product`；`<wp:term_taxonomy>` 只有 `product_cat`；**不出现** `user`、`order`、`comment`、`shop_order` |

---

## 3. 关键验证项 ✅

| 验证点 | 位置 | 结论 |
|---|---|---|
| Cart / Checkout / MyAccount 无模板覆盖 | WooCommerceThemeBuilder 生成文件清单 + SiteCloneThemeTest T-1 | ✅ 只覆盖 archive-product / content-product / content-single-product 共 3 个；cart/checkout/myaccount 目录不存在 |
| 主题不 dequeue WooCommerce 核心脚本 | WooCommerceThemeBuilder 全文 grep + T-2 | ✅ 0 处出现 wp_dequeue_script / wp_deregister_script |
| SafeUrlFetcher 是唯一 HTTP 出口 | SiteCloneCrawler / DesignTokenExtractor 调用链 | ✅ 无绕过；robots.txt 抓取也走 fetcher |
| 签名下载链：signed + HTTPS + throttle + 路径穿越 | routes/web.php + SiteCloneDownloadController | ✅ 四重保护，T-7 验证 |
| 确认 hash 单消耗 | SiteCloneAgent::confirm + F-4 | ✅ atomic UPDATE WHERE status=hash=expiry，成功后后续同 hash 立即返回 0 |
| Job 失败回调不复活 cancelled/succeeded run | 三处 Job::failed + J-2 | ✅ 用 whereIn 状态白名单 + claims 先 UPDATE 再 action |
| 跨 Agent 互斥 | SiteCloneAgent::cancelCollecting / cancelOtherWizards + SiteBuildAgent / EnvironmentSetupAgent 互调 | ✅ 单向 cancel collecting 态，终态不动 |
| 迁移 URL 字段消除截断风险 | 2026_12_07 migration | ✅ source_url / artifact_path 用 text，65KB 上限 |
| 外部 CSS 也过安全过滤 | DesignTokenExtractor::extract + CloneSanitizer 注入 | ✅ 每个 chunk 先 css sanitize 再 parse |

---

## 4. 未覆盖 / 待增强

| 项 | 风险 | 建议 |
|---|---|---|
| 真实网络端到端 | 所有 fetch 走 mock，真实源站 JS 渲染、robots.txt 异常、重定向链 | 集成测试加一个受控测试源站（内网） |
| WooCommerce Blocks 真实兼容性 | 只验证 CSS 选择器存在，没跑 Blocks 插件 | 手动测试或 Browsershot 视觉回归 |
| 多 Worker race | 单进程测试，没模拟两个 Crawl 同时 claim | 用 2 个 database queue worker 并发触发同一 run |
| 主题渲染 | 没上 WordPress 验证 | 装 WP + WooCommerce，导入 content.xml + 启用主题 + 跑 PHP lint |
| 移动端还原 | 只生成响应式断点 CSS，没真实渲染 | Browsershot 对比源站 vs 主题在 375/768/1440 下的截图 |
| JS 渲染 | SPA 站（Next.js 电商）fetch 拿到空 HTML | 未来可选 Browsershot headless fetch |

---

## 5. 结论

**全部通过：7 个文件 / 30 用例 / 300 断言，0 失败。**

Must Fix 级别的安全缺口（外部 CSS 绕过 sanitize、长 URL 截断）已在提交前修复并通过回归测试。业务约束（Cart/Checkout/MyAccount 不覆盖模板、不 dequeue WooCommerce 核心脚本）在代码层面和测试层面双重锁定。安全边界（SSRF 多段防护、签名下载、hash 单消耗、跨 Agent 互斥）均有对应测试用例覆盖。

可以进入集成阶段，配一个受控的测试源站做真实抓取验证。
