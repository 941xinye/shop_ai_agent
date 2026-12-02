import * as Lark from '@larksuiteoapi/node-sdk';
import readline from 'node:readline';
import { pathToFileURL } from 'node:url';
import { format } from 'node:util';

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

export function createHandlers(bridge) {
    return {
        'im.message.receive_v1': async (data) => {
            await bridge.dispatch(data);
        },
        'card.action.trigger': async (data) => bridge.dispatch(data),
    };
}

export class FeishuWSClient extends Lark.WSClient {
    // SDK 1.77.0 defines card frames but its dispatcher only accepts event frames.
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

function createLogger() {
    const logger = {};

    for (const level of ['trace', 'debug', 'info', 'warn', 'error']) {
        logger[level] = (...args) => {
            process.stderr.write(`[${level}] ${format(...args)}\n`);
        };
    }

    return logger;
}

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
