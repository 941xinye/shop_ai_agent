# Shop AI Agent — 交付文档整理与全功能代码注释 需求文档

## Overview
- **Summary**：整理最终的使用部署文档与上线检查文档，规范上线动作与新功能的审查测试流程；并为项目所有功能代码补充正确、详细的注释。
- **Purpose**：让项目具备可直接照做的部署/上线操作手册与可复用的新功能审查测试流程，同时让功能代码对维护者可读、可追溯，降低上线与迭代风险。
- **Target Users**：项目维护者（开发者本人，作者 聂志达）、部署/运维执行人、后续参与迭代的协作者与代码评审者。

## Goals
- 产出一份权威、详尽、与代码一致的**部署文档**（环境要求、安装、配置项清单、本地开发、生产部署、CI）。
- 产出一份**上线检查文档**：上线前检查清单、有序的上线执行动作、上线后验证、回滚预案，以及一套规范的**新功能审查与测试流程**（DoD、测试命令、CI 门禁、文档同步）。
- 为 `app/` 下全部功能 PHP 代码（及飞书 Node sidecar）补充正确、详细的注释：每个类/接口有职责说明，关键/公有方法有参数与返回说明，非显然逻辑有行内注释（含失败语义与关键取舍）。
- 注释过程**不改变任何业务逻辑**，改动后 Pint 与全量测试仍全绿。

## Non-Goals
- 不新增、不修改任何业务功能、接口、路由、配置项或数据库结构。
- 不为测试文件（tests/）补充注释（测试用例自描述，不在本次范围）。
- 不重构、不搬移逻辑、不改变量/方法签名；注释只做"增量添加"。
- 不配置真实生产服务器、不填入任何真实凭证/域名/密钥（文档中一律用占位符并标注配置位置）。
- 不臆造项目未采用的组件或命令（文档只写代码中真实存在的内容）。

## Background & Context（已核实证据）
- 仓库现状（2026-12-02 实测基线，全绿）：`php artisan test` 121 项 / 390 断言；`node --test tests/Node/feishu-websocket.test.mjs` 7/7；`vendor/bin/pint --test` 122 文件干净；`npm run build` 成功；`config:cache`/`route:cache`/`view:cache` 启动正常。
- 现有文档：`README.md`（已含部署与 CI 摘要章节，上次交付新增）、`docs/store-integration-setup.md`（店铺接入）、`.trae/documents/feishu-*.md`（飞书实施报告）。**缺少**一份权威的总部署手册与一份上线/审查流程文档。
- 注释扫描结果（`app/` 下 60 个 PHP 文件，统计 `/**` 文档块数量）：
  - **docs=0（19 个，零文档块）**：`ContextCompressor`、`FeishuWebSocketResponder`、全部 10 个 `app/Agent/Tools/*`、`FeishuListen`、`FeishuWebSocketWorker`、基类 `Controller`、`AgentMessage`/`AgentSession`/`ToolCallLog` 三个 Model。
  - **docs=1（12 个，仅 1 个文档块，多为只有类注释、方法未注释）**：`CustomerServiceAgent`、`CacheStoreProvider`、`FeishuWebSocketHandler`、`FeishuWebSocketSupervisor`、`ListStoresTool`、`SwitchStoreTool`、`AgentChat` 命令、`AgentChatController`(Web)、`WebhookController`、`AgentChatJob`、`StoreWebhookLog`、`User`。
  - docs=2~3（11 个，中度）：`StoreWebhookHandler`、`ContextAwareToolInterface`、`StoreWebhookJob`、`FeishuEventDecryptor`、`WebhookVerifier`、`SessionManager`、`ToolCallLogger`、`ToolRegistry`、`Api/AgentChatController`、`FeishuMessageJob`、`AppServiceProvider`、`AgentNotificationService`。
  - docs=4+（18 个，已较充分）：核心引擎与大 Provider，如 `LLMClient`、`ReactAgent`、`RouterAgent`、`ShopifyProvider`、`FeishuBot` 等，做轻量复核。
- 经验教训（必须遵守）：① 注释任务**只能用局部 Edit 插入，禁止整文件 Write 覆写**（避免引入 bug）；② 注释要落在关键函数/分支旁，说明字段口径、失败语义、关键取舍；③ 文档必须基于代码/`.env.example` 事实，不编造字段或组件，敏感/环境值用占位符。
- 项目硬约束：飞书 Webhook/WebSocket 双模式共存；返回列表编号用数据真实 ID；文档与代码必须同步（项目记忆约定）。

## Functional Requirements
- **FR-1**：新增 `docs/deployment.md`，作为权威部署手册，内容基于 `.env.example` 与实际 artisan 命令，覆盖：环境要求（PHP/Node/Composer 版本）、依赖安装、`.env` 关键配置项分组说明（应用/数据库/队列缓存/LLM/店铺/飞书，均用占位符）、本地开发启动、生产部署步骤、常驻进程（队列 worker + 飞书长连接）、CI 说明。README 对应章节改为摘要并链接到该文档，避免双份漂移。
- **FR-2**：新增 `docs/launch-checklist.md`，覆盖：上线前检查清单（配置/迁移/构建/权限/进程/密钥）、有序的上线执行动作（每步可勾选、含命令）、上线后验证项、回滚预案（代码/数据库/进程回退）、以及"新功能审查与测试流程"（定义 DoD、代码审查要点、必须的测试命令与覆盖要求、CI 门禁、文档同步检查）。
- **FR-3**：`app/` 下全部 60 个 PHP 文件均至少具备类/接口级文档块；关键与公有方法具备参数/返回说明；非显然逻辑具备行内注释。`resources/js/feishu-websocket.mjs`（飞书 Node sidecar，功能代码）一并核查注释充分性。
- **FR-4**：注释增量不得改变可执行逻辑：`git diff` 中非注释的可执行行无变化（允许纯注释行新增与必要的空白）；`vendor/bin/pint --test` 与全量测试（PHP 121+ / Node 7）在改动后仍通过。

## Non-Functional Requirements
- **NFR-1（注释准确性）**：注释必须与代码实际行为一致，不得臆造未实现的行为；不确定处只写中性的职责描述，不写具体断言。
- **NFR-2（注释风格一致）**：沿用项目现有中文 PHPDoc 风格（`/** ... */`），与 `ShopifyProvider`/`FeishuBot` 等已有注释文件保持一致。
- **NFR-3（文档可迁移性）**：文档中所有域名、密钥、token、主机、路径用占位符，并标注其配置位置（`.env` 键名或配置文件）；不出现本机绝对路径与真实凭证。
- **NFR-4（不回归）**：任何注释/文档改动不得破坏现有测试与 Pint 规范。

## Constraints
- **Technical**：PHP `^8.3`、PHPUnit 12、Pint；注释为 PHPDoc；仅用 Edit 工具增量插入，禁用 Write 覆写已有文件（新建文档文件除外，因用户明确要求文档）。
- **Business**：飞书双模式共存、编号用真实 ID 等硬约束不得因注释或文档而破坏。
- **Dependencies**：文档内容来源于 `.env.example`、`routes/`、`config/`、`app/Console/Commands`、`app/Jobs` 等真实代码。

## Assumptions
- "所有功能代码"指 `app/` 下全部 PHP 类/接口文件（60 个）加飞书 Node sidecar；测试文件不在注释范围内。
- 用户在 Approve 阶段确认该范围；若希望缩小到核心模块，可在审批时提出。

## Acceptance Criteria

### AC-1: 部署文档存在且基于代码事实
- **Type**: `rule`
- **Given**: 仓库根目录
- **When**: 检查 `docs/deployment.md`
- **Then**: 文件存在；内容覆盖环境要求/安装/配置项/本地启动/生产部署/常驻进程/CI；所列 `.env` 键均存在于 `.env.example`，所列 artisan 命令均真实存在（`php artisan list` 可验证）
- **Pass Condition**: 文件存在且内容与代码事实一致，无编造配置/命令
- **Evidence**: 读取文档 + 核对 `.env.example` / artisan 命令

### AC-2: 上线检查文档存在且覆盖四部分
- **Type**: `rule`
- **Given**: 仓库根目录
- **When**: 检查 `docs/launch-checklist.md`
- **Then**: 包含：① 上线前检查清单 ② 有序上线执行动作 ③ 上线后验证 ④ 回滚预案 ⑤ 新功能审查与测试流程
- **Pass Condition**: 五部分齐全且动作可执行
- **Evidence**: 读取文档

### AC-3: README 与新文档不漂移
- **Type**: `rule`
- **Given**: README.md
- **When**: 检查部署/CI 相关章节
- **Then**: README 保留摘要，并链接到 `docs/deployment.md` 与 `docs/launch-checklist.md`；无相互矛盾的命令或配置
- **Pass Condition**: 交叉链接存在且内容一致
- **Evidence**: 读取 README

### AC-4: app/ 全部 PHP 文件具备类级文档块
- **Type**: `rule`
- **Given**: 改动完成后
- **When**: 重新扫描 `app/` 下 60 个 PHP 文件的 `/**` 文档块数量
- **Then**: 每个含 class/interface/trait/enum 的文件 docs≥1，且原 docs=0 的 19 个文件 docs≥1
- **Pass Condition**: 60/60 文件 docs≥1（或对应文件有等价文件级说明）
- **Evidence**: 扫描脚本输出

### AC-5: 关键/公有方法有说明，非显然逻辑有行内注释
- **Type**: `rule`
- **Given**: 改动完成后
- **When**: 抽查 docs 从 0/1 提升的文件（工具层、命令、控制器、Job、Model）
- **Then**: 公有方法带 `@param`/`@return` 或等价中文说明；非显然分支（如上下文缺失、provider 为空、超时/幂等、加密校验）有行内注释
- **Pass Condition**: 抽查文件满足
- **Evidence**: 代码审读

### AC-6: 注释不改变逻辑且无回归
- **Type**: `rule`
- **Given**: 全部注释改动完成后
- **When**: 运行 `git diff` 审计 + `vendor/bin/pint --test` + `php artisan test` + `node --test`
- **Then**: diff 中无可执行逻辑行的变更（仅新增注释行/文档块与必要空白）；Pint 全绿；PHP 测试 ≥121 通过；Node 测试 7/7 通过
- **Pass Condition**: 三项命令全绿且 diff 无逻辑改动
- **Evidence**: 命令输出 + diff 审计

### AC-7: 注释质量（正确、详细、有帮助）
- **Type**: `rubric`
- **Dimension**: 注释准确性、详细度与帮助性——是否准确描述行为（未臆造）、是否覆盖职责/参数/返回/失败语义/关键取舍、是否落在关键函数/分支旁
- **Scale**: 1-5
- **Anchors**: 1 = 大量注释与代码不符或缺失严重；3 = 类注释齐全但方法/关键逻辑多有遗漏或有少量不准确；5 = 类与关键方法注释齐全准确，失败语义与取舍清晰，无臆造
- **Pass Threshold**: >= 4
- **Evidence**: 独立代码审读

### AC-8: 文档质量（准确、完整、可操作）
- **Type**: `rubric`
- **Dimension**: 文档与代码的一致性、完整性与可操作性——是否基于真实配置/命令、是否用占位符、上线步骤是否有序可勾选、新功能流程是否可直接执行
- **Scale**: 1-5
- **Anchors**: 1 = 存在编造内容或与代码冲突；3 = 基本完整但部分步骤不可执行或缺占位符；5 = 完全基于代码事实、占位符规范、步骤有序可直接照做
- **Pass Threshold**: >= 4
- **Evidence**: 独立文档审读 + 命令核对

## Open Questions
- [ ] **OQ-1（注释范围确认）**：是否确认注释范围为 `app/` 全部 60 个 PHP 文件 + 飞书 Node sidecar？（默认：是。若希望缩小到核心模块，请在审批时说明。）
