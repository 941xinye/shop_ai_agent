# Shop AI Agent 功能现状与推进建议

2026-12-17，基于 `c807b12` 及本地 P0-2A 至 P0-2C 改动。回归通过 PHPUnit 423 个用例、2497 个断言及 Node.js 7 个用例。已完成[单商品真人验收](p0-1-acceptance-2026-12-17.md)，尚未在生产环境验收。

[P0-2B 少量评论与追加反馈](agent-team-pipeline.md#p0-2b-少量评论与追加反馈)已在本机启用。真实模型复测中，三条混合评论提取出一个颜色问题，单条好评未提取问题，两份草稿均通过校验。补充指令和卡片提示通过自动化测试，尚未由真人在飞书复测。

## 已实现功能与文档

| 模块 | 可用操作与验证范围 | 操作说明与核查入口 |
|---|---|---|
| 助手与客服 | Web/API 对话、路由与规划、工具调用、会话压缩、画像、知识库和客服工作台。有自动化用例。 | [README 第 4～7 阶段](../README.md) · [新增 Agent](adding-agent.md) · [客服测试](../tests/Feature/Agent/ServiceDeskTest.php) |
| 飞书 | WebSocket、Webhook、消息处理与卡片回复。真人消息入站、文章审批和商品审批已在隔离测试站联验。 | [飞书配置](../README.md) · [消息处理](../app/Agent/Integrations/FeishuBot.php) |
| 店铺读取 | Shopify、WooCommerce 多站点接入，商品、订单和物流查询。平台鉴权和回调需按站验证。 | [接入与排障](store-integration-setup.md) |
| 内容生产 | 评论分析（VOC）、商品简报、参数一致性检查、标题和详情草稿（GEO）。合成评论与 HTTPS 测试商品已通过真实模型联验，定性卖点仍需复核。 | [单商品内容矩阵与 1C 验收](agent-team-pipeline.md) · [流水线测试](../tests/Feature/Agent/TeamPipelineTest.php) |
| 商品运营 | WooCommerce 批量体检、逐件草稿、差异预览、测试站审批写入与回滚。已在本地副本验证回读。批量生成不会自动修改商品。 | [P1-1A 至 1C](agent-team-pipeline.md) · [审批测试](../tests/Feature/Agent/ListingReviewTest.php) |
| 飞书任务中心 | 按发起人及原会话查询、取消、重试，查看产物、失败原因和模型用量。用量仅覆盖已记录的团队调用。 | [P1-3 指令表](agent-team-pipeline.md) · [任务测试](../tests/Feature/Agent/TaskCenterTest.php) |
| 预警与日报 | 新订单、低库存、订单异常、分币种日报和失败恢复。WooCommerce 回放已获 4 次飞书发送回执。P1-1 已增加全额付款、退款、净额、近 7 日趋势和平台订单差异，[P1-1C](store-integration-setup.md#p1-1c-经营异常预警) 已增加销售骤降、退款率异常、订单漏报和连续零订单预警。[P1-1D](store-integration-setup.md#p1-1d-经营异常诊断与行动建议) 可定位订单、商品及退款原因线索，给出核查步骤。[P1-1E](store-integration-setup.md#p1-1e-异常处理闭环) 支持原群认领、结案、结果回读及未解决追踪。[P1-1F](store-integration-setup.md#p1-1f-异常超时与升级提醒) 支持超时催办、主管升级、转派和效率统计。WooCommerce 七日回放、MySQL 和真实群发送回执已验证，待自然日调度及真人交接。 | [店铺接入 §4.7](store-integration-setup.md) · [调度](../routes/console.php) |
| 建站与管理 | 环境初始化、模板选择、创建、验证和删除。部署环境需逐项核验域名、权限和站点可达性。 | [建站流程](site-build-flow.md) · [上线清单 §六](launch-checklist.md) |
| 仿站 | 受控页面抓取、主题与内容打包、独立站导入。8 件示例商品，浏览器覆盖 5 个页面、3 档宽度，至结账摘要。未下单或支付，抓取不执行源站脚本。 | [仿站增补验收](../SITECLONE_TEST_REPORT.md) |
| 队列与运维 | 普通、环境和仿站队列保活、超时恢复、飞书告警。已有虚拟机常驻实例演练记录。 | [演练与复验](p2-queue-drill-2026-12-16.md) · [部署](deployment.md) · [回滚](launch-checklist.md) |
| 文章与验收记录 | 飞书审批后仅在绑定的 WordPress 测试站创建草稿。支持结果未知时只读核对，导出任务、计量及商品和文章审批事件。 | [P0-2C 核对与审计](article-recovery.md) · [文章审批](../app/Agent/Team/ArticleReview.php) · [证据导出](../app/Console/Commands/TeamEvidence.php) |
| 素材与广告 | 命令行基于授权照片制作九图、字幕及 27 秒无声视频。广告 CSV 输出只读建议，无自动投放或调价。 | [P3 参数与依赖](project-analysis-2026-12-16.md) · [素材命令](../app/Console/Commands/TeamMedia.php) · [广告指标](../app/Agent/Team/AdMetrics.php) |

## 建议按以下顺序推进

1. **补测重复审批。** [P0-1 单商品主流程](p0-1-acceptance-2026-12-17.md)和 [P0-2A Windows 启动自检](deployment.md#41-windows-内容任务与本机验收站)已通过。重启后已回读原测试商品及草稿 #1010。下一轮验证重复请求只产生一次写入。
2. **真人复测文章核对指令。** [P0-2C](article-recovery.md) 已完成副本断网演练。下一步可在授权测试群核对任务状态、待核对列表及导出结果。
3. **复核自然日调度。** [P1-1B](store-integration-setup.md#p1-1b-经营日报闭环验收2026-12-17) 已核实本机 MySQL 与两条真实群发送回执。12 月 18 日 09:00 核对 12 月 17 日非空日报和预警，10:00 检查防重。真人认领、转派、催办、主管提及与结案仍需在授权群内验证。
4. **用真实运营样本衡量草稿质量。** 建议选 10 个有代表性的 SKU，覆盖参数缺失、评论冲突和多语言文案。记录首稿采纳率、事实错误和每件修改耗时。把发现的错误做成固定回归样例，再决定优先改商品简报、生成提示还是校验规则。
