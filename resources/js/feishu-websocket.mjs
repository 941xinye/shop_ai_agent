/**
 * 飞书长连接（WebSocket）Node sidecar 入口。
 *
 * 由 PHP 端 FeishuListen 命令拉起，作为常驻子进程运行：
 * - 使用飞书官方 @larksuiteoapi/node-sdk 建立长连接，接收事件与卡片动作；
 * - 通过 stdout 把事件以 JSON 行（{ id, data }）写给 PHP Supervisor；
 * - 通过 stdin 读取 PHP 回包（{ id, ok, result } 或 { id, ok:false, error }）。
 *
 * 本文件仅负责连接管理与 IPC 桥接，业务处理在 PHP 侧完成。
 * 环境变量：FEISHU_APP_ID / FEISHU_APP_SECRET（必填）、FEISHU_BASE_URL、
 * FEISHU_WS_READY_TIMEOUT_MS（未就绪超时，默认 15000ms）。
 */
import * as Lark from '@larksuiteoapi/node-sdk';
import readline from 'node:readline';
import { pathToFileURL } from 'node:url';
import { format } from 'node:util';

/**
 * 创建 PHP sidecar 与 Node SDK 之间的请求-响应桥接。
 *
 * dispatch(data) 生成自增 id，把请求写入 stdout 并返回 Promise；
 * receive(line) 解析 PHP 回包，按 id 匹配并 resolve/reject 对应 Promise。
 * 每个请求带有 timeoutMs 超时，超时后 reject 并清理 pending。
 *
 * @param {function(string): void} write  把一行文本写出到 PHP 的函数（通常是 process.stdout.write）
 * @param {number} [timeoutMs=2500]  单次 IPC 请求超时（毫秒）
 * @returns {{ dispatch: function(*): Promise<*>, receive: function(string): void }}
 */
export function createBridge(write, timeoutMs = 2500) {
    let nextId = 1;
    const pending = new Map();

    function dispatch(data) {
        const id = String(nextId++);

        return new Promise((resolve, reject) => {
            const timer = setTimeout(() => {
                pending.delete(id);
                reject(new Error(`Feishu IPC request ${id} timed out.`));
            }, timeoutMs);

            pending.set(id, { resolve, reject, timer });

            try {
                write(`${JSON.stringify({ id, data })}\n`);
            } catch (error) {
                clearTimeout(timer);
                pending.delete(id);
                reject(error);
            }
        });
    }

    function receive(line) {
        const response = JSON.parse(line);
        const request = pending.get(response.id);

        if (!request) {
            return;
        }

        pending.delete(response.id);
        clearTimeout(request.timer);

        if (response.ok) {
            request.resolve(response.result);
        } else {
            request.reject(new Error(response.error || 'Feishu IPC request failed.'));
        }
    }

    return { dispatch, receive };
}

/**
 * 注册飞书事件处理器：消息与卡片动作均通过 bridge 转发给 PHP 处理。
 *
 * @param {ReturnType<typeof createBridge>} bridge  IPC 桥接实例
 * @returns {Record<string, function(*): Promise<void>>}  事件名到处理器的映射
 */
export function createHandlers(bridge) {
    return {
        'im.message.receive_v1': async (data) => {
            await bridge.dispatch(data);
        },
        'card.action.trigger': async (data) => bridge.dispatch(data),
    };
}

/**
 * 飞书官方 WSClient 的子类：补齐卡片（card）帧的分片合并与响应回包。
 *
 * 官方 SDK 1.77.0 仅对事件帧走 dispatcher，卡片帧需要自行合并分片
 * （message_id + sum/seq）、调用处理器并把结果编码回包。
 */
export class FeishuWSClient extends Lark.WSClient {
    /**
     * 处理收到的帧：非卡片帧走父类逻辑；卡片帧合并分片后调用 dispatcher 并回包。
     *
     * @param {{ headers: Array<{ key: string, value: string }>, payload: Uint8Array }} data  SDK 解码后的帧数据
     * @returns {Promise<void>}
     */
    async handleEventData(data) {
        const headers = data.headers.reduce((result, header) => {
            result[header.key] = header.value;
            return result;
        }, {});

        if (headers.type !== 'card') {
            return super.handleEventData(data);
        }

        let mergedData;

        try {
            mergedData = this.dataCache.mergeData({
                message_id: headers.message_id,
                sum: Number(headers.sum),
                seq: Number(headers.seq),
                trace_id: headers.trace_id,
                data: data.payload,
            });
        } catch (error) {
            this.logger.error('[ws]', `Failed to merge card fragments: ${error}`);
            return;
        }

        if (!mergedData) {
            return;
        }

        const response = { code: 200 };
        const startTime = Date.now();

        try {
            const result = await this.eventDispatcher?.invoke(mergedData, { needCheck: false });

            if (result) {
                response.data = Buffer.from(JSON.stringify(result)).toString('base64');
            }
        } catch (error) {
            response.code = 500;
            this.logger.error('[ws]', `Failed to invoke card handler: ${error}`);
        }

        this.sendMessage({
            ...data,
            headers: [
                ...data.headers,
                { key: 'biz_rt', value: String(Date.now() - startTime) },
            ],
            payload: new TextEncoder().encode(JSON.stringify(response)),
        });
    }
}

/**
 * 构造写入 stderr 的简易分级日志器（trace/debug/info/warn/error）。
 * 与 stdout（IPC 通道）分离，避免日志污染协议行。
 *
 * @returns {{ trace: Function, debug: Function, info: Function, warn: Function, error: Function }}
 */
function createLogger() {
    const logger = {};

    for (const level of ['trace', 'debug', 'info', 'warn', 'error']) {
        logger[level] = (...args) => {
            process.stderr.write(`[${level}] ${format(...args)}\n`);
        };
    }

    return logger;
}

/**
 * 启动 sidecar：校验凭证、构造 WSClient、绑定就绪/重连/错误回调、
 * 监听 stdin 回包并开始长连接。未在超时内就绪或连接失败则退出进程（code 1），
 * 由 PHP Supervisor 捕获退出码并记录。
 */
function startSidecar() {
    const appId = process.env.FEISHU_APP_ID;
    const appSecret = process.env.FEISHU_APP_SECRET;

    if (!appId || !appSecret) {
        throw new Error('FEISHU_APP_ID and FEISHU_APP_SECRET are required.');
    }

    const readyTimeoutMs = Number(process.env.FEISHU_WS_READY_TIMEOUT_MS) || 15000;
    const logger = createLogger();
    const bridge = createBridge((line) => process.stdout.write(line));
    const eventDispatcher = new Lark.EventDispatcher({
        logger,
        loggerLevel: Lark.LoggerLevel.info,
    }).register(createHandlers(bridge));

    let readyTimer;

    const client = new FeishuWSClient({
        appId,
        appSecret,
        domain: process.env.FEISHU_BASE_URL || undefined,
        logger,
        loggerLevel: Lark.LoggerLevel.info,
        onReady: () => {
            clearTimeout(readyTimer);
            logger.info('Feishu WebSocket connected.');
        },
        onReconnecting: () => logger.warn('Feishu WebSocket reconnecting.'),
        onReconnected: () => logger.info('Feishu WebSocket reconnected.'),
        onError: (error) => {
            logger.error('Feishu WebSocket failed.', error);
            process.exit(1);
        },
    });

    readyTimer = setTimeout(() => {
        logger.error(`Feishu WebSocket did not connect within ${readyTimeoutMs}ms.`);
        process.exit(1);
    }, readyTimeoutMs);

    const input = readline.createInterface({ input: process.stdin, crlfDelay: Infinity });
    input.on('line', (line) => {
        if (line.trim() === '') {
            return;
        }

        try {
            bridge.receive(line);
        } catch (error) {
            logger.error('Invalid IPC response.', error);
        }
    });
    input.on('close', () => client.close());

    client.start({ eventDispatcher }).catch((error) => {
        logger.error('Feishu WebSocket failed to start.', error);
        process.exit(1);
    });
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    startSidecar();
}
