# 部署手册

> 本文件是 Shop AI Agent 部署的权威操作手册。README 中的「部署上线」与「持续集成」为摘要，详细步骤以本文件为准。
> 店铺（Shopify / WooCommerce）的凭证申请、API Scopes、Webhook 配置详见 [独立站接入配置文档](store-integration-setup.md)。

## 1. 环境要求

| 组件 | 版本要求 | 说明 |
|------|----------|------|
| PHP | `^8.3`（推荐 8.4 / 8.5） | 需扩展：`pdo_mysql` 或 `pdo_sqlite`、`mbstring`、`xml`、`curl`、`zip`、`bcmath` |
| Composer | 2.x | 基于 `composer.lock` 安装 |
| Node.js | 20+（推荐 22 LTS） | 用于前端构建与飞书 WebSocket sidecar（`@larksuiteoapi/node-sdk`） |
| npm | 随 Node | 基于 `package-lock.json` 安装（`npm ci`） |
| 数据库 | MySQL 5.7+/8.0（生产）或 SQLite（开发/CI） | 队列与缓存默认也落库，需 `jobs`、`cache` 表（迁移已包含） |
| 可选：Redis | 6+ | 仅当 `QUEUE_CONNECTION=redis` 或 `CACHE_STORE=redis` 时需要 |

## 2. 安装依赖

```bash
# PHP 依赖（生产加 --no-dev）
composer install --no-interaction --prefer-dist --optimize-autoloader

# Node 依赖（严格按 package-lock.json）
npm ci
```

## 3. 配置 `.env`

复制模板并按需修改：

```bash
cp .env.example .env
php artisan key:generate
```

### 3.1 应用基础

| 键 | 示例值 | 说明 |
|----|--------|------|
| `APP_NAME` | `Shop AI Agent` | 应用名称 |
| `APP_ENV` | `production` | 生产环境必须设为 `production` |
| `APP_KEY` | （由 `key:generate` 生成） | 应用加密密钥，生产务必设置且不泄露 |
| `APP_DEBUG` | `false` | 生产必须关闭，避免暴露堆栈 |
| `APP_URL` | `https://your-domain.com` | 应用公网地址，影响生成的 URL |

### 3.2 数据库

| 键 | 示例值 | 说明 |
|----|--------|------|
| `DB_CONNECTION` | `mysql` | 生产用 `mysql`；开发/CI 可用 `sqlite` |
| `DB_HOST` | `127.0.0.1` | 数据库主机 |
| `DB_PORT` | `3306` | 端口 |
| `DB_DATABASE` | `shop_ai_agent` | 库名 |
| `DB_USERNAME` | `root` | 账号 |
| `DB_PASSWORD` | `（占位）` | 密码 |

> SQLite 开发模式：`DB_CONNECTION=sqlite` 且 `DB_DATABASE` 指向文件（如 `database/database.sqlite`），该文件已被 `.gitignore` 忽略，需在本地/服务器手动创建。

### 3.3 会话 / 队列 / 缓存

| 键 | 示例值 | 说明 |
|----|--------|------|
| `SESSION_DRIVER` | `database` | 会话驱动 |
| `QUEUE_CONNECTION` | `database` | 队列连接；`database` 依赖 `jobs` 表（迁移已创建），`redis` 需配置 `REDIS_*` |
| `DB_QUEUE_RETRY_AFTER` | `300` | **必须大于最长任务超时**（`AgentChatJob` 为 180s），否则超时任务会被其他 worker 重复执行 |
| `CACHE_STORE` | `database` | 缓存驱动；`database` 依赖 `cache` 表（迁移已创建） |

### 3.4 LLM（模型调用）

| 键 | 示例值 | 说明 |
|----|--------|------|
| `LLM_BASE_URL` | `https://api.deepseek.com/v1` | 兼容 OpenAI 协议的模型网关地址 |
| `LLM_API_KEY` | `（占位）` | API 密钥 |
| `LLM_MODEL` | `deepseek-chat` | 模型名 |

> 监控日志见 `storage/logs/agent-*.log`（LLM 耗时、tokens、失败信息）。

### 3.5 店铺接入（多站点）

| 键 | 示例值 | 说明 |
|----|--------|------|
| `STORE_DEFAULT` | `default` | 默认选中站点（对应 `config/services.php` 中 `store.sites` 的 `name`）；留空则首次使用需手动选 |
| `STORE_CACHE_ENABLED` | `true` | 站点 Provider 分层 TTL 缓存开关 |
| `STORE_HTTP_PROXY` | `（可选，如 http://127.0.0.1:8800）` | 出网代理；直连店铺域名被重置（cURL error 35/56）时启用 |
| `SHOPIFY_*` / `WOOCOMMERCE_*` | 见 `.env.example` 内分站点注释 | 每个站点的域名、凭证、Webhook Secret；详见 [独立站接入配置文档](store-integration-setup.md) |

> Shopify 自 2026-01 起不再发放永久 token，推荐用 Client Credentials（`SHOPIFY_<SITE>_CLIENT_ID` / `CLIENT_SECRET`，token 24h 自动刷新），`access_token` 留空。

### 3.6 飞书助手

| 键 | 示例值 | 说明 |
|----|--------|------|
| `FEISHU_EVENT_MODE` | `webhook` 或 `websocket` | 订阅方式，二选一，默认 `webhook` |
| `FEISHU_APP_ID` | `cli_xxx` | 开放平台 → 凭证与基础信息 |
| `FEISHU_APP_SECRET` | `（占位）` | 应用密钥 |
| `FEISHU_VERIFICATION_TOKEN` | `（占位）` | 事件订阅校验 Token |
| `FEISHU_ENCRYPT_KEY` | （不加密留空） | 事件加密 Key |
| `FEISHU_WS_NODE_BINARY` | `node` | WebSocket 模式用的 Node 可执行文件，不在 PATH 时填绝对路径 |
| `FEISHU_WS_READY_TIMEOUT_MS` | `15000` | 长连接未就绪超时（毫秒），超时 sidecar 退出 |
| `FEISHU_TIMEOUT` | `10` | 飞书 API 请求超时（秒） |

> Webhook 模式：事件回调 `https://<域名>/webhook/feishu`，卡片回调 `https://<域名>/webhook/feishu/card`。
> WebSocket 模式：上述两地址返回 404；飞书后台「事件配置」「回调配置」均选长连接，并订阅 `im.message.receive_v1` 与 `card.action.trigger`。

## 4. 本地开发启动

```bash
# 1. 初始化（首次）
cp .env.example .env
php artisan key:generate
php artisan migrate

# 2. 启动 Web 服务
php artisan serve

# 3. 启动队列 worker（模型调用在队列中执行，必须运行）
php artisan queue:work

# 4. 飞书 WebSocket 模式额外需要（先 npm ci 安装官方 Node SDK）
php artisan feishu:listen
```

Windows 下飞书服务可一键启停：`scripts/start-feishu.bat`（`start` / `status` / `stop`）。

打开 `http://localhost:8000/agent` 可进行流式对话；REST API 见 README「Agent API（Phase 4）」。

## 5. 生产部署步骤

按顺序执行（亦可作为上线动作，与 [上线检查清单](launch-checklist.md) 配合使用）：

1. **拉取代码**
   ```bash
   git pull origin main
   ```
2. **安装 PHP 依赖**（生产不安装 dev 依赖）
   ```bash
   composer install --no-dev --optimize-autoloader --no-interaction
   ```
3. **安装前端依赖并构建**
   ```bash
   npm ci
   npm run build
   ```
4. **配置环境变量**：编辑 `.env`（见第 3 节），确保 `APP_ENV=production`、`APP_DEBUG=false`、`APP_KEY` 已生成、各业务凭证已填入。
5. **数据库迁移**
   ```bash
   php artisan migrate --force
   ```
6. **生成加速缓存**
   ```bash
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
   > 修改 `.env` 后必须先 `php artisan config:clear` 再重新 `config:cache`，否则旧值会被缓存。
7. **目录权限**：确保 Web/PHP 进程对 `storage/` 与 `bootstrap/cache/` 有读写权限。
8. **Web 服务器**：Nginx/Apache 根目录指向 `public/`，配置 `try_files` 回退到 `index.php`。

## 6. 常驻进程

生产环境以下进程需常驻，建议用 supervisor / systemd 保活：

| 进程 | 启动命令 | 何时需要 |
|------|----------|----------|
| 队列 worker | `php artisan queue:work` | **始终需要**（Agent 对话、飞书消息均在队列执行） |
| 内容任务 worker | `php artisan queue:work --queue=team --timeout=180 --sleep=1` | 默认 `TEAM_QUEUE=team`，建议保活两个独立进程让 VOC 和商品查询并行。只开默认队列不会消费 team。不要使用 `--stop-when-empty`，规划结束前队列可能暂时为空 |
| Laravel 调度器 | 每分钟调用 `php artisan schedule:run`，或保活单个 `php artisan schedule:work` | 内容任务和飞书通知补派依赖调度器。用 `php artisan schedule:list` 确认已登记 `team:recover`，并检查系统调度日志确认实际执行 |
| 飞书长连接监听 | `php artisan feishu:listen` | 仅当 `FEISHU_EVENT_MODE=websocket` |

> 队列 worker 代码变更后需重启（`php artisan queue:restart` 会通知 worker 在完成当前任务后退出，由 supervisor 拉起新版）。

## 7. 持续集成（CI）

代码推送到 `main` 或发起 PR 时，GitHub Actions 自动运行 [`.github/workflows/ci.yml`](../.github/workflows/ci.yml)：Pint 风格检查 → PHP 测试 → Node sidecar 测试 → 前端构建 → 迁移冒烟 → 启动冒烟。任一步失败即阻断。本地等价自检命令见 README「持续集成（CI）」。

## 8. 安全注意事项

- **绝不**把 `.env`、真实密钥、`database/*.sqlite` 提交入库（已在 `.gitignore` 中忽略）。
- 生产 `APP_DEBUG` 必须为 `false`。
- 飞书 / 店铺 / LLM 凭证仅存于服务器 `.env` 或密钥管理，不写入代码与文档。
- 飞书 Webhook 模式需校验 `verification_token` 与（如启用）解密 `encrypt_key`；店铺 Webhook 需校验各自的共享 Secret（代码已实现）。
