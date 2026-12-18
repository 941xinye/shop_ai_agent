# 独立站数据接入：Shopify / WooCommerce 配置与申请流程

> 适用范围：Phase 5「多站点独立站数据接入」。本文档说明如何为一个 Shopify 或 WooCommerce 店铺申请 API 凭证，并接入本项目，使 Agent 能查询商品、订单、库存等数据。

## 1. 概述

项目通过 `StoreProviderInterface` 统一抽象独立站能力，当前内置三种 driver：

| driver | 说明 | 适用场景 |
|--------|------|----------|
| `mock` | 本地假数据 | 开发测试、无真实店铺时跑通全链路 |
| `shopify` | Shopify Admin REST API | 真实 Shopify 店铺 |
| `woocommerce` | WooCommerce REST API v3 | 自建 WordPress + WooCommerce 店铺 |

所有站点在 `config/services.php` 的 `store.sites` 数组中注册，每个站点指定 `name`（唯一标识）、`label`（展示名）、`driver`、`currency` 和平台专属凭证。Agent 通过 `SwitchStoreTool` 自然语言切换站点后，后续数据查询自动走目标站点的 Provider。

```
config/services.php → store.sites[]
                         ↓
.env（凭证实际值）
                         ↓
StoreRegistry::providerFor(name) → ShopifyProvider / WooCommerceProvider（包一层 CacheStoreProvider）
                         ↓
Agent 工具（search_product / query_order / check_inventory ...）
```

**切换默认站点**：`.env` 的 `STORE_DEFAULT` 指定启动时选中的站点名（对应 `sites[].name`）；留空则首次使用需 Agent 手动选。

**出网代理（可选）**：`config/services.php` 的 `store.proxy` 读取 `.env` 的 `STORE_HTTP_PROXY`，配置后所有 Shopify / WooCommerce 请求（含 Shopify token 刷新）都经由该代理发出。适合直连店铺域名被网络重置、需要走本地 VPN 客户端（如 QuickQ 的 `http://127.0.0.1:8800`）的场景；不配置则直连。

## 2. 鉴权模式总览

| 平台 | 凭证 | 有效期 | 申请入口 |
|------|------|--------|----------|
| Shopify（推荐） | `client_id` + `client_secret` | Token 24 小时，项目自动刷新 | Shopify Dev Dashboard |
| Shopify（兼容） | `access_token`（`shpat_` 永久 token） | 永久 | 仅 2026 年前创建的 legacy custom app 可用 |
| WooCommerce | `consumer_key` + `consumer_secret` | 永久，撤销即失效 | WordPress 后台 |

> ⚠️ **Shopify 2026 年起不再发放永久 token**：2026-01-01 之后创建的应用必须走 Client Credentials 流程，token 24 小时过期。本项目的 `ShopifyProvider` 已内置自动刷新，调用方无感知（详见 3.5）。

---

## 3. Shopify 配置与申请

### 3.1 2026 流程变更（必读）

- **2026-01-01 起**：无法在 Shopify Admin 后台直接创建 legacy custom app 并获取永久 `shpat_` token。
- **新流程**：在 [Dev Dashboard](https://dev.shopify.com/dashboard/) 创建应用 → 配置 Admin API scopes → 安装到店铺 → 用 **client credentials grant** 换取 token。
- **token 有效期 24 小时**（`expires_in: 86399`），到期需用相同请求刷新。
- **旧应用不受影响**：2026 年之前创建的 legacy custom app，其永久 `shpat_` token 仍可继续使用。

参考：[Shopify 官方说明](https://shopify.dev/docs/apps/build/authentication-authorization/access-tokens/client-credentials-grant)。

### 3.2 申请凭证（Client Credentials，推荐）

**前置**：一个 Shopify 开发者账号 + 一个店铺（Development Store 免费，或付费店铺）。

1. 登录 [Dev Dashboard](https://dev.shopify.com/dashboard/) → **Create app**。
2. 进入应用 → **Versions** → 配置 **Admin API scopes**（见 3.3 清单）→ **Release** 发布版本。
3. 应用 **Home** 页 → **Install app** 安装到你的店铺，确认授权 scopes。
4. 应用 **Settings** 页 → 复制 **Client ID** 和 **Client Secret**（Secret 敏感，勿提交到代码库）。
5. 用 client credentials 换取 access token（验证用，项目运行时会自动执行此步）：

```bash
curl -X POST "https://{shop}.myshopify.com/admin/oauth/access_token" \
  -H "Content-Type: application/x-www-form-urlencoded" \
  -d "grant_type=client_credentials" \
  -d "client_id={你的 Client ID}" \
  -d "client_secret={你的 Client Secret}"
```

返回示例：

```json
{
  "access_token": "f85632530bf277ec9ac6f649fc327f17",
  "scope": "read_products,read_orders",
  "expires_in": 86399
}
```

> 若给**外部商户**用（非自有店铺），client credentials 不适用，需走 [authorization code grant](https://shopify.dev/docs/apps/build/authentication-authorization/access-tokens/authorization-code-grant) OAuth 流程。

### 3.3 所需 API Scopes（对照项目工具）

| Scope | 用途 | 对应工具 |
|-------|------|----------|
| `read_products` | 商品搜索、商品详情 | `search_product`、`get_product_details` |
| `read_inventory` | 库存查询 | `check_inventory` |
| `read_orders` | 订单查询 | `query_order` |
| `read_all_orders` | 读取全部历史订单 | `query_order`（**默认关闭，需在 Dev Dashboard 单独申请**） |
| `read_fulfillments` | 读取物流追踪号 | `query_logistics` |
| `read_shipping` | 运费相关 | `calculate_shipping`（当前为占位实现，可选） |

> `read_all_orders` 不会默认授予，需在应用的 API access 页面主动申请，否则只能查到安装后产生的订单。

### 3.4 项目侧配置

在 `.env` 中填写（以美国站 `us` 为例）：

```env
# 鉴权二选一（2026 起推荐用 Client Credentials）：
#   a) Client Credentials：填下面两项，access_token 留空 → token 自动刷新
SHOPIFY_US_CLIENT_ID=你的 Client ID
SHOPIFY_US_CLIENT_SECRET=你的 Client Secret
SHOPIFY_US_ACCESS_TOKEN=
#   b) Legacy 永久 token（仅 2026 年前的应用）：填此项，上面两项留空
# SHOPIFY_US_ACCESS_TOKEN=shpat_xxx

SHOPIFY_US_DOMAIN=xxx.myshopify.com
SHOPIFY_US_WEBHOOK_SECRET=

# 通用参数（所有 Shopify 站点共用）
SHOPIFY_API_VERSION=2024-01
SHOPIFY_TIMEOUT=15
```

`config/services.php` 中站点定义（已预置，新增站点照此追加）：

```php
[
    'name' => 'us',
    'label' => '美国站',
    'driver' => 'shopify',
    'currency' => 'USD',
    'domain' => env('SHOPIFY_US_DOMAIN'),
    'access_token' => env('SHOPIFY_US_ACCESS_TOKEN'),
    'client_id' => env('SHOPIFY_US_CLIENT_ID'),
    'client_secret' => env('SHOPIFY_US_CLIENT_SECRET'),
    'api_version' => env('SHOPIFY_API_VERSION', '2024-01'),
    'timeout' => (int) env('SHOPIFY_TIMEOUT', 15),
    'webhook_secret' => env('SHOPIFY_US_WEBHOOK_SECRET'),
],
```

判断逻辑（见 [ShopifyProvider](../app/Agent/Integrations/ShopifyProvider.php)）：配置了 `client_id` + `client_secret` 即启用 Client Credentials 模式；否则使用静态 `access_token`（legacy）。

> 若 `client_id` / `client_secret` 与 `access_token` 三者均未配置，调用数据接口时会返回明确的「Shopify 未配置凭证」错误，且**不会发起网络请求**——避免得到模糊的 HTTP 401 而难以定位根因。

### 3.5 Token 自动刷新机制（Client Credentials 模式）

`ShopifyProvider` 已内置 token 自动刷新，无需人工干预：

1. **缓存复用**：token 缓存在 Laravel Cache 中，key 为 `shopify:token:{站点名}`，多站点隔离。TTL = `expires_in - 300 秒`（提前 5 分钟过期，避免临界失效）。
2. **临近过期刷新**：缓存失效后，下一次请求自动触发刷新。
3. **防并发重复刷新**：用 `Cache::lock` + 双重检查实现 single-flight，并发请求只有一个真正去换 token，其余等锁后读缓存。
4. **401 自愈**：若业务请求返回 401（token 被撤销 / 提前过期），自动清缓存、刷新一次、重试请求。
5. **失败归因**：刷新失败（HTTP 非 2xx、响应缺 `access_token`、并发取锁超时等）统一返回 `['error' => 'Shopify token 刷新失败：...']`；401 自愈重试失败同理返回 `error`。所有异常都被优雅捕获，不会冒泡成未处理的 500。
6. **可观测性**：token 解析失败与 401 重试失败会写入 `storage/logs/agent-*.log`（`Log::channel('agent')`），记录站点域名、鉴权模式与错误信息，便于生产排查（不会输出 `client_secret` 等敏感值）。

> 生产环境默认 `CACHE_STORE=database`，`Cache::lock` 依赖 `cache_locks` 表——该表已在 `0001_01_01_000001_create_cache_table` 迁移中创建，无需额外操作。

### 3.6 Webhook 配置（可选）

用于接收订单 / 商品变更事件推送，写入 `store_webhook_logs` 表并派发 `StoreWebhookJob`。

1. Shopify Admin → **Settings** → **Notifications** → 滚动到 **Webhooks** → **Create webhook**。
2. 选择事件（如 `Order creation`、`Order update`、`Product update`），Format 选 **JSON**。
3. URL 填：`https://<你的公网域名>/api/webhook/shopify/us`（`us` 换成你的站点名）。
4. 创建后，页面底部 "All your webhooks will be signed with..." 下方的一串字符即 **Webhook Secret**，复制填入 `SHOPIFY_US_WEBHOOK_SECRET`。

路由定义见 [routes/api.php](../routes/api.php)。`POST /api/webhook/{provider}/{storeName}` 按站点检查驱动和原始请求体签名。未配置密钥或签名不符时返回 `verify_failed`，不保存事件、不派发通知。启用通知后，`X-Shopify-Shop-Domain` 也必须与站点的 `domain` 一致。详见 [Shopify 回调验签说明](https://shopify.dev/docs/apps/build/webhooks/verify-deliveries)。

### 3.7 连通性验证

```bash
# 用 Client Credentials 换到的 token 调一次商品列表
curl "https://xxx.myshopify.com/admin/api/2024-01/products.json?limit=1" \
  -H "X-Shopify-Access-Token: {access_token}" \
  -H "Accept: application/json"
```

返回商品 JSON 即配置成功。也可在项目内启动后对 Agent 说「查美国站的商品」验证。

---

## 4. WooCommerce 配置与申请

### 4.1 前置条件（容易踩坑）

1. **必须启用 HTTPS**：WooCommerce REST API 的 Basic Auth 依赖 HTTPS；纯 HTTP 下 Authorization header 常被服务器剥离导致 401。
2. **固定链接不能用默认**：WordPress 后台 → **Settings → Permalinks**，改为 `Post name` 等非默认结构，否则 `/wp-json/wc/v3` 路由会 404。
3. 生成 Key 所选用户需具备店铺管理权限（Administrator 或 Shop Manager）。

参考：[WooCommerce REST API 文档](https://woocommerce.com/document/woocommerce-rest-api/)。

### 4.2 申请 Consumer Key / Secret

1. 登录 WordPress 后台 → **WooCommerce → Settings → Advanced → REST API**。
2. 点击 **Add key**（或 Create an API key）。
3. 填写：
   - **Description**：标识用途，如 `Shop AI Agent`。
   - **User**：选择一个有权限的用户。
   - **Permissions**：`Read` / `Write` / `Read/Write`（见 4.3）。
4. 点击 **Generate API key**。
5. 页面显示 **Consumer Key** 和 **Consumer Secret** —— ⚠️ **Secret 只显示一次，立即复制保存**（刷新后会被隐藏，只能重新生成）。

### 4.3 权限选择建议

| 权限 | 能力 | 适用场景 |
|------|------|----------|
| `Read` | 仅 GET | 项目当前工具（商品 / 订单 / 库存查询）**只读已足够** |
| `Write` | 仅 POST / PUT / DELETE | 仅写入 |
| `Read/Write` | 全部 | 后续要下单、改库存、回写物流时选此项 |

### 4.4 项目侧配置

在 `.env` 中填写（以日本站 `jp` 为例）：

```env
WOOCOMMERCE_JP_URL=https://yourstore.com
WOOCOMMERCE_JP_KEY=ck_xxx
WOOCOMMERCE_JP_SECRET=cs_xxx
WOOCOMMERCE_JP_WEBHOOK_SECRET=
WOOCOMMERCE_TIMEOUT=15
```

`config/services.php` 站点定义：

```php
[
    'name' => 'jp',
    'label' => '日本站',
    'driver' => 'woocommerce',
    'currency' => 'JPY',
    'url' => env('WOOCOMMERCE_JP_URL'),
    'consumer_key' => env('WOOCOMMERCE_JP_KEY'),
    'consumer_secret' => env('WOOCOMMERCE_JP_SECRET'),
    'timeout' => (int) env('WOOCOMMERCE_TIMEOUT', 15),
    'webhook_secret' => env('WOOCOMMERCE_JP_WEBHOOK_SECRET'),
],
```

### 4.5 Webhook 配置（可选）

1. WordPress 后台 → **WooCommerce → Settings → Advanced → Webhooks → Add webhook**。
2. 填写：
   - **Name**：如 `Order Created`
   - **Status**：`Active`
   - **Topic**：`Order created` / `Order updated` / `Product updated`
   - **Delivery URL**：`https://<你的公网域名>/api/webhook/woocommerce/chermory`（`chermory` 换成配置中的站点名）
   - **Secret**：自定义一个共享密钥 → 填入 `WOOCOMMERCE_JP_WEBHOOK_SECRET`
   - **API Version**：`WP REST API Integration v3`

WooCommerce 使用 [标准 Webhook 签名](https://developer.woocommerce.com/docs/apis/rest-api/v2/webhooks/)，服务端对原始请求体计算 HMAC-SHA256 后以 Base64 比较。旧版明文密钥请求头和 Basic Auth 不再通过验签。启用通知后，`X-WC-Webhook-Source` 还须匹配配置的站点地址，忽略末尾斜杠。

### 4.6 连通性验证

```bash
curl "https://yourstore.com/wp-json/wc/v3/products?per_page=1" -u ck_xxx:cs_xxx
```

返回商品 JSON 即配置成功。

---

### 4.7 P1-2 飞书主动通知

**默认关闭**。每个站点单独配置接收群，未填写群 ID 时，已验签事件仍按原有方式保存到 `store_webhook_logs`，以后启用不会补发历史消息。原始报文可能含个人信息，限制数据库访问并按业务要求清理。通知卡和队列任务不传客户姓名、联系方式或收货地址。

1. 执行 `php artisan migrate`。确认飞书应用已具备发消息权限并在目标群内，配置好应用凭据和各店铺独立的 Webhook 密钥。
2. 仅为要启用的站点设置 `SHOPIFY_US_NOTIFICATION_CHAT_ID`、`SHOPIFY_EU_NOTIFICATION_CHAT_ID` 或 `WOOCOMMERCE_JP_NOTIFICATION_CHAT_ID`，值为飞书 `oc_` 开头的群 ID。自定义站点在站点配置中设置 `notification_chat_id`。请勿将测试群或正式群 ID 提交到仓库。
3. 根据需要配置 `STORE_LOW_STOCK_THRESHOLD=5` 和 `STORE_REPORT_TIMEZONE=Asia/Shanghai`。单站点可通过 `low_stock_threshold` 覆盖库存阈值。更新配置缓存，重启常驻进程，运行默认队列 Worker 和每分钟的 Laravel 调度器。

| 通知 | Shopify | WooCommerce | 统计规则 |
|---|---|---|---|
| 新订单 | `orders/create`、`orders/paid` | `order.created` | 每站每订单一次，取先处理到的订单金额 |
| 低库存 | `inventory_levels/update` | `product.created`、`product.updated` | 已知整数库存小于等于阈值时，每日每商品一次，Shopify 细分到库存项和库位 |
| 订单异常 | `orders/updated`、`orders/cancelled` 及新订单事件 | `order.updated` 及新订单事件 | 失败、取消、退款、部分退款、付款作废，按订单和状态去重 |
| 经营日报 | 两平台通用 | 两平台通用 | 按配置时区的接收日汇总去重订单、低库存和异常事件，按币种分别求和 |

#### P1-1 经营日报与订单核对

上线时先运行 `php artisan migrate`，更新队列 Worker，再运行 `php artisan store:report-backfill`。该命令从已验签、已消费且有群绑定的历史日志补建统计记录，可重复执行，不发送飞书。应在首次新日报前完成，避免历史订单再次更新时被计入当天。已删除的回调无法恢复，已生成的日报不会改写。

用 `php artisan store:report-preview wc 2026-12-15` 预览指定站点和日期，将 wc 替换为实际站点名。预览会读取平台当前数据，展示完整差异 ID，不投递飞书。确认当日队列已消费完再核对。站点换址或更换接收群后，旧记录不会转发到新群。

- 订单额含未付、取消和失败订单。实收按首次确认全额付款时的订单总额估算，Shopify 采用 `orders/paid` 或 `financial_status=paid`，WooCommerce 采用支付事件或有效付款日期。部分支付暂列待核对，不按整单计入。同一订单在当天确认全额付款后，解除该订单的部分支付提示，不影响其他待核对订单。仅取消不冲减实收。
- Shopify 还需订阅 `refunds/create`，按成功退款交易 ID 去重，订单更新内的相同流水不重复计入。WooCommerce 按订单中退款 ID 去重，将负数转为正退款额。只有退款状态、缺少流水或金额无效时提示待核对。待核对按事件类型和订单去重，后续补充流水时仍需复核原提示。
- 新订单、付款、退款分别按首次收到对应回调的自然日归属。金额仅接受整数或十进制字符串，按币种精确相加。金额来源记录在 `store_order_events.amount_log_id`，按回调入库顺序取首份有效金额。升级已有统计表时也要执行迁移和历史回填，避免队列乱序导致金额取自后续快照。净额为实收减退款，可为负数。订单量和分币种净额显示较前一日的增减及含当日在内的近 7 日合计。空白日按零计，结果受日志覆盖范围影响，无法替代支付渠道结算单。
- 配置订单读取权限后，日报按报告时区的创建日查询 [Shopify 订单](https://shopify.dev/docs/api/admin-rest/latest/resources/order) 或 [WooCommerce 订单](https://woocommerce.github.io/woocommerce-rest-api-docs/#list-all-orders)，逐单比对 ID、币种和订单额。飞书每类最多显示 10 个 ID。跨日接收、订单修改和接入时间都可能导致差异，不自动补单。缺少凭据、接口失败或超过 50 页（每页 100 单）时不宣称核对完成。WooCommerce 返回的订单总数与实际读取的行数不符、分页信息冲突或 Shopify 订单集合格式异常时，核对标记为未完成，不累计零订单天数。平台核对不校验付款网关流水。

调度器每日 09 时起至 23 时整点执行 `store:daily`，另在 09:15 补跑，共用同一把调度锁。报告日或此前 7 个自然日内有已验签但未消费的事件时，该站日报等待下一轮，已生成的日报不会重复创建。手动运行 `php artisan store:daily` 会为所有已开启的站点派发前一日报告，可能向真实群发送消息。

每分钟执行的 `store:notify-recover` 会补派超过五分钟未处理的任务，投递失败分别等待 1、2 分钟再试，最多投递 3 次。重试使用相同的 [飞书消息 UUID](https://open.feishu.cn/document/uAjLw4CM/ukTMukTMukTM/reference/im-v1/message/create?lang=en-US)，超过平台一小时去重期后仍有重复投递的可能。通过 `store_notifications` 的 `status`、`attempts`、`last_error` 和 `message_id` 检查结果。回调 HTTP 200 不代表飞书已送达，入库异常返回 503。

本地运行 `php vendor/bin/phpunit --filter StoreNotificationTest`。测试模拟签名请求和飞书响应，覆盖数据库队列、跨站点隔离、金额精度、跨日积压、重复消费、失败重试和接收群变更，不会发送真实消息。

若首轮投递已过去 55 分钟且仍未拿到回执，自动重试停止，记录为 `uncertain`，需先核对目标群。日报每次还检查最近 7 天有事件且未生成日报的日期，待对应日期的积压处理完成后补发。更早的日期和历史空白日不自动补发。

#### P1-1B 经营日报闭环验收（2026-12-17）

按[部署文档 §4.1](deployment.md#41-windows-内容任务与本机验收站)准备本机 p01 测试站。运行 `php tests/Fixtures/Team/daily-smoke.php`。脚本使用 p01 的临时 SQLite 副本、合成订单和独立 Laravel 数据库，启动临时 PHP 和 Node 回环服务。通过 WooCommerce 的 `WC_Webhook::deliver` 生成签名事件，送入 Laravel HTTP 内核，经数据库 Worker 处理，再通过校验证书的 HTTPS 请求 WooCommerce 订单列表。飞书请求由本地模拟接口接收。脚本不改系统时间，不向真实群投递，不发起支付网关扣款或退款。

| 验收项 | 结果 |
|---|---|
| 原 p01 测试站只读检查 | 新增订单列表 GET 路由后返回 HTTP 200。12 月 10 至 16 日原站无订单，以下金额均来自临时副本 |
| 验签与去重 | 20 条有效回调、20 次重复请求。当前版本的 WooCommerce 会在同一秒复用同一 Webhook 的投递 ID，已把正文摘要纳入去重键，保留不同订单与不同退款快照 |
| 12 月 10 至 14 日 | 每日 1 笔，实收与净额均为 USD 20.00 |
| 12 月 15 日 | 实收 USD 20.00，部分退款 2.10，净额 17.90 |
| 12 月 16 日 | 已付、未付、取消各 1 单，订单额 USD 60.00，实收 20.00。前日订单再退 3.20，当日全退 20.00，净额 -3.20 |
| 订单核对与趋势 | 末日平台 4 单、回调 3 单，准确命中故意漏发的订单 ID。净额较前日 -21.10，七日共收到 9 单，净额 USD 114.70 |
| 调度与卡片 | 模拟上海时间检查整点调度，积压时暂缓生成，消费后重复运行仅生成 7 张日报，逐张比对飞书卡片正文，无残留或失败作业 |

##### P1-1B 本机 MySQL 和真实群记录（2026-12-17，北京时间）

本机 MySQL 8.4.11 已执行 6 个日报与异常处理迁移（批次 16）。独立临时 MySQL 库运行 StoreNotificationTest 和 StoreAlertCaseTest，40 项通过、368 个断言。修正了测试中假定事务回滚会重置自增 ID 的问题。临时测试库已清理，项目库保留验收记录。

本机 p01 使用此前真人验收所在群。仅在本机 .env 配置 `TEAM_P01_NOTIFICATION_CHAT_ID`、`TEAM_P01_WEBHOOK_SECRET` 和 `TEAM_P01_NOTIFICATION_UNTIL`（Unix 秒）。此次窗口截至 12 月 18 日 11:30。过期后长驻进程也会拒绝该路由投递。站点和群标识、密钥及完整回执不写入文档。

| 时间 | 已验证的事实 |
|---|---|
| 20:01 | 重启旧配置的监听与 Worker，启动 Laravel 调度器。队列健康检查正常 |
| 20:01:57 | 单站手动生成 12 月 16 日零单日报，平台 0 单。真实群卡片首次发送成功，消息 ID 的 SHA-256 前 12 位为 `1fc8cc335f8b` |
| 20:03:07–08 | 本机 WooCommerce 创建合成订单 #1011，通过回环 HTTP 送入 3 条真实签名事件，另一次重放被去重。MySQL 中 3 条均验签及消费成功。新订单卡首次发送成功，回执摘要 `6c014b56b648` |
| 20:04 | 只读预览实收 USD 20.00，退款 #1012 为 5.00，净额 15.00。平台 2 单，故意未发回调的 #1013 为唯一疑似漏报。退款率 25%。未调用支付网关 |

飞书群资料及消息回读请求返回 99991672，当前凭证仅取得发送回执，尚未验证真人可见性与两人交接。真实数据留在本机 MySQL，调度日志见 `storage/logs/p11-scheduler.out.log`（UTC）。12 月 18 日 09:00 应核对 12 月 17 日自然日报及合并预警，10:00 复核同日报告与预警无重复。以上手动补发、预览和模拟回放均不代替这两次自然调度记录。

##### 12 月 17 日 21:23–21:25 调度前复核（北京时间）

- `3b0f97b` 上复跑 StoreNotificationTest 和 StoreAlertCaseTest，默认 SQLite 测试环境 42 项、374 个断言通过。七日隔离回放通过，20 次签名回调与 20 次重复投递生成 7 张唯一日报卡、1 张合并预警卡。认领冲突、转派、催办、升级和结案均为模拟。
- `php artisan store:report-preview p01 2026-12-17` 只读核对结果与 20:04 一致。MySQL 有下单、付款、退款各 1 条，投递表只有前一日日报和当日新订单各 1 条，均首次发送成功。此时尚无 17 日日报、合并预警或异常工单。
- 调度器、飞书监听及 4 个队列 Worker 在运行，队列无积压，失败作业为 0。21:00 调度日志显示执行完成。次日核验时应查 UTC 01:00 和 02:00 的日志，分别对应北京时间 09:00 和 10:00。需分别核实日报、预警的唯一发送回执和两类异常工单，催办要与重复预警分开计数。

##### 12 月 18 日核验与清理

- **调度记录**　原调度日志截止北京时间 00:06，09:00 漏跑。恢复后台服务后，`storage/logs/p11-scheduler-resumed.out.log` 记录 UTC 02:00 和 03:00 两次 `store:daily` 完成。北京时间 10:00 首次自动投递，11:00 未重复生成，09:00 准点运行仍待复验。
- **样本与回执**　隔离站模拟订单 #1011 实收 USD 20，退款 #1012 为 USD 5，净额 USD 15。MySQL 中 12 月 17 日日报和合并预警各一份，各尝试一次并取得飞书回执。A1 为疑似漏报 #1013，A2 为退款率 25%。11:05 另有两条未认领提醒各获一次回执。截止复核时待处理和失败队列均为零。
- **真人验证**　窗口内两张卡的已读查询均返回 99991672，脚本退出码 2。未收到群成员确认。两项异常均未认领，无转派、结案、处理超时催办或主管升级记录。此前模拟交接仅覆盖流程，接口回执仅证明受理。
- **清理**　11:30 后核实原截止时间未变，仅移除本轮临时群、截止时间和 Webhook 密钥三项配置。保留其他配置与历史数据。

在窗口内运行 `php scripts/p01-read-status.php 2026-12-17`。此[只读脚本](../scripts/p01-read-status.php)只检查当前 p01 路由的日报及合并预警各一张，不发送消息。退出码 0 表示两张卡各有唯一成功回执且各至少一名用户已读，1 表示运行条件不符，2 表示证据不足。该检查仅适用于预期有合并预警的本轮样本。

若已读接口返回 99991672，可由应用管理员核准接口所需权限后重查，或由群成员分别确认日报日期、净额 USD 15 和预警中的 #1013、25% 退款率，记录确认时间及对应卡片。不要因回读失败补发。两人交接仍须核验认领、转派和结案记录。未配置主管时只能验证升级卡，不能判定主管提及通过。

#### P1-1C 经营异常预警

随次日日报计算，包含补发日期。命中一项或多项时，同一站点和接收群每天生成一张红色「经营异常预警」卡片，附数据和排查建议。与日报共用一次平台查询，在同一事务内入库，分开投递和重试。可通过 `store_notifications.kind = business_alert` 查投递记录。没有命中时仅发日报。

| 预警 | 默认条件 | 调整方式 |
|---|---|---|
| 销售骤降 | 当日实收比此前 7 个自然日的日均实收低至少 50%。至少 3 天有正实收，空白日计零。当天有疑似漏报时先查漏报，跳过销售判断 | `STORE_ALERT_SALES_DROP_PERCENT=50`，整数 1 至 100 |
| 退款率异常 | 当日退款金额 ÷ 当日实收金额 ≥ 20%。跨日退款可能超过 100%。仅退款无实收时单列金额，不计算百分比 | `STORE_ALERT_REFUND_PERCENT=20`，正整数 |
| 订单疑似漏报 | 完整读取平台订单后，任一平台订单 ID 缺少当日新单回调即提醒。卡片列前 10 个 ID，预览可查完整列表 | 需配置订单读取权限，核对失败不判漏报 |
| 连续零订单 | 连续 3 个日报日均成功核对且平台订单和本地新增均为零。只在首次达到阈值时提醒。有订单、缺日报或接口失败会中断计数 | `STORE_ALERT_ZERO_DAYS=3`，正整数 |

金额规则按币种比较，使用未舍入金额判定，百分比显示一位小数。当天仍未补齐部分支付或付款金额缺失时暂停对应币种的金额预警，币种未知时暂停全部金额预警。销售和退款基于已收到的回调，核对失败时仍可能受漏报影响。退款率按金额计算，不代表当天下单后退款的订单占比。

部署时执行 `php artisan migrate` 增加日报连续零单计数，按项目部署流程刷新配置和队列 Worker。旧日报不补发预警。用 `php artisan store:report-preview p01 2026-12-16` 查看命中内容，需先配置站点通知路由。预览不发送消息，也不写入连续计数。

本地验收使用 `php vendor/bin/phpunit --filter StoreNotificationTest` 和 `php tests/Fixtures/Team/daily-smoke.php`。七日副本回放的最后一天同时命中退款率 116.0% 和漏报 1 单，重复调度后仅有一张合并预警卡。飞书投递使用模拟响应，P1-1B 的真实群与次日调度验收仍待完成。

#### P1-1D 经营异常诊断与行动建议

预警命中时自动附上订单和商品线索。飞书按每类最多 3 个样例展示诊断明细，退款按币种分别取金额最高的 3 笔。用 `php artisan store:report-preview p01 2026-12-16` 查看完整明细，将站点和日期替换为已启用通知的目标。预览会重新读取平台订单，当时的回调和平台现状可能不同。

| 异常 | 诊断依据与处理顺序 |
|---|---|
| 销售骤降 | 按币种比较商品当日关联付款订单数和此前 7 天日均值，按减少量排序。同一订单同一商品只计一次，多商品订单可关联多个商品。优先查缺货和详情页转化。对当天未见付款回调的新单，核对取消状态、支付网关失败码和回调延迟。 |
| 退款率异常 | 逐笔列出订单 ID、流水 ID、金额、商品和原因线索。只有退款明细中明确提供的商品才标为退款商品。仅有订单行时标注“退款商品未确认”，不分摊退款额。 |
| 疑似漏报 | 取平台订单列表中的商品 ID，先排查跨日接收，再按订单号查投递记录、验签和队列。确认漏报后由运营人员重放原回调，避免重复建单。 |
| 连续零订单 | 优先选前 7 天关联付款单最多的商品测试结账，核查可售库存、配送和支付入口，无成交样本时选在售商品，再对比渠道流量。 |

WooCommerce 退款原因和 Shopify 退款备注按中英文关键词匹配破损、物流延迟、尺码不符、错发漏发、重复扣款和质量问题。只显示首个命中分类和对应建议。否定句或多原因描述可能误判，需回原单确认。无匹配时提示查原单。诊断不调用外部模型，不自动退款、改商品或重放回调。

升级时运行 `php artisan migrate` 增加 `store_order_events.evidence`，重启队列 Worker，运行 `php artisan store:report-backfill` 从已验签且已消费的回调补充线索。新增字段仅保留商品 ID、退款商品 ID 和分类。原始日志仍按原有机制保存，应限制访问。回填不重发旧卡片，缺少原始日志时无法恢复商品或原因。

2026-12-17 使用 `php tests/Fixtures/Team/daily-smoke.php` 复测 WooCommerce 合成订单。漏报 #1023 关联商品 #1009。退款 #1020 关联订单 #1019，提示核查承运商和承诺送达日。退款 #1018 关联订单 #1016，提示查看签收照片和包装。两笔均未提供退款行，卡片明确提示商品待确认，未出现备注中的测试手机号。飞书投递仍为模拟响应。

#### P1-1E 异常处理闭环

在接收预警的原飞书群中 @ 机器人并发送下列文本。按卡片上的实际编号替换 A1。每个站点、接收群、报告日和规则分别编号，销售与退款按币种拆分。同日同币种的多笔退款归在同一项，提交结果前请核对全部流水。原卡保留生成时的诊断，当前状态以查询回复为准。

| 指令 | 作用 |
|---|---|
| `未解决异常`、`未解决异常 2` | 合并待认领和处理中，按报告日从早到晚，每页 5 项 |
| `异常列表 待认领`、`异常列表 处理中`、`异常列表 我的` | 按状态筛选，或只看自己尚未处理的异常，可追加页码 |
| `异常详情 A1` | 查看所属站点、报告日期、原卡诊断、认领人标识、时间和已提交结果 |
| `认领异常 A1` | 从待认领变为处理中。只有第一位认领成功，其他人不能抢占 |
| `处理异常 A1 已核对投递记录，补发后订单数一致` | 仅当前负责人可结案，同时保存 1 至 500 字的实际处理结果。也可用「标记已处理 A1 结果」 |
| `异常列表 已处理` | 按完成时间倒序查询，重复提交不会覆盖结果 |

后续日报附上本站此前未解决总数、待认领数、处理中数量和最早报告日期。结案仅更新处理记录，不自动执行退款、回调补发或修改平台订单。群内回复可见，请勿在处理结果中输入客户资料、令牌或密钥。

**权限与部署**

- 默认允许已绑定通知群中有有效飞书 open_id 的用户操作。若该群还有非运营成员，部署前将 `STORE_ALERT_OPERATORS` 设为逗号分隔的运营人员 open_id。站点级 `alert_operators` 数组优先，空数组代表原群全员。名单只控制机器人指令权限，群内其他人仍可看到消息。调整名单前请先转派即将离开名单的成员所认领的异常。
- 支持长连接和 Webhook。Webhook 模式必须配置 Verification Token，配置 Encrypt Key 后还需有效请求签名。缺失身份、换群、换站址均无法访问旧记录。
- 上线前执行 `php artisan migrate` 创建 `store_alert_cases`，刷新配置并重启常驻 Worker 和飞书监听。新预警与异常记录在同一事务内生成，预览不会建单，升级前已生成的预警不会自动补建。

**本地验收**

运行 `php vendor/bin/phpunit --filter StoreAlertCaseTest` 和 `php tests/Fixtures/Team/daily-smoke.php`。2026-12-17 七日副本生成同卡两项异常 A1 漏报和 A2 退款率异常。通过飞书长连接处理入口模拟两人先后认领 A1，第二人被拒绝。首位认领人提交后，详情可回读处理结果，未解决列表仅剩 A2。测试不向真实群发消息，P1-1B 真实群验收仍待完成。

#### P1-1F 异常超时与升级提醒

在原通知群先 @ 机器人，再发送以下指令。转派时在编号后用飞书选择一位新负责人，确保人员提及位于消息末尾。

| 指令 | 用途 |
|---|---|
| `异常列表 超时` | 查看所有日期仍未解决且已超时的异常，按报告日从早到晚，可追加页码 |
| `转派异常 A1 @新负责人` | 当前负责人或有操作权限的值班主管可转派处理中异常。新负责人须符合站点运营名单。手输姓名或 open_id 无效 |
| `异常详情 A1` | 查看超时状态、首次认领时间、转派次数和最近 5 次交接，包括时间、经办双方和操作人尾号 |
| `异常统计`、`异常统计 7`、`异常统计 30` | 按报告时区统计本群有权查看的站点近 7 或 30 个自然日内创建的异常，含今天 |

**计时与投递**

调度器每 5 分钟运行一次 `store:alert-remind`，持续按自然时间计时，含夜间和周末。提醒通过原通知队列发往原群。手动执行也会派发真实提醒。

| 配置项 | 默认行为 |
|---|---|
| `STORE_ALERT_CLAIM_MINUTES=60` | 创建后 60 分钟仍未认领时提醒，120 分钟升级 |
| `STORE_ALERT_WORK_MINUTES=1440` | 首次认领后 24 小时未结案时催办并 @ 负责人，48 小时升级 |
| `STORE_ALERT_SUPERVISORS` | 逗号分隔的主管 open_id，可由站点 `alert_supervisors` 数组覆盖。升级时在原群追加 @ 主管。留空仍发红色升级卡。配置运营名单时，主管也须在名单内才能操作 |

同一异常、负责人版本和提醒阶段只派发一次。首次扫描已超过两倍时限时，直接发升级卡。投递前复核群绑定、当前阶段和负责人版本，失效任务记为 skipped。转派不重置首次认领时间，已超时的异常在下轮检查时按当前阶段提醒新负责人。原负责人不再有结案权限。群内提及是否实际触达仍需在真实群核验。

**统计口径**

结案率为期间创建且已处理的项数除以期间新增项数。平均认领耗时从创建算到首次认领，仅计算已认领项。平均处理耗时从首次认领算到完成，仅计算已结案项，包含转派前时间。无样本时显示“暂无样本”。转派次数按这批异常的累计转派记录统计。当前超时数量也只统计这批异常，查更早的积压请用「异常列表 超时」。

**部署与验收**

执行 `php artisan migrate`，刷新配置并重启常驻 Worker 和飞书监听，确认调度器运行。已有未结案异常按原创建及首次认领时间计时，启用前请检查历史积压和主管名单。可查 `store_alert_transfers` 和 `store_notifications` 的 `case_id` 追踪交接与投递。

2026-12-17 运行 `php vendor/bin/phpunit --filter StoreAlertCaseTest` 和 `php tests/Fixtures/Team/daily-smoke.php`。副本采用 60 分钟认领、120 分钟处理时限，重复扫描各阶段，模拟收到未认领、转派后催办、升级各 1 张卡。两项均结案，转派一次，平均认领 60 分钟，平均处理 120 分钟。P1-1B 的自然日调度和真实群验收仍待完成。

#### P1-2 本机联调记录（2026-12-16）

使用 [P1-1B 本机验收](agent-team-pipeline.md) 的临时 WooCommerce 安装和 `review-copy.sqlite`。在 PowerShell 中将 `LISTING_WP_FIXTURE` 设为该安装的根目录，运行以下命令。默认使用模拟飞书，脚本结束后清理本轮 SQLite 副本和临时 HTTP 进程。

```powershell
php tests/Fixtures/Team/notification-smoke.php
```

仅在已获授权的测试群复测真实投递。将当前进程的 `NOTICE_TEST_CHAT_ID` 设为目标测试群 ID，在上述命令后追加 `--live-feishu`，会尝试发送四张标有“验收测试”的卡片。不要把群 ID 写进代码。若部分投递失败，先核对群内消息，避免盲目重跑。

脚本复制 WooCommerce 数据库并创建合成商品和订单。通过 `WC_Webhook::deliver` 生成签名和正文，在 WordPress 发出请求前捕获，按原始正文经回环 HTTP 重放到 Laravel 路由。使用独立 SQLite、数据库队列和 Worker。日报通过推进测试进程的日期生成，未改系统时间。

| 检查项 | 实测结果 |
|---|---|
| 回调与去重 | 3 条有效事件入库，3 次重复回调均识别为重复，1 条修改正文的请求验签失败 |
| 新订单 | 订单 1011，USD 20.00 |
| 库存预警 | 商品 1010，库存 3，阈值 5 |
| 订单异常 | 订单 1011 支付失败 |
| 经营日报 | 同一日期执行两次仅生成 1 份，新增订单、低库存和异常各 1，订单总额 USD 20.00，包含该笔未支付订单 |
| 真实投递 | 授权测试群 4 次发送均首次成功，返回 4 个不同消息 ID，无剩余作业和失败作业 |

测试前后 `review-copy.sqlite` 的 SHA-256 一致。未验证真实 Shopify 店铺、外网回调、平台自动订阅和定时器在次日 09 时自然触发。消息 ID 证明飞书接口受理，未核验群成员已读状态。

## 5. 多站点：新增一个站点

项目支持任意多个站点，新增一个 Shopify 欧洲站的步骤：

1. 在 `.env` 追加：

```env
SHOPIFY_EU_DOMAIN=yyy.myshopify.com
SHOPIFY_EU_CLIENT_ID=
SHOPIFY_EU_CLIENT_SECRET=
SHOPIFY_EU_ACCESS_TOKEN=shpat_yyy
SHOPIFY_EU_WEBHOOK_SECRET=
```

2. 在 `config/services.php` 的 `store.sites` 数组追加一条（复制现有 `eu` 条目即可，修改 `name` / `label` / 凭证变量名）。
3. （可选）设为默认站点：`STORE_DEFAULT=eu`。
4. 重新加载配置：`php artisan config:clear`。

站点间 token 缓存按 `name` 隔离（`shopify:token:{name}`），互不影响。WooCommerce 站点同理，变量名前缀换成 `WOOCOMMERCE_XX_`。

---

## 6. 两平台对比速查

| 维度 | Shopify | WooCommerce |
|------|---------|-------------|
| 鉴权方式 | `X-Shopify-Access-Token` header | HTTP Basic Auth（key + secret） |
| 凭证申请入口 | Dev Dashboard（2026 起） | WP 后台 REST API 页面 |
| Token 有效期 | 24 小时（新应用），项目自动刷新 | 永久有效，撤销即失效 |
| 关键前置 | 开发者账号 + 店铺 | HTTPS + 非默认固定链接 |
| 敏感凭证 | Client Secret / Access Token | Consumer Secret（只显示一次） |
| Webhook 签名 | 平台自动生成 secret | 自定义共享 secret |
| Webhook URL | `/api/webhook/shopify/{站点名}` | `/api/webhook/woocommerce/{站点名}` |

---

## 7. 常见问题排查

**Q: Shopify 请求返回 401 / token 刷新失败？**
- 确认 `client_id` / `client_secret` 正确且应用已安装到该店铺。
- 确认应用已 Release 且 scopes 已授权。
- 查日志 `storage/logs/agent-*.log`，错误信息会带 HTTP 状态和响应体。

**Q: Shopify 只能查到最近的订单，查不到历史订单？**
- 缺少 `read_all_orders` scope，需在 Dev Dashboard 申请。

**Q: WooCommerce 返回 401？**
- 检查站点是否启用 HTTPS；确认固定链接非默认；确认 key 所属用户有店铺权限。

**Q: WooCommerce 返回 404？**
- 固定链接用了默认结构，改成 `Post name` 即可。

**Q: 查询商品时报「连接被重置」/ `cURL error 35` 或 `56`？**
- 这是出网链路问题，不是接口或密钥问题：直连店铺域名在 TLS/传输阶段被重置。
- 先验证：浏览器或 `curl` 直连店铺首页是否同样失败；若失败，把本机 VPN 客户端打开（如 QuickQ），在 `.env` 设置 `STORE_HTTP_PROXY=http://127.0.0.1:8800`（以客户端实际监听端口为准），然后重启队列 worker 与飞书监听进程。
- 注意 PHP / Guzzle 不会自动读取 Windows 系统代理，必须显式配置 `STORE_HTTP_PROXY` 才会生效。

**Q: 切换站点后数据不对？**
- 确认 `STORE_DEFAULT` 值与 `sites[].name` 一致；业务数据缓存 key 前缀为 `store:{站点名}:`，可直接 `php artisan cache:clear` 清全部缓存（会影响所有站点，开发环境可放心使用）。

**Q: 改了凭证后仍用旧 token？**
- token 有缓存，清掉对应站点的缓存：`php artisan tinker` 中执行 `Cache::forget('shopify:token:{站点名}')`，或直接 `php artisan cache:clear`。
