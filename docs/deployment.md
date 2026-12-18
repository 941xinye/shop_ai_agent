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
| `FEISHU_OPS_CHAT_ID` | 空 | 队列运维群的 `oc_` ID。留空时仅记录巡检日志，不使用店铺通知群 |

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

### 4.1 Windows 内容任务与本机验收站

`start` 启动飞书监听、默认队列、建站队列、仿站队列和一个内容队列消费者。重复运行会跳过已运行的服务。`start` 也启动调度器，使用外部调度时不要叠加此启动器。退出 `watch` 后再执行 `stop`，避免进程被重新拉起。启动器不注册系统开机任务。

在项目根目录运行以下命令。更换配置前先确认队列空闲，停止旧服务后再改配置。若使用配置缓存，改完执行 `php artisan config:clear`。

```powershell
scripts\start-feishu.bat start
scripts\start-feishu.bat status
php artisan team:check
```

- `start` 和 `status` 检查进程、配置修改时间及内容服务。返回非零时看第一条错误，已启动的进程可能仍在运行。单独执行 `team:check` 只做数据库、队列配置及站点只读检查，不检查 PID，不发消息或写商品。未配置 WordPress 时跳过站点检查。权限检查只核对审批名单配置及 WordPress 当前账号的 `edit_posts` 能力，实际写入仍须真人审批。
- 本机已配置 `APP_ENV=local` 和 `TEAM_P01_DIR`。该目录是当前用户的 `%LOCALAPPDATA%\ShopAgent\p01`，在 .env 中使用实际绝对路径。其他机器默认不启用。复用时须另行准备可信的独立 WordPress/WooCommerce SQLite 副本，含 `wordpress/wp-content/db.php`、`db.sqlite`、已发布商品 `TEST`、`cert.pem` 和 `key.pem`。副本与密钥不进入 Git。
- 在本地 .env 配置测试站的 `TEAM_P01_KEY`、`TEAM_P01_SECRET`、`TEAM_P01_APPROVER`（飞书应用内 open_id），以及 `TEAM_WP_STORE=p01`、`TEAM_WP_USER`、`TEAM_WP_APP_PASSWORD`。停用时先停止服务，再清空本组配置。不要使用正式站凭据。
- 验收站仅监听回环地址。PHP 在 19942 提供受限路由，Node 在 19943 终止 HTTPS。排障查看 `storage/logs/p01-web.log`、`p01-tls.log` 和 `team-worker.err.log`。只为该站信任指定证书。当前证书于 2027-12-17 到期，届时停止服务，换用包含 `IP:127.0.0.1` 的新证书和匹配私钥，再启动并检查状态。不要关闭 TLS 校验。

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
| 队列 worker | `php artisan queue:work database --queue=default --timeout=180` | Agent 对话、飞书消息等，保留期 300 秒 |
| 环境搭建 | `php artisan queue:work environment --queue=environment-setup --timeout=7200 --tries=1` | 独立进程，`ENVIRONMENT_QUEUE_RETRY_AFTER=7500` |
| 仿站 | `php artisan queue:work site_clone --queue=site-clone --timeout=3600 --tries=1` | 独立进程，`SITE_CLONE_QUEUE_RETRY_AFTER=5400`，抓取任务自身限制 1800 秒 |
| 内容任务 worker | `php artisan queue:work --queue=team --timeout=180 --sleep=1` | 默认 `TEAM_QUEUE=team`，建议保活两个独立进程让 VOC 和商品查询并行。只开默认队列不会消费 team。不要使用 `--stop-when-empty`，规划结束前队列可能暂时为空 |
| Laravel 调度器 | 每分钟调用 `php artisan schedule:run`，或保活单个 `php artisan schedule:work` | 内容任务和飞书通知补派依赖调度器。用 `php artisan schedule:list` 确认已登记 `team:recover`，并检查系统调度日志确认实际执行 |
| 飞书长连接监听 | `php artisan feishu:listen` | 仅当 `FEISHU_EVENT_MODE=websocket` |

> 队列 worker 代码变更后需重启（`php artisan queue:restart` 会通知 worker 在完成当前任务后退出，由 supervisor 拉起新版）。

### 6.1 保活与上线验收

本方案按四条数据库队列部署。发布前执行迁移创建 `queue_worker_leases` 表，各进程必须共享应用数据库、缓存和缓存前缀，推荐 `CACHE_STORE=database`。若修改 `DB_QUEUE` 或 `TEAM_QUEUE`，同步修改启动参数。避免混用连接消费同一队列。Redis 等驱动需要另配监控，本检查会报告配置不支持。

先执行迁移增加 `process_identity` 字段，再更新并重启 worker。升级前先让旧任务执行完毕，旧记录缺少身份信息会报告失联。Linux 通过 `/proc` 读取系统启动 ID 和进程启动时钟，Windows 通过 PowerShell 读取进程启动时间，防止 PID 重用误判。巡检账号需能读取 worker 的进程信息。多机或容器部署时，每个 PID 命名空间应有唯一的主机名。在调度器看不到进程的每台 worker 主机或容器内，每分钟执行一次 `php artisan ops:queue-health --pulse`，只刷新本机存活记录。远端记录 120 秒未刷新即视为失联。

- Linux 生产环境确认 CLI PHP 启用 PCNTL。按实际路径和用户调整 [Supervisor 模板](../deploy/supervisor/shop.conf)，安装到 Supervisor 的配置目录，执行 `supervisorctl reread`、`supervisorctl update`、`supervisorctl status`。已有 cron 或多机部署时只保留一个调度器。飞书长连接按需另行启动。
- Windows 开发机运行 `scripts\start-feishu.bat watch`，保持窗口打开，先运行健康检查，正常时每轮间隔 30 秒并补拉缺失进程。探测异常时暂停新进程启动，按 30、60、120 秒退避，恢复可读后重置间隔，不启动飞书监听。脚本按项目 artisan 绝对路径识别进程，升级前先停用旧版脚本和手工启动的相对路径 worker。不要同时运行多个 watch 或外部调度器。停止时先用 Ctrl+C 退出巡检，确认任务结束后再执行 `scripts\start-feishu.bat stop`，该命令也会停止飞书。Windows 无 PCNTL 时无法强制中断挂起的 PHP 任务。
- 发布时刷新配置和事件缓存，重启 worker。用 `php artisan schedule:list` 核对分钟任务。等待一个调度周期后运行 `php artisan ops:queue-health`，正常退出码为 0，异常为 1。独立监控每分钟运行此命令，不加 `--monitor`，这样调度器停摆也能被发现。`/up` 仅用于应用启动探测。

### 6.2 告警与超时处置

调度器每分钟运行 `ops:queue-health --monitor`。首次发现异常时记录 `Queue health degraded`，故障集合变化时立即更新，同一组持续故障每 15 分钟提醒一次。全部恢复后记录 `Queue health recovered`。监控模式在投递前两次失败登记重试后仍返回 0，同一消息连续失败 3 次、探测或存储失败时返回 1。无参数检查只读取指标和健康状态。

| 故障码 | 排查与处置 |
| --- | --- |
| `scheduler_missing` / `worker_missing` | 调度器 180 秒或空闲 worker 120 秒未更新心跳，检查进程、共享缓存、事件注册和队列名。只检查每条队列有无消费者，副本数量由进程管理器检查。 |
| `backlog` | 已到期且未领取的任务数达到 `QUEUE_BACKLOG_LIMIT`（默认 20），或最老任务等待达到 `QUEUE_BACKLOG_WAIT`（默认 600 秒）。检查下游延迟与消费者容量。 |
| `unsafe_retry_after` / `queue_name_collision` | 保留期必须严格大于对应超时，四条队列名须不同。修正后刷新配置并重启。 |
| `reservation_timeout` | 任务领取超过 10 秒后，找不到存活记录、进程已退出、远端心跳过期或已超过执行期限。先检查进程及远端操作结果，再决定是否重试。 |
| `probe_failed` | 检查迁移、共享数据库、缓存以及系统进程查询权限。 |

每次领取独立记录主机、PID 和执行期限。优先采用任务超时，未声明时采用常驻 worker 的超时。检查允许额外 30 秒收尾，最长不超过保留期。任务结束或抛出异常后清理记录，定时巡检清除残留。进程仍在但任务卡住时依赖执行期限判定。

独立任务超时直接进入失败处理。进程被强杀时，Laravel 在保留期到期后由存活 worker 再次领取，单次尝试限制使其进入失败回调并记录到 `failed_jobs`，不会再次运行任务主体。检查 `php artisan queue:failed`、业务状态、凭证和远端资源，核实后从业务入口重试。不要批量重放建站或删除任务。健康检查本身不会释放或删除任务。

### 6.3 飞书运维群

1. 将飞书应用机器人加入专用运维群，确保应用具有主动发送消息的权限。在部署环境设置 `FEISHU_APP_ID`、`FEISHU_APP_SECRET` 和 `FEISHU_OPS_CHAT_ID`，刷新配置缓存。生产与测试使用独立缓存前缀。实际群 ID 和密钥只存放在运行环境。
2. 需要群内验收时运行 `php artisan ops:queue-alert-test --send`。该命令会立即发送两张标有「演练」的卡片，先告警再恢复，不触发真实故障，不改变告警状态。若第一张未收到消息 ID，命令停止并返回 1。去掉 `--send` 只显示用法。
3. 将下列命令加入调度器以外的系统 crontab，按实际目录和 PHP 路径调整。Windows 可用任务计划程序按分钟执行同一 Artisan 命令。该检查不会写入调度器心跳，调度器停摆后仍能通知运维群。无需额外启动一份 Laravel 调度器。

```cron
* * * * * cd /srv/shop && /usr/bin/php artisan ops:queue-health --notify >> storage/logs/queue-watchdog.log 2>&1
```

`--notify` 保留健康检查退出码，发现故障返回 1。它和 `--monitor` 共用锁及告警状态。两者均直接调用飞书 API，无需业务 worker 或飞书长连接。每次发送必须收到非空 `message_id` 才算确认。查看以下日志排障。

| 日志 | 处理 |
| --- | --- |
| `Queue Feishu delivery confirmed` | 已收到接口回执。可用 `uuid`、`message_id`、`recovery` 和 `drill` 区分告警、恢复与演练。回执不表示群成员已读。 |
| `Queue Feishu delivery deferred` | 检查机器人群成员资格、发送权限及网络。后续巡检按 1、2、4、8、15 分钟间隔重试，之后每 15 分钟重试，复用同一 UUID。恢复消息也可重试。故障已消失时改发恢复摘要，停止补发旧告警。 |
| `Queue health alert processing failed` | 检查专用缓存的权限、容量及锁。主机或磁盘整体失效时需由外部系统监控命令退出码和巡检日志。 |

告警锁、重试状态与运维飞书令牌使用 `QUEUE_ALERT_STORE=queue_alerts`，默认保存在 `storage/framework/queue-alerts`。该目录包含敏感信息，限制为服务用户访问，发布时保留。调度器和独立探针应使用同一存储。跨主机运行两种探针时，应将此配置切换为独立于业务数据库、支持原子锁的共享缓存。业务数据库不可用时，独立探针仍可发送 `probe_failed`。不要依赖 Laravel 内部调度器单独覆盖数据库故障。

`php artisan ops:queue-health --delivery` 只读投递状态，不访问业务队列或发消息。`idle` 表示没有待发消息，不能证明飞书可达。`confirmed` 表示当前告警已收到回执。其余状态退出码为 1，包括未配置、配置异常、存储故障、待重试（`pending`）和连续失败（`failing`）。重试信息包含消息类型、尝试次数和下次重试的 Unix 时间戳。连续失败 3 次起写入 critical 日志。投递状态不加入待发告警集合，避免递归触发。

### 6.4 ShopAgent-BtTest 常驻实例

测试机采用 [systemd 服务模板](../deploy/systemd/shop-p2@.service) 和 [独立巡检定时器](../deploy/systemd/shop-p2-watchdog.timer)。它与上文的 Supervisor、cron 方案二选一。实例以 `deploy` 用户运行，应用目录为 `/home/deploy/.local/share/shop-agent-p2`。所有管理命令均使用该目录下的 `bin/php`。系统默认的宝塔 PHP 版本不满足本项目锁定依赖要求。

本实例只承载测试虚拟机的四条数据库队列、调度器和运维告警。数据保存在独立的 `database/queue.sqlite`，不消费 Windows 工作区或线上店铺的队列。数据库使用 `DB_SQLITE_BUSY_TIMEOUT=10000`、`DB_SQLITE_JOURNAL_MODE=WAL` 和 `DB_SQLITE_SYNCHRONOUS=NORMAL`。若需要备份，使用 SQLite 在线备份机制，避免直接复制写入中的主文件。

```bash
cd /home/deploy/.local/share/shop-agent-p2
systemctl list-units 'shop-p2*' --all --no-pager
systemctl list-timers shop-p2-watchdog.timer --no-pager
bin/php artisan ops:queue-health
sudo journalctl -u shop-p2-watchdog.service -u shop-p2@scheduler.service -n 40 --no-pager
grep -h 'Queue health\|Queue Feishu' storage/logs/laravel-*.log | tail -20
```

实例名为 `default`、`team-1`、`team-2`、`environment`、`clone` 和 `scheduler`。进程退出后 systemd 每隔 10 秒重试，不因连续崩溃触发启动次数上限。手动执行 `systemctl stop` 会停用该实例直至再次启动。独立巡检在定时器启动 150 秒后首次触发，后续每分钟运行。故障时 `--notify` 的退出码 1 会令当轮 oneshot 显示失败，应结合定时器和下一轮检查结果判断是否已恢复。

宿主机经 Hyper-V 内部交换机 `ShopAgent-Mgmt`（`192.168.161.241/28`）连接测试机 eth1（`192.168.161.242/28`）。SSH 与 `woo-bt.test` 均使用该固定地址。eth0 使用 Default Switch 的 DHCP 提供默认路由。管理网卡不配网关。更换网卡或重建虚拟机后应核对接口名、主机密钥和宿主机路由。

发布时保留 `.env`、`database/queue.sqlite` 及其附属文件、`storage` 和 `bin/php`。更新代码及依赖后执行迁移、`bin/php artisan event:cache` 和 `bin/php artisan queue:restart`。修改常驻调度器环境后，执行 `sudo systemctl restart shop-p2@scheduler.service`。更新单元文件时需将 `deploy/systemd/shop-p2*` 安装到 `/etc/systemd/system/` 并运行 `sudo systemctl daemon-reload`。确保 Linux 上的 `deploy/systemd/run.sh` 使用 LF 换行。

故障联动演练可临时设置 `FEISHU_OPS_DRILL=true`。该开关只给实际巡检结果添加演练标记，仍会向配置的群发送消息。先确认没有待处理故障，约定演练窗口与兜底恢复时间。恢复通知收到回执后立即关闭开关，并刷新配置及常驻进程。日常使用保持 `false`。

## 7. 持续集成（CI）

代码推送到 `main` 或发起 PR 时，GitHub Actions 自动运行 [`.github/workflows/ci.yml`](../.github/workflows/ci.yml)：Pint 风格检查 → PHP 测试 → Node sidecar 测试 → 前端构建 → 迁移冒烟 → 启动冒烟。任一步失败即阻断。本地等价自检命令见 README「持续集成（CI）」。

## 8. 安全注意事项

- **绝不**把 `.env`、真实密钥、`database/*.sqlite` 提交入库（已在 `.gitignore` 中忽略）。
- 生产 `APP_DEBUG` 必须为 `false`。
- 飞书 / 店铺 / LLM 凭证仅存于服务器 `.env` 或密钥管理，不写入代码与文档。
- 飞书 Webhook 模式需校验 `verification_token` 与（如启用）解密 `encrypt_key`；店铺 Webhook 需校验各自的共享 Secret（代码已实现）。
