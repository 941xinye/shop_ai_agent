# 建站 Agent 系列：审查修复、功能规划与飞书菜单

## Context

当前工作区已完成「环境搭建」与「一键建站」的拆分，但尚未提交，且缺少：

- 对既有改动的审查与修复；
- 一键仿站 / 一键采集 / 一键导入的功能规划与确定性入口；
- 飞书助手的统一功能菜单；
- 建站流程文档；
- 提交与推送。

本次目标：先修复审查中确认的问题，再把五类 Agent 功能纳入飞书菜单，将规划写入建站流程文档，最后跑完整回归并提交推送。

## 一、审查结论与修复项

### 必修（Important）

1. **向导密钥关键词误伤合法域名**
   - 位置：`app/Agent/EnvironmentSetup/EnvironmentSetupAgent.php::continueWizard()`
   - 现状：正则含裸词 `secret`、`password`，用户填写 `secret-shop.com` 会被当成密码拒绝。
   - 修复：只识别私钥块与明确的凭证赋值格式，例如：
     `-----BEGIN ... PRIVATE KEY-----`、`password=`、`passwd:`、`私钥：`、`密码：`。
   - 补测试：`secret-shop.com` 能正常作为域名进入下一步。

2. **Carbon 就地修改过期判断**
   - 位置：`EnvironmentSetupAgent::handleText()`、`SiteBuildAgent::handleText()`
   - 现状：`$active->updated_at->addMinutes(30)` 会就地修改模型属性。
   - 修复：改为 `$active->updated_at?->copy()->addMinutes(30)->isPast()`。

3. **重复触发导致两套向导互相抢消息**
   - 位置：`EnvironmentSetupAgent::handleText()`、`SiteBuildAgent::handleText()`
   - 现状：飞书入口先经过环境搭建再经过一键建站；若环境向导处于 collecting，用户输入「一键建站」后新建的建站向导收不到后续消息。
   - 修复：启动「测试/正式环境搭建」时取消同 session 处于 collecting 的建站任务；启动「一键建站」时取消同 session 处于 collecting 的环境搭建任务（仅取消 collecting，不动 running/verifying）。
   - 补测试：两个方向各一条。

4. **凭证提交后计划生成异常会卡死任务**
   - 位置：`EnvironmentSetupAgent::credentialsSubmitted()`
   - 现状：`plans->make()` 抛异常时，表单令牌已在 `acceptForm()` 消费，run 停留在 collecting+credentials，用户无法重新提交。
   - 修复：捕获 `Throwable`，标记 failed、清空向导与凭证，提示重新发起；控制器仍返回 502 文案。
   - 补测试：构造非法计划参数，断言状态为 failed 且凭证被清除。

### 记录但不改（可接受/后续）

- 正式环境一键建站目前只输出建议配置，不远程部署站点，文档中明确能力边界。
- `config/services.php` 中 `local` 站点与生成文件的 `require` 属于既定方案，不改。

## 二、五类 Agent 功能规划

依赖顺序：

```
环境搭建（测试/正式）
   └─> 一键建站（校验环境就绪 → 生成站点配置）
          ├─> 一键仿站（读取目标站 → 生成主题/模板）
          ├─> 一键采集（抓取商品/分类/内容 → 入库草稿）
          └─> 一键导入（批量导入商品/订单/客户）
```

| 功能 | 触发短语 | 前置条件 | 当前状态 | 失败/未就绪表现 |
|---|---|---|---|---|
| 环境搭建 | `测试环境搭建`、`正式环境搭建` | 测试：现有 Hyper-V 健康检查；正式：平台+域名+主机+一次性凭证 | 已实现 | 卡片提示修复或先搭建 |
| 一键建站 | `一键建站` | 环境搭建 succeeded（测试实时健康检查 / 正式需同 session 成功记录） | 已实现（生成站点配置） | 提示先完成环境搭建 |
| 一键仿站 | `一键仿站` | 已有可用站点配置 + 目标站地址 | 规划中 | 菜单/短语返回「规划中 + 前置条件」 |
| 一键采集 | `一键采集` | 已有可用站点配置 + 采集范围 | 规划中 | 同上 |
| 一键导入 | `一键导入` | 已有可用站点配置 + 导入文件 | 规划中 | 同上 |

实现原则：仿站/采集/导入沿用「固定短语 → 确定性状态机 → 独立 run 表/独立队列」模式，不交给 LLM 决定命令与参数；涉及外部站点时先做连通性与权限校验，再进入确认执行。

## 三、飞书助手菜单

新增 `app/Agent/AssistantMenu.php`：

- `card()`：输出交互卡，五个按钮：
  - 环境搭建（测试 / 正式）
  - 一键建站
  - 一键仿站
  - 一键采集
  - 一键导入
- 触发：文本精确匹配 `菜单` 或 `/menu`（`/help` 保留文本帮助）。
- 卡片动作统一前缀 `menu_`，在 `FeishuBot::handleCardAction()` 中优先路由：
  - `menu_environment_test` → 复用 `EnvironmentSetupAgent::handleText('测试环境搭建')`
  - `menu_environment_production` → 复用「正式环境搭建」
  - `menu_site_build` → 复用 `SiteBuildAgent::handleText('一键建站')`
  - `menu_clone` / `menu_collect` / `menu_import` → 直接回复固定文案：功能规划中 + 需先完成环境搭建与一键建站，并给出触发短语。
- `/help` 与普通帮助文案补充五类功能入口说明。
- 动作仍受 `claimEvent` 幂等保护；菜单动作只使用 `open_chat_id / open_message_id / operator.open_id`，不引入新凭证。

## 四、文档

新增 `docs/site-build-flow.md`，内容：

1. 总体流程图（环境搭建 → 一键建站 → 仿站/采集/导入）。
2. 各功能触发方式、前置条件、状态流转、失败处理。
3. 数据表与队列：`environment_setup_runs`、`site_build_runs`、`environment-setup` 队列。
4. 凭证安全：一次性 HTTPS 表单、加密暂存、计划 SHA-256、确认令牌、自动过期清理。
5. 测试环境站点配置生成与 `config/services.php` 合并方式；正式环境手动配置。
6. 验收清单：`composer test`、菜单按钮、未就绪拦截、凭证过期。
7. 能力边界：仿站/采集/导入为规划项。

## 五、涉及文件

- 修改：`app/Agent/EnvironmentSetup/EnvironmentSetupAgent.php`、`app/Agent/EnvironmentSetup/SiteBuildAgent.php`、`app/Agent/Integrations/FeishuBot.php`、`config/services.php`（如无需再动则不改）
- 新增：`app/Agent/AssistantMenu.php`、`docs/site-build-flow.md`
- 测试：`tests/Feature/Agent/EnvironmentSetupFlowTest.php`、`tests/Feature/Agent/StoreSiteConfigurationTest.php`、新增菜单用例（可并入 `tests/Feature/Agent/FeishuWebhookTest.php` 现有结构）

## 六、验证与提交

1. `vendor/bin/pint --test`（或 `vendor/bin/pint` 修正格式）。
2. `php artisan test --testsuite=Feature --filter=Environment` 与 `composer test` 全量回归。
3. `git diff --check`。
4. 确认不提交 `.env`、`storage/app/environment-setup/` 生成文件、私钥。
5. `git add` 指定路径 → 提交（中文 conventional message）→ `git push origin main`（不 force）。

## 验收标准

- 审查修复项均有测试覆盖并通过。
- 飞书输入 `菜单` 返回五类功能卡片；五个按钮均得到确定性响应。
- 仿站/采集/导入按钮明确提示「规划中 + 前置条件」。
- `docs/site-build-flow.md` 可独立说明完整建站流程与依赖。
- 全量测试通过，代码已提交并推送到 `origin/main`。
