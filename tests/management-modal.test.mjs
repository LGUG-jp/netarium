import assert from 'node:assert/strict';
import { test } from 'node:test';
import { installWorkspaceDom } from './helpers/workspace-dom.mjs';

import {
    buildManagementUrl,
    getDefaultManagementPort,
    normalizeManagementPort,
    openManagementUrl
} from '../public/js/modals/management-modal.js';

test('URI生成およびポート正規化の既存動作が維持されている', () => {
    assert.strictEqual(getDefaultManagementPort('http'), 80);
    assert.strictEqual(getDefaultManagementPort('https'), 443);
    assert.strictEqual(getDefaultManagementPort('ssh'), 22);

    assert.strictEqual(buildManagementUrl('http', '192.168.1.1', null), 'http://192.168.1.1/');
    assert.strictEqual(buildManagementUrl('https', '192.168.1.1', 8443), 'https://192.168.1.1:8443/');
    assert.strictEqual(buildManagementUrl('ssh', '192.168.1.1', null), 'ssh://192.168.1.1');
    assert.strictEqual(buildManagementUrl('ssh', '192.168.1.1', 2222), 'ssh://192.168.1.1:2222');

    const portResultValid = normalizeManagementPort('22', 'ssh');
    assert.strictEqual(portResultValid.isValid, true);
    assert.strictEqual(portResultValid.port, 22);

    const portResultInvalid = normalizeManagementPort('99999', 'ssh');
    assert.strictEqual(portResultInvalid.isValid, false);
});

test('buildManagementUrl / openManagementUrl は不正IPv4・スキーム不整合・注入URLを拒否する', t => {
    const globals = new Map(['window', 'document', 'HTMLElement', 'Element']
        .map(key => [key, Object.getOwnPropertyDescriptor(globalThis, key)]));
    installWorkspaceDom();
    t.after(() => {
        for (const [key, previous] of globals) {
            if (previous) Object.defineProperty(globalThis, key, previous);
            else delete globalThis[key];
        }
    });

    for (const badIp of ['192.168.1.1@evil.example', 'javascript:alert(1)', '192.168.1.1/path', 'example.com', '999.1.1.1', '']) {
        assert.strictEqual(buildManagementUrl('https', badIp, null), null);
        assert.strictEqual(buildManagementUrl('ssh', badIp, 22), null);
    }

    let openedCount = 0;
    window.open = () => {
        openedCount++;
        return {};
    };
    window.location = { href: 'http://localhost/' };

    assert.strictEqual(openManagementUrl('https', 'javascript:alert(1)'), false);
    assert.strictEqual(openManagementUrl('https', 'http://192.168.1.1/'), false);
    assert.strictEqual(openManagementUrl('https', 'https://192.168.1.1@evil.example/'), false);
    assert.strictEqual(openManagementUrl('ssh', 'https://192.168.1.1/'), false);
    assert.strictEqual(openManagementUrl('ssh', 'ssh://192.168.1.1/path'), false);
    assert.strictEqual(openedCount, 0);
    assert.strictEqual(window.location.href, 'http://localhost/');
});
