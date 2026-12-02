# Shop AI Agent — 上线就绪与 GitHub CI/CD 打通 实施计划

## Task 1: 新增 GitHub Actions CI 测试门禁工作流
- **Status**: `completed`
- **Completion Evidence**: 创建 `.github/workflows/ci.yml`；YAML 经解析合法（jobs=[test]，触发器含 push / pull_request / workflow_dispatch）。本地等价复现全绿：`npm ci`（108 包，0 漏洞，lock 同步）→ `npm run build` 成功 → `vendor/bin/pint --test` 122 文件干净 → `php artisan test` 121 passed/390 assertions（含真实 node 子进程测试，全新 node_modules 下通过）→ `node --test` 7/7 → 迁移冒烟 forward+rollback+re-apply 8 个迁移全部 DONE → `config:cache`/`route:cache` 启动冒烟通过。工作流无 `secrets.` 引用（无凭证依赖）；`npm ci` 位于 `php artisan test` 之前（TR-1.2）。TR-1.1/1.2/1.3/1.4/1.5 全部满足。
- **Priority**: high
- **Depends On**: None
- **Description**:
  - 在 `.github/workflows/ci.yml` 新建工作流，触发 `push`（含所有分支）与 `pull_request`。
  - job 运行于 `ubuntu-latest`：安装 PHP 8.4（含 pdo_sqlite、mbstring、xml、curl、zip、bcmath 扩展，coverage none）与 Node LTS；启用 Composer / npm 缓存。
  - 步骤顺序（关键：npm ci 必须在 PHP 测试之前）：
    1. `actions/checkout@v4`
    2. 安装 PHP + Composer（`shivammathur/setup-php@v2`，`tools: composer:v2`）
    3. 安装 Node（`actions/setup-node@v4`，`node-version: 20` 或 lts，`cache: npm`）
    4. `composer install --no-interaction --prefer-dist --optimize-autoloader`
    5. `cp .env.example .env` → `php artisan key:generate --ansi`
    6. `npm ci`
    7. `npm run build`（前端构建校验）
    8. `vendor/bin/pint --test`（代码风格门禁）
    9. `php artisan test`（PHP 全量测试，含真实 node 子进程测试）
    10. `node --check resources/js/feishu-websocket.mjs`（sidecar 语法）
    11. `node --test tests/Node/feishu-websocket.test.mjs`（sidecar 单元测试）
    12. 迁移冒烟：`php artisan migrate --force`（临时 sqlite 文件，`DB_CONNECTION=sqlite` 覆盖）后 `php artisan migrate:rollback`，证明迁移在干净库上可正向/反向执行
    13. 启动冒烟：`php artisan about` 证明应用在生成 key 后正常启动
  - 每步 `set -e` 语义（GitHub Actions 默认非零即停），任一步失败 job 失败。
  - 不使用任何 GitHub Secret（无凭证），不访问外网服务。
- **Acceptance Criteria Addressed**: AC-1, AC-2, AC-3, AC-7
- **Test Requirements**:
  - `rule` TR-1.1: `.github/workflows/ci.yml` 存在且 YAML 合法（用本地可用的 YAML 解析器校验，如 `python -c "import yaml,sys; yaml.safe_load(open(...))"`；无 python 则用 node 加载或人工结构核对）；`on` 含 `push` 与 `pull_request`。证据：解析无异常 + 文件内容。
  - `rule` TR-1.2: 工作流中 `npm ci` 步骤位于 `php artisan test` 步骤之前。证据：读取步骤顺序。
  - `rule` TR-1.3: 工作流包含命令 `vendor/bin/pint --test`、`php artisan test`、`node --check`、`node --test`、`npm run build`、`php artisan migrate`、`php artisan about`。证据：grep 工作流文件。
  - `rule` TR-1.4: 工作流未引用任何 `${{ secrets.* }}`（确保无凭证依赖）。证据：grep 无 `secrets.`。
  - `rubric` TR-1.5: 工作流质量（正确性/hermetic/顺序/失败即停/缓存）；scale 1-5；anchors 1=顺序错或依赖外网会误绿，3=能跑但缺缓存或冒烟，5=全部满足；threshold >= 4；evidence：工作流审读。
- **Notes**: PHP 版本选 8.4（满足 `composer.lock` 的 `platform.php: ^8.3`，稳定且 setup-php 缓存命中率高）；Node 选 20 LTS（sidecar 与 vite 均兼容）。

## Task 2: 文档同步 — README 增加 CI 与部署上线章节
- **Status**: `completed`
- **Completion Evidence**: README 顶部新增 CI 状态徽章（指向 `941xinye/shop_ai_agent` 的 ci.yml）；在 License 前新增「持续集成（CI）」章节（列出 ci.yml 9 个步骤、hermetic 设计要点、本地等价自检命令，与工作流完全一致）和「部署上线」章节（生产部署清单 + 注意事项，命令均与代码/框架一致：migrate/config:cache/route:cache/view:cache/queue:work/feishu:listen 均已本地验证可用）。核对文档引用的 `scripts/start-feishu.bat/.ps1`、`resources/js/feishu-websocket.mjs` 等路径均真实存在，无漂移。TR-2.1/2.2/2.3 满足。
- **Priority**: medium
- **Depends On**: Task 1（CI 章节需引用实际工作流）
- **Description**:
  - 在 `README.md` 顶部合适位置（License 之前）新增"持续集成（CI）"小节：说明 push/PR 自动触发的校验内容（Pint、PHP 测试、Node 测试、前端构建、迁移冒烟），以及本地等价复现命令。
  - 新增"部署上线"小节：给出与代码一致的生产上线清单 —— `.env` 配置、`php artisan key:generate`、`php artisan migrate --force`、`composer install --no-dev --optimize-autoloader`、`npm ci && npm run build`、`php artisan config:cache && route:cache && view:cache`、启动队列 worker（`php artisan queue:work`）、飞书 WebSocket 模式需额外常驻 `php artisan feishu:listen`、建议用 supervisor/systemd 保活。
  - 核对 README 与店铺文档中所有命令、端点、配置项是否仍与代码一致，修正发现的漂移（不新增未实现的能力描述）。
- **Acceptance Criteria Addressed**: AC-6, AC-5（文档部分）, FR-5
- **Test Requirements**:
  - `rule` TR-2.1: README 含"持续集成（CI）"章节，列出的校验项与 Task 1 工作流一致。证据：grep README。
  - `rule` TR-2.2: README 含"部署上线"清单，且其中每个命令（migrate/config:cache/route:cache/queue:work/feishu:listen）在代码/框架中真实存在。证据：命令在 artisan 中可用 + route 存在。
  - `rubric` TR-2.3: 文档与代码一致性；scale 1-5；threshold >= 4；evidence：审读核对。
- **Notes**: 遵循项目约定"改动完成后需同步更新对应文档"。不创建新的文档文件，仅编辑现有 README（`.claude` 规则：仅在被要求时创建新文档文件）。

## Task 3: 生产就绪性加固与全量回归验证
- **Status**: `completed`
- **Completion Evidence**: 最终全量回归全绿 —— `vendor/bin/pint --test` 122 文件 PASS；`node --check` exit 0；`node --test` 7 pass / 0 fail；`php artisan test` 121 passed (390 assertions)。迁移冒烟（forward→rollback→re-apply 8 迁移）与启动冒烟（config:cache/route:cache/view:cache）均通过（见 Task 1 证据）。安全核查：`git ls-files` 无 `.env`、`git check-ignore -v .env` 确认被 `.gitignore:3` 忽略；`database/*.sqlite` 未跟踪；`git status --short` 仅含预期改动（M README.md、?? .github/、?? .trae/specs/），无密钥/脏文件。TR-3.1/3.2/3.3/3.4/3.5 全部满足。
- **Priority**: high
- **Depends On**: Task 1, Task 2
- **Description**:
  - 在 Task 1、2 完成后，运行全量本地等价 CI 命令，确认无回归：`vendor/bin/pint --test`、`php artisan test`、`node --check`、`node --test`、`npm run build`、`php artisan migrate --force`（sqlite）、`php artisan config:cache && route:cache && route:list`、`php artisan about`，最后 `config:clear && route:clear`。
  - 核查无密钥泄露：`git grep` 确认 `.env` 未被跟踪、工作树干净；确认无硬编码的真实 token/secret/密码。
  - 若 Pint 因本次改动报告格式问题，运行 `vendor/bin/pint --dirty` 修复并重跑。
  - 若发现任何真实缺陷（测试失败、缓存启动失败、文档漂移），就地修复并补充/更新对应测试，保持无回归。
- **Acceptance Criteria Addressed**: AC-2, AC-4, AC-5, NFR-2
- **Test Requirements**:
  - `rule` TR-3.1: 改动后 `php artisan test` 输出 "Tests: 121 passed (或更多) ..." 且无失败；`node --test` 7 pass 0 fail。证据：命令输出。
  - `rule` TR-3.2: `vendor/bin/pint --test` 全部通过（无文件需修复）。证据：命令输出。
  - `rule` TR-3.3: `php artisan config:cache`、`route:cache` 成功，`route:list --except-vendor` 应用路由全部注册；`php artisan about` 正常退出；清理缓存成功。证据：命令输出。
  - `rule` TR-3.4: `git ls-files | grep -E '(^|/)\.env$'` 无结果（.env 未入库）；`git status --short` 干净（或仅含本次预期改动）。证据：命令输出。
  - `rule` TR-3.5: 迁移冒烟 `php artisan migrate --force`（sqlite 文件）成功执行所有 5 个项目迁移，无错误。证据：命令输出。

## Task 4: （条件性）自动部署 CD 工作流
- **Status**: `cancelled`
- **Priority**: low
- **Depends On**: OQ-1 用户确认
- **Cancellation Reason**: 用户在 OQ-1 中选择"仅 CI 测试门禁"，不新增自动部署工作流；生产部署走 README 中的手动上线清单。
- **Cancellation Approved By**: 用户对 AskUserQuestion "CI/CD 范围" 的回答 = "仅 CI 测试门禁（推荐）"（2026-12-02）。
- **Description**:
  - 仅当用户在 Open Question OQ-1 中确认需要自动部署、并提供目标主机/部署路径/Secret 名称后执行。
  - 新增 `.github/workflows/deploy.yml`：`workflow_dispatch` 手动触发（默认）+ 可选 push 到 main 触发；通过 SSH 执行部署脚本（git pull、composer install、migrate、cache、重启队列/飞书进程）。Secret 全部从 GitHub Secrets 读取，不在仓库或日志中明文出现。
  - 若用户不确认，则本任务取消（Cancelled），并在 README 部署章节注明自动部署为后续可选。
- **Acceptance Criteria Addressed**: AC-8（CD 可选项）
- **Test Requirements**:
  - `rule` TR-4.1: 若创建，deploy.yml 不包含明文主机/密钥，全部引用 `${{ secrets.* }}`，且 `on` 至少含 `workflow_dispatch`。证据：审读。
  - `rubric` TR-4.2: 部署步骤顺序与 README 上线清单一致；threshold >= 4；evidence：审读。
- **Notes**: 受 experience 教训：不得在文档/工作流中输出明文生产口令；部署目标细节由用户提供，不臆造。
