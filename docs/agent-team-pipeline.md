# 跨境电商多 Agent Team 协作流水线方案

## 当前状态（2026-12-16）

### P1-3 飞书任务中心

任务中心复用内容矩阵、商品体检和批量草稿的任务记录。查询和操作仅限原群、原会话和发起人。群内回复对群成员可见。执行 `php artisan migrate` 后更新配置缓存并重启队列和飞书监听进程。

| 指令 | 用途 |
|---|---|
| `任务中心`、`任务中心 2` | 按创建时间倒序查看最近任务，每页 5 条 |
| `任务中心 失败 1` | 支持排队中、执行中、已完成、失败、已取消五种状态 |
| `任务详情 <T开头的任务号>` | 查看步骤、通知失败、错误摘要、批次、模型用量和私有文件清单 |
| `任务状态 <任务号>` | 查看已有任务卡或文本结果 |
| `取消任务 <任务号>` | 停止排队或正在执行的任务，已发出的模型调用仍可能计费 |
| `重试任务 <任务号>` | 对失败或已取消的任务重新执行，可能产生模型费用 |

每个原任务最多创建一个直接重试任务，重复指令返回同一新任务号。如新任务仍失败，使用新任务号继续。批量任务仅为所选 SKU 新建独立批次，重新读取商品。粘贴评论复用已脱敏的文本。链接任务的原始链接已清理，需重新提交。旧任务缺少站点绑定或同名站点已换址时同样需要重新提交。重试不复制产物、审批或写入记录。

模型计量只覆盖开启本功能后的团队结构化调用，包括规划、评论分析和文案改写。每次调用单独记录模型名和返回的输入、输出 Token 数，不保存提示词或返回正文。未收到用量时显示用量不完整。历史任务没有调用记录时不推算成本。

可选设置 `TEAM_MODEL_RATES`，按精确模型名配置每百万输入和输出 Token 的美元价格，使用十进制字符串。下例为虚构单价，仅演示格式。

```dotenv
TEAM_MODEL_RATES='{"example-model":{"input":"2.00","output":"4.00"}}'
```

费用在调用完成时按当时配置计算。任何一次缺少用量或有效单价，整项费用显示未知。估算未考虑缓存优惠、阶梯费率等，结算以服务商账单为准。可运行 `php vendor/bin/phpunit --filter TaskCenterTest` 验证权限、重试、产物及计量。

#### P1-3 本机联调（2026-12-16）

按下方 P1-1B 本机验收说明设置 `LISTING_WP_FIXTURE`，执行 `php tests/Fixtures/Team/smoke.php --center`。默认模拟模型和飞书响应，以每百万输入 2 美元、输出 4 美元的虚构费率检查公式。追加 `--live-model` 会将本机副本的合成商品参数发送到已配置的 HTTPS 模型服务并产生费用。脚本本身不会向真实群发消息。

| 检查 | 结果 |
|---|---|
| 任务查询 | 从飞书事件适配层注入 6 个初始任务，双进程队列验证翻页、进度、失败原因及已取消筛选 |
| 权限和重试 | 跨群及跨用户的 4 次查询、重试均被拒绝。重复重试只新建 1 个关联任务，原任务保持已取消，没有新增审批 |
| 产物 | 新任务完成 2 个步骤，6 份文件逐一核对字节数和 SHA-256 |
| 计量 | 离线模拟 100 个输入、25 个输出 Token，估算 USD 0.000300。真实模型本次调用 1 次，输入 705、输出 499 Token，未按示例费率推算实际账单 |
| 投递 | 单独向授权测试群发送 1 张结果回放卡，飞书返回消息 ID。未覆盖真人从群内输入命令经长连接触发的完整流程 |

补充回归覆盖任务入队后站点换址、换址后查询已有重试号、部分用量缺失。站点换址后在规划和评论分析前停止。已知 Token 仍会显示并标明用量不完整，不计算整项费用。

### P1-1C 批量商品体检与草稿

部署时执行 `php artisan migrate` 为 `team_tasks` 增加可空的 `batch_no` 索引列，重启队列工作进程和常驻飞书进程。以下每行是一条独立消息，使用配置中的 WooCommerce 站点名和已发布商品的精确 SKU。

```text
商品体检 demo 001 002
批量草稿 demo 001，002
批次状态 <回执中的 B 开头批次号>
取消批次 <回执中的 B 开头批次号>
任务状态 <单件 T 开头任务号>
```

- 单批限同一站点 1 至 10 个不同 SKU，支持空白和中英文逗号分隔，保留前导零和大小写。相同飞书消息重投沿用原批次。主动重发一条新消息会创建新批次。
- 批次创建时绑定站点名和地址。若同名站点换址，旧批次不能继续读取、生成、预览或申请审批，请核实配置后重新提交。商品接口必须明确返回 `status=publish`，否则该件停止处理。
- 主卡投递必须取得飞书消息 ID 才会记为成功。若响应缺少 ID，通知按现有队列策略重试，不会重新生成草稿。若飞书实际已收取首张卡，可能出现重复卡片，只有成功绑定的主卡可申请审批。
- 体检只读取店铺，检查标题、主图、描述、价格、库存、公开参数和配置的合规规则。体检已完成表示生成了报告，仍需查看阻断项和建议。私有报告保存在 `storage/app/team/<任务号>/health/report.json`。
- 批量草稿会自行逐件体检。找不到商品、缺名称或公开参数、商品事实未通过合规检查时，该件停止且不调用模型。其余商品用本次读取的名称和公开参数生成草稿，不提供评论或现有营销描述。目标市场、确认场景或独立卖点不足时可预览，不能申请审批。
- 每批返回一条汇总回执，每件单独通知结果。仅发起人可在原会话查询或取消，取消保留已完成结果，已发出的模型请求可能仍计费。草稿不会自动写入，满足条件后可逐件走 P1-1B 测试站审批。

#### P1-1C 本机验收（2026-12-16）

按下方 P1-1B 本机验收说明准备临时安装和 `review-copy.sqlite`，设置 `LISTING_WP_FIXTURE`。执行 `php tests/Fixtures/Team/smoke.php --batch`。脚本复制测试数据库，在新副本创建合成商品，通过 WooCommerce REST 控制器按 SKU 查询，将响应快照交给两个独立队列进程。默认使用模拟模型。追加 `--live-model` 会通过配置的 HTTPS 模型服务生成两份草稿并产生费用。两种模式都模拟飞书入站、投递和审批，不向群聊发送消息。

| 项目 | 验收结果 |
|---|---|
| 体检 | 两件商品均生成报告，缺少公开属性的商品保留阻断原因 |
| 混合批次 | 重复 SKU 和重复事件去重后共 4 件。50g、70g 商品各生成 3 个候选标题和独立草稿，缺少属性和不存在的 SKU 各失败 1 件 |
| 取消与审批 | 另一个批次在执行前取消，步骤执行次数为零。跨商品卡片申请被拒绝，指定商品可进入待审批并由模拟审批人拒绝 |
| 真实模型 | 初次生成含从材质、重量推断出的定性描述。调整无评论提示词后复测，两份正文均保留各自重量，未再断言轻便或柔软。仍需人工复核 |
| 真实飞书 | 单独向授权群发送并更新一张验收回放卡片，两次接口调用成功。卡片仅含合成商品及验收结果，无可执行按钮 |

本次未覆盖真实用户从飞书长连接发起批次、真实审批按钮和远端店铺 HTTP 鉴权。批次验收未执行商品写入。

### 单商品内容矩阵

一期 1A 已接入飞书命令、异步规划、依赖调度、分角色模型、进度卡片与私有文件存储。下文分期验收表包含后续目标。所有草稿只供审核，不自动发布。

在已配置飞书、模型和 WooCommerce 的测试环境执行迁移，按[部署手册](deployment.md)运行默认队列和 team 队列。将下例中的 demo 换为配置中精确的站点 name，将 SKU-001 换为已发布且具有公开属性的商品 SKU。整段作为一条飞书消息发送。

```text
内容矩阵 demo SKU-001
表带戴久了有点磨手。
晚上看不清刻度。
表盘太厚，容易卡住袖口。
```

- 评论最多 8000 字，每行一条，去重后接受 1～200 条。也可发送 `内容矩阵 demo SKU-001 https://example.com/reviews`，换成有权读取的公开评论页。仅抓取一个静态 HTML 页面，按跳转目标检查 robots 规则，最多 1 MiB、100 个候选节点。支持 reviewBody、review-body、review-text 和 comment-text。动态页面、受限页面或未识别到评论时请粘贴原文。语言取站点 locale，缺省为 en。
- 发送 `任务状态 <任务号>` 可取回结果，发送 `取消任务 <任务号>` 可终止后续步骤。仅原会话发起人可操作。运行中取消会丢弃在途结果，已经发出的请求仍可能计费。
- 评论会入库并提交到所配置的模型，结果发回原聊天。群聊中的其他成员可见，使用前请去除个人信息。
- VOC 对非空评论行去重并编号，记录评论数、引用数和来源编号。按实际证据提取 0～3 个不同痛点，各自引用不同评论中的至少两个有效字符，拒绝相互包含的片段。逐字匹配不能判断语义是否准确。
- GEO 在交付前检查标题和正文中的阿拉伯数字，排除完整商品名，按公开属性值核对常见质量、长度、体积和电气单位。显式使用属性名时还核对该字段的首个数值。无法核实的数值返回 `[PARAM_DROPPED]`。缺少商品名称或公开参数返回 `[INPUT_MISSING]`。中文数字、同义字段和功效描述仍需人工审核。
- 运行 `php vendor/bin/phpunit --filter TeamPipelineTest` 复查规划、并行依赖、产物、卡片及抓取。用 `php vendor/bin/phpunit --filter ContentTasksTest` 复查两步兼容路径。已在独立 SQLite 数据库用两个常驻队列进程和模拟接口验证并行分支各领取一次、生成一份草稿、当时的 1A 版本登记 11 个文件。

### P0-2B 少量评论与追加反馈

一条评论即可开始。两条好评加一条颜色反馈时，仅围绕颜色给出建议。没有明确问题时，草稿仅参考商品资料和已确认的使用场景。模型提出的问题若全部无法核对原文，系统会以 `[VOC_INVALID]` 停止。部分引文无效时只保留核实通过的条目。低样本统计仍标记 `[LOW_SAMPLE]`。

如需更多反馈，在原飞书会话把以下内容作为一条消息发送，将尖括号部分替换成任务号。

```text
补充评论 <任务号>
2/5 The strap scratched my wrist.
3/5 The instructions were unclear.
```

- 仅发起人可补充本人已完成、失败或已取消的单商品内容任务。站点绑定必须仍然有效。每行粘贴一条脱敏原文，不接受独立链接。
- 系统合并已保存的评论和新增文本，按整行去重。网页来源仅复用已提取的评论，不重新访问链接。若之前抓取失败，仅使用本次粘贴的文本。无新增有效内容或合并后超限时不建任务。
- 系统重新读取商品，重新分析合并后的评论并生成新稿，会产生新的模型用量。原稿、审批与写入记录保留，新稿需独立审批。用「任务详情」查看上一个任务号。继续追加时请使用最新任务号。
- 部署时执行 `php artisan migrate` 并重启监听和队列。新增字段 `team_tasks.supplement_of` 指向直接来源任务，与失败重试独立。

### 规划、执行和文件

- `lead` 只接收站点、SKU、语言、来源类型及输入长度，规划时不发送评论正文。允许 2～3 个业务步骤，每个角色只出现一次。通常 VOC 和只读商品查询并行，GEO 等待两者完成。也可安排串行依赖，或省略独立商品步骤，由 GEO 自行查商品。未知角色、非法依赖或模型异常回退到三步并行计划。计划及是否回退见 `team_tasks.plan_json`。
- `TEAM_LEAD_MODEL`、`TEAM_VOC_MODEL`、`TEAM_GEO_MODEL` 使用同一模型网关，留空回退到 `LLM_MODEL`。可用 `TEAM_PLANNING=false` 保留固定两步流程，已创建的任务沿用入库的依赖。
- 卡片默认开启。接单后优先更新原卡片，更新失败时另发一张并保存新消息 ID。查询按当前状态单独回复。可用 `TEAM_CARDS=false` 切回文本。卡片内的产物路径是服务器相对路径，不是公开下载链接。
- `storage/app/team/{任务号}/` 保存 lead 计划、可选 product 快照、VOC 报告和原文证据、GEO 草稿及商品简报。文件相对路径、字节数和 SHA-256 登记在 `team_artifacts`。目录含评论原文，不要映射到 Web 根目录。多节点部署需要共享该目录和缓存锁。

### 失败恢复和消息投递

- 评论页以独立容器计数，跳过嵌套命中和重复正文。带查询参数的抓取链接临时加密，VOC 成功、任务失败或取消时清除。产物中的来源链接不含查询串和片段，GEO 只接收痛点、引文与编号。不要在路径或正文中包含密钥。
- 文件先写入临时文件再归档。数据库回滚时撤销本次写入。每小时执行的 `team:prune-orphans` 只清理失败或取消已超过一小时的步骤目录内、未登记的已知输出文件。
- 接单、查询和取消卡片按消息 ID 在 `team_card_deliveries` 去重。投递异常时最多尝试三次。队列不可用或进程中断超过五分钟后由恢复命令补派。

- 每次领取子任务保存执行令牌。只有仍在运行且令牌匹配的子任务可以提交结果或报告失败。取消和迟到回调不覆盖终态。
- `TEAM_QUEUE` 默认为 `team`。调度器每分钟执行 `php artisan team:recover`，补派等待至少 5 分钟且前置条件满足的步骤。运行超过 10 分钟的步骤标为失败，需人工重新提交，以免自动重复计费。
- 每个步骤的通知单独领取，最多尝试 3 次，常规退避 15 秒和 60 秒。滞留 5 分钟的待发或发送中通知由调度器检查。查询 `team_subtasks.notification_status`、`notification_attempts`、`notification_error` 排查。错误记录异常类型。飞书已接收但本地未确认时重试可能重复送达。通知失败不重跑模型，可用任务状态指令取回草稿。

### 1B 评论归因与 WooCommerce 审核草稿

- 评论入库前过滤粘贴文本中的常见邮箱、电话、带标签的姓名、地址及订单号。抓取结果在模型调用前执行相同过滤。规则不能识别所有个人信息，请继续使用已脱敏的评论。
- ReviewStats 对规范化行去重，最多保留 200 条。支持行首 `1/5`、`5 星`、`3 stars` 等明确标注。差评率取 1～2 星条数除以有评分的条数，无评分时均分和差评率为空。少于 20 条显示 `[LOW_SAMPLE]`。每条评论在每个匹配类别计一次，可匹配多个类别。Top 关键词仅统计已配置的问题短语，不代表全部文本的词频。缺少完整可修复性标注时不计算可修复率。以 `reviews.normalized.json` 为输入调用 `ReviewStats::compute` 可复算 `metrics.json`。
- 问题分类合并短语匹配与模型标注。模型标注须能用评论编号及原文片段核对。常见否定句会过滤，语义和可修复性仍需抽查。
- GEO 输出三个不同标题（各限 70 字符）、短描述（300 字符）、正文（2800 字符）和主词、次词、长尾词。服务端转义文本并生成详情 HTML，参数表取自公开属性，包装和保修仅使用站点提供的资料。查看 `geo/content.json` 和 `geo/lint_report.json`，完整三步计划登记 12 个文件。
- 标题检查商品名关键词、重复词、表情等。各文案字段检查数字、禁用词、品牌及使用场景。文案问题最多改写一次，参数核验失败直接阻断。模型声明的品牌和场景须在当前 SKU 的许可列表内。已配置的监测词和其他 SKU 的许可词也会在正文等字段中检查。未声明且未收录的品牌或场景仍可能漏检，发布前须人工复核。
- Product Brief 1B.2 仅从不同的公开属性选取卖点。缺目标市场、已确认场景或不足四条独立属性时，仍可生成审核草稿，简报列明缺项。下游使用前调用 `ProductBrief::requireReady` 复核必填项和卖点依据。
- 在 `config/services.php` 的 `services.store.sites` 对应站点配置目标市场 `target_market`、禁用词列表 `forbidden_words`、监测列表 `monitored_brands` 和 `monitored_scenes`。按 SKU 配置 `authorized_brands_by_sku` 和 `usage_scope_by_sku`，值为经确认的字符串列表。可选的 `package_content_by_sku`、`warranty_by_sku` 按 SKU 映射到文本。语言不代表市场。

### 1C 业务验收（2026-12-16）

在项目根目录运行 `php tests/Fixtures/Team/smoke.php`。脚本使用独立的临时 SQLite、文件缓存和产物目录，启动两个数据库队列进程，默认拦截外部 HTTP。追加 `--live-model` 只放行已配置的 HTTPS 模型端点，会提交合成数据并产生调用费用。两个模式均不会向真实群发消息。建议在开发环境使用，执行后自动清理本轮临时数据。

| 验收项 | 实测结果 |
|---|---|
| 入站和幂等 | 从 FeishuWebSocketHandler 注入相同事件两次，只创建一个任务 |
| 队列恢复 | 删除临时库中未领取的规划作业，将派发时间回拨六分钟，执行 team:recover 后补派一次，各步骤只执行一次 |
| 内容和产物 | 离线及真实模型均通过。三步计划生成 12 份文件，逐一比对 SHA-256，检查简报、三标题和 HTML 参数表 |
| 查询和取消 | 状态查询返回的内容与最终更新卡片相同。启动前取消的另一任务未进入模型步骤，没有新产物 |
| 真实服务分段验证 | 配置中的两个本地域名连接超时。在独立的本机 WooCommerce 临时站创建合成商品 TEST，通过站内 REST 调度读取 4 项公开属性。将响应快照输入隔离队列，真实模型处理 4 条合成评论。向获授权测试群发送一张标明测试的卡片，并用本次结果更新同一条消息，两次接口均成功 |

群内投递为验收回放，移除了临时产物路径和本地链接。尚未覆盖真人群消息经 Node 长连接进入队列、原消息回复权限及指定本地站点的 HTTP 鉴权。真实模型对舒适性、轻便性等定性表述仍需人工复核。未写入现有店铺。

### P1 商品差异预览

运营人员在应用服务器执行 `php artisan team:preview <任务号>`。命令只读取成功任务及对应 WooCommerce 站点的已发布 SKU，输出 JSON，包含商品 ID、当前修改时间、简报缺项和有差异的字段。对比项为首选标题、短描述和详情 HTML。输出含店铺原文，请勿直接渲染未清洗的 HTML。

商品 ID、名称、公开参数或链接变化时，命令要求重新生成草稿。旧任务缺少商品 ID 时无法确认商品身份，也需重新生成。预览不会授权写入或更改任务状态。

### P1-1B 测试站审批、写入与回滚

审批默认关闭。只在已确认可修改的 WooCommerce 测试站配置以下字段。站点还需有 HTTPS 地址、读写凭据及完整的 1B 商品简报配置。不要把正式站标记为测试站。站点环境取自本地配置，应用无法从 URL 判断店铺是否真实营业。

```php
'environment' => 'test',
'listing_approvers' => ['ou_替换为指定审批人的应用内标识'],
```

部署时先运行 `php artisan migrate`，同步配置缓存并重启飞书监听进程和队列 Worker。多进程共享数据库、支持原子锁的缓存和同一应用密钥。保持 team 队列和每分钟的 `team:recover` 运行。更换审批人时须让所有常驻进程重新加载配置。

若使用 Webhook 接收飞书商品审批动作，须配置 `FEISHU_VERIFICATION_TOKEN`。配置了 `FEISHU_ENCRYPT_KEY` 时还须通过签名校验。长连接模式仍由飞书 SDK 接收事件。

1. 草稿成功、简报完整且商品有 ID 时，发起人可在原始任务卡点击“申请测试站审批”。原会话将收到完整的当前值和拟写入值，群内成员可见。超长差异会阻断审批，不会截断后继续。
2. 配置中的审批人在原审批卡上批准或拒绝。有效期 15 分钟。发起人只有被列为审批人时才能自审。拒绝后需重新生成草稿，过期后可在原始任务卡重新申请。
3. 队列再次核对站点、权限、商品 ID、SKU、当前版本和草稿规则，按最新规则复核公开属性、包装与保修，仅更新已发布测试商品的名称、短描述及详情 HTML。除时间戳和文案外，版本校验还覆盖商品类型、属性、常规价、促销价及库存字段。写入响应须与回读版本一致，非文案字段出现变化时转人工核对。
4. 写入核验成功后 24 小时内，审批人可在同一张卡上确认回滚。商品版本若已变化，自动回滚会被阻止。版本检查和 WooCommerce PUT 为两个请求，应用锁只覆盖本应用的写入。请避免其他系统或人员在执行窗口内同时编辑该商品。

发起人用 `任务状态 <任务号>` 查询最近一次审批，关闭审批配置后仍可查历史。数据库 `listing_reviews` 保存当前状态和加密快照，`listing_review_events` 按 ID 记录人员、操作状态与时间。审批结果卡片更新失败记录为 `notice_failed`，分别延迟 15 秒和 60 秒补发，状态变化后丢弃过期通知。补发不会重新写店铺。写入中断或回读不一致时标记 `uncertain`，需人工比对店铺与快照，禁止直接重放。恢复命令会将超过五分钟的在途写入转为待核对。

#### 本机验收

`php vendor/bin/phpunit --filter ListingReviewTest` 默认隔离外部接口。另可在 [P0-2 保留的测试目录](../SITECLONE_TEST_REPORT.md) 下将安装好的测试 SQLite 复制为根目录的 `review-copy.sqlite`，设置 `LISTING_WP_FIXTURE` 指向该目录后运行 `php vendor/bin/phpunit --filter test_only_bound_approver`。只使用可信的临时测试安装，不要使用生产数据库。测试通过 CLI 在副本内调用 WooCommerce REST 控制器，模拟飞书事件和 HTTP 传输，验证写入、重复投递、回读与回滚。未覆盖真实飞书审批按钮、远端 TLS 及接口凭据权限。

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

### 1.4 对标项目结论

参考仓库：[AI-Cross-Border-Ecommerce-Agent-Toolkit](https://github.com/heqiangdiao-wq/AI-Cross-Border-Ecommerce-Agent-Toolkit)（MIT，7 个基于运营 SOP 的 Agent 模块）。

值得吸收的 6 个做法：

| 做法 | 说明 | 本项目如何落地 |
|---|---|---|
| 七 Agent 闭环 | 01 市场 → 02 策略 → 03 Listing → 04 图片 → 05 视频 → 06 广告 / 07 评论 → 回流 03/04 | 保留 lead / voc / geo / reddit / tiktok，新增 market / strategy / image / ads，按阶段上线 |
| 确定性计算 | 指标由脚本算，模型只解读，能算的别让模型猜 | 用 PHP Metrics 服务实现，不引入 Python 运行时 |
| 输入/输出契约 | 缺字段返回 `[INPUT_MISSING]`，不猜参数；模块间用 Product Brief 通信 | 新增 Product Brief 契约与校验器 |
| 合规守卫 | 绝对化、未授权品牌、参数虚标、促销词入标题等硬拦截 | 新增 ComplianceGuard，文本与图片/视频共用同一套规则 |
| 可验证交付 | 每个模块一份自检清单，未打满不发布 | 自检清单作为产物和发布闸门 |
| 平台规范与案例 | 平台字数/字段硬指标 + 真实案例 + 预期结果 | 平台规范做成配置，案例做成回归样本 |

不直接照搬：

- 该仓库是 Prompt / 方法论仓库，不是运行时系统；本项目仍用 Laravel 任务总线承载执行。
- 它的一等平台是 Shopee 巴西 / Mercado Livre；本项目一期只做 WooCommerce，其他平台后续按配置扩展。
- 它的脚本是 Python；本项目用 PHP 实现同等确定性计算，避免引入第二套运行时。
- 原始 SOP 含刷单、刷评、恶意举报、参数虚标等违规做法；只吸收合规路径，不实现灰产动作。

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

图中只画一期到四期的核心链路；五期、六期的 `market` / `strategy` / `image` / `ads` 复用同一任务总线、状态机和队列，不改变整体架构。

关键设计：

- **队列就是 `sessions_send` 的对应物**：Agent 之间不靠群聊互相 @，而是通过数据库任务记录和 Laravel 队列传递任务，避免飞书 Bot-to-Bot 循环限制。
- **大总管只规划、不执行**：用一次结构化输出生成计划，再由任务总线派发；不在 ReAct 循环里同步执行派发工具。
- **子任务独立上下文**：每个子任务使用 `team_{task_id}_{agent}` 作为独立 session，工具集由配置裁剪，产物写入独立工作区。

## 3. 角色与职责

| Agent Key | 对标编号 | 角色 | 阶段 | 主要产出 | 外部写入 |
|---|---|---|---|---|---|
| `lead` | — | 大总管 | 一期 | 任务拆解、派发、汇总 | 无 |
| `voc` | 07 | 评论 / VOC 分析 | 一期 | 归因统计、痛点、竞品弱点、证据 | 无 |
| `geo` | 03 | Listing / GEO 内容 | 一期 / 二期 | 标题、详情、Product Brief | 二期经审批发布到 WooCommerce |
| `reddit` | — | Reddit 运营 | 三期 | 选题、评论草稿 | 经审批后提交评论 |
| `image` | 04 | 商品图片 | 四期 | 9 图规划、出图 Prompt、合规校验 | 经审批后交付 |
| `tiktok` | 05 | 商品视频 | 四期 | 脚本、分镜、配音、短视频 | 经审批后交付；不自动发布到 TikTok |
| `market` | 01 | 市场分析 | 五期 | 容量、集中度、价格带、配置机会 | 无 |
| `strategy` | 02 | 产品策略 | 五期 | 定位、定价、SKU 角色、主卖点 | 无 |
| `ads` | 06 | 广告诊断 | 六期 | 漏斗诊断、盈亏线、P0/P1/P2 动作 | 只建议，不执行后台 |

角色设计原则：按职能划分，不按平台划分。GEO 负责内容策略与输出，Reddit / TikTok 只做平台格式适配与执行，避免同一份品牌内容在不同平台被重复“创作”。

阶段说明：一期只启用 `lead` / `voc` / `geo`；`reddit` 三期接入，`image` / `tiktok` 四期接入，`market` / `strategy` 五期接入，`ads` 六期接入，避免一次性铺开。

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
- 需要站点的子任务执行前，把主任务的 `store_name` 写入子会话：`CurrentStoreManager::set("team_{task_id}_{agent}", $storeName)`；`market` / `ads` 等无站点任务跳过绑定。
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
- 提示词：放在 `resources/prompts/team/{agent}/*.md`，不把长提示词写进 Provider。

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

### 4.6 确定性计算层

原则：**能算的别让模型猜**。所有金额、比例、字符数、计数、参数溯源都由 PHP 服务计算，模型只做解读和表达。

一期实现：

- `ReviewExtractor`：把页面文本或粘贴文本转成结构化评论（评分、正文、日期、来源）；抽取由模型完成，`ReviewStats` 只接收结构化结果。抽取结果必须保留来源 URL 或原文片段，无法溯源的条目不进入统计。
- `ReviewStats`：输入标准化评论数组，输出总数、评分分布、问题类型计数、Top 关键词、可修复率（可修复问题数 / 问题总数）；VOC Agent 只解读结果。
- `ListingLint`：标题字符数（`mb_strlen`，字符不是字节）、平台上限、禁用词、核心词覆盖、重复词、促销词、表情符号。核心词来自任务输入或商品标题；缺失时跳过覆盖检查并标记 `[KEYWORDS_MISSING]`。
- `SpecConsistency`：标题、短描述和正文中与商品参数相关的数字必须能溯源到 `spec_table`；支持千分位、单位换算和允许列表（步骤序号、年份等常量）。

后续阶段：

- `MarketMetrics`：容量、CR3/CR10/HHI、价格带分箱与波谷、配置交叉表。
- `PricingCalculator`：净利率、盈亏价、目标价、优惠券余量。
- `AdMetrics`：盈亏线 ROAS/ACOS、可承受 CPC、P0/P1/P2 分级。

约束：

- 工具返回「数值 + 来源字段」，提示词禁止让模型自行重算。
- 模型怀疑数字不一致时输出 `[METRIC_SUSPECT]`，由人检查脚本输入，而不是在 Prompt 里再算一遍。
- 计算服务必须有固定样本和预期结果，作为回归测试。

### 4.7 输入/输出契约（Product Brief）

新增 `App\Agent\Team\Contracts\ProductBrief`，作为 VOC / GEO / 图片 / 视频 / Reddit / 发布之间的通信契约。

阻塞字段（缺任一则下游拒绝执行）：

- `product_name`
- `target_market`
- `platform`
- `core_selling_point`：一句话主卖点，必须可验证
- `secondary_points`：3–5 条副卖点
- `spec_table`：唯一数值来源
- `forbidden_words`
- `usage_scope_confirmed`

补充字段：`package_content`、`warranty`、`keyword_classified`、`visual_tone_hint`、`review_insights`。

规则：

- 缺失字段返回 `[UPSTREAM_MISSING]` 并停止，禁止用推测值填充。
- GEO 在一期产出 `product_brief.json`，存入 `team_artifacts`（`kind=product_brief`）。
- 图片、视频、Reddit、发布消费同一份 brief，避免每个 Agent 各自“理解”一遍卖点。
- 跨模块完成后做一次一致性比对：主卖点、关键参数、禁用词、视觉调性。

归属与版本：

- 五期之前由 GEO 根据用户输入和商品信息生成初版 brief；五期起由 `strategy` 持有 `core_selling_point` 等策略字段，GEO 只追加 `keyword_classified`、`review_insights` 和文案字段，不能覆盖主卖点。
- brief 增加 `brief_version`、`source_agent`、`updated_at`；回流生成新版本，旧版本保留可追溯。
- 阻塞校验只作用于下游消费者：GEO 的输入必须包含产品基础信息与 `spec_table`；`core_selling_point`、`secondary_points` 由 GEO 产出后才对图片 / 视频 / Reddit / 发布阻塞。

### 4.8 合规守卫

新增 `App\Agent\Team\Compliance\ComplianceGuard`，Prompt 与代码双层拦截：

| 规则 | 拦截内容 | 处理 |
|---|---|---|
| R1 | 绝对化用语（最好、100%、永久） | 改写为可验证的量化表达 |
| R2 | 未授权品牌词 / 型号 | 改为“兼容 <品牌> <型号>”或删除 |
| R3 | 参数虚标 | 数值必须能在 `spec_table` 找到，否则删除并记录 `[PARAM_DROPPED]` |
| R4 | 标题促销词 | 移出标题，记录 `[MOVE_TO_DESCRIPTION]` |
| R5 | 医疗功效、安全承诺、金融收益 | 删除并记录 `[SENSITIVE_REMOVED]` |
| R6 | 超出 `usage_scope_confirmed` 的场景 | 删除并记录 `[SCENE_DROPPED]` |

- Guard 负责检测、拦截与标注；改写由 Agent 在 Prompt 约束下完成，改写后必须重新扫描通过。
- 每次面向买家的文本或素材输出末尾必须附「合规扫描结果」区块；未命中也要写「无命中」。
- 图片 / 视频额外规则：不伪造认证标识、不伪造买家评价截图、不生成可识别真人面孔、不特指竞品外观做对比、图内参数与 `spec_table` 一致。
- 合规不通过的产物不能进入发布审批。

### 4.9 自检清单

- 每个 Agent 产出 `qa_checklist.json`，每项为二元判断（通过 / 不通过），不允许“尽量”“注意”这类模糊项。
- 一期检查项：语言规则、数值溯源、标题长度、禁用词、参数漂移、无 `TODO` 占位、证据来源可定位（URL 或原文片段）。
- 自检不通过时子任务置为 `failed`，不允许标记 `succeeded`，也不允许进入发布审批。
- 清单摘要写入飞书进度卡片。

### 4.10 Prompt 规范

所有 `resources/prompts/team/*` 使用五段结构：

1. ROLE：角色、平台、判断标准。
2. CONTEXT：平台硬规则、类目特性、业务约束。
3. INPUT：必需字段，缺失则返回 `[INPUT_MISSING]`，禁止猜测。
4. OUTPUT：固定 Markdown 标题，便于下游解析。
5. SELF-CHECK：二元检查项，任一不通过则重写。

语言规则：

- 面向买家的文本使用目标市场母语，禁止先写英文再翻译。
- 内部备注用中文；参数统一公制单位。
- 平台规则写在 CONTEXT，不写在 OUTPUT。

## 5. 数据模型

### 5.1 `team_tasks`

| 字段 | 类型 | 说明 |
|---|---|---|
| `id` | bigint | 主键 |
| `task_no` | string unique | 对外展示任务号，如 `T20261209-001` |
| `session_id` | string | 发起会话 |
| `chat_id` | string | 飞书群 ID，用于回推进度 |
| `store_name` | string nullable | 目标站点标识；内容 / 发布类任务必填，`market` / `ads` 等可空 |
| `locale` | string | 内容语言，如 `en` / `ja`；默认取站点配置，站点未配置时为 `en` |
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
| `kind` | string | `report` / `content` / `product_brief` / `qa_checklist` / `compliance_report` / `metrics` / `storyboard` / `image` / `video` |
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

> 交付建议：一期拆成 1A（任务总线 + VOC / GEO 基础文本 + 飞书）和 1B（ReviewStats / ListingLint、Product Brief、合规与自检）；1A 先跑通链路，1B 补齐质量闸门。

**范围**

- 任务表、任务总线、状态机、任务 Job。
- 大总管规划器。
- VOC Agent：抓取用户提供的评论页或粘贴文本，输出痛点与证据。
- GEO Agent：结合任务指定站点的 WooCommerce 商品信息，输出 WooCommerce 可用的长文草稿。
- 飞书入口、进度卡片、状态查询、取消。
- 模型分级配置。
- 确定性计算：`ReviewStats`（评论归因统计）、`ListingLint`（标题 / 禁用词 / 堆砌）、`SpecConsistency`（参数溯源）。
- Product Brief 契约产物，供二期发布和四期图片 / 视频消费。
- 合规守卫与自检清单，未通过不得标记成功。

**数据来源**

- 一期支持用户提供 URL，或直接在飞书消息中粘贴评论文本。
- 暂不支持 CSV / 文件上传：现有 `FeishuBot` 只处理文本消息，`FeishuClient` 也没有文件下载能力；文件能力补齐后再开放。
- 页面抓取必须复用现有 `SafeUrlFetcher`，保留其重定向逐跳校验、私网地址拦截、robots、超时、字节和页数限制，禁止直接 `Http::get()` 抓取用户 URL。
- GEO 的 `spec_table` 优先从目标 WooCommerce 商品属性读取；缺失时要求用户粘贴参数，仍缺失则返回 `[INPUT_MISSING]`，不生成推测参数。
- 不依赖 Amazon 官方评价 API；如后续需要批量数据，再评估第三方数据源或搜索 API。

**产物**

- VOC：`report.md`、`report.json`、`reviews.normalized.json`、`metrics.json`、`evidence.json`。
- GEO：`product_brief.json`、`content.json`、`content.md`、`lint_report.json`、`qa_checklist.json`。
- 所有产物写入 `storage/app/team/{task_no}/{agent}/`。

**验收标准**

| 编号 | 验收项 | 验证方式 |
|---|---|---|
| P1-01 | 飞书输入 `内容矩阵 <站点标识> <产品/主题>` 后校验站点并返回任务号 | 手工验证 + 功能测试 |
| P1-02 | 大总管输出 2–5 个子任务，Agent 和依赖合法 | 单元测试覆盖 Schema 收敛与非法计划兜底 |
| P1-03 | 无依赖子任务并发执行，有依赖子任务等待上游 | 队列测试 + 状态断言 |
| P1-04 | 子任务状态严格按状态机流转，重复 Job 不重复执行 | 功能测试模拟重复投递 |
| P1-05 | VOC 报告包含 0～3 个有独立原文证据的痛点；统计数字由 `ReviewStats` 计算并可从原始数据复现 | 人工抽查 + 结构化断言 |
| P1-06 | GEO 草稿包含标题、正文、数据或来源引用；通过 `ListingLint` 与 `SpecConsistency` | 人工抽查 + 工具断言 |
| P1-07 | 每个子任务完成/失败后飞书收到进度卡片 | 手工验证 |
| P1-08 | `任务状态` 与 `取消任务` 可用 | 手工验证 + 功能测试 |
| P1-09 | 一期不产生任何外部平台写入，仅对用户提供的 URL 做只读抓取 | 代码审查 + 网络调用断言 |
| P1-10 | 新增测试全部通过，`pint` 无格式问题 | `php artisan test` + `vendor/bin/pint --test` |
| P1-11 | 站点缺失或不存在时拒绝创建任务 | 功能测试 |
| P1-12 | GEO 子任务能读取目标站点商品信息（子会话已绑定站点） | 功能测试 |
| P1-13 | 模型不自行重算统计指标，报告数字与 `ReviewStats` 输出一致 | 对比测试 |
| P1-14 | 标题超长、禁用词、参数无法溯源时被工具拦截 | 工具单测 |
| P1-15 | `product_brief.json` 必填字段齐全，下游可消费 | Schema 校验 |
| P1-16 | 每次面向买家的文本产物都包含合规扫描区块；无命中时写「无命中」 | 结构化断言 |
| P1-17 | 自检清单未通过时子任务不能标记成功 | 状态机测试 |
| P1-18 | VOC 抽取结果保留来源片段，PII 已脱敏，无法溯源的条目不进入统计 | 结构化断言 |
| P1-19 | GEO 输出 3 个标题、短描述、详情 HTML 和关键词分类 | Schema 校验 |
| P1-20 | `spec_table` 来自商品属性或用户输入；为空时返回 `[SPEC_MISSING]` | 功能测试 |

**一期不做**

- 不发布到 WooCommerce。
- 不调用 Reddit / TikTok / 火山方舟。
- 不做多飞书机器人。

#### 7.1.1 VOC Agent 实现细节

**目标**：把用户提供的评论页或粘贴文本，转成可复现的痛点报告和证据集，供 GEO 使用。

**输入契约**

```json
{
  "source_type": "url|text",
  "source": "https://... 或评论文本",
  "site_name": "可选，提供后绑定子会话",
  "product_name": "可选",
  "locale": "en",
  "max_reviews": 200
}
```

规则：`source` 必填；URL 仅允许 `http/https`；文本长度 50–50,000 字符；`max_reviews` 20–500，默认 200。不满足时返回 `[INPUT_MISSING]`，不创建子任务。

**处理链路**

```mermaid
flowchart LR
    A[URL / 粘贴文本] --> B[fetch_review_source]
    B --> C[extract_reviews]
    C --> D[compute_review_stats]
    D --> E[VOC Agent 解读]
    E --> F[report + reviews.normalized + metrics + evidence]
```

1. `fetch_review_source`
   - URL：调用 `SafeUrlFetcher::fetch($url, 2 * 1024 * 1024)`，检查 `isSuccessful()`；HTML 去导航、页脚、脚本，保留正文段落；失败返回 `[SOURCE_UNREACHABLE]`。
   - 文本：直接清洗空白、重复换行和页眉页脚。
2. `extract_reviews`
   - 按 20–30 段分批调用 `LLMClient::chatStructured()`，Schema 固定为 `{reviews:[{rating,text,date,author,source_url,source_snippet}]}`。
   - 按 `sha1(text)` 去重；PII 脱敏（姓名、电话、地址、订单号）；没有来源片段的条目丢弃；最多保留 200 条。
   - 0 条返回 `[NO_REVIEWS]`；少于 20 条标记 `[LOW_SAMPLE]` 并降低置信度。
3. `compute_review_stats`
   - 输出总数、评分分布、平均分、差评率、问题类型计数、Top 关键词、可修复率；模型不得重算。
   - 问题类型固定：质量 / 耐用、尺寸 / 适配、兼容性、物流、包装、说明书、缺件、虚假宣传、价格 / 价值、售后。
4. `VOC Agent` 解读
   - 只基于 metrics 和 evidence 写报告；事实与推断分开；每条痛点必须带证据编号。
5. `save_voc_report` 落盘。

**报告结构**（固定标题）

1. 数据概览：来源、条数、时间范围、评分。
2. 评分与情绪。
3. 问题归因 Top 5：数量、占比、证据。
4. 用户原话证据：原文 + 来源。
5. 竞品 / 品类弱点。
6. 机会点与内容建议：供 GEO 使用的痛点、场景、禁用表达。
7. 数据限制与置信度。
8. 合规扫描结果：VOC 为内部报告，若不含面向买家文本写「不适用」。

`report.json` 顶层字段：`source`、`metrics`、`issues[]`、`evidence[]`、`opportunities[]`、`confidence`、`limitations`。

**工具与产物**

- 工具：`fetch_review_source`、`extract_reviews`、`compute_review_stats`、`save_voc_report`；需要商品上下文时复用 `get_product_details`。
- 产物：`report.md`、`report.json`、`reviews.normalized.json`、`metrics.json`、`evidence.json`。
- 标记：`[INPUT_MISSING]`、`[SOURCE_UNREACHABLE]`、`[NO_REVIEWS]`、`[LOW_SAMPLE]`、`[PII_REMOVED:n]`、`[METRIC_SUSPECT]`。

**Prompt 要点**

- ROLE：跨境电商评论分析师，先证据后结论。
- INPUT：只接受 metrics 和 normalized reviews；缺字段拒答。
- OUTPUT：固定标题；每条结论必须带 evidence id。
- SELF-CHECK：数字可溯源、证据可定位、无编造、PII 已脱敏。

**成本与限制**

- 单任务最多 200 条评论、2MB 页面、3 次抓取重试；抽取批处理 30 条 / 次。
- 只读，不登录、不绕过反爬；Amazon 等强反爬站点失败时提示用户粘贴文本。
- `chatStructured()` 目前固定 `config('agent.model')`；需先按 3.4 增加可选 `model` 参数，VOC 才能使用 `TEAM_VOC_MODEL`。

#### 7.1.2 GEO Agent 实现细节

**目标**：基于指定 WooCommerce 商品，产出可发布的标题、短描述、详情 HTML、关键词和 Product Brief。

**输入契约**

```json
{
  "site_name": "required",
  "product_id": "required，商品 ID 或 SKU",
  "locale": "en",
  "content_type": "product_description|blog_post",
  "target_keywords": ["可选"],
  "tone": "professional|friendly",
  "forbidden_words": ["可选"]
}
```

规则：站点必须存在；商品必须存在；`locale` 默认取站点配置，未配置时为 `en`；`content_type` 默认 `product_description`。

**数据准备**

当前 `WooCommerceProvider::mapProduct()` 只返回 `id/sku/name/category/price/currency/stock/description/image_url`，不足以生成参数化文案。需要补充：

| 字段 | 用途 |
|---|---|
| `short_description` | 短描述基线 |
| `description_html` / `description_text` | 保留段落结构，避免 `strip_tags` 后丢失信息 |
| `attributes[]` | 组装 `spec_table` |
| `variations[]` | 可变商品的规格差异；属性不足时按需拉取，最多 20 条 |
| `images[]` | 图片 / 视频参考图与详情图规划 |
| `tags[]`、`permalink`、`type` | 关键词与发布上下文 |
| `weight`、`dimensions` | 尺寸 / 物流卖点，必须与 `spec_table` 一致 |

`GetProductDetailsTool` 继续复用，扩展 `mapProduct` 或新增 `get_product_specs` 工具；`spec_table` 为空时返回 `[SPEC_MISSING]`，要求用户粘贴参数，禁止推测。

**生成链路**

```mermaid
flowchart LR
    A[站点 + 商品] --> B[get_product_details]
    B --> C[build_product_brief]
    C --> D[generate_listing]
    D --> E[lint_listing]
    E --> F[check_spec_consistency]
    F --> G[scan_compliance]
    G --> H[run_self_check]
    H --> I[product_brief / content / lint_report / qa_checklist]
```

1. `build_product_brief`：生成 `core_selling_point`（一句可验证）、3–5 条副卖点、`usage_scope_confirmed`、`spec_table`、`forbidden_words`；阻塞字段不全则停止。
2. `generate_listing`：一次 `chatStructured` 输出 3 个标题、短描述、详情 HTML、关键词分类；标题必须前置核心词。
3. `lint_listing`：字符数（WooCommerce 内部 60–70）、禁用词、促销词、表情、重复词、核心词覆盖；不通过则重写一次。
4. `check_spec_consistency`：短描述和详情 HTML 中与商品参数相关的数字必须溯源 `spec_table`；支持千分位、单位换算和 allowlist；无法溯源返回 `[PARAM_DROPPED]` 并阻止通过。
5. `scan_compliance`：R1–R6；不合规重写一次，二次失败子任务失败。
6. `run_self_check`：语言、标题、参数、禁用词、结构、无 `TODO`；输出 `qa_checklist.json`。

**WooCommerce 输出格式**

- 标题：3 个候选，商品标题内部上限 60–70 字符，博客标题 50–60 字符；无促销词、无表情、无全大写堆砌；飞书卡片展示字符数。一期默认取第一个通过 Lint 的标题，二期发布前由用户选一个。
- 短描述：1–2 句，纯文本，≤ 300 字符，不含 HTML；博客场景作为 excerpt。
- 详情 HTML：固定 6 段。
  1. 开场：目标语言，1–2 句。
  2. 核心卖点：3–5 条，每条带参数或证据。
  3. 使用场景：必须在 `usage_scope_confirmed` 内。
  4. 参数表：`<table>`，数值与 `spec_table` 完全一致。
  5. 包装清单与保修。
  6. 注意事项：仅当 VOC 有明确证据时生成。
- `blog_post` 使用文章结构：H2 引言 / 问题 / 方案 / 证据 / FAQ / 结论；短描述作为 excerpt；正文中的参数仍须溯源 `spec_table`。
- 关键词：写入 `content.json.keywords`，二期映射到 WooCommerce tags / meta；不堆在正文。
- 合规扫描结果只写入 `content.json.compliance_scan`，不进入买家可见 HTML。
- 详情 HTML 只允许 `h2/h3/p/ul/ol/li/table/thead/tbody/tr/th/td/strong/em/br`；保存前过滤 `script/style/iframe` 和 `on*` 属性。
- `content.json` 顶层字段：`brief_version`、`titles[]`、`selected_title`、`short_description`、`description_html`、`keywords`、`compliance_scan`、`lint`。

**工具与产物**

- 工具：`get_product_details`（扩展）、`build_product_brief`、`generate_listing`、`lint_listing`、`check_spec_consistency`、`scan_compliance`、`run_self_check`、`save_artifact`。
- 产物：`product_brief.json`、`content.json`、`content.md`、`lint_report.json`、`qa_checklist.json`。
- 标记：`[INPUT_MISSING]`、`[PRODUCT_NOT_FOUND]`、`[SPEC_MISSING]`、`[KEYWORDS_MISSING]`、`[PARAM_DROPPED]`、`[MOVE_TO_DESCRIPTION]`、`[SCENE_DROPPED]`。

**Prompt 要点**

- ROLE：目标市场母语 Listing 文案，证据优先，不写无法举证的话。
- CONTEXT：`woocommerce.json`、locale、tone、forbidden_words、商品属性。
- INPUT：Product Brief 字段；缺字段拒答。
- OUTPUT：固定 JSON Schema，不增删章节。
- SELF-CHECK：标题字符、参数溯源、场景白名单、禁用词、无 `TODO`。

**失败与重试**

- 商品不存在 → `[PRODUCT_NOT_FOUND]`。
- `spec_table` 为空 → `[SPEC_MISSING]`。
- lint / compliance 失败 → 重写 1 次；仍失败则子任务 `failed`。
- WooCommerce 读取失败 → 透传 provider 错误，不生成内容。

**验收映射**

对应 P1-06、P1-14、P1-15、P1-16、P1-17、P1-19、P1-20；VOC 额外对应 P1-05、P1-13、P1-18。

### 7.2 二期：WooCommerce 内容发布

**范围**

- `ContentPublisher` 接口与 `WooCommercePublisher` 实现。
- 支持创建草稿、更新商品描述、发布文章；默认创建草稿。
- 所有外部写入（含创建草稿）都进入审批，审批通过后才执行；草稿创建与正式发布使用不同审批动作。
- 商品描述走 WooCommerce REST `/wp-json/wc/v3/products/{id}`，博客文章走 WP REST `/wp-json/wp/v2/posts`；沿用现有 `/wp-json` 与 `?rest_route=` 回退逻辑。写入需要具备写权限的密钥或 Application Password，并默认 `status=draft`。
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
| P2-08 | 自检清单或合规扫描未通过时禁止进入发布审批 | 状态机测试 |

### 7.3 三期：Reddit 半自动运营

**范围**

- `RedditClient`：OAuth 读取、搜索帖子与评论；API 访问需按 Reddit 当前政策申请并遵守额度。
- Reddit Agent：根据 VOC 结论和 Product Brief 的 `core_selling_point` 生成评论草稿。
- 评论草稿必须通过 ComplianceGuard，不允许绝对化、未授权品牌或参数虚标。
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

### 7.4 四期：商品图片 + TikTok 视频 + 火山方舟媒体生成

**范围**

- Image Agent：生成 9 图规划（主图、场景、细节、参数、包装、对比、步骤、背书、售后）、画面描述与出图 Prompt，消费 Product Brief 的主卖点和参数；商品图优先使用实拍参考图做图生图，避免模型改变产品外观；无实拍图时降级为文生图并标记必须人工复核。
- TikTok Agent 生成结构化分镜（建议 25 宫格），包含镜头、画面、文案、时长；配音字幕与 Product Brief 一致。
- 图片 / 视频必须通过合规校验：不伪造认证标识、评价截图、真人面孔，不特指竞品外观。
- 配音与字幕优先使用供应商能力；若火山方舟当前模型不支持音频，则输出配音稿和 SRT 字幕文件，视频先交付无声版。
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
| P4-07 | 图片 / 视频中的卖点与参数与 Product Brief 一致 | 一致性比对 |
| P4-08 | 商品图使用实拍参考图生成，产品外观无明显改变 | 人工抽查 |
| P4-09 | 供应商不支持音频时，能输出配音稿与 SRT 字幕 | 功能测试 |

### 7.5 五期：市场分析 + 产品策略

> 五期、六期为路线占位，不进入当前排期；一期到四期稳定后再启动。

**范围**

- `market` Agent：导入类目 CSV，调用 `MarketMetrics` 计算容量、CR3/CR10/HHI、价格带分箱与波谷、配置交叉表；模型只解读。
- `strategy` Agent：调用 `PricingCalculator` 计算净利率、盈亏价、目标价、优惠券余量；输出定位、配置、SKU 四角色（引流 / 利润 / 形象 / 防守）和唯一主卖点。
- `strategy` 产出上游 `product_brief`，`market` 的分析结果作为 `strategy` 的输入；brief 供 GEO / 图片 / 视频消费。
- `market` 的 `source_platform`（研究平台）与 brief 的 `platform`（发布平台）分开记录，由 `strategy` 映射，避免把研究平台当成发布平台。
- 继续遵守输入契约：缺列返回 `[INPUT_MISSING]`，不猜数据。

**数据来源**

- 类目 CSV 由 Web 后台上传或 CLI 导入，存入工作区；不依赖飞书文件消息。
- 导入仅限后台登录用户或服务器 CLI，限制文件类型与大小，解析前校验表头。
- 解析器按列名映射，缺列返回 `[INPUT_MISSING]`；导出格式变化时更新解析器并补回归样本。

**验收标准**

| 编号 | 验收项 | 验证方式 |
|---|---|---|
| P5-01 | 同一份样本 CSV 重复计算结果一致，指标可复现 | 回归测试 |
| P5-02 | 缺失关键列时返回 `[INPUT_MISSING]` 并列出可用列 | 功能测试 |
| P5-03 | 定价公式有单元测试，盈亏价与净利率可手算复核 | 单元测试 |
| P5-04 | 输出唯一主卖点和 3–5 条副卖点，下游可直接消费 | Schema 校验 |
| P5-05 | 税率、平台费率可配置，不写死在 Prompt 里 | 配置切换测试 |

### 7.6 六期：广告诊断 + 评论回流闭环

**范围**

- `ads` Agent：导入广告报表，调用 `AdMetrics` 计算盈亏线 ROAS/ACOS、可承受 CPC，输出 P0/P1/P2（止血 / 改善 / 放量）动作清单；只建议，不执行后台。分级阈值、税率、平台费率放配置，按站点和类目校准。
- 评论回流：VOC 的归因结果回流 GEO 的注意事项段和 Image 的详情图规划。
- 广告回流：CTR 低回流图片，零订单回流 Listing，ROAS 达标才建议放量。
- 每次回流生成新版本 Product Brief 和自检清单，保留版本记录。

**数据来源**

- 广告报表由 Web 后台或 CLI 导入，不依赖飞书文件消息；字段映射与五期共用。

**验收标准**

| 编号 | 验收项 | 验证方式 |
|---|---|---|
| P6-01 | 广告指标由 `AdMetrics` 计算，与样本报表可复现 | 回归测试 |
| P6-02 | 输出 P0/P1/P2 动作清单，不直接修改任何后台 | 代码审查 + 网络调用断言 |
| P6-03 | 回流后生成新版本 brief，旧版本可追溯 | 版本测试 |
| P6-04 | 闭环案例可按固定输入复跑，结果一致 | 端到端回归 |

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

`ImageRequest` 需支持 `reference_images`（商品实拍图）与 `aspect_ratio`；`VideoRequest` 同样支持首帧参考图，商品视频优先走图生视频。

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

`ContentDraft` 需包含 `type=product|post`、`store_name`、`locale`、`brief_version`；`WooCommercePublisher` 根据 `type` 选择 WC REST 商品接口或 WP REST 文章接口。

二期实现 `WooCommercePublisher`；Shopify 后续实现 `ShopifyPublisher`，Agent 与工具不需要改。

### 8.3 `config/team.php`

```php
return [
    'agents' => [
        'lead' => ['model' => env('TEAM_LEAD_MODEL')],
        'voc' => ['model' => env('TEAM_VOC_MODEL')],
        'geo' => ['model' => env('TEAM_GEO_MODEL')],
        'reddit' => ['model' => env('TEAM_REDDIT_MODEL')],
        'image' => ['model' => env('TEAM_IMAGE_MODEL')],
        'tiktok' => ['model' => env('TEAM_TIKTOK_MODEL')],
        'market' => ['model' => env('TEAM_MARKET_MODEL')],
        'strategy' => ['model' => env('TEAM_STRATEGY_MODEL')],
        'ads' => ['model' => env('TEAM_ADS_MODEL')],
    ],

    'publish' => [
        'driver' => env('TEAM_PUBLISH_DRIVER', 'woocommerce'),
    ],

    'platform_specs' => [
        'path' => resource_path('specs/platforms'),
        'default' => 'woocommerce',
    ],

    'compliance' => [
        'enabled' => true,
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

### 8.5 平台规范与 Prompt 文件

- 平台规范放 `resources/specs/platforms/{platform}.json`，一期先建 `woocommerce.json`，包含内部建议的标题长度（60–70 字符）、描述结构、禁用词、图片规则、版本与更新时间。WooCommerce 没有统一硬上限，这里是项目内部规范，可按主题和 SEO 调整。
- 后续扩展 `amazon.json` / `shopee.json` / `mercadolivre.json` / `tiktokshop.json`，只改配置不改代码。
- 平台规则变更时更新配置并记录版本；发布前重新跑 `ListingLint`，不依赖上一次结果。
- Prompt 放 `resources/prompts/team/{agent}/00_system.md` 与任务级 Prompt，遵循 4.10 的五段结构。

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
| `app/Agent/Team/Metrics/ReviewStats.php`、`ListingLint.php`、`SpecConsistency.php` | 一期确定性计算 |
| `app/Agent/Team/Extractors/ReviewExtractor.php` | 评论结构化抽取 |
| `app/Agent/Team/Metrics/MarketMetrics.php`、`PricingCalculator.php`、`AdMetrics.php` | 五期、六期确定性计算 |
| `app/Http/Controllers/Team/TeamImportController.php`、`app/Console/Commands/ImportTeamData.php` | CSV 导入入口 |
| `app/Agent/Team/Contracts/ProductBrief.php` | 模块间契约与校验 |
| `app/Agent/Team/Compliance/ComplianceGuard.php` | 文本与媒体合规检查 |
| `resources/specs/platforms/woocommerce.json` | 平台输出规范 |
| `resources/samples/team/*` | 回归样本与预期结果 |
| `app/Agent/Tools/Team/*.php` | 抓取、抽取、统计、Brief、Listing、Lint、合规、保存产物等工具 |
| `app/Agent/Team/DTO/ReviewItem.php`、`ReviewBatch.php`、`ListingDraft.php` | 结构化输入输出 |
| `app/Agent/Integrations/MediaGenerator.php`、`ArkMediaGenerator.php` | 媒体生成接口与默认实现 |
| `app/Agent/Integrations/ContentPublisher.php`、`WooCommercePublisher.php` | 发布接口与 WooCommerce 实现 |
| `app/Agent/Integrations/RedditClient.php` | 三期 Reddit 客户端 |
| `config/team.php` | 团队配置 |
| `resources/prompts/team/{agent}/*.md` | 各角色系统与任务提示词 |

### 9.2 修改

| 路径 | 改动 |
|---|---|
| `app/Agent/LLMClient.php` | 支持按调用指定模型 |
| `app/Agent/ReactAgent.php` / `ReactLoop.php` | 透传模型参数 |
| `app/Providers/AppServiceProvider.php` | 注册团队 Agent、工具与适配器 |
| `app/Agent/Integrations/WooCommerceProvider.php` | 一期扩展 `mapProduct` 输出 short_description / attributes / images / tags 等；二期增加发布能力 |
| `app/Agent/Tools/GetProductDetailsTool.php` | 复用并透传新增商品字段 |
| `app/Agent/Tools/SearchProductTool.php` | 搜索结果裁剪为摘要字段，避免新增详情字段撑大模型上下文 |
| `app/Agent/Integrations/FeishuBot.php` | 新增团队入口、状态查询、取消与审批回调，并同步 `HELP_TEXT` |
| `app/Agent/AssistantMenu.php` | 增加「内容矩阵」入口按钮 |
| `app/Agent/Integrations/FeishuClient.php` | 增加卡片更新、图片/文件上传与发送 |
| `config/queue.php` | 新增 `team`、`team-media` 队列 |
| `config/services.php` | 站点配置增加可选 `locale`（默认 `en`），供团队任务确定输出语言 |
| `scripts/start-feishu.ps1`、`.bat` | 启动新队列 worker |
| `docs/agent-team-pipeline.md` | 随实现进度同步更新 |

## 10. 风险与边界

| 风险 | 影响 | 应对 |
|---|---|---|
| 评论页反爬 | VOC 数据抓取不稳定 | 优先用户提供 URL / 文本；失败降级为人工提供数据 |
| WooCommerce 写权限 | 误发布或凭证泄露 | 使用最小权限账号；所有写入（含草稿）都需审批；默认 `draft` |
| WooCommerce REST 被禁用 | 二期无法写入 | 发布前做连通性与权限预检；失败回发明确原因，不重试写入 |
| 页面构建器覆盖描述 | 发布后前台不生效 | 发布前确认主题使用标准 `description` / `short_description`，必要时改用区块字段 |
| Reddit 平台规则 | 封号、限流、内容被删 | 只做搜索与草稿；审批后提交；不做自动养号 |
| Reddit API 审批/额度 | 三期能力不可用 | 先只读搜索 + 草稿；API 不可用时人工复制草稿 |
| 火山方舟成本 | 视频生成费用不可控 | 限制时长、次数和并发；`team-media` 低并发 |
| 媒体任务耗时 | 队列超时或重复提交 | 异步任务 + 轮询；`retry_after` 大于超时；状态幂等 |
| 飞书文件大小限制 | 视频无法回传 | 压缩或提供受控下载链接 |
| 视频模型无音频 | 交付不完整 | 输出配音稿 / 字幕，后续接 TTS 合成 |
| 飞书 3 秒限制 | 入口阻塞 | 入口只入队，规划与执行异步化 |
| 任务超时卡死 | 任务永久 running | 调度命令超时置 failed，允许人工重试 |
| 模型成本 | 多 Agent 调用放大费用 | 分级模型；限制 `max_steps`；子任务上下文独立且可压缩 |
| 模型编造数字 | 报告不可信 | Metrics 服务计算 + 溯源校验 + `[METRIC_SUSPECT]` |
| 跨模块参数漂移 | 文案、图片、视频卖点不一致 | Product Brief 契约 + 一致性比对 |
| 纯文生图改变产品外观 | 商品图不可用 | 图生图 + 实拍参考图 + 人工抽查 |
| 合规违规 | 下架、限流、法律风险 | ComplianceGuard + 自检闸门 + 发布前复检 |
| 平台规则变化 | 字符上限 / 禁用词过期 | 平台规范版本化，发布前重新跑 `ListingLint` |
| 导出字段变化 | CSV 解析失败 | 解析器版本化 + `[INPUT_MISSING]` + 回归样本 |
| 评论含个人信息 | 隐私与合规风险 | 入库前脱敏，移除姓名、电话、地址、订单号 |

## 11. 交付顺序

1. 一期合并前完成迁移、任务总线、VOC / GEO 与飞书入口测试。
2. 在测试 WooCommerce 站点完成二期端到端验证后，再开放生产站点写入。
3. 三期 Reddit 先以只读搜索 + 草稿上线，审批提交单独开关。
4. 四期媒体能力先在测试密钥下验证成本与稳定性，再切换默认供应商。
5. 五期先做离线 CSV 分析与策略计算，不接平台 API；策略结果先生成 brief，人工确认后再进入内容生产。
6. 六期先做只读广告诊断和回流建议，不接自动调价；闭环案例通过后再考虑自动化。

每期完成后同步更新本文档的「当前状态」与 `/help`、菜单文案，避免文档与实现不一致。
