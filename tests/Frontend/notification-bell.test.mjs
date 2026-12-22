import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const source = fs.readFileSync(new URL('../../public/assets/js/notification-bell.js', import.meta.url), 'utf8');

function api() {
    const context = { URL };
    vm.runInNewContext(source, context);
    return context.HrNotificationBell;
}

test('the initial response establishes a baseline without replaying old notifications', () => {
    const state = api().feedState(null);
    assert.equal(state.cursor, null);
    assert.equal(state.accept({ cursor: 10, notifications: [{ id: 10 }] }).length, 0);
    assert.equal(state.cursor, 10);
    assert.deepEqual(Array.from(state.accept({ cursor: 11, notifications: [{ id: 11 }] }), n => n.id), [11]);
});

test('saved cursors survive navigation and repeated polls do not repeat toasts', () => {
    const state = api().feedState('10');
    const response = { cursor: 12, notifications: [{ id: 11 }, { id: 11 }, { id: 12, read_at: 'already read' }] };
    assert.deepEqual(Array.from(state.accept(response), n => n.id), [11]);
    assert.equal(state.accept(response).length, 0);
    assert.equal(state.cursor, 12);
});

test('bad responses preserve the cursor for a retry and backwards responses cannot rewind it', () => {
    const state = api().feedState('5');
    assert.throws(() => state.accept({ cursor: 'invalid', notifications: [] }));
    assert.equal(state.cursor, 5);
    state.accept({ cursor: 3, notifications: [] });
    assert.equal(state.cursor, 5);
    assert.equal(api().feedState('undefined').cursor, null);
});

test('notification links allow local application pages and reject scripts and external sites', () => {
    const { safeUrl } = api();
    const origin = 'http://127.0.0.1:8000';
    assert.equal(safeUrl('/hr/leave/1', '/dashboard', origin), origin + '/hr/leave/1');
    assert.equal(safeUrl(null, '/dashboard', origin), origin + '/dashboard');
    assert.equal(safeUrl('https://example.com', '/dashboard', origin), null);
    assert.equal(safeUrl('javascript:alert(1)', '/dashboard', origin), null);
});

class Element {
    constructor(tag = 'div') { this.tag = tag; this.children = []; this.dataset = {}; this.events = {}; this.attributes = {}; this.classList = { add() {}, toggle() {} }; this.textContent = ''; }
    set textContent(value) { this.text = value; this.children = []; }
    get textContent() { return this.text; }
    setAttribute(key, value) { this.attributes[key] = value; }
    getAttribute(key) { return this.attributes[key]; }
    addEventListener(key, callback) { this.events[key] = callback; }
    append(...items) { items.forEach(item => this.appendChild(item)); }
    appendChild(item) { item.parent = this; this.children.push(item); }
    contains(item) { return item === this || this.children.some(child => child.contains(item)); }
    get firstElementChild() { return this.children[0]; }
    remove() { if (this.parent) this.parent.children = this.parent.children.filter(child => child !== this); }
}

test('the full page loads on entry, switches filters, and keeps the badge and toasts in sync', async () => {
    const origin = 'http://127.0.0.1:8000';
    const bell = new Element('a');
    bell.dataset = { userId: '1', feedUrl: '/notifications/feed', readBase: '/notifications' };
    const badge = new Element();
    const list = new Element();
    list.dataset = { url: '/notifications/inbox', filter: 'updates' };
    const toasts = new Element();
    const more = new Element('button');
    const needsAction = new Element('button');
    needsAction.dataset.inboxFilter = 'action';
    const elements = { 'hr-notification-bell': bell, 'hr-notification-count': badge, 'hr-notification-list': list, 'notification-toast-container': toasts, 'hr-notification-more': more };
    const events = {};
    const timers = [];
    const requests = [];
    let unreadCount = 1;
    const responses = [
        { cursor: 4, unread_count: 1, notifications: [] },
        new Error('offline'),
        { cursor: 6, unread_count: 3, notifications: [
            { id: 5, title: '<img onerror=attack()>', message: '<script>attack()</script>', action_status: 'pending', action_url: '/returns/5' },
            { id: 6, title: 'An update' }
        ] },
        { cursor: 7, unread_count: 4, notifications: [{ id: 7, title: 'Arrived while away', action_status: 'pending' }] },
    ];
    const window = {
        URL, location: { origin, href: origin + '/notifications/center?filter=updates', assign() {} },
        history: { replaceState(_, __, url) { window.location.href = url.href; } },
        document: { hidden: false, addEventListener(name, fn) { events[name] = fn; }, getElementById(id) { return elements[id]; }, querySelectorAll() { return [needsAction]; }, createElement(tag) { return new Element(tag); } },
        setTimeout(fn, delay) { timers.push({ fn, delay }); return timers.length; }, clearTimeout() {},
        addEventListener(name, fn) { events[name] = fn; },
        async fetch(url) {
            const request = new URL(url);
            requests.push(request);
            if (request.pathname === '/notifications/inbox') {
                const isAction = request.searchParams.get('filter') === 'action';
                const secondPage = request.searchParams.get('page') === '2';
                const item = isAction
                    ? { title: 'Return for review', forwarded_by: 'Alex', initiated_by: 'Jo', stage: 'Approval level 2', action_status: 'pending', unread: true, action_url: secondPage ? '/returns/8' : '/returns/7' }
                    : { title: 'Office update' };
                return { ok: true, async json() { return { unread_count: unreadCount, items: [item], has_more: isAction && !secondPage }; } };
            }
            const result = responses.shift();
            if (result instanceof Error) throw result;
            unreadCount = result.unread_count;
            return { ok: true, async json() { return result; } };
        }
    };
    vm.runInNewContext(source, { window, URL });
    const settle = () => new Promise(resolve => setImmediate(resolve));
    events.DOMContentLoaded();
    await settle();
    assert.equal(requests[0].searchParams.get('filter'), 'updates');
    assert.equal(list.children[0].children[0].children[0].textContent, 'Office update');
    assert.equal(toasts.children.length, 0);
    assert.equal(badge.textContent, '1');
    assert.equal(timers.at(-1).delay, 15000);
    await timers.at(-1).fn();
    events.focus();
    await settle();
    assert.equal(requests.findLast(request => request.pathname === '/notifications/feed').searchParams.get('after_id'), '4');
    assert.equal(badge.textContent, '3');
    assert.equal(toasts.children.length, 1);
    assert.equal(toasts.children[0].children[1].textContent, '<img onerror=attack()>');
    assert.equal(toasts.children[0].children[2].textContent, '<script>attack()</script>');
    assert.equal(toasts.children[0].children[3].href, 'http://127.0.0.1:8000/returns/5');
    window.document.hidden = true;
    events.visibilitychange();
    window.document.hidden = false;
    events.visibilitychange();
    await settle();
    assert.equal(badge.textContent, '4');
    assert.equal(toasts.children.length, 1);

    needsAction.events.click();
    await settle();
    assert.equal(requests.at(-1).searchParams.get('filter'), 'action');
    assert.equal(new URL(window.location.href).searchParams.get('filter'), 'action');
    assert.equal(list.children.at(-1).href, 'http://127.0.0.1:8000/returns/7');
    assert.match(list.children.at(-1).children[1].textContent, /Forwarded by Alex.*Submitted by Jo/);
    assert.equal(list.children.at(-1).children.at(-1).textContent, 'Review request');
    assert.equal(more.hidden, false);
    more.events.click();
    await settle();
    assert.equal(list.children.length, 2);
    assert.equal(list.children.at(-1).href, 'http://127.0.0.1:8000/returns/8');
    assert.equal(more.hidden, true);
});

test('HR notifications pop up as they arrive, and plain updates from other modules still do not', async () => {
    const origin = 'http://127.0.0.1:8000';
    const bell = new Element('a');
    bell.dataset = { userId: '1', feedUrl: '/notifications/feed', readBase: '/notifications' };
    const toasts = new Element();
    const elements = { 'hr-notification-bell': bell, 'hr-notification-count': new Element(), 'notification-toast-container': toasts };
    const events = {};
    const timers = [];
    const responses = [
        { cursor: 10, unread_count: 0, notifications: [] },
        { cursor: 15, unread_count: 5, notifications: [
            { id: 11, title: 'Bonus request', message: 'Waiting for approval', popup: true, action_url: '/payroll/bonus-requests/abc' },
            { id: 12, title: 'A return update', message: 'Not HR', popup: false, action_url: '/returns/1' },
            { id: 13, title: 'Approval needed', message: 'Level 2', action_status: 'pending', action_url: '/returns/5' },
            { id: 14, title: 'Older style update', message: 'No flag at all' },
            { id: 15, title: 'Already read HR update', message: 'Read', popup: true, read_at: '2026-12-22' },
        ] },
    ];
    const window = {
        URL, location: { origin, href: origin + '/dashboard', assign() {} }, history: { replaceState() {} },
        document: { hidden: false, addEventListener(name, fn) { events[name] = fn; }, getElementById(id) { return elements[id]; }, querySelectorAll() { return []; }, createElement(tag) { return new Element(tag); } },
        setTimeout(fn, delay) { timers.push({ fn, delay }); return timers.length; }, clearTimeout() {},
        addEventListener(name, fn) { events[name] = fn; },
        async fetch() { const result = responses.shift(); return { ok: true, async json() { return result; } }; }
    };
    vm.runInNewContext(source, { window, URL });
    const settle = () => new Promise(resolve => setImmediate(resolve));
    events.DOMContentLoaded();
    await settle();
    assert.equal(toasts.children.length, 0, 'what was already there is not replayed');
    await timers.at(-1).fn();
    await settle();

    assert.deepEqual(toasts.children.map(box => box.children[1].textContent), ['Bonus request', 'Approval needed']);
    assert.equal(toasts.children[0].children[2].textContent, 'Waiting for approval');
    assert.equal(toasts.children[0].children[3].textContent, 'Open', 'an update is opened, not "reviewed"');
    assert.equal(toasts.children[0].children[3].href, origin + '/payroll/bonus-requests/abc');
    assert.equal(toasts.children[1].children[3].textContent, 'Review request', 'what is waiting for action keeps its wording');
});

test('the staff workspace provides the controls required during startup', () => {
    const script = fs.readFileSync(new URL('../../resources/js/staff-messaging.js', import.meta.url), 'utf8');
    const markup = fs.readFileSync(new URL('../../resources/views/staff-messaging/workspace.blade.php', import.meta.url), 'utf8');
    const controls = [...script.matchAll(/element\('([^']+)'\)/g)].map(match => match[1]);
    assert.ok(controls.includes('sm-start'));
    for (const id of controls) assert.ok(markup.includes('id="' + id + '"'), id);
});

test('expanded filters apply together and reset without clearing the search', async () => {
    const origin = 'http://localhost';
    const elements = {};
    for (const id of ['hr-notification-bell', 'hr-notification-count', 'hr-notification-list',
        'hr-notification-more', 'nc-toggle', 'nc-panel', 'nc-applied', 'nc-reset',
        'nc-since', 'nc-order', 'nc-unread', 'nc-archived', 'nc-query']) {
        elements[id] = new Element();
    }
    elements['hr-notification-bell'].dataset.feedUrl = '/notifications/feed';
    elements['hr-notification-list'].dataset = { url: '/notifications/inbox', filter: 'updates' };
    elements['nc-panel'].hidden = true;
    elements['nc-order'].value = 'desc';
    elements['nc-query'].value = 'contract';
    let ready, params;
    const window = {
        location: { origin },
        document: {
            addEventListener(name, fn) { if (name === 'DOMContentLoaded') ready = fn; },
            getElementById(id) { return elements[id]; },
            querySelectorAll() { return []; },
            createElement(tag) { return new Element(tag); }
        },
        addEventListener() {}, clearTimeout() {}, setTimeout() {},
        async fetch(url) {
            const request = new URL(url);
            if (request.pathname === '/notifications/inbox') params = request.searchParams;
            return { ok: true, async json() { return { items: [], notifications: [], unread_count: 0 }; } };
        }
    };
    vm.runInNewContext(source, { window, URL });
    ready();
    const toggle = elements['nc-toggle'];
    toggle.events.click();
    assert.equal(elements['nc-panel'].hidden, false);
    assert.equal(toggle.getAttribute('aria-expanded'), 'true');
    elements['nc-since'].value = '2026-12-01';
    elements['nc-order'].value = 'asc';
    elements['nc-unread'].checked = true;
    elements['nc-archived'].checked = true;
    elements['nc-archived'].events.change();
    assert.equal(params.get('filter'), 'archived');
    assert.equal(params.get('since'), '2026-12-01');
    assert.equal(params.get('order'), 'asc');
    assert.equal(params.get('unread'), '1');
    toggle.events.click();
    assert.equal(elements['nc-applied'].textContent, '4');
    assert.equal(elements['nc-panel'].hidden, true);
    toggle.events.click();
    elements['nc-reset'].events.click();
    assert.equal(params.get('filter'), 'updates');
    assert.equal(params.get('q'), 'contract');
    assert.equal(params.get('since'), null);
    assert.equal(params.get('order'), 'desc');
    assert.equal(params.get('unread'), null);
    assert.equal(elements['nc-applied'].hidden, true);
});
