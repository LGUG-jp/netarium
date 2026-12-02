import assert from 'node:assert/strict';
import { test } from 'node:test';
import { installWorkspaceDom } from './helpers/workspace-dom.mjs';
import { appState, normalizeDevice } from '../public/js/core/state.js';
import { discardDeviceDrafts, getDeviceDraft } from '../public/js/core/device-drafts.js';
import { openLedgerDetail, closeLedgerDetailPane, refreshOpenLedgerAfterReload } from '../public/js/modals/ledger-modal.js';
import { closeManagementConnectionDialog, openManagementConnectionDialog, updateManagementConnectionPreview } from '../public/js/modals/management-modal.js';
import { closeHelpPopover } from '../public/js/ui/help-popover.js';
import { getTopModalContainer, initModalFocusTrap, registerModalClose } from '../public/js/core/modal-focus.js';
import { eventBus } from '../public/js/core/event-bus.js';
import { closePanel } from '../public/js/ui/property-panel.js';
import { onKeyDown } from '../public/js/canvas/selection.js';

async function setup(t) {
    const globals = new Map(['window', 'document', 'HTMLElement', 'Element', 'HTMLInputElement', 'HTMLButtonElement', 'confirm']
        .map(key => [key, Object.getOwnPropertyDescriptor(globalThis, key)]));
    const state = { ...appState };
    const dom = installWorkspaceDom({
        templates: ['templates/components/property_panel.php', 'templates/modals/ledger.php', 'templates/modals/management_connection.php'],
        phpSetup: '$isAdmin = true;'
    });
    globalThis.HTMLInputElement = class { static [Symbol.hasInstance](node) { return node?.tagName === 'INPUT'; } };
    globalThis.HTMLButtonElement = class { static [Symbol.hasInstance](node) { return node?.tagName === 'BUTTON'; } };
    document.readyState = 'loading';
    const { registerStaticListeners } = await import('../public/js/main.js');
    registerStaticListeners();
    initModalFocusTrap();
    t.after(async () => {
        closeHelpPopover();
        closeManagementConnectionDialog();
        discardDeviceDrafts('sheet');
        await closeLedgerDetailPane();
        registerModalClose('ledger-device-sheet', { restoreFocus: false });
        Object.assign(appState, state);
        for (const [key, descriptor] of globals) {
            if (descriptor) Object.defineProperty(globalThis, key, descriptor);
            else delete globalThis[key];
        }
    });
    return dom;
}

function escape() {
    return onKeyDown({ key: 'Escape', preventDefault() {}, stopImmediatePropagation() {} });
}

test('右パネルの Ping ヘルプは再クリック・×・Esc・外側クリックで閉じる', async t => {
    const dom = await setup(t);
    const panel = dom.get('panel');
    panel.hidden = false;
    panel.classList.remove('hidden');
    dom.get('p-group-extra').open = true;
    const opener = dom.get('p-ping-help-btn');
    const help = dom.get('ping-help-popover');
    const close = help.querySelector('.modal-close-btn');
    for (const dismiss of [() => opener.click(), () => close.click(), escape]) {
        await opener.click();
        assert.equal(help.hidden, false);
        assert.equal(opener.getAttribute('aria-expanded'), 'true');
        assert.equal(getTopModalContainer(), null);
        assert.equal(document.activeElement, close);
        await dismiss();
        assert.equal(help.hidden, true);
        assert.equal(opener.getAttribute('aria-expanded'), 'false');
        assert.equal(document.activeElement, opener);
    }
    const outside = dom.add('button', 'outside');
    let activated = false;
    outside.addEventListener('click', () => { activated = true; });
    await opener.click();
    outside.focus();
    await dom.events.dispatch('click', { target: outside, preventDefault: () => assert.fail('外側クリックの既定動作を維持する') });
    await outside.click();
    assert.equal(help.hidden, true);
    assert.equal(document.activeElement, outside);
    assert.equal(activated, true);

    await opener.click();
    await closePanel();
    assert.equal(help.hidden, true);
});

test('右パネルのヘルプ内から配置解除や検索のショートカットを実行しない', async t => {
    const dom = await setup(t);
    const panel = dom.get('panel');
    panel.hidden = false;
    panel.classList.remove('hidden');
    dom.get('p-group-extra').open = true;
    const opener = dom.get('p-ping-help-btn');
    const help = dom.get('ping-help-popover');
    const search = dom.add('input', 'device-search-input');
    search.value = '検索文字列';
    search.select = () => search.setSelectionRange(0, search.value.length);
    const canvas = dom.add('div', 'canvas-key-target');
    const placement = { id: 1, device_id: 1, view_id: 1, x: 0, y: 0 };
    Object.assign(appState, { views: [{ id: 1, view_type: 'topology' }], currentViewId: 1,
        placements: [placement], selectedPlacementIds: new Set([placement.id]) });
    const confirmations = [];
    globalThis.confirm = message => { confirmations.push(message); return false; };
    const keydown = async (key, ctrlKey = false) => {
        const event = { key, ctrlKey, target: document.activeElement,
            preventDefault() { this.defaultPrevented = true; },
            stopImmediatePropagation() { this.stopped = true; } };
        await onKeyDown(event);
        return event;
    };

    await opener.click();
    for (const target of [help.querySelector('.modal-close-btn'), help.querySelector('.help-popover-content')]) {
        target.focus();
        for (const [key, ctrlKey] of [['Delete'], ['Backspace'], ['k', true], ['Tab'], ['Enter'], [' '], ['PageDown']]) {
            const event = await keydown(key, ctrlKey);
            assert.equal(event.defaultPrevented, undefined, key);
            assert.equal(event.stopped, undefined, key);
        }
        assert.deepEqual(confirmations, []);
        assert.equal(document.activeElement, target);
    }
    await escape();
    assert.equal(help.hidden, true);
    assert.equal(document.activeElement, opener);

    canvas.focus();
    await keydown('Delete');
    await keydown('Backspace');
    assert.equal(confirmations.length, 2);
    assert.match(confirmations[0], /このビューから外しますか/);
    await keydown('k', true);
    assert.equal(document.activeElement, search);
    assert.equal(search.selectionEnd, search.value.length);
});

const rect = (left, top, width, height) => ({ left, top, width, height, right: left + width, bottom: top + height });

test('狭幅の端でも吹き出しは画面に収まり、スクロールに追従して起点の消失で閉じる', async t => {
    const dom = await setup(t);
    const panel = dom.get('panel');
    panel.hidden = false;
    panel.classList.remove('hidden');
    dom.get('p-group-extra').open = true;
    const opener = dom.get('p-ping-help-btn');
    const help = dom.get('ping-help-popover');
    const cssNumber = property => Number.parseFloat(help.style[property]) || 0;
    let anchor = rect(295, 390, 60, 30);
    opener.getBoundingClientRect = () => anchor;
    help.getBoundingClientRect = () => rect(cssNumber('left'), cssNumber('top'),
        Math.min(360, window.innerWidth - 24), Math.min(200, cssNumber('maxHeight') || 200));
    window.innerWidth = 360;
    window.innerHeight = 440;

    await opener.click();
    assert.equal(help.dataset.side, 'top');
    assert.deepEqual(help.getBoundingClientRect(), rect(12, 180, 336, 200));
    assert.equal(help.style['--help-arrow-offset'], '313px');
    anchor = rect(295, 16, 60, 30);
    await dom.events.dispatch('scroll', { target: panel });
    assert.equal(help.dataset.side, 'bottom');
    assert.deepEqual(help.getBoundingClientRect(), rect(12, 56, 336, 200));
    anchor = rect(295, -32, 60, 30);
    await dom.events.dispatch('scroll', { target: panel });
    assert.equal(help.hidden, true);
    assert.equal(opener.getAttribute('aria-expanded'), 'false');
});

test('個票の Ping ヘルプは同じ説明を使い、親の入力・Tab 順・閉鎖順を保つ', async t => {
    const dom = await setup(t);
    appState.devices = [normalizeDevice({ id: 1, name: 'Synthetic switch', type: 'switch', status: 'red' })];
    appState.views = [];
    appState.placements = [];
    appState.deviceImages = [];
    appState.isPinging = false;
    appState.authExpired = false;
    const outside = dom.add('button', 'sheet-opener');
    outside.focus();
    const help = dom.get('ping-help-popover');
    await openLedgerDetail(1);
    const parent = dom.get('ledger-device-sheet-overlay');
    const input = dom.get('ledger-sheet-body').querySelector('[data-field="name"]');
    input.value = '保持する未適用入力';
    await input.dispatch('input');
    await dom.get('ledger-sheet-tab-1').click();
    const opener = dom.get('ledger-sheet-ping-help-btn');
    const close = help.querySelector('.modal-close-btn');

    await opener.click();
    assert.equal(getTopModalContainer(), parent);
    assert.equal(parent.inert, false);
    assert.equal(parent.querySelector('[role="dialog"]').getAttribute('aria-modal'), 'true');
    assert.equal(opener.nextElementSibling, help);
    assert.equal(document.activeElement, close);
    for (const shiftKey of [false, true]) {
        const tab = await dom.events.dispatch('keydown', { key: 'Tab', shiftKey, preventDefault: () => assert.fail('Tab をヘルプ内に閉じ込めない') });
        assert.equal(tab.stopped, undefined);
    }
    // 本物のブラウザの Tab 移動に相当する、親へのフォーカス移動。
    const parentClose = dom.get('close-ledger-detail-pane-btn');
    parentClose.focus();
    await dom.events.dispatch('focusin', { target: parentClose });
    assert.equal(help.hidden, true);
    assert.equal(document.activeElement, parentClose);

    await opener.click();
    await escape();
    assert.equal(help.hidden, true);
    assert.equal(parent.hidden, false);
    assert.equal(document.activeElement, opener);
    assert.equal(input.value, '保持する未適用入力');
    assert.equal(getDeviceDraft('sheet', 1).name, '保持する未適用入力');

    await opener.click();
    refreshOpenLedgerAfterReload();
    assert.equal(opener.isConnected, false);
    assert.equal(help.hidden, true);
    const refreshed = dom.get('ledger-sheet-ping-help-btn');
    assert.equal(document.activeElement, refreshed);
    await refreshed.click();
    assert.equal(refreshed.nextElementSibling, help);
    discardDeviceDrafts('sheet');
    await closeLedgerDetailPane();
    assert.equal(help.hidden, true);
    assert.equal(getTopModalContainer(), null);
    assert.equal(document.activeElement, outside);
});

test('個票の接続・ポートヘルプは一覧更新で残り、タブ・対象変更と個票再描画では閉じる', async t => {
    const dom = await setup(t);
    Object.assign(appState, {
        devices: [1, 2].map(id => normalizeDevice({ id, name: `試験機器 ${id}`, type: 'switch' })),
        views: [], placements: [], links: [], devicePorts: [], deviceImages: []
    });
    const tab = key => dom.get('ledger-sheet-tabs').querySelector(`[data-tab-key="${key}"]`);
    const opener = () => dom.get('ledger-sheet-ports-help-btn');
    const help = () => dom.get(opener().getAttribute('aria-controls'));
    await openLedgerDetail(1, { tab: 'ports' });
    const first = help();
    await opener().click();
    assert.equal(first.hidden, false);
    assert.equal(document.activeElement, first.querySelector('.modal-close-btn'));
    eventBus.emit('link-systems:changed');
    assert.equal(first.hidden, false);

    await tab('ports').dispatch('keydown', { key: 'ArrowLeft' });
    assert.equal(first.hidden, true);
    assert.equal(document.activeElement, tab('secondary'));
    await tab('ports').click();
    await opener().click();
    assert.equal(first.hidden, false);
    refreshOpenLedgerAfterReload();
    assert.equal(first.hidden, true);
    assert.equal(document.activeElement, opener());

    const second = help();
    await opener().click();
    await openLedgerDetail(2);
    assert.equal(second.isConnected, false);
    assert.equal(help().hidden, true);
    assert.equal(document.activeElement, opener());
});

test('SSH ヘルプは親の Enter を実行せず、方式変更・Esc・親の閉鎖に追従する', async t => {
    const dom = await setup(t);
    const device = normalizeDevice({ id: 1, name: 'Synthetic switch', ip: '192.0.2.10', management_scheme: 'ssh' });
    appState.devices = [device];
    appState.editingDeviceId = device.id;
    dom.get('p-ip').value = device.ip;
    window.location = { href: 'http://localhost/' };
    // The lightweight DOM does not uncheck the default radio when the SSH radio is selected.
    document.querySelector('input[name="management-connection-scheme"][value="https"]').checked = false;
    const open = () => openManagementConnectionDialog({ ip: device.ip, device });
    open();
    const parent = dom.get('management-connection-overlay');
    const opener = dom.get('management-connection-ssh-help-btn');
    const help = dom.get('management-ssh-help-popover');
    const scroller = help.querySelector('.help-popover-content');
    const port = dom.get('management-connection-port');
    const enter = target => onKeyDown({ target, key: 'Enter', preventDefault() {}, stopImmediatePropagation() {} });
    await opener.click();
    assert.equal(help.hidden, false);
    assert.equal(opener.nextElementSibling, help);
    assert.equal(getTopModalContainer(), parent);
    await enter(scroller);
    assert.equal(help.hidden, false);
    assert.equal(window.location.href, 'http://localhost/');

    const setScheme = scheme => {
        for (const radio of document.querySelectorAll('input[name="management-connection-scheme"]')) {
            radio.checked = radio.value === scheme;
        }
        updateManagementConnectionPreview();
    };
    setScheme('https');
    assert.equal(help.hidden, true);
    assert.equal(opener.hidden, true);
    assert.equal(parent.hidden, false);
    setScheme('ssh');
    await opener.click();
    await escape();
    assert.equal(help.hidden, true);
    assert.equal(parent.hidden, false);
    assert.equal(document.activeElement, opener);
    await escape();
    assert.equal(parent.hidden, true);

    open();
    await opener.click();
    await dom.get('close-management-connection-dialog-btn').click();
    assert.equal(help.hidden, true);
    assert.equal(parent.hidden, true);

    open();
    await enter(port);
    assert.equal(window.location.href, 'ssh://192.0.2.10');
});
