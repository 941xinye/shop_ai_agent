<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Agent 对话观察面板</title>
    <style>
        :root {
            --bg: #f6f7f9;
            --panel: #ffffff;
            --border: #e3e6eb;
            --text: #1f2328;
            --muted: #6b7280;
            --user: #2563eb;
            --assistant: #f1f3f6;
            --tool: #fff7e6;
            --tool-border: #f0c36d;
            --error: #fdecec;
            --error-border: #e57373;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            background: var(--bg);
            color: var(--text);
            font-family: "Segoe UI", "PingFang SC", "Microsoft YaHei", system-ui, sans-serif;
            display: flex;
            justify-content: center;
            min-height: 100vh;
        }

        .app {
            width: 100%;
            max-width: 880px;
            display: flex;
            flex-direction: column;
            height: 100vh;
            padding: 16px;
        }

        header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 12px;
        }

        h1 {
            font-size: 18px;
            margin: 0;
        }

        .session {
            display: flex;
            align-items: center;
            gap: 8px;
            color: var(--muted);
            font-size: 12px;
        }

        .session code {
            background: #eef1f4;
            border-radius: 6px;
            padding: 4px 8px;
            font-size: 12px;
            max-width: 260px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        button {
            border: 1px solid var(--border);
            background: var(--panel);
            border-radius: 8px;
            padding: 6px 12px;
            font-size: 13px;
            cursor: pointer;
        }

        button:hover { border-color: #c3c9d2; }

        #log {
            flex: 1;
            overflow-y: auto;
            background: var(--panel);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 16px;
            display: flex;
            flex-direction: column;
            gap: 16px;
        }

        .turn { display: flex; flex-direction: column; gap: 8px; }

        .bubble {
            max-width: 86%;
            padding: 10px 14px;
            border-radius: 12px;
            line-height: 1.6;
            font-size: 14px;
            white-space: pre-wrap;
            word-break: break-word;
        }

        .bubble.user {
            align-self: flex-end;
            background: var(--user);
            color: #fff;
            border-bottom-right-radius: 4px;
        }

        .assistant { display: flex; flex-direction: column; gap: 8px; align-items: flex-start; }

        .bubble.assistant-text {
            background: var(--assistant);
            border-bottom-left-radius: 4px;
        }

        .tool-card {
            width: 100%;
            background: var(--tool);
            border: 1px solid var(--tool-border);
            border-radius: 10px;
            padding: 10px 12px;
            font-size: 12px;
        }

        .tool-card .tool-name {
            font-weight: 600;
            margin-bottom: 6px;
        }

        .tool-card pre {
            margin: 4px 0 0;
            white-space: pre-wrap;
            word-break: break-all;
            font-family: Consolas, "Courier New", monospace;
            font-size: 12px;
            color: #4a3b12;
        }

        .bubble.error {
            background: var(--error);
            border: 1px solid var(--error-border);
            color: #8a1f1f;
        }

        .route-chip {
            font-size: 12px;
            color: #374151;
            background: #eef1f4;
            border-radius: 999px;
            padding: 3px 10px;
        }

        .route-chip.handoff {
            color: #8a4b00;
            background: #fff1e0;
        }

        .handoff-note {
            width: 100%;
            background: #fff7e6;
            border: 1px solid var(--tool-border);
            border-radius: 10px;
            padding: 8px 12px;
            font-size: 12px;
            color: #8a4b00;
        }

        .hint { color: var(--muted); font-size: 13px; text-align: center; margin: auto; }

        form {
            display: flex;
            gap: 8px;
            margin-top: 12px;
        }

        input[type="text"] {
            flex: 1;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 12px 14px;
            font-size: 14px;
            outline: none;
        }

        input[type="text"]:focus { border-color: var(--user); }

        form button {
            background: var(--user);
            border-color: var(--user);
            color: #fff;
            padding: 0 20px;
        }

        form button:disabled { opacity: .5; cursor: not-allowed; }
    </style>
</head>
<body>
<div class="app">
    <header>
        <h1>Agent 对话观察面板</h1>
        <div class="session">
            <span>会话</span>
            <code id="session-id"></code>
            <button type="button" id="new-session">新会话</button>
        </div>
    </header>

    <div id="log">
        <p class="hint">试试：A1001 到哪了？有蓝牙耳机吗？寄到美国 1.5 公斤运费多少？我要投诉，转人工！</p>
    </div>

    <form id="composer">
        <input type="text" id="message" autocomplete="off" placeholder="输入问题，回车发送">
        <button type="submit" id="send">发送</button>
    </form>
</div>

<script>
    const log = document.getElementById('log');
    const form = document.getElementById('composer');
    const input = document.getElementById('message');
    const sendButton = document.getElementById('send');
    const sessionLabel = document.getElementById('session-id');
    const newSessionButton = document.getElementById('new-session');

    const storageKey = 'agent_session_{{ hash("sha256", session()->getId()) }}';

    const AGENT_LABELS = {
        customer_service: '售后客服',
        product_advisor: '商品导购',
        data_analyst: '数据分析',
        human_handoff: '转人工',
    };

    const SENTIMENT_LABELS = {
        positive: '满意',
        neutral: '正常',
        negative: '不满',
        angry: '愤怒',
    };

    function newSessionId() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }

        return 'session-' + Date.now() + '-' + Math.random().toString(16).slice(2);
    }

    let sessionId = localStorage.getItem(storageKey) || newSessionId();
    localStorage.setItem(storageKey, sessionId);

    function renderSession() {
        sessionLabel.textContent = sessionId;
    }

    function scrollToBottom() {
        log.scrollTop = log.scrollHeight;
    }

    function createTurn(text) {
        const hint = log.querySelector('.hint');
        if (hint) {
            hint.remove();
        }

        const turn = document.createElement('div');
        turn.className = 'turn';

        const user = document.createElement('div');
        user.className = 'bubble user';
        user.textContent = text;

        const assistant = document.createElement('div');
        assistant.className = 'assistant';

        turn.appendChild(user);
        turn.appendChild(assistant);
        log.appendChild(turn);
        scrollToBottom();

        return assistant;
    }

    function appendToken(assistant, chunk) {
        if (!assistant.currentText) {
            const bubble = document.createElement('div');
            bubble.className = 'bubble assistant-text';
            assistant.appendChild(bubble);
            assistant.currentText = bubble;
        }

        assistant.currentText.textContent += chunk;
        scrollToBottom();
    }

    function appendTool(assistant, data) {
        // 工具调用后重新开一段文本，避免后续回答黏在工具卡片上
        assistant.currentText = null;

        const card = document.createElement('div');
        card.className = 'tool-card';

        const name = document.createElement('div');
        name.className = 'tool-name';
        name.textContent = '工具调用：' + data.name;

        const args = document.createElement('pre');
        args.textContent = '参数：' + data.arguments;

        const result = document.createElement('pre');
        result.textContent = '结果：' + JSON.stringify(data.result, null, 2);

        card.appendChild(name);
        card.appendChild(args);
        card.appendChild(result);
        assistant.appendChild(card);
        scrollToBottom();
    }

    function appendError(assistant, message) {
        const bubble = document.createElement('div');
        bubble.className = 'bubble error';
        bubble.textContent = '出错了：' + message;
        assistant.appendChild(bubble);
        scrollToBottom();
    }

    function appendRoute(assistant, data) {
        const chip = document.createElement('div');
        chip.className = 'route-chip' + (data.handoff ? ' handoff' : '');
        chip.textContent = '路由：' + (AGENT_LABELS[data.agent] || data.agent)
            + ' · 情绪：' + (SENTIMENT_LABELS[data.sentiment] || data.sentiment);
        assistant.appendChild(chip);
        scrollToBottom();
    }

    function appendHandoff(assistant, data) {
        const note = document.createElement('div');
        note.className = 'handoff-note';
        note.textContent = '已触发转人工：' + (data.reason || '需要人工协助');
        assistant.appendChild(note);
        scrollToBottom();
    }

    function setBusy(busy) {
        sendButton.disabled = busy;
        input.disabled = busy;
    }

    function send(text) {
        const assistant = createTurn(text);
        setBusy(true);

        const url = '/agent/stream?session=' + encodeURIComponent(sessionId)
            + '&message=' + encodeURIComponent(text);
        const source = new EventSource(url);

        source.addEventListener('route', function (event) {
            appendRoute(assistant, JSON.parse(event.data));
        });

        source.addEventListener('handoff', function (event) {
            appendHandoff(assistant, JSON.parse(event.data));
        });

        source.addEventListener('token', function (event) {
            appendToken(assistant, JSON.parse(event.data).content);
        });

        source.addEventListener('tool', function (event) {
            appendTool(assistant, JSON.parse(event.data));
        });

        source.addEventListener('done', function (event) {
            const data = JSON.parse(event.data);

            // 模型没有流式输出任何文本时，兜底展示最终回答
            if (!assistant.currentText) {
                appendToken(assistant, data.answer);
            }

            source.close();
            setBusy(false);
            input.focus();
        });

        source.addEventListener('error', function (event) {
            // 后端主动推送的错误带 data；网络断开等浏览器错误没有 data
            const message = event.data
                ? JSON.parse(event.data).message
                : '连接中断或服务异常';

            appendError(assistant, message);
            source.close();
            setBusy(false);
        });
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();

        const text = input.value.trim();

        if (text === '') {
            return;
        }

        input.value = '';
        send(text);
    });

    newSessionButton.addEventListener('click', function () {
        sessionId = newSessionId();
        localStorage.setItem(storageKey, sessionId);
        renderSession();
        log.innerHTML = '<p class="hint">已开启新会话，试试：A1001 到哪了？</p>';
        input.focus();
    });

    renderSession();
    input.focus();
</script>
</body>
</html>
