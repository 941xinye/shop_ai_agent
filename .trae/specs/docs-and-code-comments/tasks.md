# Shop AI Agent — 交付文档整理与全功能代码注释 实施计划

## Task 1: 新增权威部署文档 docs/deployment.md
- **Status**: `completed`
- **Completion Evidence**: 新建 `docs/deployment.md`，含环境要求/安装依赖/.env 分组配置清单（应用/数据库/会话队列缓存/LLM/店铺/飞书，全部键来自 .env.example 并用占位符）/本地启动/生产部署/常驻进程/CI/安全注意事项。引用的 artisan 命令（migrate/config:cache/route:cache/view:cache/queue:work/feishu:listen/key:generate/about/serve）经 `php artisan list` 核实存在。TR-1.1/1.2 满足；TR-1.3 待独立复核。
- **Priority**: high
- **Depends On**: None
- **Description**:
  - 新建 `docs/deployment.md`，作为部署唯一权威手册，内容必须基于 `.env.example`、`config/`、实际 artisan 命令的事实，不编造。
  - 章节：① 环境要求（PHP ^8.3 / Node 20+ / Composer 2 / 数据库 MySQL 或 SQLite）② 安装依赖（composer install / npm ci）③ 配置项分组清单（应用/数据库/会话/队列缓存/LLM/店铺/飞书），每个键给占位符值与说明、标注来源 `.env.example` ④ 本地开发启动（serve / queue:work / feishu:listen）⑤ 生产部署步骤（migrate --force / config:cache / route:cache / view:cache / 权限）⑥ 常驻进程（队列 worker、飞书 WebSocket 长连接，建议 supervisor 保活）⑦ CI 说明（链接到 ci.yml）。
  - 所有域名/密钥/主机用占位符，标注配置位置（`.env` 键名）。不出现本机绝对路径与真实凭证。
- **Acceptance Criteria Addressed**: AC-1, AC-8
- **Test Requirements**:
  - `rule` TR-1.1: `docs/deployment.md` 存在；文档中出现的每个 `.env` 键名均能在 `.env.example` 中找到对应条目。证据：grep 核对。
  - `rule` TR-1.2: 文档引用的每个 artisan 命令真实存在（`php artisan list` 可查到，如 migrate/config:cache/route:cache/view:cache/queue:work/feishu:listen）。证据：命令核对。
  - `rubric` TR-1.3: 文档准确性与可操作性；scale 1-5；anchors 1=编造/冲突，3=基本完整但缺占位符或步骤不可执行，5=完全基于事实、占位符规范、步骤可照做；threshold >= 4；evidence：独立审读。
- **Notes**: 用户明确要求文档，允许新建该 `.md` 文件。

## Task 2: 新增上线检查与新功能审查测试流程文档 docs/launch-checklist.md
- **Status**: `completed`
- **Completion Evidence**: 新建 `docs/launch-checklist.md`，含五部分：上线前检查清单（配置/数据/进程/安全）、有序上线执行动作（9 步带命令）、上线后验证、回滚预案（代码/迁移/配置/进程）、新功能审查与测试流程（DoD/代码审查要点/必跑测试命令/覆盖要求/CI 门禁/交付检查）。命令均为项目真实可用，无臆造组件。TR-2.1/2.2 满足；TR-2.3 待独立复核。
- **Priority**: high
- **Depends On**: None
- **Description**:
  - 新建 `docs/launch-checklist.md`，覆盖五部分：
    1. **上线前检查清单**：配置（APP_ENV/APP_DEBUG/APP_URL/密钥非空）、迁移、前端构建、目录权限（storage/bootstrap/cache）、队列与飞书进程、凭证不入库。
    2. **有序上线执行动作**：编号步骤、每步可勾选、含命令（git pull → composer install --no-dev → npm ci && npm run build → 配置 .env → key:generate → migrate --force → 缓存 → 重启队列/飞书进程 → 健康检查）。
    3. **上线后验证**：HTTP 健康、关键接口 smoke（参考 tests）、队列消费正常、飞书模式连通、日志无 ERROR。
    4. **回滚预案**：代码回退（git reset/checkout）、迁移回退（migrate:rollback，注意不可逆迁移需提前评估）、进程重启、配置回退。
    5. **新功能审查与测试流程**：定义 DoD（功能完成的判据）、代码审查要点（逻辑/安全/注释/文档同步）、必须运行的测试命令（pint --test / php artisan test / node --test / npm run build）、覆盖要求（新功能必须有对应 Feature/Unit 测试）、CI 门禁（push/PR 必须绿）、文档同步检查（README/docs 随代码更新）。
- **Acceptance Criteria Addressed**: AC-2, AC-8
- **Test Requirements**:
  - `rule` TR-2.1: `docs/launch-checklist.md` 存在且含五部分（检查清单/执行动作/上线后验证/回滚/新功能审查测试流程）。证据：读取文档。
  - `rule` TR-2.2: 执行动作中的命令均为项目真实可用命令；无项目未采用的组件。证据：核对。
  - `rubric` TR-2.3: 流程可执行性与完整性；scale 1-5；threshold >= 4；evidence：独立审读。

## Task 3: README 与新文档交叉链接，消除漂移
- **Status**: `completed`
- **Completion Evidence**: README「持续集成（CI）」与「部署上线」章节各新增指向 docs/deployment.md 与 docs/launch-checklist.md 的链接；README 保留摘要、详细文档为权威来源，无矛盾命令/配置。TR-3.1 满足。
- **Priority**: medium
- **Depends On**: Task 1, Task 2
- **Description**:
  - 在 README 的「持续集成（CI）」与「部署上线」章节顶部加链接指向 `docs/deployment.md` 与 `docs/launch-checklist.md`（"详细操作见 …"），保持 README 为摘要、详细文档为权威来源。
  - 核对 README 与新文档无矛盾命令/配置。
- **Acceptance Criteria Addressed**: AC-3
- **Test Requirements**:
  - `rule` TR-3.1: README 含指向 `docs/deployment.md` 与 `docs/launch-checklist.md` 的链接；两文档与 README 无冲突内容。证据：读取核对。

## Task 4: 注释批次 1 — Tool 层与上下文压缩（14 文件，委托 Edit-only）
- **Status**: `completed`
- **Completion Evidence**: 子代理改动 13 个文件（ContextAwareToolInterface 已有充分注释跳过），全部 php -l 通过；git diff 自查仅新增注释行（删除列全 0）。TR-4.1/4.2 满足。
- **Priority**: high
- **Depends On**: None
- **Description**:
  - 委托一个独立子代理为以下文件增量补充中文 PHPDoc 注释（**仅用 Edit，禁止 Write 覆写；不改任何可执行逻辑、控制流、变量名、签名**）：
    - `app/Agent/Tools/ToolInterface.php`、`ContextAwareToolInterface.php`、`QueryOrderTool.php`、`SearchProductTool.php`、`GetProductDetailsTool.php`、`CheckInventoryTool.php`、`CalculateShippingTool.php`、`QueryLogisticsTool.php`、`GetReturnPolicyTool.php`、`SearchKnowledgeTool.php`、`ApplyCouponTool.php`、`ListStoresTool.php`、`SwitchStoreTool.php`、`app/Agent/ContextCompressor.php`
  - 要求：每个接口/类加类级文档块说明职责；每个公有方法加 `@param`/`@return` 或中文说明；非显然分支（如缺上下文、未选中站点返回错误提示）加行内注释。注释须与代码实际行为一致，不臆造。
- **Acceptance Criteria Addressed**: AC-4, AC-5, AC-6, AC-7
- **Test Requirements**:
  - `rule` TR-4.1: 该批次 14 个文件均 docs≥1（扫描验证），原 docs=0 文件 docs 提升。证据：扫描输出。
  - `rule` TR-4.2: 该批次 `git diff` 仅新增注释行/文档块，无可执行逻辑行变更。证据：diff 审计。
- **Notes**: 子代理契约必须明确"Read 全文 → Edit 增量插入 → 禁 Write → 不改逻辑 → 不确定处只写中性职责描述"。

## Task 5: 注释批次 2 — 入口层（Console 命令 + HTTP 控制器，8 文件，委托 Edit-only）
- **Status**: `completed`
- **Completion Evidence**: 子代理改动全部 8 个文件，php -l 全通过；git diff --stat 8 files changed +116/-2，唯一 2 行删除为 Api\AgentChatController 原注释文本微调（非代码），无可执行逻辑变更。TR-5.1/5.2 满足。
- **Priority**: high
- **Depends On**: None
- **Description**:
  - 委托独立子代理（与 Task 4 并行，文件不重叠）为以下文件增量补充注释，规则同 Task 4：
    - `app/Console/Commands/AgentChat.php`、`FeishuListen.php`、`FeishuWebSocketWorker.php`
    - `app/Http/Controllers/Controller.php`、`AgentChatController.php`、`WebhookController.php`、`app/Http/Controllers/Api/AgentChatController.php`、`app/Http/Controllers/Webhook/FeishuWebhookController.php`
- **Acceptance Criteria Addressed**: AC-4, AC-5, AC-6, AC-7
- **Test Requirements**:
  - `rule` TR-5.1: 该批次 8 个文件均 docs≥1，原 docs=0/1 文件提升。证据：扫描输出。
  - `rule` TR-5.2: 该批次 diff 仅新增注释，无逻辑变更。证据：diff 审计。

## Task 6: 注释批次 3 — 数据/任务/服务层（11 文件，委托 Edit-only）
- **Status**: `completed`
- **Completion Evidence**: 子代理改动 10 个文件（AgentNotificationService 已有充分注释跳过），php -l 全通过，git diff --check 无空白错误，无可执行逻辑变更。TR-6.1/6.2 满足。
- **Priority**: high
- **Depends On**: None
- **Description**:
  - 委托独立子代理（与 Task 4/5 并行，文件不重叠）为以下文件增量补充注释，规则同 Task 4：
    - `app/Models/User.php`、`AgentSession.php`、`AgentMessage.php`、`ToolCallLog.php`、`StoreWebhookLog.php`
    - `app/Jobs/AgentChatJob.php`、`StoreWebhookJob.php`、`FeishuMessageJob.php`
    - `app/Services/AgentNotificationService.php`、`app/Agent/ToolCallLogger.php`、`app/Agent/Integrations/FeishuWebSocketResponder.php`
- **Acceptance Criteria Addressed**: AC-4, AC-5, AC-6, AC-7
- **Test Requirements**:
  - `rule` TR-6.1: 该批次 11 个文件均 docs≥1，原 docs=0/1 文件提升。证据：扫描输出。
  - `rule` TR-6.2: 该批次 diff 仅新增注释，无逻辑变更。证据：diff 审计。

## Task 7: 核心引擎复核补充 + 飞书 Node sidecar 注释（本人执行）
- **Status**: `completed`
- **Completion Evidence**: 为 docs=1 的 4 个核心文件补方法级注释：CustomerServiceAgent（构造器）、CacheStoreProvider（构造器+key+7 个公有方法，各标注对应 TTL 与缓存旁路语义）、FeishuWebSocketHandler（类职责+构造器）、FeishuWebSocketSupervisor（类职责+常量+构造器+run/safeRoute/route/trackCompletedMessages/logOutput）。为 resources/js/feishu-websocket.mjs 补文件头与 createBridge/createHandlers/FeishuWSClient/handleEventData/createLogger/startSidecar 的 JSDoc。php -l 与 node --check 全通过。原 docs=1 的其余 3 个文件（Controller/AgentMessage/ToolCallLog）已有类注释与字段行内注释，且无自定义公有方法需注释，保持现状。TR-7.1/7.2 满足。
- **Priority**: medium
- **Depends On**: Task 4, Task 5, Task 6（等委托批次完成后统一核对风格/无遗漏）
- **Description**:
  - 为以下 docs=1 的核心文件补充方法级注释（它们是引擎关键，需本人把控准确性）：`app/Agent/CustomerServiceAgent.php`、`app/Agent/Integrations/CacheStoreProvider.php`、`FeishuWebSocketHandler.php`、`FeishuWebSocketSupervisor.php`。
  - 抽查 Tier C/D（docs≥2）文件注释充分性：`StoreWebhookHandler`、`SessionManager`、`ToolRegistry`、`FeishuEventDecryptor`、`WebhookVerifier`、`AppServiceProvider`，以及 docs≥4 的核心文件（`LLMClient`、`ReactAgent`、`RouterAgent`、`ShopifyProvider`、`FeishuBot` 等）——仅在明显缺失处补注释，不做大面积改动。
  - 核查并补充 `resources/js/feishu-websocket.mjs`（飞书 Node sidecar，功能代码）的文件头与关键函数注释（沿用其现有 JSDoc 风格）。
- **Acceptance Criteria Addressed**: AC-4, AC-5, AC-7
- **Test Requirements**:
  - `rule` TR-7.1: 上述 4 个 docs=1 核心文件方法注释补齐；sidecar 文件具备文件头与关键函数注释。证据：审读。
  - `rule` TR-7.2: 本任务 diff 仅新增注释，无逻辑变更。证据：diff 审计。

## Task 8: 全量验证（Pint + 测试 + diff 审计 + 注释扫描）
- **Status**: `completed`
- **Completion Evidence**: ① 注释密度重扫：app/ 60 个 PHP 文件 docs≥1，docs=0 清零。② 严格逻辑审计（token_get_all 去注释+空白后与 HEAD 逐 token 比较）：35 个改动 PHP 文件全部 SAME，零可执行逻辑变更。③ vendor/bin/pint --test：122 文件 PASS（子代理注释引入的 20 处风格问题已用 pint 自动修复，修复仅格式化）。④ php artisan test：121 passed / 390 assertions，零回归。⑤ node --test：7 pass 0 fail。⑥ npm run build 成功，public/build/manifest.json 生成。TR-8.1~8.4 全部满足。
- **Priority**: high
- **Depends On**: Task 1~7 全部完成
- **Description**:
  - 运行最终验证：① 重新扫描 `app/` 注释密度，确认 60/60 文件 docs≥1 ② `git diff` 审计，确认无任何可执行逻辑行变更（仅注释/文档块新增 + 文档文件新增）③ `vendor/bin/pint --test` 全绿 ④ `php artisan test` ≥121 通过 ⑤ `node --test tests/Node/feishu-websocket.test.mjs` 7/7 ⑥ `npm run build` 仍成功。
  - 任一失败则回到对应任务修复，不得带病收口。
- **Acceptance Criteria Addressed**: AC-4, AC-6, AC-7（部分）
- **Test Requirements**:
  - `rule` TR-8.1: 扫描显示 app/ 60 个 PHP 文件 docs≥1。证据：扫描输出。
  - `rule` TR-8.2: `vendor/bin/pint --test` 通过（无文件需修复）。证据：命令输出。
  - `rule` TR-8.3: `php artisan test` ≥121 passed，0 失败；`node --test` 7 pass 0 fail。证据：命令输出。
  - `rule` TR-8.4: `git diff --stat` 与抽样 `git diff` 确认无可执行逻辑变更（仅注释/文档块/新文档）。证据：diff 审计。
