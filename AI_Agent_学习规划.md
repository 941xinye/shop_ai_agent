# AI Agent 开发学习规划（Laravel 版）

> 目标岗位：外贸电商 AI Agent 应用开发
> 起点：项目已有的 `CustomerServiceAgent`（只会调用工具的最小 Agent）
> 原则：**POC 先行，每步可运行，逐步抽象**

---

## 当前起点解读

你项目里的 `app/Agent/CustomerServiceAgent.php` 已经跑通了 Agent 最核心的一条链路：

```
用户输入 → 带 tools 请求模型 → 模型返回 tool_calls
    → 本地执行工具 → 结果以 role=tool 塞回 messages → 再请求模型
    → 直到模型不再返回 tool_calls，给出最终回答
```

这个循环叫做 **ReAct（Reason + Act）模式** 的简化版，也是所有 Agent 框架（LangChain、AutoGen、Dify）的基石。

---

## 阶段总览

| 阶段 | 主题 | 产出 | 预计时间 |
|------|------|------|----------|
| **Phase 0** | 吃透起点代码 | 注释版最小Agent + 扩展3个工具 | 1-2天 |
| **Phase 1** | Agent 核心基础设施 | Session管理 + 上下文压缩 + 工具注册中心 | 3-5天 |
| **Phase 2** | 对话体验升级 | 流式输出 + 多轮记忆 + 结构化输出 | 3-5天 |
| **Phase 3** | 架构演进 | Planner + 多Agent协作 + 长期记忆(RAG) | 5-7天 |
| **Phase 4** | 生产化落地 | 数据库持久化 + 队列 + 监控 + API | 5-7天 |
| **Phase 5** | 接入独立站数据 | Shopify/WooCommerce 真实商品/订单/库存接入 | 3-5天 |
| **Phase 6** | 接入飞书助手 | 飞书机器人 + 事件订阅 + 卡片交互 | 3-5天 |
| **Phase 7** | 业务实战 | 外贸电商场景完整Agent（含独立站+飞书） | 5-7天 |

---

## Phase 0：吃透起点代码（1-2天）

### 目标
不是"看懂"，而是把现有 190 行代码**拆碎、标注释、扩展**到你能默写出来。

### Step 0.1：逐行注释 + 跑通
给 `CustomerServiceAgent.php` 每块核心逻辑加注释，重点标注：
- `messages` 数组的结构：每轮怎么 append、为什么 tool 结果要带 `tool_call_id`
- `completion()` 里 HTTP 调用与 OpenAI 兼容格式（`/chat/completions`、`choices.0.message`）
- `tool_calls` 的格式：模型返回的是数组，每个 call 有 `id` 和 `function.name/arguments`

### Step 0.2：扩展3个工具（练手）
在现有 Agent 上加：
1. **`search_product`** — 按关键字搜商品（硬编码几个商品）
2. **`calculate_shipping`** — 根据目的地/重量算运费（硬编码价格表）
3. **`apply_coupon`** — 检查优惠券是否有效

**实现要点**：
- 仿照现有三个工具的写法：`tool()` 注册 + `runTool()` 里 match 分发 + 私有方法实现
- 注意 `required` 字段要和实际必填参数对齐，减少模型调错

### Step 0.3：换模型验证兼容性
在 `.env` 里换一个模型，确保 Agent 不绑定具体厂商：
- DeepSeek → 豆包（`ark.cn-beijing.volces.com/api/v3`）
- 或换 MiniMax、Moonshot

**验证方法**：`php artisan agent:chat` 分别用不同模型问同样的问题，看工具调用是否正常。

### 验收标准
- [ ] 能用自己的话解释 messages 里每一轮四种 role 的作用
- [ ] 新增的 3 个工具都能被模型正确调用
- [ ] 换模型不改代码就能跑通

---

## Phase 1：Agent 核心基础设施（3-5天）

### 目标
把"能用的 demo"变成"可持续运行的引擎"——解决真实场景里会遇到的问题。

### Step 1.1：Session 管理（多用户隔离）

**问题**：现在每次 `new CustomerServiceAgent()` 都是新会话，用户多次交互就断了。

**方案**：用 Laravel Cache 存对话上下文，按 session_id 隔离。

新建 `app/Agent/SessionManager.php`：
```php
class SessionManager
{
    public function getMessages(string $sessionId): array;
    public function append(string $sessionId, array $message): void;
    public function reset(string $sessionId): void;
}
```

工具实现建议：用 `Cache::put($sessionId, $messages, now()->addHour())`。

### Step 1.2：上下文压缩（token 预算）

**问题**：多轮对话后 messages 太长，超过模型窗口。

**方案**：实现两种策略：

| 策略 | 做法 | 适用场景 |
|------|------|----------|
| **截断式** | 保留 system prompt + 最近 N 轮 | 简单，够用 |
| **摘要式** | 把历史对话交给模型生成摘要，替换旧消息 | 长对话 |

新建 `app/Agent/ContextCompressor.php`：
```php
class ContextCompressor
{
    public function truncate(array $messages, int $keepRounds = 6): array;
    public function summarize(array $messages, LLMClient $llm): array;
}
```

### Step 1.3：工具注册中心

**问题**：现在工具硬编码在 Agent 构造函数里，加新工具要改 Agent 类。

**方案**：每个工具独立成类，统一注册。

```
app/Agent/
├── Tools/
│   ├── ToolInterface.php      // name(), description(), parameters(), execute()
│   ├── QueryOrderTool.php
│   ├── QueryLogisticsTool.php
│   ├── GetReturnPolicyTool.php
│   ├── SearchProductTool.php
│   ├── CalculateShippingTool.php
│   └── ApplyCouponTool.php
├── ToolRegistry.php           // 收集所有 ToolInterface，导出 tools 数组
└── CustomerServiceAgent.php   // 只依赖 ToolRegistry，不直接写工具
```

**ToolInterface 设计**：
```php
interface ToolInterface
{
    public function name(): string;          // 'query_order'
    public function description(): string;    // 模型靠这个决定调不调
    public function parameters(): array;      // JSON Schema
    public function execute(array $args): array;
}
```

### Step 1.4：LLM 客户端封装

把 `CustomerServiceAgent::completion()` 里的 HTTP 调用抽出来：

```php
class LLMClient
{
    public function chat(array $messages, array $tools = [], ?callable $stream = null): array;
    public function summarize(string $text): string;   // 给摘要压缩用
}
```

这样：
- Agent 只管对话循环，不管怎么调模型
- 换模型只改 LLMClient，不改 Agent
- 后续加流式、加 Embedding 都在这层

### 验收标准
- [ ] 不同 session 的对话上下文互不干扰
- [ ] 对话 20 轮后触发压缩，上下文长度可控
- [ ] 新增工具只需新建一个 Tool 类并注册
- [ ] LLMClient 独立出来，Agent 里没有直接的 Http 调用

---

## Phase 2：对话体验升级（3-5天）

### 目标
让 Agent 真正好用——像真人聊天而不是冰冷的调用。

### Step 2.1：流式输出

**问题**：现在要等模型完整返回才显示，体验差。

**方案**：用 Laravel SSE（Server-Sent Events）或直接返回 StreamedResponse。

```php
// AgentChat.php 或新的 Http 接口
public function streamChat(string $sessionId, string $input)
{
    $response = $this->agent->chatStream($input, function(string $chunk) {
        echo "data: " . json_encode(['content' => $chunk]) . "\n\n";
        flush();
    });
}
```

后端 SSE 前端最简单：用 EventSource 原生支持。

### Step 2.2：多轮记忆优化

**问题**：简单截断会丢失早期关键信息（比如用户说"我是VIP"，截断后后面工具调用就不知道了）。

**方案**：
1. 在 system prompt 里动态注入用户画像（从工具结果里提取的稳定特征）
2. 对用户明确说过的偏好/身份信息，用摘要策略保留

### Step 2.3：结构化输出（JSON Mode）

**问题**：工具调用之外，有时候你希望模型输出固定格式，方便后续解析。

```php
// LLMClient 增加
public function chatStructured(array $messages, string $schema): array;
// 内部：response_format => { type: "json_schema", json_schema: {...} }
```

**外贸电商场景示例**：让 Agent 输出订单总结、客户画像、商品对比等结构化数据存库。

### Step 2.4：工具执行观察面板

在 `AgentChat.php` 命令里已有的 `$onToolCall` 回调基础上，做一个简易 Web 页面：
- 每一步 tool_call 的 name、参数、执行结果
- 完整的 messages timeline
- 最终回答

这样面试演示的时候可以直观展示 Agent 在"思考→调用→再思考"的过程。

### 验收标准
- [ ] 流式输出能边生成边显示
- [ ] 用户在前几轮说的关键信息不会被截断丢失
- [ ] 能让模型输出指定 JSON 结构并成功解析

---

## Phase 3：架构演进（5-7天）

### 目标
从"一个会调用工具的客服"变成"能自主规划任务的智能体"。

### Step 3.1：Planner 模式

**问题**：ReAct 循环是"一步一看"，复杂任务可能走弯路。

**方案**：加一个前置规划步骤：
```
用户输入 → Planner 生成执行计划（步骤列表）
    → 按计划逐步执行，每步内部用 ReAct
    → 最终汇总结果
```

```php
class PlannerAgent
{
    public function plan(string $task, ToolRegistry $tools): array;
    public function executePlan(array $plan): string;
}
```

**外贸电商场景示例**：用户说"帮我对比这三款耳机的价格、参数和退货政策"
- Planner 输出：[搜索三款商品 → 查价格对比 → 查退货政策 → 汇总]
- 每步内部调用相应工具

### Step 3.2：多 Agent 协作

**问题**：不同任务需要不同专长，一个 Agent 管不过来。

**方案**：Router Agent + 专职 Agent：

```
用户输入
   ↓
Router Agent（判断意图）
   ├── 客服 Agent（现有 CustomerServiceAgent）
   ├── 商品推荐 Agent
   ├── 数据分析 Agent
   └── 转人工（无法处理）
```

关键：Router Agent 也是一个独立的 LLM 调用，tools 是"把任务转给 X Agent"。

### Step 3.3：长期记忆（RAG 轻量版）

**问题**：Agent 只有对话上下文，记不住产品知识、FAQ、物流规则。

**方案**：先用 SQLite 或文件做极简版本，不上向量库：
1. 把知识（产品列表、政策文档）切成小段存 `documents` 表
2. Agent 每轮调用 `search_knowledge(query)` 工具
3. 用简单关键词匹配（或 `str_contains`）返回相关段落

**后续升级**：上 Embedding + 向量数据库（Chroma/Pinecone/SQLite-vec），但 Phase 3 先用关键词匹配把链路跑通。

### Step 3.4：反思与自纠错

**问题**：工具执行返回 error 后，Agent 可能直接放弃。

**方案**：在 `runTool` 返回 error 后，加一个"反思"步骤让模型决定：
- 换参数重试？
- 换另一个工具？
- 告知用户查不到？

### 验收标准
- [ ] Planner 能把复杂任务拆成 3+ 步骤的计划
- [ ] Router 能正确把至少 3 类意图路由到不同 Agent
- [ ] Agent 能从知识库检索相关段落辅助回答

---

## Phase 4：生产化落地（5-7天）

### 目标
让 Agent 从 CLI demo 变成一个可以被真实用户访问的服务。

### Step 4.1：数据库持久化

创建表：
```
agent_sessions  — 会话（id, user_id, system_prompt, created_at）
agent_messages  — 消息（id, session_id, role, content, tool_call_id, step_order）
tool_calls_log  — 工具调用日志（id, session_id, tool_name, args_json, result_json, duration_ms）
```

把 SessionManager 从 Cache 改成 DB 存储。

### Step 4.2：队列异步处理

**问题**：长对话或慢工具调用会阻塞 Web 请求。

**方案**：
- HTTP 接口只负责创建 session + 触发 Job
- `AgentChatJob` 在队列里执行完整 ReAct 循环
- 前端轮询（或 WebSocket）拿结果

```php
class AgentChatJob implements ShouldQueue
{
    public function __construct(public string $sessionId, public string $input) {}
    public function handle() { /* 完整 Agent 循环 */ }
}
```

### Step 4.3：监控与日志

记录：
- 每次 LLM 调用的 prompt tokens / completion tokens（省钱！）
- 工具调用耗时分布（找慢工具）
- 最大步数命中率（判断是规划有问题还是工具设计有问题）

用 `Log::channel('agent')->info(...)` 写独立日志文件。

### Step 4.4：REST API

对外暴露：
```
POST /api/agent/chat       — 发送消息（返回 session_id + 响应）
GET  /api/agent/session/{id} — 获取历史
DELETE /api/agent/session/{id} — 清除会话
```

### 验收标准
- [ ] 会话能持久化到 DB，App 重启后还能继续对话
- [ ] 队列异步跑通，HTTP 不阻塞
- [ ] API 文档清晰，能用 Postman/curl 调通

---

## Phase 5：接入独立站数据（3-5天）

### 目标
把 Agent 从"只能回答硬编码问题"升级为"能读取真实独立站数据的智能客服"——打通 Shopify 或 WooCommerce 的核心 API。

### 选型建议

| 平台 | 难度 | 适用场景 | API 鉴权方式 |
|------|------|----------|-------------|
| **Shopify** | 中 | 面试高频，生态好 | Admin API Key + Secret |
| **WooCommerce** | 低 | 自建站，简单直接 | REST API Basic Auth |
| **同时接两个** | 高 | 展示适配能力 | 统一 Provider 接口 |

**建议从 Shopify 起步**，因为：
- 外贸电商面试高频考点
- `laravel/shopify` 社区有现成包
- 可以用 Shopify Partner 账号创建 Development Store 免费测试

### Step 5.1：独立站 API 客户端封装

创建统一的 Provider 接口：

```php
// app/Agent/Integrations/StoreProviderInterface.php
interface StoreProviderInterface
{
    public function getProducts(array $filters = []): array;
    public function getProduct(string $productId): array;
    public function getOrders(array $filters = []): array;
    public function getOrder(string $orderId): array;
    public function getInventory(string $productId): array;
    public function getShippingRates(array $params): array;
}
```

分别实现：
- `ShopifyProvider` — 用 Shopify Admin API
- `WooCommerceProvider` — 用 WooCommerce REST API

**配置管理**：`.env` 里存各平台 Key/Secret，用 `config/services.php` 读取：
```env
SHOPIFY_DOMAIN=xxx.myshopify.com
SHOPIFY_ACCESS_TOKEN=shpat_xxx
WOOCOMMERCE_URL=https://yourstore.com
WOOCOMMERCE_KEY=ck_xxx
WOOCOMMERCE_SECRET=cs_xxx
```

### Step 5.2：真实数据工具对接

把 Phase 0 扩展的硬编码工具替换为真实 API 调用：

| 原有工具 | 改造成 |
|----------|--------|
| `search_product`（硬编码） | 调 `StoreProvider::getProducts()` 搜索 |
| `query_order`（硬编码） | 调 `StoreProvider::getOrder()` 查真实订单 |
| `calculate_shipping`（硬编码） | 调 `StoreProvider::getShippingRates()` |
| ~~`apply_coupon`~~ | 暂时去掉或保留 mock（优惠券逻辑平台差异大） |
| **新增** `check_inventory` | 调 `StoreProvider::getInventory()` 查库存 |
| **新增** `get_product_details` | 调 `StoreProvider::getProduct()` 拿详情 |

**关键设计**：工具层不直接依赖具体平台，而是注入 `StoreProviderInterface`，方便切换。

### Step 5.3：数据缓存与同步

**问题**：独立站 API 调用有频率限制，且实时拉取慢。

**方案**：商品/库存数据本地缓存：
```php
// 商品列表缓存 10 分钟
Cache::remember('shop_products', now()->addMinutes(10), function() {
    return $this->provider->getProducts();
});

// 库存查询实时（库存敏感）
$stock = $this->provider->getInventory($productId);
Cache::put("stock_{$productId}", $stock, now()->addMinute());
```

### Step 5.4：Webhook 事件处理（进阶）

让独立站的真实事件反向推送到 Agent 服务：

```
Shopify Webhook → /webhook/shopify/orders/create
    → 触发 AgentChatJob：通知用户有新订单
    → 或写入数据库，供后续查询
```

实现要点：
- 验证 Webhook 签名（防止伪造请求）
- 队列异步处理，Webhook 快速返回 200
- 记录 Webhook 日志，方便排查

### 验收标准
- [ ] 能用 CLI `agent:chat` 问出独立站真实商品列表
- [ ] 订单查询返回真实订单号和状态
- [ ] 换独立站平台（Shopify ↔ WooCommerce）只需改配置，不改工具代码
- [ ] API 调用有缓存，连续问同一个商品不会重复打接口

---

## Phase 6：接入飞书助手（3-5天）

### 目标
让 Agent 不只是在 CLI 和 API 里跑——把它变成一个飞书群里的机器人，用户在飞书里 @机器人 就能和 Agent 对话。

### Step 6.1：飞书应用创建与鉴权

1. 在 [飞书开放平台](https://open.feishu.cn) 创建企业自建应用
2. 开启机器人能力，拿到 `App ID` 和 `App Secret`
3. 配置事件订阅：
   - 请求地址：`https://yourdomain.com/webhook/feishu`
   - 事件类型：`im.message.receive_v1`（接收消息）
   - 验证方式：配置 `Encrypt Key` 和 `Verification Token`

**Laravel 端配置**：
```env
FEISHU_APP_ID=cli_xxx
FEISHU_APP_SECRET=xxx
FEISHU_VERIFICATION_TOKEN=xxx
FEISHU_ENCRYPT_KEY=xxx
```

### Step 6.2：消息接收与响应

飞书消息流转：

```
用户在飞书发消息 → 飞书服务器 POST 到 /webhook/feishu
    → 验证签名 + 解密（如果配置了 Encrypt Key）
    → 提取用户消息内容
    → 创建/复用 Agent Session
    → 触发 AgentChatJob（Phase 4 的队列）
    → Agent 返回结果 → 调用飞书消息发送 API 回复用户
```

核心类设计：
```php
// app/Agent/Integrations/FeishuBot.php
class FeishuBot
{
    public function handleIncoming(array $event): void;  // 接收消息
    public function replyText(string $chatId, string $text): void;
    public function replyCard(string $chatId, array $card): void;
    private function getTenantAccessToken(): string;     // 缓存 2 小时
}
```

**注意事项**：
- 飞书要求 3 秒内响应 Webhook，Agent 调用必须走队列异步
- 用 `event_id` 做幂等校验（飞书可能重试）
- Tenant Access Token 缓存 2 小时（不要每次都换）

### Step 6.3：卡片消息交互

用飞书卡片消息替代纯文本回复，展示结构化数据：

| 场景 | 卡片内容 |
|------|----------|
| 商品搜索结果 | 商品图片 + 价格 + 库存 + 「查看详情」按钮 |
| 订单查询 | 订单号 + 状态 + 物流轨迹 + 「催发货」按钮 |
| 运费计算 | 目的地 + 重量 + 运费 + 预计时效 |
| 转人工 | 确认卡片 + 填写原因 + 提交 |

卡片模板示例（商品列表）：
```json
{
  "config": {"wide_screen_mode": true},
  "header": {"title": {"tag": "plain_text", "content": "搜索结果：耳机"}},
  "elements": [
    {"tag": "img", "img_key": "...", "alt": {"tag": "plain_text", "content": "商品图"}},
    {"tag": "div", "text": {"tag": "lark_md", "content": "**Sony WH-1000XM5**\n价格：¥2,499  库存：23"}},
    {"tag": "action", "actions": [
      {"tag": "button", "text": {"tag": "plain_text", "content": "查看详情"}, "type": "primary"}
    ]}
  ]
}
```

**点击按钮回调**：按钮点击会触发另一个事件，走 `/webhook/feishu/card` → 更新原卡片或发送新消息。

### Step 6.4：会话管理适配

飞书场景的 Session 设计：
```
session_id 生成规则：feishu_{chat_id}_{user_id}

群聊 @机器人：session 按 chat_id 隔离（群里共享上下文？或按 user_id 隔离）
单聊：session 按 user_id 隔离
```

建议群聊按 `chat_id + user_id` 隔离（避免多人对话上下文串味）。

### Step 6.5：指令扩展（可选）

让机器人支持斜杠指令：
```
/help           — 列出能做什么
/order <单号>   — 直接查订单（跳过意图识别）
/product <关键词> — 直接搜商品
/reset          — 重置当前会话
```

实现方式：在消息处理入口先判断是否以 `/` 开头，是则走快速路径调用对应工具，否则走完整 Agent 循环。

### 验收标准
- [ ] 飞书群里 @机器人 提问，Agent 能正确回复
- [ ] 商品搜索结果以卡片形式展示
- [ ] 3 秒内响应 Webhook，不被飞书判定超时
- [ ] 不同用户在同一个群里的对话互不干扰

---

## Phase 7：业务实战（5-7天）

### 目标
挑一个外贸电商场景，把前面堆的积木串起来，做一个可演示的完整 Agent。

### 推荐场景：跨境电商智能客服 Agent

**功能清单**（从易到难）：

| 优先级 | 功能 | 用到的组件 |
|--------|------|-----------|
| P0 | 订单查询 + 物流追踪 | Phase 0 已有 + Phase 5 真实数据 |
| P0 | 退货政策解答 | Phase 0 已有 |
| P0 | 商品搜索（真实独立站数据） | Phase 5 StoreProvider |
| P1 | 运费计算 | Phase 0 扩展 + Phase 5 真实运费 |
| P1 | 库存查询 | Phase 5 Inventory 工具 |
| P1 | 商品详情页（图片/描述） | Phase 5 Product 工具 |
| P2 | 多轮记忆（用户画像） | Phase 2 |
| P2 | 流式对话接口 | Phase 2 |
| P2 | 知识库 FAQ | Phase 3 RAG |
| P2 | 飞书群机器人对话 | Phase 6 FeishuBot |
| P2 | 飞书卡片消息（商品/订单） | Phase 6 卡片模板 |
| P3 | 转人工判断 | Phase 3 Router |
| P3 | 情绪检测 + 安抚 | 结构化输出 |

### 面试演示建议

准备三个 demo：
1. **CLI demo**：`php artisan agent:chat` 展示完整 ReAct 过程（工具调用可视化）
2. **Web demo**：简单前端页，展示流式对话效果
3. **飞书 demo**：在飞书群里 @机器人 提问，展示真实独立站数据的卡片回复（Phase 5 + Phase 6 联动）

### 验收标准
- [ ] 用户 5 种典型问题都能正确解答（真实独立站数据）
- [ ] 关键路径的 tool_call 不超过 3 步（验证工具设计合理）
- [ ] 能现场演示 CLI 循环 + Web 流式 + 飞书卡片交互

---

## 学习资源索引

| 资源 | 类型 | 什么时候看 |
|------|------|-----------|
| [OpenAI Function Calling 文档](https://platform.openai.com/docs/guides/function-calling) | 官方 | Phase 0 |
| [Anthropic Tool Use 文档](https://docs.anthropic.com/en/docs/build-with-claude/tool-use) | 官方 | Phase 0（对比） |
| [ReAct: Synergizing Reasoning and Acting](https://arxiv.org/abs/2210.03629) | 论文 | Phase 1（理解为什么要有这个循环） |
| [LangChain Agent 概念](https://python.langchain.com/docs/concepts/agents/) | 文档 | Phase 3（参考，但别先学框架） |
| [Laravel HTTP Client](https://laravel.com/docs/http-client) | 文档 | 全程 |
| [Laravel Queue](https://laravel.com/docs/queues) | 文档 | Phase 4 |
| [Shopify Admin API 文档](https://shopify.dev/docs/api/admin-rest) | 官方 | Phase 5 |
| [WooCommerce REST API 文档](https://woocommerce.github.io/woocommerce-rest-api-docs/) | 官方 | Phase 5 |
| [Shopify 开放平台 Partner 注册](https://partners.shopify.com/) | 官网 | Phase 5（创建 Development Store） |
| [飞书开放平台文档](https://open.feishu.cn/document/) | 官方 | Phase 6 |
| [飞书卡片消息模板搭建](https://open.feishu.cn/document/uAjLw4CM/ukzMukzMukzM/feishu-cards/card-json-description) | 官方 | Phase 6 |
| [飞书事件订阅配置](https://open.feishu.cn/document/uAjLw4CM/ukTMukTMukTM/reference/im-v1/message/events/receive) | 官方 | Phase 6 |

---

## 避坑清单（来自踩坑经验）

1. **别一开始就学 LangChain/AutoGen** — 你已经手写了最小 Agent，先搞懂核心循环再看框架，否则只会背 API 不会设计
2. **工具设计 > 模型选择** — 80% 的 Agent 问题出在工具描述不清、参数不全，而不是模型不够强
3. **Phase 0 必须真动手** — 光看代码以为懂了，加一个新工具就会暴露问题
4. **流式输出不要用 WebSocket 起手** — Laravel SSE 更简单，够用
5. **上下文压缩不要急着上向量库** — 关键词匹配 + 截断在 Phase 3 足够用，先把链路跑通
6. **不要追求 100% 成功率** — Agent 本质有随机性，工具设计好 + 错误处理到位即可

---

## 每阶段检查点

每完成一个阶段，自问：
- [ ] 这个阶段的核心能力，我能**不用查文档**写出来吗？
- [ ] 如果让我给别人讲，我能**画流程图**说明它的工作原理吗？
- [ ] 这个阶段的产出，能和**已有代码串起来跑通**吗？

三个 yes 再进下一阶段。
