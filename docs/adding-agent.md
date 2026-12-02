# 新增 Agent 开发指南

> 本文归总新增专职 Agent 涉及的文件、注册流程与验证步骤。适用于在现有多 Agent 路由中增加售后、导购、数据分析之外的新角色。
> 上线与交付检查见 [上线检查清单](launch-checklist.md)，运行环境见 [部署手册](deployment.md)。

## 1. 先判断需要新增什么

| 需求 | 应做的改动 |
|------|------------|
| 只是增加一个不同职责、提示词和工具权限的对话角色 | 通常**只修改 `AppServiceProvider`**，直接复用 `ReactAgent`，无需新建 Agent 类 |
| 新角色需要一种模型尚不能调用的业务能力 | 新增一个 Tool，注册到 `ToolRegistry`，再授权给目标 Agent |
| 新角色有完全不同的对话循环或持久化逻辑 | 才考虑新增独立 Agent 类；优先评估能否通过提示词与工具解决 |
| 只是增加知识问答内容 | 更新 `resources/knowledge/` 中的知识文档，不需要新增 Agent |

**推荐最小路径：新增路由项 + 复用 `ReactAgent` + 按需选择工具。**

## 2. Agent 相关文件地图

### 核心运行文件

| 文件 | 职责 | 新增普通专职 Agent 是否修改 |
|------|------|------------------------------|
| `app/Providers/AppServiceProvider.php` | 注册全部工具，定义专职 Agent 的工具子集、提示词和路由目录 | **是，主要修改点** |
| `app/Agent/ReactAgent.php` | 带会话、画像、上下文压缩的通用 ReAct Agent | 否，直接复用 |
| `app/Agent/ReactLoop.php` | 执行模型与工具之间的循环 | 否 |
| `app/Agent/RouterAgent.php` | 根据专职 Agent 目录动态生成路由提示词和结构化 Schema，并分发请求 | **通常否**，新增目录项后自动生效 |
| `app/Agent/ServiceDesk.php` | 统一编排路由、情绪安抚和转人工，供各渠道调用 | 否 |
| `app/Agent/ToolRegistry.php` | 注册工具、按名称裁剪工具子集、执行工具 | 否，在 Provider 中注册即可 |
| `app/Agent/SessionManager.php` | 共享会话的读写与清理 | 否 |
| `app/Agent/ContextCompressor.php` | 超长上下文压缩 | 否 |
| `app/Agent/UserProfileManager.php` | 共享用户画像 | 否 |
| `app/Agent/LLMClient.php` | OpenAI 兼容模型调用、结构化输出与流式输出 | 否 |
| `config/agent.php` | 模型、循环步数、压缩、画像等全局配置 | 仅新增全局能力时需要 |

### 工具与现有 Agent

| 文件/目录 | 说明 |
|-----------|------|
| `app/Agent/Tools/ToolInterface.php` | 所有工具必须实现：名称、描述、参数 Schema、执行方法 |
| `app/Agent/Tools/ContextAwareToolInterface.php` | 需要当前会话或已选站点的工具额外实现 |
| `app/Agent/Tools/*Tool.php` | 现有业务工具，可作为实现参考 |
| `app/Agent/CustomerServiceAgent.php` | `agent:chat --mode=react` 使用的单客服 Agent；**新增路由专职 Agent 不需要修改它** |
| `app/Agent/PlannerAgent.php` | 规划—执行模式，与 Router 下的专职 Agent 注册相互独立 |

### 渠道入口（一般不需要修改）

| 文件 | 入口 |
|------|------|
| `routes/api.php` + `app/Http/Controllers/Api/AgentChatController.php` | REST 同步/异步对话 |
| `routes/web.php` + `app/Http/Controllers/AgentChatController.php` | Web 页面与 SSE 流式对话 |
| `app/Http/Controllers/Webhook/FeishuWebhookController.php` + `app/Jobs/FeishuMessageJob.php` | 飞书消息异步入队与回复 |
| `app/Console/Commands/AgentChat.php` | CLI 的 `react / planner / router` 三种模式 |

这些入口最终都调用 `ServiceDesk`。因此，在 Router 中新增的专职 Agent 会自动对 API、Web、飞书和 CLI 生效，**不要为每个 Agent 复制一套控制器和路由**。

## 3. 标准新增流程

以下以新增“退款专员 Agent”（示例键名 `refund_specialist`）为例。示例仅展示注册结构，不代表项目已提供退款工具。

### 第一步：准备工具（无新工具可跳过）

在 `app/Agent/Tools/` 新建工具类：

- 实现 `ToolInterface`。
- `name()` 使用唯一、稳定的 snake_case 名称，例如 `query_refund`。
- `description()` 明确说明“什么用户问题应调用它”，这会直接影响模型的工具选择。
- `parameters()` 返回 JSON Schema 风格数组，列清 `properties` 和 `required`。
- 不依赖会话/站点的工具实现 `execute()`。
- 依赖当前站点的工具额外实现 `ContextAwareToolInterface::executeWithContext()`；`ToolRegistry` 会自动传入 `sessionId`。
- 参数缺失、未选站点、外部查询失败等情况返回带 `error` 的数组，不要把预期业务错误直接抛成未捕获异常。
- 工具结果只返回真实数据；商品、订单等列表的 `id` 必须保留，Agent 展示编号时使用真实 `id`，禁止顺序编号。

在 `AppServiceProvider::register()` 的 `ToolRegistry` 构造列表中注册新工具。构造器需要容器依赖时，使用 `$app->make(...)`；需要站点上下文时参照现有工具注入 `CurrentStoreManager`。

### 第二步：定义 Agent 的工具子集

仍在 `AppServiceProvider::register()` 中，用 `$tools->only([...])` 从完整工具表裁剪：

```php
$refundTools = $tools->only([
    'query_order',
    'query_logistics',
    'search_knowledge',
    'switch_store',
    'list_stores',
    // 新工具注册后在此加入，例如 'query_refund'
]);
```

只授予该角色真正需要的工具，避免无关工具干扰模型选择。`only()` 会忽略未注册的名称，因此工具名写错不会自动报错，必须通过测试确认它确实出现在模型请求的 `tools` 中。

### 第三步：注册到 Router 专职 Agent 目录

在 `new RouterAgent(...)` 的第三个参数数组中增加一项：

```php
'refund_specialist' => [
    'name' => '退款专员 Agent',
    'description' => '退款进度、退款规则、退款异常与退货退款衔接问题',
    'agent' => $specialist(
        '你是跨境电商退款专员。只依据工具返回值回答，查不到就直说，不要编造。'
        ."\n\n".'涉及订单、物流或站点数据时，先确认用户已选站点；未选站点时引导用户调用 switch_store。'
        ."\n\n".self::OUTPUT_RULE,
        $refundTools,
    ),
],
```

目录项的三个字段要求：

- **数组键**：稳定的路由 ID，使用 snake_case；模型结构化输出的 `agent` 会使用这个值。
- **`name`**：供路由提示词展示的中文角色名。
- **`description`**：路由选择依据，应写清职责边界和典型问题，避免与现有 Agent 描述重叠。
- **`agent`**：通过现有 `$specialist` 闭包创建，自动共享会话、压缩器、模型客户端、用户画像和站点管理器。

`RouterAgent` 会自动把新目录项加入路由提示词与 `agent` 字段的 `enum`，无需再修改路由 Schema。无法识别或模型返回未知键时仍回退到 `customer_service`。

### 第四步：检查提示词与会话语义

新增 Agent 的提示词至少明确：

1. 角色与职责边界。
2. 只能依据工具结果回答，查不到不得编造。
3. 需要站点数据时如何处理“未选站点”。
4. 拼接 `AppServiceProvider::OUTPUT_RULE`，保证列表编号使用真实数据 ID。

所有专职 Agent 共享同一个 `sessionId` 的会话和画像。每轮发给模型时，`ReactAgent` 会换成当前 Agent 的 system prompt，不会沿用上一个角色的提示词；不要为每个 Agent 拼接独立的 session 后缀。

### 第五步：按需处理渠道展示

普通文本回答无需修改渠道代码。

如果新工具需要飞书专用卡片，再修改 `FeishuCardBuilder` 和 `FeishuMessageJob` 的工具结果到卡片映射；否则保持文本回复。新增卡片逻辑时必须补充对应 Feature 测试，并确认命令快速路径与普通 ReAct 路径都符合预期。

下面沿用前文**虚拟的** `query_refund` 工具，给出一套完整适配示例。假设工具成功时返回：

```php
[
    'refund_id' => 'RF2026001',
    'order_id' => 'A1001',
    'status' => 'processing',
    'amount' => 19.95,
    'currency' => 'USD',
]
```

工具失败时返回 `['error' => '...']`。新增卡片前应先固定这个结果契约，避免卡片层猜测多种字段格式。

#### 5.1 在 FeishuCardBuilder 中新增卡片方法

在 `app/Agent/Integrations/FeishuCardBuilder.php` 中新增公有方法。错误结果或缺少业务主键时返回 `null`，让现有调用方自动回退为文本：

```php
/**
 * 把退款查询结果转换为飞书卡片。
 *
 * @param  array<string, mixed>  $result  query_refund 工具结果
 * @param  string  $answer  模型最终回答，作为卡片备注
 * @return array<string, mixed>|null 无有效退款数据时返回 null
 */
public function refundCard(array $result, string $answer = ''): ?array
{
    $refundId = (string) ($result['refund_id'] ?? '');

    // 业务失败或缺少主键时不生成卡片，由调用方回退为文本回复
    if ($refundId === '' || isset($result['error'])) {
        return null;
    }

    $lines = [
        '**订单号**：'.(string) ($result['order_id'] ?? '-'),
        '**退款状态**：'.(string) ($result['status'] ?? '-'),
        '**退款金额**：'.$this->money(
            $result['amount'] ?? null,
            (string) ($result['currency'] ?? 'USD'),
        ),
    ];

    return $this->card('退款 '.$refundId, [
        [
            'tag' => 'div',
            'text' => [
                'tag' => 'lark_md',
                'content' => implode("\n", $lines),
            ],
        ],
        [
            'tag' => 'action',
            'actions' => [
                $this->button(
                    '查询最新进度',
                    '查询退款 '.$refundId.' 的最新进度',
                    'primary',
                ),
            ],
        ],
    ], $answer);
}
```

这里复用了类内已有的 `card()`、`button()` 和 `money()`，不需要新增卡片协议封装。按钮的 `query` 会被现有 `FeishuBot::handleCardAction()` 读取，并作为一条新消息交给 Agent 处理；不要另造一套按钮回调协议。

#### 5.2 把新工具注册到普通 ReAct 卡片选择流程

在同一个 `FeishuCardBuilder` 的 `fromToolResults()` 中增加匹配项：

```php
$card = match ($name) {
    'search_product' => $this->productCard($result, $answer),
    'query_order' => $this->orderCard($result, $answer),
    'calculate_shipping' => $this->shippingCard($result, $answer),
    'query_refund' => $this->refundCard($result, $answer),
    default => null,
};
```

这里的键必须与 `ToolInterface::name()` 完全一致。`fromToolResults()` 会按工具调用顺序倒序挑选第一个可生成的卡片；如果多个工具都能出卡片，应把更符合“最后执行结果优先”语义的工具留在该统一流程中，不要在 Job 里再写一套优先级。

普通 ReAct 对话路径下，`FeishuMessageJob::handle()` 已经收集工具结果并选择卡片，**无需修改**：

```php
$card = $handoff
    ? $cards->handoffCard($result)
    : $cards->fromToolResults($toolResults, $answer);

if ($card !== null) {
    $client->replyCard($this->messageId, $card);
} else {
    $client->replyText($this->messageId, $answer);
}
```

`FeishuClient::replyCard()` 已负责用 `msg_type=interactive` 回复并把卡片 JSON 编码到 `content`，因此也不需要修改 HTTP 客户端。

#### 5.3 仅在支持斜杠命令快速路径时补 Job 映射

如果新工具还会通过 `/refund` 之类的斜杠命令直接执行，才需要修改 `FeishuMessageJob::runCommand()` 的匹配：

```php
$card = match ($tool) {
    'search_product' => $cards->productCard($result),
    'query_order' => $cards->orderCard($result),
    'query_refund' => $cards->refundCard($result),
    default => null,
};
```

项目当前只注册了已有斜杠命令；新增 `/refund` 还需同步修改 `FeishuBot::parseCommand()` 的命令解析并补测试。若只通过自然语言由 Agent 调用 `query_refund`，则不做本步骤。

#### 5.4 增加卡片结构与真实回复测试

可以先对 Builder 做快速单元测试，验证字段映射、按钮 query 和错误回退：

```php
public function test_it_builds_a_refund_card(): void
{
    $card = (new FeishuCardBuilder)->refundCard([
        'refund_id' => 'RF2026001',
        'order_id' => 'A1001',
        'status' => 'processing',
        'amount' => 19.95,
        'currency' => 'USD',
    ], '退款正在处理中。');

    $this->assertNotNull($card);
    $this->assertSame('退款 RF2026001', $card['header']['title']['content']);
    $this->assertStringContainsString('A1001', $card['elements'][0]['text']['content']);
    $this->assertStringContainsString('19.95 USD', $card['elements'][0]['text']['content']);
    $this->assertSame(
        '查询退款 RF2026001 的最新进度',
        $card['elements'][1]['actions'][0]['value']['query'],
    );

    $this->assertNull((new FeishuCardBuilder)->refundCard(['error' => '未找到退款记录']));
}
```

再参考 `tests/Feature/Agent/FeishuMessageJobTest.php`，用 `Http::fake()` 模拟模型工具调用和飞书回复接口，并断言实际发送的是交互卡片：

```php
Http::assertSent(function (Request $request): bool {
    if (! str_contains($request->url(), '/messages/om_msg/reply')) {
        return false;
    }

    if ($request['msg_type'] !== 'interactive') {
        return false;
    }

    $card = json_decode((string) $request['content'], true);

    return is_array($card)
        && ($card['header']['title']['content'] ?? '') === '退款 RF2026001'
        && str_contains(
            (string) ($card['elements'][0]['text']['content'] ?? ''),
            'A1001',
        );
});
```

Feature 测试还应分别覆盖：成功时发送卡片、工具返回 `error` 时回退文本、转人工时仍优先使用 `handoffCard()`；若新增了斜杠命令，再断言快速路径不请求 `chat/completions`。

只有需要暴露一个独立于统一对话接口的新业务能力时，才新增路由或控制器；单纯新增专职 Agent 不做这一步。

## 4. 必须补充的测试

参考 `tests/Feature/Agent/RouterAgentTest.php` 和 `tests/Unit/Agent/Tools/`，使用 `Http::fake()` 模拟模型与外部 HTTP，不请求真实服务。

### 新 Agent 至少覆盖

- 路由能选中新增的 Agent 键。
- 分发后使用新 Agent 自己的 system prompt。
- 模型请求只包含授权的工具子集。
- 与既有 Agent 切换时仍共享历史，且不串 system prompt。
- 未知路由仍回退到默认 Agent（已有回归测试时无需重复）。

### 新工具至少覆盖

- 正常参数返回正确业务结果。
- 缺少必填参数或参数非法时返回明确错误。
- 需要站点的工具覆盖“未选站点/provider 为空”。
- 涉及外部 API 时覆盖 HTTP 失败与成功响应。
- 涉及列表输出时保留真实数据 ID。

### 渠道行为变化时追加

- API/Web/飞书中被修改的渠道增加对应 Feature 测试。
- 触及飞书 Node sidecar 时补充或更新 `tests/Node/feishu-websocket.test.mjs`。
- 触及前端资源时验证生产构建。

## 5. 本地验证与交付清单

新增 Agent 后，可用 CLI 做手工冒烟（需要本地 `.env` 中配置有效模型凭证）：

```bash
php artisan agent:chat --mode=router --session=new-agent-smoke
```

输入新 Agent 的典型问题，观察 `[路由]` 是否选中目标 Agent、`[tool]` 是否只调用授权工具；再用追问验证共享会话与角色切换。

合并前运行：

```bash
vendor/bin/pint --test
php artisan test
```

触及飞书 sidecar 时：

```bash
node --test tests/Node/feishu-websocket.test.mjs
```

触及前端时：

```bash
npm run build
```

交付前逐项确认：

- [ ] 新工具已加入完整 `ToolRegistry`，且名称与 `only()` 中完全一致。
- [ ] 新 Agent 的键、`name`、`description` 和提示词完整，职责不与现有角色含糊重叠。
- [ ] 复用 `ReactAgent` 和 `ServiceDesk`，未复制会话、路由或渠道代码。
- [ ] 列表/表格编号使用真实数据 ID，提示词包含 `OUTPUT_RULE`。
- [ ] 新类与关键公有方法有准确的中文注释，说明职责、参数、返回值和失败语义。
- [ ] 测试使用 fake/mock，不依赖真实外部服务，全套测试通过。
- [ ] 若新增配置项，已同步 `.env.example`、相关配置文档和部署说明。
- [ ] 若改变接口、命令或渠道行为，已同步 README 与相关文档。
- [ ] 按 [上线检查清单](launch-checklist.md) 完成代码审查、CI 与上线验证。

## 6. 最常见改动组合速查

| 场景 | 需要修改/新增的文件 |
|------|---------------------|
| 只新增一个专职 Agent，复用现有工具 | `AppServiceProvider.php` + 路由/提示词 Feature 测试 |
| 新增 Agent + 新业务能力 | 新 `Tools/*Tool.php` + `AppServiceProvider.php` + 工具测试 + 路由测试 |
| 新 Agent 需要新的飞书卡片 | 上述文件 + `FeishuCardBuilder.php` + `FeishuMessageJob.php` + 飞书 Feature 测试 |
| 只给现有 Agent 增加工具权限 | 新工具及其注册（如需要）+ 对应 Agent 的 `$tools->only()` 列表 + 测试 |
| 只调整角色话术 | `AppServiceProvider.php` 中对应提示词 + 相关测试断言（如有） |
