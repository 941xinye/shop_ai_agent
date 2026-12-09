# 一键仿站：WooCommerce 主题素材生成实现方案

## 1. 修订摘要

本方案替代前一版“静态页面复制”思路。仿站目标不是把源站 HTML 原样搬成静态页，而是：

1. 从已获授权的目标电商站提取**视觉设计系统**：布局结构、色彩、字体、间距、圆角、按钮、商品卡片、表单与表格风格。
2. 生成一个**WooCommerce 兼容的 classic 主题**，用 CSS 覆盖与少量模板覆盖还原视觉。
3. 通过 WXR 导入**内容页、商品分类和可选示例商品**，让导入后立即能预览 Shop、单产品、分类、搜索等页面。
4. **Shop、Cart、Checkout、My Account 的功能逻辑、短代码/区块、表单与支付流程全部保留 WooCommerce 原生实现**，仿站只改外观，不静态化、不重写下单逻辑。

> 关键认知：目标站是 WordPress + WooCommerce 时，功能页由 WooCommerce 生成。仿站要复刻的是这些页面的**外观与信息层级**，不是复制它们的 HTML 和业务逻辑。即使源站是 Shopify 等非 WooCommerce 站点，也能通过样式令牌映射到 WooCommerce 原生结构。

交付仍是私有、限时的总 ZIP，但内容从“静态主题”升级为“WooCommerce 主题 + 内容包”。

## 2. 页面类型与仿站策略

| 页面 | 重点复刻 | 实现载体 | 功能保留方式 |
|---|---|---|---|
| 首页 Home | 布局结构、色彩、字体、间距、按钮风格、商品卡片 | `front-page.php` + `tokens.css` + `[products]` 短代码 | 商品区走 WooCommerce 商品循环；静态区块用主题模板 |
| 商店 / 产品列表 Shop | 筛选栏、排序、商品网格、分页、侧边栏、卡片 hover | `woocommerce/archive-product.php` + `content-product.php` + CSS | 排序、分页、循环、加购全部原生；筛选栏用注册侧边栏承载 |
| 单产品 Single Product | 图库、价格/促销价、变体、数量、加购、库存/配送、Tabs、相关产品 | `woocommerce/content-single-product.php` + hooks + CSS | 图库、变体、数量、加购、Tabs、相关产品全部由 WooCommerce 输出 |
| 购物车 Cart | 商品表格、数量调整、删除、优惠券、小计/总价、继续购物/结账按钮 | 页面短代码 `[woocommerce_cart]` + CSS 覆盖 | 不覆盖 `cart/*.php`，保留全部原生逻辑与 nonce |
| 结账 Checkout | 收货表单、订单摘要、支付方式、优惠券、条款勾选、下单按钮 | 页面短代码 `[woocommerce_checkout]` + CSS 覆盖 | 不覆盖 `checkout/*.php`，字段、校验、支付网关、nonce 全部原生 |
| 我的账户 My Account | 登录/注册、订单历史、地址、账户详情、下载 | 页面短代码 `[woocommerce_my_account]` + CSS 覆盖 | 不覆盖 `myaccount/*.php`，导航与表单状态原生 |
| 商品分类归档 | 特殊 Banner、分类描述、子分类展示 | `archive-product.php` 条件区块 + `inc/category-banners.php` + WXR termmeta | 循环、分页、排序原生；Banner 图存主题 assets |
| 搜索结果 | 无结果状态、搜索标题、筛选、分页 | `search.php` + `searchform.php` + CSS | 商品搜索循环与分页原生 |
| 内容与信任页 | 关于、联系、FAQ、配送、退换、隐私、条款 | WXR 页面导入 | 静态正文可在 WP 编辑器继续编辑 |

### 2.1 功能页为什么不能静态化

- Cart、Checkout、My Account 依赖 WooCommerce 会话、nonce、AJAX、支付网关和账户状态，复制 HTML 会直接破坏下单与安全校验。
- 因此这三类页面**默认不覆盖任何 PHP 模板**，只生成 CSS 覆盖层；模板覆盖仅用于结构稳定的 `archive-product.php`、`content-product.php`、`content-single-product.php`。
- Checkout 支付方式、优惠券、条款勾选全部保留 WooCommerce 原生输出，主题只负责排版与视觉状态（错误、必填、聚焦、禁用）。

### 2.2 模板覆盖边界

| 文件 | 是否覆盖 | 原因 |
|---|---|---|
| `woocommerce/archive-product.php` | 是 | 需要加入分类 Banner、侧边栏筛选容器、网格结构 |
| `woocommerce/content-product.php` | 是 | 商品卡片是本项目核心视觉，必须重排结构 |
| `woocommerce/content-single-product.php` | 是 | 需要按源站顺序重排图库、摘要、Tabs、相关产品 |
| `woocommerce/single-product.php` | 否 | 保持默认路由，减少版本耦合 |
| `woocommerce/cart/*` | 否 | 保留全部购物车逻辑 |
| `woocommerce/checkout/*` | 否 | 保留表单、校验、支付流程 |
| `woocommerce/myaccount/*` | 否 | 保留账户导航与表单状态 |
| `woocommerce/global/*` | 否 | 保留提示、登录、数量输入等原生行为 |

所有覆盖文件复制 WooCommerce 官方模板结构，并带 `@version` 注释；`report.json` 记录基线版本，WooCommerce 大版本升级后提示复核。

## 3. 视觉提取与设计令牌

### 3.1 提取内容

新增 `DesignTokenExtractor`，解析抓取到的 CSS（含内联样式），输出：

- 调色板：主色、强调色、文字色、背景色、边框色、价格色、促销色。
- 字体：正文、标题、按钮、价格的 `font-family`、字号、字重、行高、字距。
- 间距与布局：容器最大宽度、区块间距、网格间距、商品卡内边距。
- 形态：圆角、阴影、边框宽度、按钮高度与内边距。
- 断点：从 `@media` 提取移动端、平板断点。

来源优先级：`:root` CSS 变量 → 关键选择器计算样式 → 页面内联样式。无法确定的令牌使用 WooCommerce/主题默认值，并在报告中标注为推断项。

### 3.2 关键选择器映射

| 源站常见选择器 | 生成目标 |
|---|---|
| `body`、`h1-h6`、`p`、`a` | `tokens.css` 基础排版变量 |
| `.button`、`.btn`、`button[type=submit]` | `.woocommerce a.button`、`.single_add_to_cart_button`、`.checkout-button` |
| `.product`、`.product-card`、`li.product` | `.woocommerce ul.products li.product` |
| `.price`、`.sale-price`、`del`、`ins` | `.woocommerce-Price-amount`、`.price del`、`.price ins` |
| 表格、表单控件 | `.woocommerce table.shop_table`、`.woocommerce form .form-row input` |
| 分类 banner、标题区 | `.woocommerce-products-header`、`.term-description` |

### 3.3 移动端适配

- 使用提取到的断点生成 `responsive.css`：商品网格降列、侧边栏折叠、购物车表格转卡片或横向滚动、结账双栏堆叠、按钮全宽。
- 首版无法获得真实移动端渲染结果，断点与布局属于推断；`report.json` 明确标注“移动端需人工复核”。
- 后续可选 Browsershot 截图对比，但不在本次范围。

### 3.4 CSS 解析依赖

新增 `sabberworm/php-css-parser`（MIT，纯 PHP）解析 CSS 规则、媒体查询和声明，避免用正则处理嵌套与优先级。与 `spatie/crawler` 一起作为仅有的两个新增运行依赖。

## 4. 采集与页面识别

### 4.1 识别策略

`PageTypeDetector` 按两档识别：

1. **WooCommerce 源站（高置信）**：读取 `<body class>` 中的 `woocommerce`、`woocommerce-cart`、`woocommerce-checkout`、`woocommerce-account`、`single-product`、`archive`、`search`，以及 `woocommerce-page`、`product_cat` 等标记。
2. **非 WooCommerce 源站（启发式）**：结合 URL 路径关键词（shop、store、products、cart、checkout、account、category、search）和 DOM 特征（`add-to-cart`、`product`、`price`、`cart`、`checkout` 表单、账户导航）打分。

预检阶段只读取首页与导航链接，加上有限次数的常见路径探测（GET，遵守 robots 与限额），输出识别结果与采样计划供用户确认。

### 4.2 采样范围

| 类型 | 默认采样 |
|---|---:|
| 首页 | 1 |
| Shop / 列表 | 1 |
| 单产品 | 3 |
| 商品分类 | 2 |
| Cart / Checkout / My Account | 各 1（仅样式采样） |
| 搜索结果 | 1 |
| 内容页 | 最多 6（关于、联系、FAQ、配送、退换、隐私/条款） |

- 仅同源 HTML 页面；图片、CSS、字体允许公开跨域 CDN，但每个 URL 独立通过 SSRF 校验。
- 功能页采样只用于提取颜色、间距、按钮、表格、表单样式，不用于复制 HTML 结构。
- 页面数、深度、字节、超时等上限沿用统一配置，默认总页数 20、深度 2、总下载 100 MiB。

### 4.3 抓取安全

`SafeUrlFetcher` 仍是唯一网络出口，并向 Spatie Crawler 注入 HandlerStack：

- 仅 HTTP/HTTPS 与 80/443；拒绝 userinfo、控制字符和异常协议。
- 每次解析全部 A/AAAA，拒绝回环、私网、链路本地、保留、组播地址，覆盖 IPv4、IPv6、IPv4-mapped IPv6。
- 固定解析到的 IP 建立连接，同时保留 Host 与 TLS SNI/证书校验，防止 DNS 重绑定。
- 最多 5 跳重定向，每跳重新校验并固定 IP。
- 不使用 Cookie、HTTP Auth、源站凭证；默认 UA 明确标识。
- 流式写入私有目录，同时校验声明长度与实际长度，超限终止。

## 5. 交付包

总文件：`site-clone-{uuid}.zip`

```text
site-clone-{uuid}/
├── theme/
│   └── {theme-slug}.zip          # 可上传安装的 WooCommerce classic 主题
├── content.xml                   # WXR 1.2：内容页、商品分类、可选示例商品
├── manifest.json                 # 标准内容包索引
├── report.json                   # 页面识别、令牌推断、覆盖文件、兼容与风险
└── IMPORT.txt                    # 安装顺序、页面绑定、筛选/支付配置说明
```

主题 ZIP 内：

```text
{theme-slug}/
├── style.css                     # 主题头信息 + WooCommerce 声明
├── functions.php                 # 主题支持、资源加载、菜单与侧边栏
├── header.php
├── footer.php
├── index.php
├── front-page.php                # 首页布局
├── page.php
├── search.php
├── searchform.php
├── sidebar-shop.php
├── inc/
│   ├── woocommerce.php           # WooCommerce 支持与 hooks
│   ├── category-banners.php      # 分类 slug 到 Banner 图映射
│   └── template-functions.php    # 卡片、价格、按钮辅助输出
├── woocommerce/
│   ├── archive-product.php
│   ├── content-product.php
│   └── content-single-product.php
└── assets/
    ├── css/
    │   ├── tokens.css
    │   ├── base.css
    │   ├── woocommerce.css
    │   ├── blocks-compat.css
    │   └── responsive.css
    ├── images/
    └── fonts/
```

### 5.1 交付包契约

- `manifest.json`：`schema_version`、`run_id`、`site_id`、`environment`、生成器版本、源站规范化地址、页面类型映射、设计令牌、资源清单、文件 SHA-256、限额与警告。
- `report.json`：识别置信度、未识别页面、令牌推断项、模板覆盖文件及基线版本、插件兼容提示、移动端复核提示、跳过/失败项。
- `IMPORT.txt` 固定步骤：
  1. 安装并启用 WooCommerce。
  2. 上传并启用主题 ZIP。
  3. 导入 `content.xml`，作者映射到现有管理员。
  4. 设置首页为静态首页；确认 Shop、Cart、Checkout、My Account 页面已绑定。
  5. 在 WooCommerce 设置中指定条款页面与支付/配送方式。
  6. 将价格筛选、属性筛选等 widget 拖入「Shop 筛选栏」。
  7. 按需替换示例商品和示例图片。

### 5.2 WXR 内容

- 内容页：关于、联系、FAQ、配送、退换、隐私、条款，正文清理后导入。
- 商品分类：生成与源站对应的分类层级、名称、slug、描述。
- 示例商品：可选生成 8 个商品，带名称、价格、SKU、库存状态、简短描述和分类；不导入特色图片，使用 WooCommerce 占位图，避免附件回源与包体膨胀。
- 不导入订单、用户、评论、优惠券等业务数据。
- 联系我们表单只保留联系方式和占位说明，不复制第三方表单逻辑；报告提示按需安装表单插件。

## 6. 功能与插件兼容原则

1. **不修改 WooCommerce 核心文件**，只通过主题模板覆盖、hooks、CSS 和 `add_theme_support` 实现。
2. **不 dequeue WooCommerce 核心脚本**：`wc-add-to-cart`、`wc-cart-fragments`、`woocommerce`、checkout 依赖脚本必须保留。
3. **保留关键 hooks**：商品循环、单产品摘要、Tabs、相关产品、购物车、结账、账户导航，第三方插件（愿望清单、快速查看、订阅、会员等）仍可挂载。
4. **CSS 加载顺序**：覆盖样式依赖 `woocommerce-general`，确保在核心样式之后加载。
5. **Cart/Checkout Blocks 兼容**：同时生成 classic 与 block 两套选择器（`.woocommerce-cart` 与 `.wc-block-cart`、`.woocommerce-checkout` 与 `.wc-block-checkout`），不覆盖 block 模板。
6. **支付方式不拦截**：结账页支付网关输出原样保留，主题只包裹容器和排版。
7. **条款勾选**：保留 WooCommerce 原生条款复选框与校验，`IMPORT.txt` 提示在设置中绑定条款页。
8. **筛选栏**：只注册侧边栏与视觉容器，不绑定特定筛选插件；默认使用 WooCommerce 自带价格/属性筛选 widget，其他插件可替换。
9. **模板版本提示**：`report.json` 记录覆盖文件对应的 WooCommerce 版本，升级后提示复核。

## 7. 状态机与队列

### 7.1 用户流程

1. 输入「一键仿站」或点击菜单按钮。
2. 校验默认建站环境与 `EnvironmentSiteCatalog` 中已有站点；不满足时只提示，不创建 run。
3. 创建 `site_clone_runs`，收集源站 URL 与目标站点标识（统一 `site_id`）。
4. 进入 `preflighting`，识别页面类型、采样计划、限额与授权声明，计算 `plan_hash`。
5. 发起人确认「已获授权并确认执行」后原子切到 `queued`；确认需状态、有效期、hash 三者一致，且只能消费一次。
6. 队列抓取并打包，成功后返回 24 小时 HTTPS 签名下载链接；发起人可重新获取未过期链接。
7. 取消只允许 `collecting/preflighting/awaiting_confirmation`；失败重试必须重新预检和确认。

### 7.2 状态流转

```text
collecting → preflighting → awaiting_confirmation → queued → crawling → packaging → succeeded
     │             │                  │               │          │          │
     └─────────────┴──────────────────┴───────────────┴──────────┴──────────→ failed
     └─────────────┴──────────────────┴───────────────→ cancelled
```

- 每个 Job 按 UUID 读取并检查唯一前置状态，使用 `WHERE id=? AND status IN (...)` 原子迁移。
- `tries=1`，避免重复抓取；迟到 Job 不能复活已取消或已完成任务。
- 抓取 Job 超时 1800 秒，打包 Job 300 秒；`site-clone` 队列 `retry_after` 大于 worker 超时。
- 飞书通知失败只记录日志，以数据库与产物为准。

## 8. 具体文件改动

### 8.1 新增

| 文件 | 责任 |
|---|---|
| `app/Agent/SiteClone/SiteCloneAgent.php` | 文本向导、站点选择、授权确认、取消/重试、下载链接、跨向导互斥 |
| `app/Agent/SiteClone/SiteCloneCardBuilder.php` | 识别结果、计划、状态、确认与成功卡片 |
| `app/Agent/SiteClone/SafeUrlFetcher.php` | URL 规范化、DNS/IP 校验与固定、逐跳重定向、限额下载、安全 HandlerStack |
| `app/Agent/SiteClone/PageTypeDetector.php` | WooCommerce 标记与启发式页面类型识别、采样计划 |
| `app/Agent/SiteClone/SiteCloneCrawler.php` | 按采样计划抓取页面、CSS、图片、字体，构建资源图 |
| `app/Agent/SiteClone/DesignTokenExtractor.php` | 解析 CSS，提取调色板、字体、间距、形态、断点 |
| `app/Agent/SiteClone/CloneSanitizer.php` | DOM/CSS 清理、协议与危险标签移除、URL 重写 |
| `app/Agent/SiteClone/WooCommerceThemeBuilder.php` | 生成主题骨架、`front-page.php`、模板覆盖、CSS 层与 functions |
| `app/Agent/SiteClone/WxrContentBuilder.php` | WXR 1.2：内容页、分类、termmeta、可选示例商品 |
| `app/Agent/SiteClone/WordPressPackageBuilder.php` | 汇总主题、WXR、manifest/report/IMPORT、ZIP 与 SHA-256 |
| `app/Models/SiteCloneRun.php` | JSON、确认与产物时间 casts |
| `app/Jobs/PreflightSiteCloneJob.php` | 页面识别、计划与 hash，切到待确认 |
| `app/Jobs/CrawlSiteCloneJob.php` | 按计划抓取到私有工作目录 |
| `app/Jobs/PackageSiteCloneJob.php` | 生成主题与内容包、收口状态并通知 |
| `app/Http/Controllers/SiteCloneDownloadController.php` | 签名校验、状态与路径校验后私有下载 |
| `app/Console/Commands/PruneSiteCloneArtifacts.php` | 清理过期产物和工作目录 |
| `database/migrations/2026_12_07_000000_create_site_clone_runs_table.php` | 独立 run 表 |
| `config/site_clone.php` | 限额、采样数、生成器版本、TTL |

### 8.2 修改

- `app/Agent/AssistantMenu.php`：`menu_clone` 接入真实入口，更新规划中提示。
- `app/Agent/Integrations/FeishuBot.php`：注册文本优先分派与 `site_clone_` 卡片动作，保证仿站输入不进入 LLM。
- `app/Agent/EnvironmentSetup/SiteBuildAgent.php`、`EnvironmentSetupAgent.php`：新向导启动或切换环境时取消收集中的仿站向导。
- `config/queue.php`：新增 `site_clone` database 连接与 `site-clone` 队列。
- `scripts/start-feishu.ps1`：增加仿站长队列 worker，复用启动/停止/状态管理。
- `routes/web.php`：新增签名下载 GET 路由，强制 HTTPS 与限流。
- `routes/console.php`：每 15 分钟清理过期产物。
- `composer.json`、`composer.lock`：新增 `spatie/crawler`、`sabberworm/php-css-parser`；需要 `ext-dom`、`ext-libxml`、`ext-zip`。
- `.env.example`：新增队列与限额示例。
- `docs/site-build-flow.md`：更新一键仿站为已实现，补充页面策略、双入口导入与兼容边界。

### 8.3 数据表

`site_clone_runs`：`uuid`、`session_id`、`user_id`、`chat_id`、`message_id`、`environment`、`site_id`、`source_url`、`status`、`wizard_step`、`parameters`、`result`、`plan_hash`、`confirmation_expires_at`、`artifact_path`、`artifact_expires_at`、`last_error`、`finished_at`、`timestamps`。索引：`uuid`、`session_id+status`、`user_id`。

## 9. 测试与验收

### 9.1 自动化测试

| 文件 | 覆盖 |
|---|---|
| `tests/Feature/Agent/SiteCloneFlowTest.php` | 菜单/文本同入口、环境与站点前置、两步收集、跨向导互斥、取消、发起人校验、确认过期/篡改/重放、不走 LLM |
| `tests/Feature/Agent/SiteCloneJobsTest.php` | Queue fake、三 Job 顺序、状态机、原子迁移、迟到任务、失败重试需重新确认、通知失败不回滚 |
| `tests/Feature/Agent/SiteClonePageDetectionTest.php` | WooCommerce body class、通用电商启发式、识别不到时的降级、采样数量上限 |
| `tests/Feature/Agent/SiteCloneThemeTest.php` | 主题必需文件、WooCommerce 声明、模板覆盖仅限 3 个文件、hooks 保留、核心脚本未 dequeue、CSS 加载顺序、blocks 选择器、响应式断点 |
| `tests/Feature/Agent/SiteCloneWxrTest.php` | WXR 1.2 可解析、内容页、分类层级与 termmeta、示例商品字段、无订单/用户/评论 |
| `tests/Feature/Agent/SiteCloneSecurityTest.php` | 私网/回环/IPv6、DNS 重绑定、重定向、协议/端口、页数与字节限额、危险 HTML/CSS/SVG、签名下载、ZIP 穿越 |
| `tests/Feature/Agent/SiteClonePackageTest.php` | 本地 fixture 的令牌提取、资源本地化与去重、ZIP 哈希、manifest/report 结构 |

全部使用 fake HTTP 与本地 fixture，不访问公网，不依赖 Node/Chrome。

### 9.2 人工烟测

1. 在测试 WordPress 安装 WooCommerce，上传启用生成主题。
2. 导入 `content.xml`，绑定 Shop、Cart、Checkout、My Account 页面，设置静态首页。
3. 验证首页布局、商品卡片 hover、Shop 网格/排序/分页、单产品图库/变体/数量/加购/Tabs/相关产品。
4. 完整走一遍：加购 → 修改数量 → 删除 → 优惠券 → 结账填写 → 选择支付方式 → 下单。
5. 验证 My Account 登录、订单历史、地址、账户详情、下载；验证搜索有结果与无结果状态；验证分类 Banner、描述、子分类。
6. 在移动端断点检查网格降列、侧边栏折叠、购物车表格、结账堆叠。
7. 启用一个常见 WooCommerce 插件（如愿望清单或价格筛选），确认 hooks 未被破坏。
8. 断开源站后检查页面，确认图片、CSS、字体不依赖源站。

## 10. 风险与边界

- 视觉还原是启发式结果，报告必须列出令牌推断项与未识别页面，不能宣称像素级一致。
- 源站若使用强 JS 渲染，首版可能拿不到完整 DOM；报告标注，后续再评估 Browsershot。
- Cart/Checkout Blocks 与 classic shortcode 的 DOM 不同，首版同时生成两套 CSS，但仍可能存在差异。
- 筛选功能依赖 WooCommerce 内置 widget 或第三方插件，主题只提供容器与视觉。
- 示例商品用于预览，真实商品、支付、配送、税务和条款绑定需用户自行配置。
- 模板覆盖存在 WooCommerce 版本耦合，升级后需按报告复核。
- 用户必须拥有源站复制授权，并自行处理版权、商标、隐私和第三方资源许可。

## Sources

- [cite:1] https://github.com/spatie/crawler
- [cite:2] https://github.com/spatie/browsershot
- [cite:3] https://github.com/janreges/siteone-crawler
- [cite:4] https://github.com/html2wp/simple-wp-starter-theme
- [cite:5] https://github.com/f1nnix/node-wxr
- [cite:6] https://github.com/WordPress/wordpress-importer
- [cite:7] https://developer.wordpress.org/themes/core-concepts/theme-structure/ ；https://wordpress.org/documentation/article/tools-import-screen/
- [cite:8] https://github.com/siddik-web/wp-block-theme-converter
