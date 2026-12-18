# Shop AI Agent 功能现状与推进建议

截至 2026-12-18，基于 `a19e07e` 和本地改动。当日本机复跑 PHPUnit 463 个用例、2853 个断言及 Node.js 7 个用例，全部通过。尚未在生产环境验收。

[日报跨夜观察记录](daily-observation-2026-12-18.md)区分自然运行与隔离演练。[第二批商品评测](listing-evaluation-2026-12-18.md#第二批商品与修复复测)记录了 5 件属性缺口、提示词修复和双版本对照。

## 当前可以试用到哪一步

- **商品内容可在隔离站继续试用。** [单商品真人验收](p0-1-acceptance-2026-12-17.md)覆盖飞书发起、模型生成、人工审批、WordPress 草稿回读、WooCommerce 写入和回滚。样本为一个合成商品和四条英文评论，另有两批共 20 件真实商品的无评论英文评测，尚缺真人采纳率与编辑耗时。
- **经营日报已重新开始观察。** 12 月 18 日下午曾中断，17:55 重新启动，四条队列和调度心跳恢复，18:00 日报命令完成。详见[本轮观察](daily-observation-2026-12-18.md#重新观察)。
- **会话归属校验已实现。** [REST 令牌与浏览器会话](../app/Http/ChatSessionAccess.php)隔离同步、异步、历史、清空和流式入口。[部署与客户端调整](../README.md)包括迁移和令牌配置。公开部署前仍需面板登录、用户与店铺授权。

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
| 通知与经营日报 | 新订单、低库存、异常通知与失败恢复。按币种统计实收、退款、净额和七日趋势，按订单创建日核对平台差异。跨日付款需要单独解释。已完成 WooCommerce 回放和本机 MySQL 验证。 | [统计口径](store-integration-setup.md#p1-1-经营日报与订单核对) · [调度](../routes/console.php) · [测试](../tests/Feature/Agent/StoreNotificationTest.php) |
| 经营异常诊断 | 检测销售骤降、退款率异常、订单漏报和连续零订单。提供订单、商品、退款原因线索及核查步骤。已用七日副本回放。 | [预警](store-integration-setup.md#p1-1c-经营异常预警) · [诊断](store-integration-setup.md#p1-1d-经营异常诊断与行动建议) |
| 飞书异常处理 | 原群认领、转派、催办、主管升级、结案与效率统计。模拟交接通过，待真人验证。结案只更新记录，不执行退款或补发回调。 | [处理指令](store-integration-setup.md#p1-1e-异常处理闭环) · [超时规则](store-integration-setup.md#p1-1f-异常超时与升级提醒) · [测试](../tests/Feature/Agent/StoreAlertCaseTest.php) |
| 建站与管理 | 环境初始化、模板选择、创建、验证和删除。部署环境需逐项核验域名、权限和站点可达性。 | [建站流程](site-build-flow.md) · [上线清单 §六](launch-checklist.md) |
| 仿站 | 支持同源动态页面回放、响应式主题生成、商品草稿和变体导入、确认部署与三档宽度首页视觉验收。已用隔离 WordPress 验证部署和主题恢复，真实远端 SSH 部署仍需验证。 | [流程和运行条件](site-build-flow.md#43-一键仿站) |
| 队列与运维 | 普通、环境和仿站队列保活、超时恢复、飞书告警。已有虚拟机常驻实例演练记录。 | [演练与复验](p2-queue-drill-2026-12-16.md) · [部署](deployment.md) · [回滚](launch-checklist.md) |
| 文章与验收记录 | 飞书审批后仅在绑定的 WordPress 测试站创建草稿。支持结果未知时只读核对，导出任务、计量及商品和文章审批事件。 | [P0-2C 核对与审计](article-recovery.md) · [文章审批](../app/Agent/Team/ArticleReview.php) · [证据导出](../app/Console/Commands/TeamEvidence.php) |
| 素材与广告 | 命令行基于授权照片制作九图、字幕及 27 秒无声视频。广告 CSV 输出只读建议，无自动投放或调价。 | [P3 参数与依赖](project-analysis-2026-12-16.md) · [素材命令](../app/Console/Commands/TeamMedia.php) · [广告指标](../app/Agent/Team/AdMetrics.php) |

## 下一轮建议与验收标准

以下为下一步验收项目。时间为北京时间。历史验收以各原始记录中的代码版本和环境为准。

| 顺序 | 推进项 | 通过标准 |
|---|---|---|
| P0 | [恢复调度和队列](daily-observation-2026-12-18.md#下午观察中断) | 已恢复心跳，继续观察 72 小时。分别记录准点运行、补跑和重复投递。 |
| 多人试用前 | [会话归属](../routes/api.php) | 双身份测试已通过。待验证真实客户端和网关转发授权头，并配置面板登录与店铺权限。 |
| 1 | [群内可见性与准点调度](store-integration-setup.md#12-月-18-日核验与清理) | 由群成员分别确认 12 月 17 日日报净额 USD 15 和预警中的 #1013、退款率 25%。另在授权窗口复验跨夜常驻与 09:00 准点运行。 |
| 2 | [飞书两人交接](store-integration-setup.md#p1-1e-异常处理闭环) | 在授权群由甲认领，乙重复认领被拒，按权限转派给乙，乙结案后双方回读，未解决列表移除该项。另用足够长的窗口验证超时催办和主管提及。 |
| 3 | [审批重复提交](p0-1-acceptance-2026-12-17.md)与[响应丢失恢复](article-recovery.md) | 在隔离站重复提交同一审批，核对商品仅写入一次、文章仅一份草稿。模拟响应丢失后通过飞书只读核对，确认任务状态、待核对列表和审计导出一致。已有[自动化覆盖](../tests/Feature/Agent/ListingReviewTest.php)。 |
| 4 | [真实商品盲评](listing-evaluation-2026-12-18.md) | 两批共 20 件商品已做无评论英文评测。已生成[评分表](listing-evaluation-2026-12-18.md#运营评分)，待运营盲审记录采纳率、事实错误和每件修改耗时。少量评论、追加反馈、冲突和多语言仍需单独评测。 |

**2026-12-18 上午记录**　p01 于 09:00 漏跑，恢复后 10:00 自动投递，11:00 防重通过。飞书受理日报和合并预警各一份，11:05 另受理两条未认领提醒。11:30 窗口结束，临时配置已清理。已读查询权限不足，未取得群成员确认，两项异常均未认领。真实群验收尚未完成。
