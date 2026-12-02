# 飞书双模式事件订阅 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 保留现有飞书 Webhook，并新增由配置选择的 WebSocket 长连接，同时接管消息事件和卡片按钮回调。

**Architecture:** 使用官方 Node SDK 建立长连接，Laravel Artisan 命令监管 Node 子进程，二者通过双向 NDJSON 通信。PHP 适配器把 SDK 的扁平事件恢复为现有 v2 payload，继续调用 `FeishuBot`，从而复用幂等、队列、回复和卡片 toast 逻辑。

**Tech Stack:** PHP 8.3+、Laravel 13、Node.js、`@larksuiteoapi/node-sdk:^1.77.0`、Symfony Process、PHPUnit、Node `node:test`。

**Spec:** 当前对话已确认的需求与下述全局约束；无独立设计文档。

## Status（2026-12-02）

- **完成状态：已完成（4 个 Task / 20 个步骤，20/20）**；实施总结见 [feishu-dual-mode-implementation-report.md](feishu-dual-mode-implementation-report.md)。
- 实现与自动化验证已完成：飞书相关 PHP 测试 45 项、Node sidecar 测试 7 项全部通过。
- 真实长连接联调：本地 `FEISHU_EVENT_MODE=websocket` 下，文本消息经长连接接收、入队并正常回复。
- 真机验证（2026-12-02 22:00–22:02）：卡片按钮点击后返回 toast 并正常回复；断网恢复后自动重连成功（22:02:49 触发重连，22:02:58 恢复）。

## Context

当前只有 `/webhook/feishu` 和 `/webhook/feishu/card` 两个入口。飞书官方没有 PHP 长连接 SDK，而项目已有 Node 工具链，因此采用官方 Node SDK sidecar，避免自行维护 WebSocket 协议。升级后默认仍使用 `webhook`；设置 `FEISHU_EVENT_MODE=websocket` 后，两个 Webhook 入口停用，改由 `php artisan feishu:listen` 接收消息和卡片回调。

## Global Constraints

- `FEISHU_EVENT_MODE` 仅允许 `webhook` / `websocket`，缺省为 `webhook`，保持向后兼容。
- Webhook 模式：两个现有路由正常工作，监听命令拒绝启动；WebSocket 模式：两个路由返回 404，监听命令启动 sidecar。
- 长连接同时注册 `im.message.receive_v1` 和 `card.action.trigger`；不重复做 Webhook 验签或解密。
- 保留原始 `event_id`，继续使用 `FeishuBot` 的十分钟幂等；不修改其业务异常处理语义。
- 子进程 stdout 只传 NDJSON，SDK 日志全部写 stderr；卡片回调必须在 3 秒内返回，IPC 超时设为 2500ms。
- 不输出或提交 `.env` 中的凭据；不修改当前 `.env` 的生效模式，仅在 `.env.example` 提供配置说明。
- 不创建额外产品文档，仅更新现有 `README.md`；不执行 Git 提交（实施阶段约束，完成后已按用户要求提交并推送）。

## Review Focus

- 配置切换后误入旧通道：由 Task 1 和 Task 4 测试路由 404 与监听命令失败。
- Node SDK 扁平 payload 丢失事件头或业务字段：由 Task 2 测试消息分发和事件 ID 幂等。
- 卡片同步 toast 被当成普通 ACK：由 Task 2 和 Task 3 测试 PHP 结果经 IPC 原样返回。
- 无效事件或 IPC 失败被错误确认：由 Task 2 和 Task 3 测试异常传播及超时拒绝。
- 缺少凭证时启动常驻连接：由 Task 4 测试命令在启动 Node 前失败。

---

### Task 1: 配置与 Webhook 模式守卫

**Files:**
- Modify: `config/services.php`
- Modify: `.env.example`
- Modify: `app/Http/Controllers/Webhook/FeishuWebhookController.php`
- Test: `tests/Feature/Agent/FeishuWebhookTest.php`

**Interfaces:**
- Produces: `config('services.feishu.event_mode')`，值为 `webhook` 或 `websocket`。

- [x] **Step 1: 写失败测试。** 在现有测试 `setUp()` 显式设置 `event_mode=webhook`；新增测试在 `websocket` 模式下分别 POST 消息和卡片区路由，均断言 404，且消息不入队。
- [x] **Step 2: 运行 `php artisan test --filter=FeishuWebhookTest`，确认新增测试因模式守卫不存在而失败。**
- [x] **Step 3: 实现最小改动。** 在飞书配置加入 `event_mode => env('FEISHU_EVENT_MODE', 'webhook')`，在两个控制器动作入口仅允许 `webhook`，否则 `abort(404)`；`.env.example` 添加 `FEISHU_EVENT_MODE=webhook` 及可选值注释。
- [x] **Step 4: 重跑上述测试，确认原 URL 验证、验签、消息和卡片测试全部回归通过。**

### Task 2: PHP 长连接事件适配器

**Files:**
- Create: `app/Agent/Integrations/FeishuWebSocketHandler.php`
- Test: `tests/Feature/Agent/FeishuWebSocketHandlerTest.php`

**Interfaces:**
- Consumes: `FeishuBot::handleIncoming(array $payload): void` 和 `FeishuBot::handleCardAction(array $payload): array`。
- Produces: `FeishuWebSocketHandler::handle(array $data): ?array`；消息成功返回 `null`，卡片返回 toast/card 数组，不支持的事件抛出 `InvalidArgumentException`。

- [x] **Step 1: 写失败测试。** 构造 Node SDK `RequestHandle::parse()` 风格的扁平消息数据，断言调用后派发原有 `FeishuMessageJob`；用相同 `event_id` 再调用一次，断言仍只入队一次。
- [x] **Step 2: 增加卡片与异常测试。** 扁平卡片数据应返回包含 `正在处理，请稍候…` 的原 toast 数组并入队；未知 `event_type` 应抛出 `InvalidArgumentException`。
- [x] **Step 3: 运行 `php artisan test --filter=FeishuWebSocketHandlerTest`，确认因适配器不存在而失败。**
- [x] **Step 4: 实现适配器。** 将 `event_id/event_type/token/create_time/tenant_key/app_id` 收归 `header`，其余业务字段放入 `event`，重建 `schema=2.0`；按事件类型调用现有 Bot，不复制其业务逻辑。
- [x] **Step 5: 重跑适配器测试，确认消息、幂等、卡片同步结果和异常路径均通过。**

### Task 3: 官方 Node SDK 与 NDJSON sidecar

**Files:**
- Modify: `package.json`
- Modify: `package-lock.json`
- Create: `resources/js/feishu-websocket.mjs`
- Test: `tests/Node/feishu-websocket.test.mjs`

**Interfaces:**
- Produces: `createBridge(write, timeoutMs = 2500)`，返回 `dispatch(data): Promise<mixed>` 与 `receive(line: string): void`。
- Produces: `createHandlers(bridge)`，返回消息和卡片两个 SDK handler；消息等待成功 ACK 后返回 `undefined`，卡片返回 PHP 的 `result`。
- IPC 请求为 `{id, data}`；响应为 `{id, ok:true, result}` 或 `{id, ok:false, error}`。

- [x] **Step 1: 安装 `npm install @larksuiteoapi/node-sdk@^1.77.0 --save`，生成运行时依赖和锁文件。**
- [x] **Step 2: 写 Node 失败测试。** 覆盖请求 ID 关联、消息成功 ACK、卡片 `result` 原样返回、`ok:false` 拒绝及 2500ms 超时路径；测试中使用可控短超时，不真实等待 2500ms。
- [x] **Step 3: 运行 `node --test tests/Node/feishu-websocket.test.mjs`，确认测试在实现前失败。**
- [x] **Step 4: 实现 sidecar。** 仅脚本直接执行时启动 `Lark.WSClient`；从子进程环境读取 app ID、secret 和 base URL，注册两类 handler，stdin 按行交给 `receive`，stdout 仅写 IPC 请求，SDK/logger 输出重定向到 stderr。
- [x] **Step 5: 重跑 Node 测试，并执行 `node --check resources/js/feishu-websocket.mjs`，确认协议测试和语法检查通过。**

### Task 4: Artisan 常驻命令、使用说明与整体验证

**Files:**
- Create: `app/Console/Commands/FeishuListen.php`
- Test: `tests/Feature/Agent/FeishuListenTest.php`
- Modify: `README.md`

**Interfaces:**
- Consumes: Task 2 的 `FeishuWebSocketHandler::handle()` 与 Task 3 的 IPC 协议。
- Produces: `php artisan feishu:listen` 常驻命令。

- [x] **Step 1: 写命令失败测试。** `webhook` 模式以及 `websocket` 模式缺少 app ID/secret 时均断言 `FAILURE`，并确保不会启动 Node。
- [x] **Step 2: 运行 `php artisan test --filter=FeishuListenTest`，确认命令不存在时失败。**
- [x] **Step 3: 实现 `feishu:listen`。** 使用 Symfony `Process` + `InputStream` 启动并监管 sidecar；正确处理 stdout 分片和多行 NDJSON，逐条调用适配器并写回关联响应；stderr 写入 `agent` 日志，子进程退出则命令非零退出，`finally` 关闭输入并停止子进程。
- [x] **Step 4: 更新现有 README。** 写明两种模式、环境变量、监听命令和队列 worker；提示飞书后台的“事件配置”和“回调配置”需分别选择长连接，且保存前监听端必须在线。
- [x] **Step 5: 运行完整自动验证。** 执行 `php artisan test`、`vendor/bin/pint --test`、`node --test tests/Node/feishu-websocket.test.mjs`、`node --check resources/js/feishu-websocket.mjs`，全部通过才算完成。
- [x] **Step 6: 真实联调。** 已验证：长连接文本消息接收、入队与回复；卡片按钮点击返回 toast 并正常回复；断网恢复后 SDK 自动重连（2026-12-02 22:02:49 触发重连，22:02:58 恢复）。

## Sources

- [飞书：使用长连接接收事件](https://open.feishu.cn/document/server-docs/event-subscription-guide/event-subscription-configure-/request-url-configuration-case?lang=zh-CN)
- [飞书：Node SDK 处理回调](https://open.feishu.cn/document/server-side-sdk/nodejs-sdk/handling-callbacks?lang=zh-CN)
- [飞书：服务端 SDK 概述](https://open.feishu.cn/document/server-docs/server-side-sdk?lang=zh-CN)
- [Node SDK：RequestHandle.parse](https://github.com/larksuite/node-sdk/blob/main/dispatcher/request-handle.ts)
- [Node SDK：WSClient](https://github.com/larksuite/node-sdk/blob/main/ws-client/index.ts)
- [Node SDK 1.77.0](https://www.npmjs.com/package/@larksuiteoapi/node-sdk/v/1.77.0)
