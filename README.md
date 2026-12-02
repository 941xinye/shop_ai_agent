<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## Agent API（Phase 4）

启动 Web 服务与队列 worker：

```bash
php artisan serve
php artisan queue:work
```

**同步对话**（直接返回回答）：

```bash
curl -X POST http://localhost:8000/api/agent/chat \
  -H "Content-Type: application/json" \
  -d '{"message":"A1001 到哪了？","session_id":"demo"}'
```

响应：

```json
{"session_id":"demo","status":"completed","answer":"..."}
```

**异步对话**（立即返回 202，由队列执行，前端轮询历史接口）：

```bash
curl -X POST http://localhost:8000/api/agent/chat \
  -H "Content-Type: application/json" \
  -d '{"message":"A1001 到哪了？","session_id":"demo","async":true}'
```

响应：

```json
{"session_id":"demo","status":"queued"}
```

**获取历史 / 轮询结果**：

```bash
curl http://localhost:8000/api/agent/session/demo
```

**清除会话**：

```bash
curl -X DELETE http://localhost:8000/api/agent/session/demo
```

监控数据：

- `storage/logs/agent-*.log`：LLM 调用耗时、prompt/completion tokens、失败信息、最大步数命中
- `tool_calls_log` 表：每次工具调用的参数、结果、耗时和成功状态

## 飞书助手（Phase 6）

把 Agent 接入飞书群机器人：群里 @机器人 即可对话，商品、订单、运费会以卡片回复。

**1. 配置 `.env`**（开放平台 → 凭证与基础信息 / 事件订阅）：

```env
FEISHU_APP_ID=cli_xxx
FEISHU_APP_SECRET=xxx
FEISHU_VERIFICATION_TOKEN=xxx
FEISHU_ENCRYPT_KEY=
```

**2. 事件订阅**：

- 请求地址：`https://<公网域名>/webhook/feishu`
- 事件类型：`im.message.receive_v1`
- 卡片回调地址：`https://<公网域名>/webhook/feishu/card`

**3. 启动服务与队列 worker**（Webhook 3 秒内返回，模型调用在队列里执行）：

```bash
php artisan serve
php artisan queue:work
```

本地联调可用内网穿透（如 ngrok）把 `/webhook/feishu` 暴露成公网地址。

**快捷指令**：

| 指令 | 作用 |
|------|------|
| `/help` | 查看能力与指令 |
| `` /order <订单号> `` | 跳过意图识别，直接查订单 |
| `` /product <关键词> `` | 跳过意图识别，直接搜商品 |
| `/reset` | 重置当前飞书会话 |
会话按 `feishu_{chat_id}_{open_id}` 隔离，同一群里不同用户的上下文互不影响；重复的事件用 `event_id` 做幂等，不会被飞书重试重复处理。


## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
