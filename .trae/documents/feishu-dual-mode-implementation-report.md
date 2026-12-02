# 飞书双模式事件订阅实施总结报告

- **日期**：2026-12-02
- **范围**：Phase 6 飞书助手消息通道增强（Webhook / WebSocket 双模式）
- **状态**：已完成（自动化测试 + 真机联调均通过）
- **相关提交**：`a7c9722` → `5089668` → `a50d457` → `54c54ed` → `0af06a9` → `96c4a4d`

## 1. 目标

在保留现有 Webhook 接入的前提下，新增基于官方 Node SDK 的 WebSocket 长连接接入，通过配置项一键切换，并复用已有的幂等、队列、会话隔离、卡片交互逻辑，做到：

- 本地/内网无需公网域名即可接收飞书事件
- 消息事件与卡片按钮回调都由长连接承载
- 原有的 Webhook 模式完整保留，可随时回退

## 2. 架构设计

### 2.1 双模式切换

通过 `FEISHU_EVENT_MODE` 控制，默认 `webhook`：

| 模式 | 事件入口 | 说明 |
|---|---|---|
| `webhook` | `POST /webhook/feishu`、`POST /webhook/feishu/card` | 原有链路，验签 + 解密 |
| `websocket` | `php artisan feishu:listen` | 上述两个路由返回 404，由长连接接收 |

### 2.2 数据流

Webhook 模式：

```
飞书 → /webhook/feishu → 验签/解密 → FeishuBot → FeishuMessageJob(队列) → Agent → 回复
```

WebSocket 模式：

```
飞书 ⇄ Node SDK sidecar（stdout NDJSON / stdin 响应）
        ⇅ 由 feishu:listen 监管
   feishu:listen（Supervisor）
        ├─ 消息事件 → feishu:websocket-worker 子进程 → FeishuBot → 队列 → Agent
        └─ 卡片事件 → FeishuWebSocketResponder 同步处理 → 返回 toast
```

### 2.3 关键设计决策

- **Sidecar 独立进程**：PHP 无官方长连接 SDK，由 Node sidecar 承担协议层，stdout 仅输出 NDJSON，SDK 日志全部走 stderr 并写入 `agent` 日志通道。
- **消息与卡片分流**：消息事件转发给独立 worker 子进程，避免慢消息阻塞卡片回调；卡片事件在监管进程中同步处理，保证 3 秒内返回 toast。
- **复用业务层**：sidecar 的扁平事件由 `FeishuWebSocketHandler` 还原为 v2 payload，继续调用 `FeishuBot`，不重复实现幂等、路由和卡片逻辑。
- **背压保护**：未完成消息数超过 100 时拒绝新事件并回写失败，防止事件堆积。
- **卡片分片兼容**：SDK 1.77.0 的 event dispatcher 不接受卡片帧，自定义 `FeishuWSClient` 重写 `handleEventData`，基于 `dataCache` 合并分片后分发。

## 3. 核心实现

| 组件 | 职责 |
|---|---|
| `FeishuClient` | tenant_access_token 获取与缓存、回复/主动发送文本与卡片 |
| `FeishuEventDecryptor` | Webhook 模式事件解密 |
| `FeishuBot` | 事件幂等（event_id 10 分钟）、斜杠指令、会话隔离、入队 |
| `FeishuCardBuilder` | 商品/订单/运费/转人工卡片构建，按钮携带 query |
| `FeishuMessageJob` | 队列消费：调用 Agent、回复文本或卡片，异常兜底 |
| `FeishuWebhookController` | Webhook 入口，模式守卫（websocket 下 404） |
| `FeishuListen` | 长连接监管命令，启动并监管 sidecar 与 worker |
| `FeishuWebSocketSupervisor` | 双向 NDJSON 路由、背压、子进程退出处理 |
| `FeishuWebSocketHandler` | 扁平事件 → v2 payload 还原 |
| `FeishuWebSocketResponder` | 卡片回调的同步响应封装 |
| `FeishuWebSocketWorker` | stdin 逐行消费消息事件 |
| `resources/js/feishu-websocket.mjs` | Node SDK sidecar、IPC bridge、卡片分片处理 |

配套变更：`widen_session_id_columns` 迁移（session_id 放宽至 128）、`config/services.php` 新增长连接配置、`.env.example` 补充配置说明、README 补充两种模式与排查步骤。

## 4. 配置与运行

| 配置项 | 默认值 | 说明 |
|---|---|---|
| `FEISHU_EVENT_MODE` | `webhook` | `webhook` / `websocket` |
| `FEISHU_APP_ID` / `FEISHU_APP_SECRET` | - | 应用凭证 |
| `FEISHU_VERIFICATION_TOKEN` / `FEISHU_ENCRYPT_KEY` | - | Webhook 验签/解密，不加密时留空 |
| `FEISHU_WS_NODE_BINARY` | `node` | 长连接使用的 Node 可执行文件 |
| `FEISHU_WS_READY_TIMEOUT_MS` | `15000` | 长连接就绪超时 |
| `FEISHU_TIMEOUT` | `10` | 调用飞书接口超时（秒） |

飞书后台需将「事件配置」和「回调配置」的订阅方式分别切换为长连接，并订阅 `im.message.receive_v1` 与 `card.action.trigger`；保存前监听端必须已在线。

本地启动：

```bash
php artisan feishu:listen
php artisan queue:work
```

Windows 下可使用一键脚本 `scripts/start-feishu.bat`（支持 `status` / `stop`），日志写入 `storage/logs`。

## 5. 质量验证

### 5.1 自动化测试

| 范围 | 结果 |
|---|---|
| 飞书相关 PHP 测试（Webhook、解密、Bot、Job、Handler、Listen、端到端子进程） | 45 项通过（123 断言） |
| Node sidecar 测试（IPC 关联、ACK、超时、卡片分片） | 7 项通过 |

### 5.2 真机联调（2026-12-02）

| 场景 | 结果 |
|---|---|
| 文本消息经长连接接收、入队、回复 | 通过 |
| 卡片按钮点击 | toast「正在处理，请稍候…」并正常回复站点列表（22:00:20 回调 → 22:00:22 回复） |
| 断网恢复自动重连 | 22:02:49 触发重连，22:02:58 恢复，耗时约 9 秒 |

## 6. 问题与修复

| 问题 | 处理 |
|---|---|
| 飞书 session 格式超长导致写库失败 | 迁移将 session_id 相关字段放宽至 128 |
| 失败消息被误 ACK，丢失重试机会 | 失败时释放幂等标记并拒绝 ACK，交由飞书重试 |
| 消息堆积无上限 | 增加 100 条待处理上限，超限回写失败 |
| SDK 1.77.0 不支持卡片帧分发 | 自定义 `FeishuWSClient` 合并分片后分发并回写响应 |
| 切换站点后站点上下文被覆盖 | 修正 `CurrentStoreManager` 覆盖逻辑 |
| 后台进程随终端关闭退出 | 新增一键启停脚本，README 补充无响应排查步骤 |

## 7. 已知限制与后续建议

- **进程常驻依赖手动启动**：脚本已在后台运行，但关机/重启发后需重新启动，建议后续注册 Windows 服务或计划任务实现开机自启与退出重启。
- **单实例假设**：同一应用多实例同时连长连接会分散事件，部署多副本时需选主或只让一个实例订阅。
- **半开连接检测延迟**：当前未启用 SDK 的 `pingTimeout` 存活探测，极端网络半开场景下的断线发现可能滞后（本次真实断网场景 9 秒内已恢复）。
- **站点接口稳定性**：真机联调中切换宠物站后商品查询出现过 `cURL error 35`（连接被重置），属于上游接口问题，与本次长连接改造无关，建议补充重试与降级提示。

## 8. 变更清单

| 提交 | 内容 |
|---|---|
| `5089668` | 支持 WebSocket 长连接与 Webhook 双模式 |
| `a50d457` | WebSocket 模式健壮性与卡片操作幂等性改进 |
| `54c54ed` | 新增一键启停脚本并补充文档 |
| `0af06a9` | 更新实施计划完成状态 |
| `96c4a4d` | 完成 Step 6 真机验证记录 |
