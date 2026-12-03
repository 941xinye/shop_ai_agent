# 建站流程与 Agent 功能规划

本文说明飞书助手中建站系列 Agent 的触发方式、前置条件、执行流程、状态与验收标准。

## 1. 总体流程

```mermaid
flowchart LR
    A[环境搭建] -->|测试/正式环境就绪| B[一键建站]
    B -->|站点配置可用| C[一键仿站]
    B -->|站点配置可用| D[一键采集]
    B -->|站点配置可用| E[一键导入]
    style A fill:#c8e6c9,color:#1a5e20
    style B fill:#bbdefb,color:#0d47a1
    style C fill:#f3e5f5,color:#7b1fa2
    style D fill:#f3e5f5,color:#7b1fa2
    style E fill:#f3e5f5,color:#7b1fa2
```

- 环境必须先搭建成功，才允许一键建站。
- 一键建站成功后才允许仿站、采集、导入。
- 所有动作都由固定短语或菜单按钮触发，不经过 LLM 决定命令与参数。

## 2. 飞书入口

输入 `菜单` 或 `/menu` 打开「建站助手菜单」，包含五类功能按钮：

| 功能 | 菜单按钮 | 直接触发短语 | 当前状态 |
|---|---|---|---|
| 测试环境搭建 | 测试环境搭建 | `测试环境搭建` | 已实现 |
| 正式环境搭建 | 正式环境搭建 | `正式环境搭建` | 已实现 |
| 一键建站 | 一键建站 | `一键建站` | 已实现 |
| 一键仿站 | 一键仿站 | `一键仿站` | 规划中 |
| 一键采集 | 一键采集 | `一键采集` | 规划中 |
| 一键导入 | 一键导入 | `一键导入` | 规划中 |

规划中的功能目前返回确定性提示：需先完成环境搭建与一键建站，并给出所需材料（目标站点地址、采集范围、导入文件与字段映射）。

## 3. 环境搭建

### 3.1 测试环境

1. 输入 `测试环境搭建`。
2. 系统创建 `environment_setup_runs` 记录，状态 `inspecting`，投递 `InspectEnvironmentSetupJob`。
3. 通过已有 Hyper-V 虚拟机的 SSH 连接做只读健康检查：
   - nginx、mysql 活跃；
   - `/www/server/panel` 存在；
   - PHP >= 8.3；
   - 本机带 Host 头 HTTP 探针通过。
4. 健康时状态 `succeeded`，直接复用，不创建、不恢复快照。
5. 不健康时状态 `failed`，提示先修复现有环境。
6. 仅在配置了新建 VM 模板参数时，才生成新建虚拟机计划并等待用户确认。

### 3.2 正式环境

1. 输入 `正式环境搭建`，返回平台选择卡片（宝塔 Linux / cPanel / Windows Server）。
2. 依次收集域名、主机、端口、部署用户名；不允许在聊天中发送密码或私钥。
3. 生成一次性 HTTPS 凭证表单链接（有效期 10 分钟，提交后立即失效）。
4. 凭证只以密文暂存在数据库，有效期 15 分钟；执行前原子消费并清除。
5. 根据固定模板生成执行计划，展示计划 SHA-256 供确认。
6. 用户点击「确认执行」后投递 `ExecuteEnvironmentSetupJob`，在独立队列执行。
7. 成功后状态 `succeeded`；正式环境站点配置需手动添加到 `config/services.php`。

### 3.3 安全约束

- 私钥、密码、主机公钥不进入飞书消息、卡片、日志或 Session。
- SSH 使用 `StrictHostKeyChecking=yes` 与临时 known_hosts；WinRM 仅走 HTTPS。
- 计划执行前校验 SHA-256，确认令牌一次性消费。
- 过期凭证由每分钟调度任务自动清理。

## 4. 一键建站

1. 输入 `一键建站`，创建 `site_build_runs` 记录，状态 `collecting`，先选择环境。
2. 选择测试环境：
   - `VerifySiteBuildJob` 调用 `HyperVBtAdapter::inspectCurrent()` 实时检查；
   - 未就绪：状态 `failed`，提示先完成测试环境搭建；
   - 就绪：进入站点配置补充流程，依次询问站点标识与展示名；
   - 写入 `storage/app/environment-setup/store-sites.php`，由 `config/services.php` 合并进 `services.store.sites`。
3. 选择正式环境：
   - 要求同一会话存在状态为 `succeeded` 的正式环境搭建记录；
   - 成功后输出建议配置（url、ipaddr），由人工写入 `config/services.php`。
4. 已有同地址站点时直接复用并更新地址信息，不重复创建。

## 5. 数据与队列

| 对象 | 说明 |
|---|---|
| `environment_setup_runs` | 环境搭建状态机、计划、确认令牌、加密凭证 |
| `site_build_runs` | 一键建站独立状态机 |
| `environment-setup` 队列 | 环境检测、环境执行、建站环境校验，`retry_after` 7500 秒 |
| `default` 队列 | 飞书普通消息与客服 Agent |

启动脚本 `scripts/start-feishu.ps1` 会分别拉起默认队列与环境搭建长队列 worker。

## 6. 状态流转

环境搭建：`inspecting → succeeded | awaiting_confirmation → queued → running → succeeded | failed`，任意未执行状态可 `cancelled`。

一键建站：`collecting → verifying → collecting（补充站点配置）→ succeeded`，失败为 `failed`，可重试。

## 7. 依赖与失败处理

| 场景 | 行为 |
|---|---|
| 测试环境未就绪时一键建站 | 失败并提示先完成测试环境搭建 |
| 正式环境未搭建成功时一键建站 | 失败并提示先完成正式环境搭建 |
| 同会话重复触发另一套向导 | 新向导启动时取消同会话仍在收集的旧向导 |
| 凭证过期 | 自动清理并提示重新发起 |
| 执行计划生成失败 | 任务置为失败并清除凭证，可重新发起 |
| 飞书通知失败 | 以数据库状态为准，不回滚服务器执行结果 |

## 8. 后续规划

一键仿站、一键采集、一键导入将沿用相同模式：

- 独立 run 表与独立队列，固定状态机；
- 先做目标站点连通性、权限与数据量校验；
- 需要用户确认后再执行，不把命令交给 LLM；
- 采集与导入先落草稿，确认后再发布。

## 9. 验收清单

- `composer test` 全量通过。
- 输入 `菜单` 返回五类功能卡片，按钮均有确定性响应。
- 测试环境健康时可复用，未就绪时拦截一键建站。
- 正式环境必须成功搭建后才能一键建站。
- 凭证表单一次性、仅 HTTPS、过期自动清理。
- 站点配置写入后 `config/services.php` 能读取到新站点。
