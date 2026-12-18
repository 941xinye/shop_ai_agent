<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/941xinye/shop_ai_agent/actions/workflows/ci.yml"><img src="https://github.com/941xinye/shop_ai_agent/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Shop AI Agent

[功能现状、文档索引与推进建议](docs/project-status.md)（2026-12-18）

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## Agent API（Phase 4）

启动 Web 服务与队列 worker：

```bash
php artisan serve
php artisan queue:work
```

**会话访问配置**

部署时先运行 `php artisan migrate`。为每个客户端单独生成 32 字节随机令牌，例如 `php -r "echo bin2hex(random_bytes(32));"`，将令牌文本的 SHA-256 小写十六进制摘要填入服务端 `AGENT_API_TOKEN_HASHES`，多个摘要用逗号分隔。客户端通过 HTTPS 使用原始令牌，仅在本机调试时使用下方 HTTP 地址。示例假设客户端已将令牌放入 `AGENT_API_TOKEN` 环境变量。不要将原始令牌提交到仓库。

缺少有效令牌返回 401，未配置时默认关闭 REST 对话访问。会话别名最长 64 个字符，不支持斜杠、反斜杠、控制字符或单独的 `.` 和 `..`。每个会话别名由首次发送者占用，建议省略 `session_id` 让服务端生成 UUID。其他令牌无法继续、读取或重置该会话，返回 404。清空历史保留归属。更换令牌或 APP_KEY 后需新建会话。旧版未绑定的历史保留在数据库中，不开放认领。Web 观察面板使用浏览器会话隔离，过期后重新加载页面开始新对话。公开部署前仍需为面板配置登录或网关鉴权。

**同步对话**（直接返回回答）：

```bash
curl -X POST -H "Authorization: Bearer $AGENT_API_TOKEN" http://localhost:8000/api/agent/chat \
  -H "Content-Type: application/json" \
  -d '{"message":"A1001 到哪了？","session_id":"demo"}'
```

响应：

```json
{"session_id":"demo","status":"completed","answer":"..."}
```

**异步对话**（立即返回 202，由队列执行，前端轮询历史接口）：

```bash
curl -X POST -H "Authorization: Bearer $AGENT_API_TOKEN" http://localhost:8000/api/agent/chat \
  -H "Content-Type: application/json" \
  -d '{"message":"A1001 到哪了？","session_id":"demo","async":true}'
```

响应：

```json
{"session_id":"demo","status":"queued"}
```

**获取历史 / 轮询结果**：

```bash
curl -H "Authorization: Bearer $AGENT_API_TOKEN" http://localhost:8000/api/agent/session/demo
```

**清除会话**：

```bash
curl -X DELETE -H "Authorization: Bearer $AGENT_API_TOKEN" http://localhost:8000/api/agent/session/demo
```

监控数据：

- `storage/logs/agent-*.log`：LLM 调用耗时、prompt/completion tokens、失败信息、最大步数命中
- `tool_calls_log` 表：每次工具调用的参数、结果、耗时和成功状态

## 独立站数据接入（Phase 5）

把 Agent 接到真实独立站：一个项目可同时挂多个 Shopify / WooCommerce 店铺，Agent 用自然语言切换站点后即可查询商品、订单、库存、物流。

**核心文件**：

- `app/Agent/Integrations/StoreProviderInterface.php`：统一能力契约（商品、订单、库存、运费、物流）
- `app/Agent/Integrations/ShopifyProvider.php` / `WooCommerceProvider.php` / `MockStoreProvider.php`：三种 driver 实现
- `app/Agent/Integrations/CacheStoreProvider.php`：分层 TTL 缓存装饰器，包裹每个真实 Provider
- `app/Agent/Integrations/StoreRegistry.php`：按站点名解析 Provider，含 Webhook 入口

**三种 driver**：

| driver | 说明 |
|--------|------|
| `mock` | 本地假数据，开箱即用，适合无真实店铺时跑通全链路 |
| `shopify` | Shopify Admin REST API |
| `woocommerce` | WooCommerce REST API v3 |

**配置入口**：站点在 `config/services.php` 的 `store.sites` 注册，凭证放 `.env`，用 `STORE_DEFAULT` 选默认站点。

**出网代理**：若本机/服务器直连店铺域名被重置（`cURL error 35/56: Connection was reset`），在 `.env` 配置 `STORE_HTTP_PROXY`（例如本地 QuickQ 代理 `http://127.0.0.1:8800`），所有 Shopify / WooCommerce 请求（含 Shopify token 刷新）会自动走该代理。

> ⚠️ Shopify 自 2026-01 起不再发放永久 token，新应用须用 Client Credentials（token 24 小时自动刷新）；`ShopifyProvider` 已内置自动刷新，调用方无感知。

完整的凭证申请步骤、所需 API Scopes、Webhook 配置、Token 刷新机制和常见问题排查见 [独立站接入配置文档](docs/store-integration-setup.md)。

## 飞书助手（Phase 6）

把 Agent 接入飞书群机器人：群里 @机器人 即可对话，商品、订单、运费会以卡片回复。

**1. 配置 `.env`**（开放平台 → 凭证与基础信息 / 事件订阅）：

```env
FEISHU_EVENT_MODE=webhook
FEISHU_APP_ID=cli_xxx
FEISHU_APP_SECRET=xxx
FEISHU_VERIFICATION_TOKEN=xxx
FEISHU_ENCRYPT_KEY=
# 可选：长连接模式使用的 Node 可执行文件，默认 node
FEISHU_WS_NODE_BINARY=node
# 可选：长连接未就绪超时（毫秒），默认 15000
FEISHU_WS_READY_TIMEOUT_MS=15000
```

`FEISHU_EVENT_MODE` 可选 `webhook` / `websocket`，默认 `webhook`，两种模式只启用其中一种。

**2. 选择事件订阅方式**：

- **Webhook（默认）**：请求地址为 `https://<公网域名>/webhook/feishu`，事件类型为 `im.message.receive_v1`，卡片回调地址为 `https://<公网域名>/webhook/feishu/card`。本地联调可用内网穿透（如 ngrok）暴露公网地址。
- **WebSocket 长连接**：设置 `FEISHU_EVENT_MODE=websocket`，此时上述两个 Webhook 地址返回 404。飞书后台的“事件配置”和“回调配置”要分别选择长连接，并订阅 `im.message.receive_v1` 和 `card.action.trigger`；保存前必须先启动监听端并确认已连接。

**3. 启动服务与队列 worker**（模型调用在队列里执行）：

Webhook 模式：

```bash
php artisan serve
php artisan queue:work
```

WebSocket 模式（先执行 `npm install` 安装官方 Node SDK；`node` 不在 PATH 时可用 `FEISHU_WS_NODE_BINARY` 指定绝对路径）：

```bash
php artisan feishu:listen
php artisan queue:work
```

Windows 下可直接双击 `scripts/start-feishu.bat` 一键启动（后台运行，日志写入 `storage/logs`）；查看状态用 `scripts/start-feishu.bat status`，停止用 `scripts/start-feishu.bat stop`。

默认启动包含调度器。需要保活四条数据库队列和调度器时，另开窗口运行 `scripts/start-feishu.bat watch`，可附加 `-WatchMinutes 4320` 限时三天。每轮检查缺失进程及队列心跳，运行异常的存活进程仅报告，保活到期后服务继续运行。同一 Windows 会话内 `stop` 会先结束项目保活，再停止服务。详见[部署与故障处置](docs/deployment.md#61-保活与上线验收)。

**自然语言能力**：查询订单状态与物流轨迹，搜索商品并查看详情和库存，计算运费，咨询退货政策与优惠券，查看或切换站点，以及投诉、纠纷时转人工。发送 `/help` 可查看各项能力的提问示例。

**快捷指令**：

| 指令 | 作用 |
|------|------|
| `/help` | 查看能力与指令 |
| `` /order <订单号> `` | 跳过意图识别，直接查订单 |
| `` /product <关键词> `` | 跳过意图识别，直接搜商品 |
| `/reset` | 重置当前飞书会话 |
会话按 `feishu_{chat_id}_{open_id}` 隔离，同一群里不同用户的上下文互不影响；重复的事件用 `event_id` 做幂等，不会被飞书重试重复处理。

**常见问题：飞书里发消息没有回复**

1. 运行 `scripts/start-feishu.bat status` 确认监听和队列 worker 都在运行；WebSocket 模式下两者缺一不可。
2. 查看 `storage/logs/agent-*.log` 中是否有 `Feishu WebSocket connected`；若出现 `feishu_websocket_process_failed`，按紧邻的 sidecar 日志排查。
3. 后台进程随终端关闭或关机退出后不会自动恢复，重新运行 `scripts/start-feishu.bat` 即可。

## 业务实战（Phase 7）

Phase 7 把前六个阶段的积木串成一个完整的跨境电商客服 Agent：路由、情绪安抚、转人工、真实站点数据、流式输出和飞书卡片共用同一套业务编排。

### 业务链路

```
用户消息
  -> ServiceDesk（业务编排入口）
       -> RouterAgent 一次结构化调用
            { agent, reason, sentiment, handoff }
       -> 情绪为 negative / angry：回答前自动补安抚语
       -> handoff=true：强制转人工，记录 agent_handoff 日志
       -> 按路由结果交给专职 Agent（售后 / 导购 / 数据分析 / 转人工）
            -> ReAct 循环 + 工具调用（Phase 0/5）
            -> 会话记忆 + 用户画像 + 上下文压缩（Phase 1/2）
```

入口覆盖：CLI（`--mode=router`）、Web SSE（`/agent`）、REST API（`/api/agent/chat`）、飞书群机器人。

### 五种典型问题

| 用户问题 | 预期路由 | 工具 |
|----------|----------|------|
| A1001 到哪了？ | customer_service | query_order → query_logistics |
| 有蓝牙耳机吗？ | product_advisor | search_product |
| 寄到美国 1.5 公斤运费多少？ | product_advisor | calculate_shipping |
| 电子品类退货政策是什么？ | customer_service | get_return_policy / search_knowledge |
| 我要投诉，转人工！ | human_handoff | 无（安抚 + 转接说明） |

关键路径的 tool_call 控制在 3 步以内；`LLM_MAX_STEPS` 仍是防死循环的保险丝。

### 输出格式约定

商品、订单等列表/表格中的编号统一使用数据自身的 `id` 字段（而不是 1、2、3 顺序序号）；模型回复与飞书商品卡片保持一致，方便用户按编号继续查询详情。

### 三个演示

```bash
# 1. CLI：观察路由、情绪、工具调用与 ReAct 过程
php artisan agent:chat --mode=router --stream

# 2. Web：流式对话 + 路由/情绪/工具调用可视化
php artisan serve
# 打开 http://localhost:8000/agent

# 3. 飞书：群里 @机器人 提问，商品/订单/运费以卡片回复
php artisan serve
php artisan queue:work
```

REST API 同步响应新增业务字段：

```json
{
  "session_id": "demo",
  "status": "completed",
  "agent": "customer_service",
  "sentiment": "neutral",
  "handoff": false,
  "answer": "..."
}
```

情绪判断与安抚语由 `ServiceDesk` 统一处理，各渠道行为一致；转人工目前记录 `agent_handoff` 日志，后续可平滑接入工单系统或人工坐席。

## 持续集成（CI）

> 完整部署与上线操作见 [部署手册](docs/deployment.md) 与 [上线检查清单](docs/launch-checklist.md)。

代码推送到 `main` 或发起 Pull Request 时，GitHub Actions 会自动运行 `.github/workflows/ci.yml`，任一环节失败即阻断合并（也可在 Actions 页面手动 `workflow_dispatch` 触发）。

工作流运行在 `ubuntu-latest`，依次执行：

1. **环境**：PHP 8.4（扩展 `pdo_sqlite mbstring xml curl zip bcmath`，Composer v2）+ Node 22
2. **依赖**：`composer install`（基于 `composer.lock`）、`npm ci`（基于 `package-lock.json`）
3. **应用初始化**：`cp .env.example .env` → `php artisan key:generate`
4. **前端构建**：`npm run build`
5. **代码风格**：`vendor/bin/pint --test`
6. **PHP 测试**：`php artisan test`
7. **飞书 sidecar 校验**：`node --check resources/js/feishu-websocket.mjs` + `node --test tests/Node/feishu-websocket.test.mjs`
8. **迁移冒烟**：在临时 sqlite 文件上执行 `migrate` → `migrate:rollback` → `migrate`，验证迁移可正向/反向执行
9. **启动冒烟**：`config:cache` / `route:cache` 成功后清理，验证生产缓存路径可用

> 设计要点：`phpunit.xml` 已强制 `DB_CONNECTION=sqlite` + `DB_DATABASE=:memory:` + `QUEUE_CONNECTION=sync`，飞书长连接测试指向 `127.0.0.1:1`（拒绝连接），因此整个 CI 不依赖任何外部真实服务或交互式输入。`FeishuListenProcessTest` 会启动真实 Node sidecar 子进程，故 `npm ci` 必须在 `php artisan test` 之前完成。

**提交前本地等价自检**（与 CI 一致）：

```bash
npm ci
npm run build
vendor/bin/pint --test
php artisan test
node --check resources/js/feishu-websocket.mjs
node --test tests/Node/feishu-websocket.test.mjs
```

## 部署上线

> 完整步骤见 [部署手册](docs/deployment.md)；上线动作、验证与回滚见 [上线检查清单](docs/launch-checklist.md)。

生产部署（Linux）参考清单：

1. **拉取代码**：`git pull origin main`
2. **PHP 依赖**：`composer install --no-dev --optimize-autoloader`
3. **前端构建**：`npm ci && npm run build`
4. **环境变量**：复制并编辑 `.env`，至少设置 `APP_ENV=production`、`APP_DEBUG=false`、`APP_URL`、数据库、`QUEUE_CONNECTION`、`CACHE_STORE`，以及 `LLM_*`、`STORE_*`、`FEISHU_*` 等业务凭证；执行 `php artisan key:generate`
5. **数据库迁移**：`php artisan migrate --force`
6. **加速缓存**：`php artisan config:cache && php artisan route:cache && php artisan view:cache`（修改 `.env` 后需 `php artisan config:clear` 再重新缓存）
7. **目录权限**：确保 `storage/` 与 `bootstrap/cache/` 可被 Web/PHP 进程写入
8. **常驻进程**：
   - 队列 worker：`php artisan queue:work`（建议用 supervisor/systemd 保活）
   - 若 `FEISHU_EVENT_MODE=websocket`：还需常驻 `php artisan feishu:listen`（同样建议 supervisor 保活）
9. **Web 服务器**：Nginx/Apache 根目录指向 `public/`

生产注意事项：

- `DB_QUEUE_RETRY_AFTER` 必须大于最长任务超时（`.env.example` 已设 `300` > Job 超时 `180`），避免任务被误判失败而重复执行。
- 队列连接用 `database` 时依赖 `jobs` 表（迁移已创建）；用 `redis` 时需配置 `REDIS_*`。
- 切勿把 `.env`、真实密钥或 `database/*.sqlite` 提交入库（已在 `.gitignore` 中忽略）。
- 自动部署（push 后 SSH 上线）当前为可选项，未内置；如需可按上述清单在 GitHub Actions 中新增 deploy 工作流并配置 SSH Secrets。

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
