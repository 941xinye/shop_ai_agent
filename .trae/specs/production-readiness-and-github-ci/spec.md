# Shop AI Agent — 上线就绪与 GitHub CI/CD 打通 需求文档

## Overview
- **Summary**：逐步审查 Shop AI Agent 已实现功能与对应文档，补齐文档承诺但缺失的部分，修复发现的问题，确保应用可稳定上线，并在 GitHub 上跑通 CI/CD 流水线。
- **Purpose**：当前仓库功能完整、测试本地全绿，但**没有任何 GitHub Actions 工作流**，push/PR 不会触发任何校验，无法证明"可上线"。本次交付补上 CI 门禁、核对并同步文档、加固生产就绪性。
- **Target Users**：项目维护者（开发者本人，作者 聂志达）以及评审合并的协作者。

## Goals
- 新增一个在 push / pull_request 时自动运行的 GitHub Actions CI 工作流，完整复现本地绿色基线（PHP 测试 + Pint + Node sidecar 测试 + 前端构建 + 迁移冒烟），任一环节失败即非零退出。
- 核对 README、`docs/store-integration-setup.md`、飞书实施报告与实际代码的一致性，补齐真实存在的缺口。
- 确认生产启动路径（配置/路由缓存、队列 worker、飞书长连接进程）可稳定运行，并在文档中给出可执行的上线清单。
- 不引入回归：改动后全量测试仍通过。

## Non-Goals
- 不新增文档未承诺的产品功能（例如店铺事件→飞书群主动推送，除非用户在 Open Question 中明确要求）。
- 不代用户配置生产服务器、SSH 密钥或真实第三方凭证（属用户运维职责）。
- 不改变 Agent 的业务行为、路由策略或工具语义。
- 不修改已有测试的断言语义（除非发现真实缺陷）。

## Background & Context（已核实的证据）
- **本地基线（2026-12-02 实测，全部通过）**：
  - `php artisan test --compact` → 121 项通过（390 断言），约 22.75s。
  - `node --test tests/Node/feishu-websocket.test.mjs` → 7 项通过。
  - `vendor/bin/pint --test` → 122 文件全部通过。
  - `npm run build` → 成功生成 `public/build/manifest.json` 等产物。
  - `php artisan config:cache && php artisan route:cache` → 成功；`route:list` 应用路由全部注册。
- **头号缺口**：仓库根目录无 `.github/`（Glob 检索 `.github/**/*` 无结果），即没有 CI/CD。
- **一处薄实现**：`app/Services/AgentNotificationService.php` 的 `routeToChannels()` 仅写日志，`order_received` 分支留有 `// Phase 6 TODO: 调用 FeishuBot::replyCard`（L64）。但类注释已自承"目前是薄实现"，README 与店铺文档均未明确承诺"新订单主动推送到飞书群"，因此**不是文档缺失项**，列为可选增强（见 Open Question）。
- **配置完备性**：`app/` 与 `routes/` 无直接 `env()` 调用，全部走 `config()`；`config/services.php`、`config/agent.php` 引用的环境变量均在 `.env.example` 中有对应条目。无密钥泄露：`.env` 已被 `.gitignore` 忽略，`database/database.sqlite` 被 `database/.gitignore`（`*.sqlite*`）忽略。
- **CI 安全性**：`phpunit.xml` 强制 `DB_CONNECTION=sqlite` + `DB_DATABASE=:memory:` + `QUEUE_CONNECTION=sync`，测试不依赖 MySQL/Redis/外网；`FeishuListenProcessTest` 的真实 node 子进程测试指向 `127.0.0.1:1`（拒绝连接），不访问真实飞书。但该测试需要 `node_modules` 已安装（sidecar 导入 `@larksuiteoapi/node-sdk`），故 CI 中 `npm ci` 必须早于 PHP 测试。
- **平台约束**：`composer.lock` 的 `platform.php` 为 `^8.3`，CI 可用 PHP 8.4（满足约束、稳定、缓存命中率高）。
- **部署目标未知**：项目记忆与文档中均未记录目标服务器地址/SSH 信息，故自动部署（CD）范围需用户确认（见 Open Question）。

## Functional Requirements
- **FR-1**：存在 `.github/workflows/ci.yml`，在 push（含 main）和 pull_request 时触发；YAML 语法合法；任一校验步骤失败则工作流失败（非零退出）。
- **FR-2**：CI 在 `ubuntu-latest` 上依次完成：检出代码 → 安装 PHP 8.4 + 扩展 → 安装 Node（LTS）→ `composer install`（基于锁文件，不升级）→ `npm ci`（基于锁文件）→ 拷贝 `.env.example` 为 `.env` 并 `php artisan key:generate` → 运行 Pint → 运行 PHP 测试 → 运行 Node 语法检查与测试 → 前端构建 → 迁移冒烟。
- **FR-3**：CI 执行的命令集合必须能复现本地绿色基线：`vendor/bin/pint --test`、`php artisan test`、`node --check resources/js/feishu-websocket.mjs`、`node --test tests/Node/feishu-websocket.test.mjs`、`npm run build`，外加 `php artisan migrate --force`（sqlite 文件）迁移冒烟与 `php artisan about` 启动冒烟。
- **FR-4**：`npm ci`（安装 node_modules）在 PHP 测试步骤之前完成，保证真实 node 子进程测试可用。
- **FR-5**：README 新增"持续集成（CI）"与"部署上线"章节，内容与代码一致（缓存命令、队列 worker、飞书监听进程、迁移命令）。
- **FR-6**：改动后已有测试套件无回归（121 PHP + 7 Node 仍全绿，Pint 仍干净）。

## Non-Functional Requirements
- **NFR-1（Hermetic）**：CI 不访问任何外部真实服务（LLM / Shopify / WooCommerce / 飞书云端），不依赖交互式输入，不依赖 Windows 专属路径或脚本。
- **NFR-2（Secrets）**：CI 不使用、不打印任何真实凭证；仓库不含已提交的密钥。
- **NFR-3（速度）**：启用 Composer 与 npm 缓存，单轮 CI 期望在数分钟内完成。
- **NFR-4（可维护）**：工作流结构清晰、步骤命名可读，遵循 GitHub Actions 通用约定，便于后续扩展（如加部署 job）。

## Constraints
- **Technical**：PHP `^8.3`（CI 用 8.4）、Node LTS、Composer v2、PHPUnit 12、Vite 8。不得修改 `composer.json`/`package.json` 的依赖（无批准）。
- **Business**：飞书 Webhook 与 WebSocket 双模式必须共存，不得删除任一模态（项目硬约束）。返回数据编号必须用真实 ID（项目硬约束）。
- **Dependencies**：`composer.lock`、`package-lock.json` 已存在并已提交，CI 基于锁文件安装。

## Assumptions
- 本地绿色基线在干净 ubuntu runner 上可复现（测试本身设计为 hermetic）。
- 用户希望至少先打通 CI（测试门禁）；是否需要自动部署（CD）由 Open Question 确认。
- 生产部署目标环境为 Linux（与 CI 一致），Windows `.bat` 脚本仅用于本地开发。

## Acceptance Criteria

### AC-1: CI 工作流存在且触发正确
- **Type**: `rule`
- **Given**: 仓库根目录下
- **When**: 检查 `.github/workflows/ci.yml`
- **Then**: 文件存在，`on` 包含 `push` 与 `pull_request`，YAML 可被解析
- **Pass Condition**: 文件存在且 YAML 合法、触发器含 push + pull_request
- **Evidence**: 读取文件内容 + YAML 解析校验

### AC-2: CI 复现绿色基线且失败即中断
- **Type**: `rule`
- **Given**: 一个干净的 ubuntu 环境（CI 本地等价复现）
- **When**: 顺序执行 CI 中的命令（pint、php test、node --test、npm build、migrate 冒烟、about 冒烟）
- **Then**: 每条命令退出码为 0
- **Pass Condition**: 所有命令本地复现均通过；CI 工作流中任一命令失败会使 job 失败
- **Evidence**: 本地命令输出（121 pass / 7 pass / pint PASS / build 成功 / migrate 无错 / about 正常）

### AC-3: npm ci 先于 PHP 测试
- **Type**: `rule`
- **Given**: CI 工作流步骤定义
- **When**: 检查 job 的步骤顺序
- **Then**: `npm ci` 步骤在 `php artisan test` 步骤之前
- **Pass Condition**: 步骤顺序满足依赖
- **Evidence**: 工作流文件步骤顺序

### AC-4: 无测试回归
- **Type**: `rule`
- **Given**: 本次所有改动完成后
- **When**: 重新运行 `php artisan test` 与 `node --test`
- **Then**: PHP 测试数 ≥ 121 且全部通过，Node 测试 7/7 通过
- **Pass Condition**: 全绿、无跳过导致的覆盖缺失
- **Evidence**: 命令输出

### AC-5: 生产启动路径干净
- **Type**: `rule`
- **Given**: 改动完成后
- **When**: 执行 `php artisan config:cache`、`php artisan route:cache`，再 `php artisan route:list --except-vendor`
- **Then**: 缓存生成成功，应用路由全部注册，无异常；随后清缓存不报错
- **Pass Condition**: 命令成功且路由齐全
- **Evidence**: 命令输出

### AC-6: 文档与代码一致性
- **Type**: `rubric`
- **Dimension**: README/店铺文档 所述功能、端点、配置、命令与实际代码的一致程度
- **Scale**: 1-5
- **Anchors**: 1 = 多处漂移/失效链接/不存在的命令；3 = 基本对齐，存在 1-2 处过时引用；5 = 完全一致，含 CI 与部署清单且可直接照做
- **Pass Threshold**: >= 4
- **Evidence**: 文档审读 + 关键端点/命令在代码中存在性核对

### AC-7: CI 工作流质量
- **Type**: `rubric`
- **Dimension**: 工作流的正确性、hermetic 性、步骤顺序、失败即停、缓存与可维护性
- **Scale**: 1-5
- **Anchors**: 1 = 顺序错误/依赖外部服务/会误绿；3 = 能跑通但缺少缓存或冒烟；5 = 顺序正确、全 hermetic、含缓存与启动/迁移冒烟、失败即停
- **Pass Threshold**: >= 4
- **Evidence**: 工作流文件审读 + 本地等价命令复现

## Open Questions
- [ ] **OQ-1（部署 CD）**：是否需要新增自动部署工作流（例如 push 到 main 后通过 SSH 部署到目标服务器）？若需要，请提供：目标主机、部署路径、要使用的 GitHub Secret 名称（SSH 私钥等）。若暂不需要，本次只交付 CI + 文档化的手动上线清单。
- [ ] **OQ-2（店铺事件→飞书推送）**：是否要把 `AgentNotificationService` 的薄实现补全为"新订单/订单更新/库存变更主动推送飞书群卡片"？该功能需要新增目标 chat_id 配置，且会改变当前行为。默认：保持现状（仅日志），列为后续增强。
