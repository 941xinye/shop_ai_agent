# 跨境电商多 Agent Team 协作流水线方案

> 本文定义多 Agent Team 流水线的目标、角色、核心机制、数据模型、阶段计划与验收标准。
> 当前已确认：一期只做 VOC + GEO 文本；内容发布先做 WooCommerce；Reddit / TikTok 采用人工审批后的半自动模式；图片/视频生成使用火山方舟，并通过适配器保持可替换。

## 1. 目标与范围

### 1.1 总目标

在现有 Laravel 项目内复刻「大总管 + 专职 Agent」的协作方式：

1. 用户在飞书用一个入口下达营销任务。
2. 大总管拆解任务，生成可执行子任务并异步派发。
3. 每个专职 Agent 在独立会话、独立工具集、独立工作区中执行。
4. 产物落库、落盘，并在飞书回推进度。
5. 涉及外部平台写入的动作必须经过人工审批。

### 1.2 已确认决策

| 决策项 | 结论 |
|---|---|
| 一期范围 | 只做 VOC 分析 + GEO 文本产出，不对外发布 |
| 一期数据来源 | 用户提供 URL 或粘贴评论文本；暂不支持文件上传 |
| 内容发布目标 | 先做 WooCommerce；Shopify 预留接口，后续按需实现 |
| Reddit / TikTok | 半自动：Agent 生成方案或草稿，人工审批后提交或交付；不自动发布 |
| 图片 / 视频生成 | 默认接火山方舟，通过 `MediaGenerator` 接口支持替换其他供应商 |
| 飞书形态 | 一期使用单机器人 + 大总管入口，不做多机器人 |
| Agent 框架 | 复用现有 `ReactAgent` / `ReactLoop` / `ToolRegistry`，不引入 OpenClaw |

### 1.3 非目标

- 不做 Reddit 自动养号、多账号自动互动。
- 不做未经审批的独立站自动发布、Reddit 自动评论。
- 不在本期实现 Shopify 内容发布。
- 不追求每个角色一个飞书机器人；角色隔离通过会话、工具集和工作区实现。
- 不把外部平台凭证写入模型上下文、聊天记录或日志。

## 2. 总体架构

```mermaid
flowchart TB
    U[飞书群：指令 / 审批] --> FB[FeishuBot]
    FB -->|确定性入口| L[大总管 TeamLeadAgent]
    L -->|结构化计划| TB[TeamTaskBus]
    TB --> DB[(team_tasks / team_subtasks / team_artifacts)]
    TB --> Q1[team 队列]
    TB --> Q2[team-media 队列]

    Q1 --> VOC[VOC 分析师]
    Q1 --> GEO[GEO 优化师]
    Q1 --> RD[Reddit 运营]
    Q2 --> TT[TikTok 编导]

    VOC --> SRC[页面抓取 / 用户提供数据]
    GEO --> WCP[WooCommerce 发布器<br/>二期]
    RD --> RAPI[Reddit API<br/>三期]
    TT --> MG[MediaGenerator<br/>火山方舟适配器<br/>四期]

    VOC -.进度/审批.-> FB
    GEO -.进度/审批.-> FB
    RD -.进度/审批.-> FB
    TT -.进度/审批.-> FB
```

关键设计：

- **队列就是 `sessions_send` 的对应物**：Agent 之间不靠群聊互相 @，而是通过数据库任务记录和 Laravel 队列传递任务，避免飞书 Bot-to-Bot 循环限制。
- **大总管只规划、不执行**：用一次结构化输出生成计划，再由任务总线派发；不在 ReAct 循环里同步执行派发工具。
- **子任务独立上下文**：每个子任务使用 `team_{task_id}_{agent}` 作为独立 session，工具集由配置裁剪，产物写入独立工作区。

## 3. 角色与职责

| Agent Key | 角色 | 阶段 | 主要产出 | 外部写入 |
|---|---|---|---|---|
| `lead` | 大总管 | 一期 | 任务拆解、派发、汇总 | 无 |
| `voc` | VOC 市场分析师 | 一期 | 痛点、竞品弱点、证据来源报告 | 无 |
| `geo` | GEO 内容优化师 | 一期 / 二期 | 独立站或商品长文草稿 | 二期经审批发布到 WooCommerce |
| `reddit` | Reddit 运营 | 三期 | 选题、评论草稿 | 经审批后提交评论 |
| `tiktok` | TikTok 编导 | 四期 | 分镜、图片、短视频 | 经审批后交付；不自动发布到 TikTok |

角色设计原则：按职能划分，不按平台划分。GEO 负责内容策略与输出，Reddit / TikTok 只做平台格式适配与执行，避免同一份品牌内容在不同平台被重复“创作”。

## 4. 核心机制

### 4.1 任务总线

新增 `App\Agent\Team\TeamTaskBus`，负责：

- `createTask()`：创建主任务和子任务记录。
- `dispatchReadySubtasks()`：派发所有依赖已满足的子任务。
- `markRunning()` / `markSucceeded()` / `markFailed()`：状态流转。
- `cancel()`：取消未完成子任务并标记主任务。
- `progress()`：汇总进度供飞书卡片展示。

派发方式：

- 普通子任务投递到 `team` 队列。
- 图片 / 视频生成投递到 `team-media` 队列，低并发运行，控制外部 API 成本。
- 依赖关系使用 `step_no` + `depends_on` 表达；`depends_on` 引用上游的 `step_no`，子任务成功后调用 `dispatchReadySubtasks()` 释放后继。
- 子任务执行前必须把主任务绑定的 `store_name` 写入子会话：`CurrentStoreManager::set("team_{task_id}_{agent}", $storeName)`，否则现有商品/站点类工具会提示未选站点。
- 取消只对 `pending` / `waiting_approval` 立即生效；`running` 子任务标记 `cancelled` 后由执行代码在每次外部副作用前检查状态，不能强行中断已发出的请求。

幂等要求：

- Job 开头在事务中用 `lockForUpdate` 做 `pending → running` 条件更新，抢不到直接返回。
- 子任务成功后写入 `output_json` 和 `team_artifacts`，重复执行不能产生重复产物。

### 4.2 状态机

| 状态 | 含义 | 允许流转 |
|---|---|---|
| `pending` | 等待执行 | `running` / `cancelled` |
| `running` | 正在执行 | `succeeded` / `failed` / `waiting_approval` / `cancelled` |
| `waiting_approval` | 等待人工审批 | `running`（批准）/ `cancelled`（拒绝） |
| `succeeded` | 成功 | 无 |
| `failed` | 失败 | 允许人工重试后回到 `pending` |
| `cancelled` | 已取消 | 无 |

主任务状态由子任务汇总：全部 `succeeded` 为 `succeeded`；任一 `failed` 为 `failed`（成功子任务的产物保留）；存在 `waiting_approval` 为 `waiting_approval`；存在 `pending` / `running` 为 `running`；全部 `cancelled` 为 `cancelled`。

`running` 超过配置时长仍无结果的子任务，由每分钟调度命令置为 `failed` 并记录超时原因，避免任务永久卡住。

### 4.3 工作区与上下文隔离

- 工作区：`storage/app/team/{task_no}/{agent}/`。
- 会话：`team_{task_id}_{agent}`，与客服会话互不影响。
- 工具集：通过 `ToolRegistry::only([...])` 按 Agent 裁剪。
- 提示词：放在 `resources/prompts/team/*.md`，不把长提示词写进 Provider。

### 4.4 模型分级

- 大总管使用较强模型，负责拆解、依赖判断和最终汇总。
- VOC / GEO / Reddit / TikTok 使用性价比模型，负责抓取、整理和格式化。
- 给 `LLMClient::chat()` 与 `chatStructured()` 增加可选 `?string $model` 参数，由 `ReactLoop` / `ReactAgent` 透传；未指定时回退 `config('agent.model')`。
- 若需要跨供应商，再为每个 Agent 增加独立 `base_url` / `api_key`；一期只做同网关不同模型即可。

### 4.5 人工审批

- 外部写入类子任务（包括创建草稿）进入 `waiting_approval`，生成一次性审批令牌。
- 审批令牌只对任务发起人有效，默认 30 分钟过期，消费一次后失效；过期记录由调度命令清理。
- 审批内容与被执行内容绑定：保存 `approval_payload_hash`，执行前重新计算并比对，防止审批后内容被替换。
- 飞书卡片按钮 `team_approve:{subtask_id}` / `team_reject:{subtask_id}`。
- 审批通过后重新投递执行 Job；拒绝则将子任务置为 `cancelled`。
- 审批与执行结果写入 `agent` 日志通道，保留任务号、子任务号、操作人、内容哈希与结果。

## 5. 数据模型

### 5.1 `team_tasks`

| 字段 | 类型 | 说明 |
|---|---|---|
| `id` | bigint | 主键 |
| `task_no` | string unique | 对外展示任务号，如 `T20261209-001` |
| `session_id` | string | 发起会话 |
| `chat_id` | string | 飞书群 ID，用于回推进度 |
| `store_name` | string | 目标站点标识，对应 `services.store.sites[].name` |
| `locale` | string | 内容语言，如 `en` / `ja`，默认取站点配置 |
| `requester_id` | string | 发起人 open_id，用于审批校验 |
| `goal` | text | 用户原始目标 |
| `status` | string | 主任务状态 |
| `plan_json` | json | 大总管生成的计划 |
| `summary` | text nullable | 最终汇总 |
| `error` | text nullable | 失败原因 |
| `finished_at` | timestamp nullable | 完成时间 |

### 5.2 `team_subtasks`

| 字段 | 类型 | 说明 |
|---|---|---|
| `id` | bigint | 主键 |
| `task_id` | bigint | 关联 `team_tasks` |
| `agent` | string | `voc` / `geo` / `reddit` / `tiktok` |
| `step_no` | int | 计划内步骤序号，从 1 开始 |
| `title` | string | 子任务标题 |
| `instruction` | text | 给专职 Agent 的指令 |
| `depends_on` | json | 依赖的 `step_no` 数组 |
| `status` | string | 子任务状态 |
| `input_json` | json nullable | 上游产物或补充输入 |
| `output_json` | json nullable | 结构化结果 |
| `error` | text nullable | 失败原因 |
| `attempts` | int | 尝试次数 |
| `approval_token_hash` | string nullable | 审批令牌哈希 |
| `approval_payload_hash` | string nullable | 审批时的内容哈希，执行前复核 |
| `approval_expires_at` | timestamp nullable | 审批过期时间 |
| `started_at` / `finished_at` | timestamp nullable | 执行时间 |

索引：`(task_id, status)`、`(agent, status)`。

### 5.3 `team_artifacts`

| 字段 | 类型 | 说明 |
|---|---|---|
| `id` | bigint | 主键 |
| `subtask_id` | bigint | 关联子任务 |
| `kind` | string | `report` / `content` / `storyboard` / `image` / `video` |
| `path` | string | 工作区相对路径 |
| `meta_json` | json nullable | 标题、来源、尺寸、时长等 |

## 6. 飞书交互

### 6.1 入口

一期新增确定性入口，放在现有向导拦截之前：

| 用户输入 | 行为 |
|---|---|
| `内容矩阵 <站点标识> <产品/主题>` | 校验站点后创建团队任务并进入规划 |
| `任务状态 <task_no>` | 返回任务进度卡片 |
| `取消任务 <task_no>` | 取消未完成子任务（仅发起人） |
| 审批卡片按钮 | 批准或拒绝外部写入（仅发起人） |

缺少站点、站点不存在或不在 `services.store.sites` 中时直接拒绝，不创建任务。菜单与 `/help` 只展示已实现能力；规划中的功能明确标注「规划中」，不提前暴露。

### 6.2 卡片

- 接单卡片：任务号、拆解结果、预计执行的 Agent。
- 进度卡片：优先编辑原消息更新状态；`FeishuClient` 需新增 `updateCard()`（`PATCH /open-apis/im/v1/messages/{message_id}`）。接口不可用时降级为发送新卡片。
- 审批卡片：展示待发布内容摘要、目标站点、审批有效期。
- 汇总卡片：最终结论、产物路径、下一步建议。

### 6.3 异步约束

飞书 Webhook 仍需在 3 秒内返回。入口只做参数校验、建任务、入队，规划和执行全部在队列中完成。

## 7. 阶段规划与验收

### 7.1 一期：底座 + VOC + GEO 文本

**范围**

- 任务表、任务总线、状态机、任务 Job。
- 大总管规划器。
- VOC Agent：抓取用户提供的评论页或粘贴文本，输出痛点与证据。
- GEO Agent：结合任务指定站点的 WooCommerce 商品信息，输出 WooCommerce 可用的长文草稿。
- 飞书入口、进度卡片、状态查询、取消。
- 模型分级配置。

**数据来源**

- 一期支持用户提供 URL，或直接在飞书消息中粘贴评论文本。
- 暂不支持 CSV / 文件上传：现有 `FeishuBot` 只处理文本消息，`FeishuClient` 也没有文件下载能力；文件能力补齐后再开放。
- 页面抓取必须复用现有 `SafeUrlFetcher`，保留其重定向逐跳校验、私网地址拦截、robots、超时、字节和页数限制，禁止直接 `Http::get()` 抓取用户 URL。
- 不依赖 Amazon 官方评价 API；如后续需要批量数据，再评估第三方数据源或搜索 API。

**产物**

- VOC：`report.md` + `report.json`，包含痛点、竞品弱点、证据 URL、置信度。
- GEO：`content.md` + `content.json`，包含标题、摘要、正文、来源引用、目标站点、建议发布方式。
- 所有产物写入 `storage/app/team/{task_no}/{agent}/`。

**验收标准**

| 编号 | 验收项 | 验证方式 |
|---|---|---|
| P1-01 | 飞书输入 `内容矩阵 <站点标识> <产品/主题>` 后校验站点并返回任务号 | 手工验证 + 功能测试 |
| P1-02 | 大总管输出 2–5 个子任务，Agent 和依赖合法 | 单元测试覆盖 Schema 收敛与非法计划兜底 |
| P1-03 | 无依赖子任务并发执行，有依赖子任务等待上游 | 队列测试 + 状态断言 |
| P1-04 | 子任务状态严格按状态机流转，重复 Job 不重复执行 | 功能测试模拟重复投递 |
| P1-05 | VOC 报告包含至少 3 条痛点、对应证据 URL，不编造数据 | 人工抽查 + 结构化断言 |
| P1-06 | GEO 草稿包含标题、正文、数据或来源引用，无关键词堆砌 | 人工抽查 + 提示词约束 |
| P1-07 | 每个子任务完成/失败后飞书收到进度卡片 | 手工验证 |
| P1-08 | `任务状态` 与 `取消任务` 可用 | 手工验证 + 功能测试 |
| P1-09 | 一期不产生任何外部平台写入，仅对用户提供的 URL 做只读抓取 | 代码审查 + 网络调用断言 |
| P1-10 | 新增测试全部通过，`pint` 无格式问题 | `php artisan test` + `vendor/bin/pint --test` |
| P1-11 | 站点缺失或不存在时拒绝创建任务 | 功能测试 |
| P1-12 | GEO 子任务能读取目标站点商品信息（子会话已绑定站点） | 功能测试 |

**一期不做**

- 不发布到 WooCommerce。
- 不调用 Reddit / TikTok / 火山方舟。
- 不做多飞书机器人。

### 7.2 二期：WooCommerce 内容发布

**范围**

- `ContentPublisher` 接口与 `WooCommercePublisher` 实现。
- 支持创建草稿、更新商品描述、发布文章；默认创建草稿。
- 所有外部写入（含创建草稿）都进入审批，审批通过后才执行；草稿创建与正式发布使用不同审批动作。
- 商品描述走 WooCommerce REST `/wp-json/wc/v3/products/{id}`，博客文章走 WP REST `/wp-json/wp/v2/posts`；写入需要具备写权限的密钥或 Application Password，并默认 `status=draft`。
- 站点写入凭证从站点配置注入，不进入模型上下文。
- Shopify 只保留接口与配置位，不实现。

**验收标准**

| 编号 | 验收项 | 验证方式 |
|---|---|---|
| P2-01 | 审批通过后可向指定 WooCommerce 站点创建文章或商品草稿 | 测试站端到端验证 |
| P2-02 | 未审批不能创建草稿；草稿为 `draft`，正式发布需二次审批 | 审批流程测试 |
| P2-03 | 审批令牌仅发起人可用、单次有效、30 分钟过期 | 功能测试 |
| P2-04 | 外部接口失败时保留产物并回发失败原因 | 模拟 4xx/5xx |
| P2-05 | 凭证不出现在日志、模型上下文和飞书消息 | 代码审查 + 日志抽查 |
| P2-06 | 同一子任务重复审批不会重复发布 | 幂等测试 |
| P2-07 | 站点禁用 REST API 或权限不足时返回明确错误，不重复写入 | 模拟 401/403/404 |

### 7.3 三期：Reddit 半自动运营

**范围**

- `RedditClient`：OAuth 读取、搜索帖子与评论；API 访问需按 Reddit 当前政策申请并遵守额度。
- Reddit Agent：根据 VOC 结论生成评论草稿。
- 审批通过后才允许提交评论；审批内容与提交内容用哈希绑定，提交结果与链接回推飞书。
- 不做自动养号、多账号切换、批量点赞或私信。

**验收标准**

| 编号 | 验收项 | 验证方式 |
|---|---|---|
| P3-01 | 可按关键词搜索相关帖子并返回链接与摘要 | 功能测试 |
| P3-02 | 未审批的评论无法提交 | 功能测试 |
| P3-03 | 审批后只提交一次，失败可重试且不重复评论 | 幂等测试 |
| P3-04 | 限流、权限或平台错误能回发明确原因 | 模拟错误响应 |
| P3-05 | 不实现自动养号相关能力 | 代码审查 |

### 7.4 四期：TikTok 编导 + 火山方舟媒体生成

**范围**

- TikTok Agent 生成结构化分镜（建议 25 宫格），包含镜头、画面、文案、时长。
- `MediaGenerator` 接口与 `ArkMediaGenerator` 默认实现。
- 图片生成同步返回；视频生成异步提交并轮询。
- 媒体任务进入 `team-media` 队列，限制并发、时长和次数。
- 飞书回传图片或视频文件；受飞书文件大小限制，超限时生成压缩版或提供受控下载链接。
- 四期只生成并交付素材，不自动发布到 TikTok；如需自动发布，需单独评估 TikTok Content Posting API 与账号权限。

**验收标准**

| 编号 | 验收项 | 验证方式 |
|---|---|---|
| P4-01 | 分镜输出通过 Schema 校验，镜头数量与时长符合配置 | 单元测试 |
| P4-02 | 可通过火山方舟生成图片并落盘 | 测试密钥端到端验证 |
| P4-03 | 可通过火山方舟提交并轮询视频任务 | 异步任务测试 |
| P4-04 | 切换 `team.media.driver` 即可替换供应商，业务代码不改 | 配置切换测试 |
| P4-05 | 超过时长、次数或并发限制时拒绝执行并提示 | 限额测试 |
| P4-06 | 视频可上传并回推飞书；超限时有压缩或下载链接降级 | 手工验证 |

## 8. 关键接口与配置

### 8.1 媒体生成适配器

业务层只依赖接口，不直接依赖火山方舟字段：

```php
interface MediaGenerator
{
    public function generateImage(ImageRequest $request): MediaResult;

    public function submitVideo(VideoRequest $request): MediaTask;

    public function pollVideo(string $taskId): MediaResult;
}
```

默认实现 `ArkMediaGenerator`；其他供应商实现同一接口后，在 `AppServiceProvider` 中按配置绑定即可。

### 8.2 内容发布适配器

```php
interface ContentPublisher
{
    public function platform(): string;

    public function createDraft(ContentDraft $draft): PublishResult;

    public function publish(string $remoteId): PublishResult;
}
```

二期实现 `WooCommercePublisher`；Shopify 后续实现 `ShopifyPublisher`，Agent 与工具不需要改。

### 8.3 `config/team.php`

```php
return [
    'agents' => [
        'lead' => ['model' => env('TEAM_LEAD_MODEL')],
        'voc' => ['model' => env('TEAM_VOC_MODEL')],
        'geo' => ['model' => env('TEAM_GEO_MODEL')],
        'reddit' => ['model' => env('TEAM_REDDIT_MODEL')],
        'tiktok' => ['model' => env('TEAM_TIKTOK_MODEL')],
    ],

    'publish' => [
        'driver' => env('TEAM_PUBLISH_DRIVER', 'woocommerce'),
    ],

    'media' => [
        'driver' => env('TEAM_MEDIA_DRIVER', 'ark'),
        'providers' => [
            'ark' => [
                'base_url' => env('ARK_BASE_URL', 'https://ark.cn-beijing.volces.com/api/v3'),
                'api_key' => env('ARK_API_KEY'),
                'image_model' => env('ARK_IMAGE_MODEL'),
                'video_model' => env('ARK_VIDEO_MODEL'),
            ],
        ],
        'limits' => [
            'max_images' => 25,
            'max_video_seconds' => 15,
            'max_video_attempts' => 2,
        ],
    ],

    'approval_ttl_minutes' => 30,
];
```

### 8.4 队列

在 `config/queue.php` 增加：

- `team`：普通子任务，`retry_after` 1800 秒。
- `team-media`：媒体生成，`retry_after` 7200 秒，worker 并发 1–2。
- 所有队列的 `retry_after` 必须大于 Job `$timeout`，否则会出现任务仍在执行却被重复投递。

启动脚本同步加入 `scripts/start-feishu.ps1` 与 `scripts/start-feishu.bat`。

## 9. 工程改动清单

### 9.1 新增

| 路径 | 说明 |
|---|---|
| `database/migrations/*_create_team_tables.php` | 任务、子任务、产物表 |
| `app/Models/TeamTask.php`、`TeamSubtask.php`、`TeamArtifact.php` | 模型 |
| `app/Agent/Team/TeamTaskBus.php` | 任务总线 |
| `app/Agent/Team/TeamLeadAgent.php` | 大总管规划器 |
| `app/Agent/Team/TeamAgentRegistry.php` | 专职 Agent 装配 |
| `app/Agent/Team/TeamCardBuilder.php` | 飞书进度与审批卡片 |
| `app/Jobs/TeamTaskJob.php`、`TeamSubtaskJob.php` | 规划与子任务执行 |
| `app/Console/Commands/ExpireTeamApprovals.php` | 清理过期审批与超时子任务 |
| `tests/Feature/Team/*`、`tests/Unit/Team/*` | 任务总线、规划器、状态机与工具测试 |
| `app/Agent/Tools/Team/*.php` | 抓取、保存产物、发布、审批等工具 |
| `app/Agent/Integrations/MediaGenerator.php`、`ArkMediaGenerator.php` | 媒体生成接口与默认实现 |
| `app/Agent/Integrations/ContentPublisher.php`、`WooCommercePublisher.php` | 发布接口与 WooCommerce 实现 |
| `app/Agent/Integrations/RedditClient.php` | 三期 Reddit 客户端 |
| `config/team.php` | 团队配置 |
| `resources/prompts/team/*.md` | 各角色提示词 |

### 9.2 修改

| 路径 | 改动 |
|---|---|
| `app/Agent/LLMClient.php` | 支持按调用指定模型 |
| `app/Agent/ReactAgent.php` / `ReactLoop.php` | 透传模型参数 |
| `app/Providers/AppServiceProvider.php` | 注册团队 Agent、工具与适配器 |
| `app/Agent/Integrations/FeishuBot.php` | 新增团队入口、状态查询、取消与审批回调，并同步 `HELP_TEXT` |
| `app/Agent/AssistantMenu.php` | 增加「内容矩阵」入口按钮 |
| `app/Agent/Integrations/FeishuClient.php` | 增加卡片更新、图片/文件上传与发送 |
| `config/queue.php` | 新增 `team`、`team-media` 队列 |
| `scripts/start-feishu.ps1`、`.bat` | 启动新队列 worker |
| `docs/agent-team-pipeline.md` | 随实现进度同步更新 |

## 10. 风险与边界

| 风险 | 影响 | 应对 |
|---|---|---|
| 评论页反爬 | VOC 数据抓取不稳定 | 优先用户提供 URL / 文本；失败降级为人工提供数据 |
| WooCommerce 写权限 | 误发布或凭证泄露 | 使用最小权限账号；所有写入（含草稿）都需审批；默认 `draft` |
| WooCommerce REST 被禁用 | 二期无法写入 | 发布前做连通性与权限预检；失败回发明确原因，不重试写入 |
| Reddit 平台规则 | 封号、限流、内容被删 | 只做搜索与草稿；审批后提交；不做自动养号 |
| Reddit API 审批/额度 | 三期能力不可用 | 先只读搜索 + 草稿；API 不可用时人工复制草稿 |
| 火山方舟成本 | 视频生成费用不可控 | 限制时长、次数和并发；`team-media` 低并发 |
| 媒体任务耗时 | 队列超时或重复提交 | 异步任务 + 轮询；`retry_after` 大于超时；状态幂等 |
| 飞书文件大小限制 | 视频无法回传 | 压缩或提供受控下载链接 |
| 飞书 3 秒限制 | 入口阻塞 | 入口只入队，规划与执行异步化 |
| 任务超时卡死 | 任务永久 running | 调度命令超时置 failed，允许人工重试 |
| 模型成本 | 多 Agent 调用放大费用 | 分级模型；限制 `max_steps`；子任务上下文独立且可压缩 |

## 11. 交付顺序

1. 一期合并前完成迁移、任务总线、VOC / GEO 与飞书入口测试。
2. 在测试 WooCommerce 站点完成二期端到端验证后，再开放生产站点写入。
3. 三期 Reddit 先以只读搜索 + 草稿上线，审批提交单独开关。
4. 四期媒体能力先在测试密钥下验证成本与稳定性，再切换默认供应商。

每期完成后同步更新本文档的「当前状态」与 `/help`、菜单文案，避免文档与实现不一致。
