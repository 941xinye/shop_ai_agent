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

日报只统计当前站点和群绑定期间收到的有效事件。新订单金额取十进制字符串或整数，缺失或格式不符时计入待核对笔数。金额未扣退款，未补采漏报的订单，不能替代平台对账单。站点换址或更换接收群后，旧通知不会转发到新群。

调度器每日 09 时起至 23 时整点执行 `store:daily`。前一日有待处理事件时等待下一轮，已生成的日报不会重复创建。手动运行 `php artisan store:daily` 会为所有已开启的站点派发前一日报告，可能向真实群发送消息。

每分钟执行的 `store:notify-recover` 会补派超过五分钟未处理的任务，投递失败分别等待 1、2 分钟再试，最多投递 3 次。重试使用相同的 [飞书消息 UUID](https://open.feishu.cn/document/uAjLw4CM/ukTMukTMukTM/reference/im-v1/message/create?lang=en-US)，超过平台一小时去重期后仍有重复投递的可能。通过 `store_notifications` 的 `status`、`attempts`、`last_error` 和 `message_id` 检查结果。回调 HTTP 200 不代表飞书已送达，入库异常返回 503。

本地运行 `php vendor/bin/phpunit --filter StoreNotificationTest`。测试模拟签名请求和飞书响应，覆盖数据库队列、跨站点隔离、金额精度、跨日积压、重复消费、失败重试和接收群变更，不会发送真实消息。

若首轮投递已过去 55 分钟且仍未拿到回执，自动重试停止，记录为 `uncertain`，需先核对目标群。日报每次还检查最近 7 天有事件且未生成日报的日期，待对应日期的积压处理完成后补发。更早的日期和历史空白日不自动补发。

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
