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
| **Phase 5** | 业务实战 | 外贸电商场景完整Agent | 5-7天 |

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

## Phase 5：业务实战（5-7天）

### 目标
挑一个外贸电商场景，把前面堆的积木串起来，做一个可演示的完整 Agent。

### 推荐场景：跨境电商智能客服 Agent

**功能清单**（从易到难）：

| 优先级 | 功能 | 用到的组件 |
|--------|------|-----------|
| P0 | 订单查询 + 物流追踪 | Phase 0 已有 |
| P0 | 退货政策解答 | Phase 0 已有 |
| P1 | 商品搜索与推荐 | Phase 1 工具扩展 |
| P1 | 运费计算 | Phase 0 扩展 |
| P1 | 优惠券/促销查询 | Phase 0 扩展 |
| P2 | 多轮记忆（用户画像） | Phase 2 |
| P2 | 流式对话接口 | Phase 2 |
| P2 | 知识库 FAQ | Phase 3 RAG |
| P3 | 转人工判断 | Phase 3 Router |
| P3 | 情绪检测 + 安抚 | 结构化输出 |

### 面试演示建议

准备一个 CLI demo + 一个 Web demo：
1. **CLI demo**：`php artisan agent:chat` 展示完整 ReAct 过程（工具调用可视化）
2. **Web demo**：简单前端页，展示流式对话效果

### 验收标准
- [ ] 用户 5 种典型问题都能正确解答
- [ ] 关键路径的 tool_call 不超过 3 步（验证工具设计合理）
- [ ] 能现场演示 CLI 循环 + Web 流式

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
