import test from 'node:test';
import assert from 'node:assert/strict';

import * as Lark from '@larksuiteoapi/node-sdk';

import { createBridge, createHandlers, FeishuWSClient } from '../../resources/js/feishu-websocket.mjs';

test('bridge correlates responses by request id', async () => {
    const requests = [];
    const bridge = createBridge((line) => requests.push(JSON.parse(line)), 100);

    const first = bridge.dispatch({ event_id: 'evt-first' });
    const second = bridge.dispatch({ event_id: 'evt-second' });

    assert.equal(requests.length, 2);
    assert.notEqual(requests[0].id, requests[1].id);
    assert.deepEqual(requests[0].data, { event_id: 'evt-first' });
    assert.deepEqual(requests[1].data, { event_id: 'evt-second' });

    bridge.receive(JSON.stringify({ id: requests[1].id, ok: true, result: 'second' }));
    bridge.receive(JSON.stringify({ id: requests[0].id, ok: true, result: 'first' }));

    assert.equal(await first, 'first');
    assert.equal(await second, 'second');
});

test('message handler waits for a successful ack and returns undefined', async () => {
    const requests = [];
    const bridge = createBridge((line) => requests.push(JSON.parse(line)), 100);
    const handlers = createHandlers(bridge);
    const data = { event_id: 'evt-message', event_type: 'im.message.receive_v1' };

    const handling = handlers['im.message.receive_v1'](data);

    assert.equal(requests.length, 1);
    assert.deepEqual(requests[0].data, data);
    bridge.receive(JSON.stringify({ id: requests[0].id, ok: true, result: null }));

    assert.equal(await handling, undefined);
});

test('card handler returns the PHP result unchanged', async () => {
    const requests = [];
    const bridge = createBridge((line) => requests.push(JSON.parse(line)), 100);
    const handlers = createHandlers(bridge);
    const toast = { toast: { type: 'info', content: '正在处理，请稍候…' } };

    const handling = handlers['card.action.trigger']({ event_id: 'evt-card' });
    bridge.receive(JSON.stringify({ id: requests[0].id, ok: true, result: toast }));

    assert.deepEqual(await handling, toast);
});

test('bridge rejects when PHP reports an error', async () => {
    const requests = [];
    const bridge = createBridge((line) => requests.push(JSON.parse(line)), 100);
    const handlers = createHandlers(bridge);

    const handling = handlers['card.action.trigger']({ event_id: 'evt-card' });
    bridge.receive(JSON.stringify({ id: requests[0].id, ok: false, error: 'invalid event' }));

    await assert.rejects(handling, /invalid event/);
});

test('bridge rejects a request that exceeds its IPC timeout', async () => {
    const bridge = createBridge(() => {}, 10);

    await assert.rejects(bridge.dispatch({ event_id: 'evt-timeout' }), /timed out/);
});

test('card frames reach the dispatcher and return the toast in the original frame type', async () => {
    const requests = [];
    const sent = [];
    const bridge = createBridge((line) => requests.push(JSON.parse(line)), 100);
    const logger = Object.fromEntries(['trace', 'debug', 'info', 'warn', 'error'].map((level) => [level, () => {}]));
    const client = Object.create(FeishuWSClient.prototype);
    client.dataCache = {
        mergeData: ({ data }) => JSON.parse(Buffer.from(data).toString('utf8')),
    };
    client.eventDispatcher = new Lark.EventDispatcher({ logger }).register(createHandlers(bridge));
    client.logger = logger;
    client.sendMessage = (frame) => sent.push(frame);

    const handling = client.handleEventData({
        headers: [
            { key: 'type', value: 'card' },
            { key: 'message_id', value: 'msg-card' },
            { key: 'sum', value: '1' },
            { key: 'seq', value: '0' },
            { key: 'trace_id', value: 'trace-card' },
        ],
        payload: new TextEncoder().encode(JSON.stringify({
            schema: '2.0',
            header: { event_id: 'evt-card-frame', event_type: 'card.action.trigger' },
            event: { action: { value: { query: 'A1001' } } },
        })),
    });

    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(requests.length, 1);

    const toast = { toast: { type: 'info', content: '正在处理，请稍候…' } };
    bridge.receive(JSON.stringify({ id: requests[0].id, ok: true, result: toast }));
    await handling;

    assert.equal(sent.length, 1);
    assert.equal(sent[0].headers.find((header) => header.key === 'type').value, 'card');
    const response = JSON.parse(Buffer.from(sent[0].payload).toString('utf8'));
    assert.equal(response.code, 200);
    assert.deepEqual(JSON.parse(Buffer.from(response.data, 'base64').toString('utf8')), toast);
});
