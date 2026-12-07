# 上线检查清单与新功能审查测试流程

> 本文件规范生产上线动作与新功能交付前的审查/测试流程，确保每次上线稳定、可回溯、可回滚。部署细节见 [部署手册](deployment.md)。

## 一、上线前检查清单

> 每项确认后勾选；任一项不满足不得上线。

### 配置与凭证
- [ ] `.env` 存在且 `APP_ENV=production`、`APP_DEBUG=false`
- [ ] `APP_KEY` 非空（`php artisan key:generate` 已执行）
- [ ] `APP_URL` 为生产公网域名
- [ ] 数据库 `DB_*` 配置指向生产库，账号权限仅限所需库
- [ ] `LLM_API_KEY`、店铺凭证（`SHOPIFY_*` / `WOOCOMMERCE_*`）、飞书凭证（`FEISHU_APP_SECRET` 等）已填入且非占位符
- [ ] `.env` 未被提交入库（`git ls-files | grep .env` 为空）

### 数据与构建
- [ ] `php artisan migrate --force` 可在生产库成功执行（先在预发/备份上验证）
- [ ] 存在不可逆迁移时，已评估回滚方案并备份数据库
- [ ] `npm ci && npm run build` 成功，`public/build/manifest.json` 已生成
- [ ] `storage/` 与 `bootstrap/cache/` 目录对 Web/PHP 进程可写

### 进程
- [ ] 队列 worker `php artisan queue:work` 已配置 supervisor/systemd 保活
- [ ] 若 `FEISHU_EVENT_MODE=websocket`，`php artisan feishu:listen` 已配置保活；否则确认飞书后台为 Webhook 模式且回调地址可达
- [ ] `DB_QUEUE_RETRY_AFTER`（默认 300）> 最长任务超时（180）

### 安全
- [ ] Web 服务器根目录指向 `public/`，未暴露 `.env`、`storage/`
- [ ] 生产域名已配置 HTTPS
- [ ] 无真实密钥/密码出现在代码、文档或日志中

## 二、上线执行动作（有序执行）

1. [ ] **备份**：备份生产数据库与当前 `.env`（回滚基线）
2. [ ] **拉取代码**
   ```bash
   git pull origin main
   ```
3. [ ] **安装依赖**
   ```bash
   composer install --no-dev --optimize-autoloader --no-interaction
   npm ci
   ```
4. [ ] **前端构建**
   ```bash
   npm run build
   ```
5. [ ] **更新配置**：按需修改 `.env`（新增配置项需补入；不要覆盖已有生产值）
6. [ ] **执行迁移**
   ```bash
   php artisan migrate --force
   ```
7. [ ] **刷新缓存**
   ```bash
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
8. [ ] **重启常驻进程**
   ```bash
   php artisan queue:restart
   # WebSocket 模式下重启 feishu:listen 进程（由 supervisor 拉起）
   ```
9. [ ] **健康检查**：见第三节；全部通过后方可宣告上线完成

## 三、上线后验证

- [ ] **HTTP 健康**：访问 `https://<域名>/` 返回 200（页面正常渲染）
- [ ] **API 冒烟**：
  - `GET https://<域名>/api/agent/session/test` 返回合法 JSON（不存在则 404/空，不应 500）
  - `POST https://<域名>/api/agent/chat` 带 `{"message":"你好","session_id":"smoke"}` 返回 202 或 completed（需 LLM 凭证有效）
- [ ] **队列消费**：发起一次对话后，确认 `agent-*.log` 有处理记录、`jobs` 表无长期堆积
- [ ] **飞书连通**（如启用）：
  - Webhook 模式：飞书群 @机器人发消息，收到回复；`storage/logs` 无 `feishu_*` 错误
  - WebSocket 模式：日志出现 `Feishu WebSocket connected`，群内发消息有回复
- [ ] **错误日志**：`storage/logs/laravel.log` 与 `agent-*.log` 无新增 ERROR / 未捕获异常
- [ ] **前端资源**：页面 CSS/JS 正常加载（`public/build` 可访问）

## 四、回滚预案

按影响范围从小到大选择：

### 4.1 仅代码回滚（无破坏性迁移）
```bash
# 回到上一个稳定版本（替换为实际 tag/commit）
git reset --hard <last-stable-commit>
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart
```

### 4.2 迁移回滚
```bash
# 回滚上一批迁移（仅当迁移具备可逆 down() 时）
php artisan migrate:rollback --force
```
> ⚠️ 若本次迁移含不可逆操作（删表/删字段/数据销毁），**不可直接 rollback**，应从上线前数据库备份恢复。执行迁移前必须评估可逆性。

### 4.3 配置回滚
- 用备份的 `.env` 覆盖当前 `.env`，然后 `php artisan config:clear && php artisan config:cache`。

### 4.4 进程异常
- 队列 worker / 飞书监听退出：由 supervisor 自动拉起；手动重启对应进程。
- 持续异常时先 `php artisan down` 进入维护模式，排查后 `php artisan up`。

## 五、新功能审查与测试流程

> 每个新功能 / 修复在合并前必须走完以下流程，CI 是强制门禁。

### 5.1 完成定义（DoD）
功能视为完成，当且仅当：
- [ ] 功能代码实现完毕，且**每个类与关键公有方法有中文注释**（职责、参数、返回、失败语义）
- [ ] 有对应的自动化测试覆盖（Feature 或 Unit），且本地通过
- [ ] 文档已同步：涉及接口/配置/命令/行为变更时，更新 `README.md` 和/或 `docs/` 下对应文档
- [ ] `vendor/bin/pint --test` 通过（代码风格无问题）
- [ ] `php artisan test` 全绿，无跳过导致的覆盖缺失
- [ ] 如触及飞书 sidecar，`node --test tests/Node/feishu-websocket.test.mjs` 通过
- [ ] 如触及前端，`npm run build` 成功
- [ ] 无 `dd()`、`var_dump()`、硬编码密钥、`TODO` 遗留（除非在注释中显式标注为后续增强并说明原因）

### 5.2 代码审查要点
- **逻辑正确性**：边界条件、空值/异常分支、幂等性（飞书事件 `event_id` 幂等、工具重复调用）
- **安全**：无 SQL 注入（用 Eloquent/查询构造器参数绑定）、无明文密钥、Webhook 签名校验未被绕过、`APP_DEBUG` 生产关闭
- **并发与队列**：`DB_QUEUE_RETRY_AFTER` 与任务超时关系、队列任务失败重试策略
- **可维护性**：注释与代码一致、无死代码、命名清晰
- **一致性**：列表编号用数据真实 `id`（项目硬约束）、飞书双模式共存未被破坏
- **文档同步**：代码变更是否已反映到 README / docs

### 5.3 必须运行的测试命令
```bash
# 1. 代码风格
vendor/bin/pint --test

# 2. PHP 全量测试（Feature + Unit，使用 sqlite :memory: + queue=sync，无需外部服务）
php artisan test

# 3. 飞书 Node sidecar 测试（仅当触及飞书长连接相关代码时必跑）
node --test tests/Node/feishu-websocket.test.mjs

# 4. 前端构建（仅当触及前端资源时必跑）
npm run build
```

> 测试套件是 hermetic 的：`phpunit.xml` 强制 `DB_CONNECTION=sqlite` / `DB_DATABASE=:memory:` / `QUEUE_CONNECTION=sync`，飞书长连接测试指向 `127.0.0.1:1`（拒绝连接），不依赖任何外部真实服务。

### 5.4 覆盖要求
- 新增业务能力（新工具、新 Provider 方法、新路由、新 Job）必须有对应测试用例：
  - 工具：正常路径 + 参数缺失/非法的错误返回
  - Provider：API 调用成功与失败（HTTP fake）、缓存命中/未命中
  - 路由/控制器：请求成功 + 鉴权/参数校验失败
  - Job：入队与消费、失败重试语义
- 回归：修改现有逻辑时，确保原有相关测试仍通过；如改变行为，同步更新对应测试断言。

### 5.5 CI 门禁
- 推送到 `main` 或发起 PR 时，[`.github/workflows/ci.yml`](../.github/workflows/ci.yml) 自动运行上述全部校验。
- **CI 必须全绿方可合并**；红态禁止合并，修复后重新推送。
- CI 不依赖任何 Secret 或外部服务，本地能跑通则 CI 应能跑通。

### 5.6 交付检查（合并前最终确认）
- [ ] 本地按 5.3 全部命令跑通
- [ ] `git diff` / `git status` 仅含本次预期改动，无脏文件、无 `.env`、无密钥
- [ ] 文档已同步（5.1）
- [ ] 已在预发环境（如有）按本文件第二、三节完成一轮上线演练

## 六、一键建站与站点管理端到端验证

> 本节覆盖默认环境切换、一键建站、环境站点列表与按地址删除。删除会真实移除服务器站点、目录与数据库，**必须在可恢复的测试环境执行**。
> 参考基线：测试机 `192.168.161.242`，站点域名 `woo-bt.test`，面板 `https://woo-bt.test:33375/...`。

### 6.1 前置条件
- [ ] 已部署待上线代码，`php artisan migrate --force` 成功
- [ ] `default` 与 `environment-setup` 两类队列 worker 均已启动（`scripts/start-feishu.ps1` 或 supervisor）
- [ ] 飞书事件模式与后台一致（Webhook 或 WebSocket），群内机器人可正常回复
- [ ] 本机可访问 `http://woo-bt.test/`（DNS/hosts 已配置），`curl -I http://woo-bt.test/` 返回 200
- [ ] 模板站点可选：存在时 `/www/wwwroot/woo-bt.test/wp-config.php` 应可读、模板数据库可被 `mysqldump`；不存在时首次建站会从头安装 WordPress/WooCommerce，测试机需能访问 `cn.wordpress.org` 与 `downloads.wordpress.org`
- [ ] 准备一个待建站域名（如 `e2e-shop.test`）并解析到测试机；无 DNS 时在测试机与本机 hosts 中登记
- [ ] 目标域名在当前环境内未被任何站点配置使用
- [ ] 测试机 SSH 使用 `ENV_TEST_SSH_USER` 登录且 `sudo -n true` 成功（删除脚本依赖免密 sudo）
- [ ] 已为测试虚拟机创建快照（删除验证后用于恢复）
- [ ] 记录当前 `services.store.sites` 与 `storage/app/environment-setup/store-sites.php` 内容作为基线
- [ ] 测试站点无产品数据：`curl -s 'http://woo-bt.test/wp-json/wc/store/v1/products?per_page=1'` 返回 `[]`；若固定链接为默认结构导致该路径返回首页 HTML，校验回退路径 `curl -s 'http://woo-bt.test/?rest_route=/wc/store/v1/products&per_page=1'` 返回 `[]` 与响应头 `X-WP-Total: 0`（Agent 会自动回退，无需手工改固定链接）
- [ ] 出网代理 `STORE_HTTP_PROXY` 未启动时，删除前的商品校验会自动回退直连；仅当全部路径都不可达时才提示「无法确认」

### 6.2 环境查询与切换
1. [ ] 新会话发送 `查询当前环境`，预期提示「尚未设置默认建站环境」
2. [ ] 发送 `切换测试环境`，预期回复已切换；再发送 `查询当前环境`，预期返回「当前默认建站环境：测试环境」
3. [ ] 不再次切换，连续发送 `一键建站` 两次，预期两次都按测试环境建站（默认环境持续生效）
4. [ ] 发送 `切换正式环境` 后 `查询当前环境`，预期返回正式环境；再切回测试环境
5. [ ] 发送 `菜单`，预期出现「查询当前环境」「环境站点列表」「切换测试环境」「切换正式环境」「一键建站」入口

### 6.3 一键建站（测试环境）
1. [ ] 发送 `一键建站`，预期回复进度卡片且目标环境为测试环境
2. [ ] 环境健康时依次回复域名（如 `e2e-shop.test`，需已解析到测试机）、站点标识（如 `e2e-shop`）、展示名与模板站：
   - 展示名之后进入模板站选择，回复已有站点标识则使用该模板站，回复「默认」则按默认模板站处理
   - 模板站确定后立即回复「正在创建站点」，任务状态为 `provisioning`，不在 Webhook 线程执行创建
   - `environment-setup` 队列消费后回发创建结果，预期最终状态 `succeeded`
3. [ ] 默认模板站：发送 `设置模板站 e2e-shop`，预期回发已设为默认模板站；随后另建一个站点并在模板站步骤回复「默认」，服务器核验新站点从 `e2e-shop` 复制（`/www/wwwroot/.shopagent-site-template` 指向 `e2e-shop`）
4. [ ] 显式模板站：建站时在模板站步骤回复 `e2e-shop`，预期新站点从该站点复制；回复不存在的站点标识时停留在选择步骤并提示未找到
5. [ ] 服务器核验（SSH 登录测试机）：
   - `test -d /www/wwwroot/e2e-shop.test` 成功（站点目录已从模板复制）
   - `test -f /www/server/panel/vhost/nginx/e2e-shop.test.conf` 成功（Nginx 配置已生成）
   - `nginx -t` 通过，`systemctl is-active nginx` 为 `active`
   - 模板库已导入新库，`wp-config.php` 中 `DB_NAME`/`DB_USER` 指向新库
   - 站点后台管理员已按站点标识创建：浏览器打开 `http://e2e-shop.test/wp-admin`，使用用户名 `e2e-shop`、密码 `123123` 可登录，且该用户角色为管理员
   - `curl -I -H 'Host: e2e-shop.test' http://127.0.0.1/` 返回 200
6. [ ] 检查生成配置：`storage/app/environment-setup/store-sites.php` 包含 `e2e-shop`，`url` 为 `http://e2e-shop.test/`，`php artisan tinker --execute="dump(config('services.store.sites'));"` 可见该站点
7. [ ] 再次建站并回复**同一域名**，预期被拒绝并提示域名已被使用，不重复创建服务器站点
8. [ ] 使用已存在的站点标识建站，预期被拒绝并提示名称重复
9. [ ] 回复未解析到测试机的域名，预期被拒绝并提示修正 DNS
10. [ ] 临时移走模板站点目录、清除 `/www/wwwroot/.shopagent-site-template` 并改错 `ENV_TEST_SITE_TEMPLATE_PATH` 后建站，预期从头安装 WordPress/WooCommerce 成功，回发结果包含「设为模板站」，标记文件记录该站点；随后用另一域名再次建站，预期直接复制该模板，不再重复下载安装
11. [ ] 临时阻断测试机外网下载后，在无可用模板与模板标记的情况下建站，预期任务失败、回发从零安装失败原因且不写入站点配置；恢复网络与模板
12. [ ] 临时停用测试环境服务（或使用未搭建成功的正式环境）后建站，预期失败并提示先完成环境搭建，不产生站点配置

### 6.4 环境站点列表
1. [ ] 测试环境下发送 `环境站点列表`，预期列出 6.3 创建的站点及静态测试站点，包含名称、展示名、访问地址
2. [ ] 切换正式环境后发送 `环境站点列表`，预期只列人工配置站点，不包含测试生成站点、mock 站点与测试主机站点
3. [ ] 未设置默认环境时发送 `环境站点列表`，预期提示先切换环境

### 6.5 按访问地址或站点标识删除站点（破坏性，需快照）
> 删除前确认快照可用；建议记录站点域名、数据库名、Nginx 配置路径。删除指令支持 `删除站点 <访问地址>` 或 `删除站点 <站点标识>`；确认指令使用同一参数。删除脚本使用站点 `wp-config.php` 中的数据库账号复查产品数与删库，该账号需对本站点数据库具备查询与 DROP 权限；不要再假设 MySQL root 免密。

1. [ ] **有产品时拒绝**：在测试站点添加 1 个商品后发送 `删除站点 http://woo-bt.test/`，预期提示仍有产品数据；配置与服务器站点均未变化
2. [ ] **无法确认时拒绝**：临时让商品接口不可达（如改错端口/停 Nginx）后重试删除，预期提示无法确认并取消；恢复服务
3. [ ] **无产品时二次确认**：清空商品（含草稿、回收站）后发送删除指令，预期提示「已确认无产品数据」并给出 `确认删除站点 <地址>`，此时服务器站点仍在
4. [ ] 5 分钟内回复 `确认删除站点 <地址>`，预期立即回复「已开始删除」，`environment-setup` 队列消费后回发「已删除站点」
5. [ ] 服务器核验（SSH 登录测试机）：
   - `test ! -d /www/wwwroot/woo-bt.test` 成功（站点目录已删除）
   - `test ! -f /etc/nginx/sites-available/woo-bt.test.conf` 且 `test ! -f /www/server/panel/vhost/nginx/woo-bt.test.conf` 成功
   - `nginx -t` 通过，`systemctl is-active nginx` 为 `active`
   - 原站点数据库已不存在：使用删除前记录的站点数据库账号或具备权限的账号执行 `SHOW DATABASES LIKE '<原DB_NAME>';`，无结果
6. [ ] 配置核验：生成文件中该站点的全部同地址条目已移除；若仍有静态配置引用该地址，结果消息包含人工移除提示
7. [ ] 重复发送同一条 `确认删除站点 <地址>`，预期提示确认已过期，不重复删除
8. [ ] **失败保留配置**：在另一测试站点上临时撤销 SSH 免密 sudo（或改错 `ENV_TEST_SSH_PRIVATE_KEY_PATH`）后确认删除，预期回发失败原因，站点配置仍存在；恢复配置
9. [ ] 使用站点标识重复一次步骤 3–5（如 `删除站点 e2e-shop` → `确认删除站点 e2e-shop`），预期与按地址删除结果一致
10. [ ] 正式环境下删除站点，预期提示需在服务器面板手动删除，不做任何变更
11. [ ] 删除验证完成后从快照恢复测试虚拟机，再次执行 `curl -I http://woo-bt.test/` 确认环境可用

### 6.6 证据与收尾
- [ ] 保存关键飞书回复截图、`storage/logs/agent-*.log` 中删除任务记录
- [ ] `jobs` / `failed_jobs` 无与本流程相关的长期堆积或失败任务
- [ ] `storage/logs/laravel.log` 无新增未捕获异常
- [ ] 记录验证人、时间、环境版本（commit）、快照名称
- [ ] 确认测试产生的站点配置、测试商品与临时环境变量均已清理或恢复

> 注意：一键建站会从模板站点复制文件、创建独立数据库并生成 Nginx 配置，成功后域名可直接访问；建站时可选模板站，未选择时使用 `设置模板站 <站点标识>` 登记的默认模板站（未登记则用配置模板，仍无则从头安装并登记为模板站）。删除模板站会同时清除模板标记、下次建站重新创建模板。删除服务器站点后，如需继续使用该域名，必须重新建站或恢复快照。
