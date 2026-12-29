import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/assets/js/return-due.js', import.meta.url), 'utf8');

/** Just enough of a page for the script: elements with children, text, attributes and [data-rd="x"] look-ups. */
class Element {
    constructor(tag = 'div', dataset = {}) {
        this.tag = tag; this.dataset = dataset; this.children = []; this.hidden = true; this.className = ''; this.href = ''; this.ownText = '';
        this.attributes = {}; this.listeners = {};
    }
    appendChild(child) { this.children.push(child); return child; }
    set textContent(value) { this.ownText = String(value); if (value === '') this.children = []; }
    get textContent() { return this.ownText + this.children.map(child => child.textContent).join(''); }
    all() { return this.children.flatMap(child => [child, ...(child.all ? child.all() : [])]); }
    querySelectorAll(selector) {
        const name = /\[data-rd="(.+)"\]/.exec(selector)[1];
        return this.all().filter(node => node.dataset && node.dataset.rd === name);
    }
    querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    getAttribute(name) { return name in this.attributes ? this.attributes[name] : null; }
    addEventListener(type, handler) { (this.listeners[type] = this.listeners[type] || []).push(handler); }
    click() { (this.listeners.click || []).forEach(handler => handler()); }
}

function page({ bar = true, card = true } = {}) {
    const barEl = bar ? Object.assign(new Element('div', { endpoint: '/ajax/return-due/summary' }), { className: 'return-due-bar' }) : null;
    const cardEl = card ? new Element('section', { endpoint: '/ajax/return-due/summary' }) : null;
    if (cardEl) {
        ['toggle', 'panel', 'overdue', 'overdue_mine', 'today', 'today_mine', 'soon', 'soon_label', 'soon_mine', 'paid', 'sub', 'link', 'tile', 'tile', 'tile', 'tile'].forEach(name => cardEl.appendChild(new Element(name === 'tile' || name === 'link' ? 'a' : name === 'toggle' ? 'button' : 'span', { rd: name })));
        cardEl.querySelector('[data-rd="toggle"]').setAttribute('aria-expanded', 'false'); // as the page is sent: closed
    }
    const document = {
        getElementById: id => (id === 'return-due-bar' ? barEl : null),
        querySelectorAll: selector => (selector === '[data-return-due-card]' && cardEl ? [cardEl] : []),
        createElement: tag => new Element(tag),
        createTextNode: text => Object.assign(new Element('#text'), { ownText: text }),
    };
    return { barEl, cardEl, document };
}

async function run(data, options) {
    const { barEl, cardEl, document } = page(options);
    const requests = [];
    const fetch = async (url, init) => { requests.push([url, init]); return typeof data === 'function' ? data() : { ok: true, json: async () => data }; };
    const window = {};
    vm.runInNewContext(source, { window, document, fetch });
    await new Promise(resolve => setImmediate(resolve));
    return { barEl, cardEl, requests, window };
}

/** A page without the card: the only page the bar is shown on. */
const runBar = data => run(data, { card: false });

const summary = (extra = {}) => ({ visible: true, granular: false, soon_days: 3, since: '2026-11-01', overdue: 0, overdue_mine: 0, today: 0, today_mine: 0, soon: 0, soon_mine: 0,
    month_due: 0, month_paid: 0, url: '/returns/list?year=2026&month=11', ...extra });
const text = (card, name) => card.querySelectorAll(`[data-rd="${name}"]`)[0].textContent;

test('the bar says what is overdue, due today and due soon, and how many are waiting on the user', async () => {
    const { barEl, requests } = await runBar(summary({ overdue: 7, overdue_mine: 2, today: 1, soon: 3, soon_mine: 1 }));
    assert.equal(barEl.hidden, false);
    assert.equal(barEl.textContent, '7 landlord returns are overdue (2 waiting on you) \u00b7 1 due today \u00b7 3 due in the next 3 days (1 waiting on you)Open my returns');
    assert.equal(barEl.className, 'return-due-bar rd-bar-danger');
    assert.equal(barEl.children.at(-1).href, '/returns/list?year=2026&month=11');
    assert.equal(requests.length, 1);
    assert.equal(requests[0][1].credentials, 'same-origin');
});

test('the most urgent group is the sentence and one return reads as one', async () => {
    assert.equal((await runBar(summary({ overdue: 1 }))).barEl.textContent, '1 landlord return is overdue' + 'Open my returns');
    assert.equal((await runBar(summary({ overdue: 4 }))).barEl.textContent, '4 landlord returns are overdue' + 'Open my returns');
    assert.equal((await runBar(summary({ today: 2, soon: 3 }))).barEl.textContent, '2 landlord returns are due today \u00b7 3 due in the next 3 days' + 'Open my returns');
    assert.equal((await runBar(summary({ soon: 1, soon_mine: 1 }))).barEl.textContent, '1 landlord return is due in the next 3 days (1 waiting on you)' + 'Open my returns');
});

test('the bar no longer opens with a label in front of the figures', async () => {
    const { barEl } = await runBar(summary({ overdue: 4 }));
    assert.doesNotMatch(barEl.textContent, /^Returns due/);
    assert.equal(barEl.children[0].textContent, '4 landlord returns are overdue');
    assert.equal(barEl.children[0].className, 'rd-part rd-overdue');
});

test('the bar is a warning, not an alarm, while nothing is overdue yet', async () => {
    const { barEl } = await runBar(summary({ soon: 1 }));
    assert.equal(barEl.className, 'return-due-bar rd-bar-warn');
    assert.match(barEl.textContent, /^1 landlord return is due in the next 3 days/);
});

test('HR managers and Directors are pointed to the page that shows who held the returns', async () => {
    const { barEl } = await runBar(summary({ granular: true, overdue: 4, url: '/dashboard/returns-due?month=2026-11' }));
    assert.equal(barEl.textContent, '4 landlord returns are overdue' + 'See who is holding them up');
    assert.equal(barEl.children.at(-1).href, '/dashboard/returns-due?month=2026-11');
});

test('the bar stays hidden when nothing is due or the user does not work with returns', async () => {
    assert.equal((await runBar(summary())).barEl.hidden, true);
    assert.equal((await runBar({ visible: false })).barEl.hidden, true);
});

test('on a page that has the card the bar stays hidden, and the card carries the figures from the one request', async () => {
    const { barEl, cardEl, requests } = await run(summary({ granular: true, overdue: 4, url: '/dashboard/returns-due?month=2026-11' }));
    assert.equal(barEl.hidden, true);
    assert.equal(barEl.textContent, '');
    assert.equal(cardEl.hidden, false);
    assert.equal(text(cardEl, 'overdue'), '4');
    assert.equal(requests.length, 1);
});

test('the card shows the figures, who holds them and where it leads', async () => {
    const { cardEl } = await run(summary({ granular: true, overdue: 4, overdue_mine: 1, soon: 2, month_due: 12, month_paid: 9, url: '/dashboard/returns-due?month=2026-11' }));
    assert.equal(cardEl.hidden, false);
    assert.equal(text(cardEl, 'overdue'), '4');
    assert.equal(text(cardEl, 'overdue_mine'), '1 waiting on you');
    assert.equal(text(cardEl, 'today_mine'), '');
    assert.equal(text(cardEl, 'soon'), '2');
    assert.equal(text(cardEl, 'soon_label'), 'Due in the next 3 days');
    assert.equal(text(cardEl, 'paid'), '9 of 12');
    assert.match(text(cardEl, 'sub'), /Counted from November 2026\./);
    const link = cardEl.querySelectorAll('[data-rd="link"]')[0];
    assert.equal(link.href, '/dashboard/returns-due?month=2026-11');
    assert.equal(link.textContent, 'Who held them behind');
});

test('the four tiles lead to the same page as the button, so the whole card can be clicked', async () => {
    const hr = await run(summary({ granular: true, overdue: 4, url: '/dashboard/returns-due?month=2026-11' }));
    const tiles = hr.cardEl.querySelectorAll('[data-rd="tile"]');
    assert.equal(tiles.length, 4);
    assert.deepEqual(tiles.map(tile => tile.href), Array(4).fill('/dashboard/returns-due?month=2026-11'));
    assert.equal(tiles[0].textContent, '', 'a tile keeps its own text, only its address is set');

    const other = await run(summary({ overdue: 1 }));
    assert.deepEqual(other.cardEl.querySelectorAll('[data-rd="tile"]').map(tile => tile.href), Array(4).fill('/returns/list?year=2026&month=11'));
});

test('other users open their own returns list from the card', async () => {
    const { cardEl } = await run(summary({ overdue: 1 }));
    assert.equal(cardEl.querySelectorAll('[data-rd="link"]')[0].textContent, 'Open my returns');
});

test('the card stays hidden for someone the server does not count', async () => {
    assert.equal((await run({ visible: false })).cardEl.hidden, true);
});

test('the card starts collapsed: its title shows, the figures stay shut until the title is clicked', async () => {
    const { cardEl } = await run(summary({ overdue: 4 }));
    const toggle = cardEl.querySelector('[data-rd="toggle"]');
    const panel = cardEl.querySelector('[data-rd="panel"]');
    assert.equal(cardEl.hidden, false, 'the title is there for anyone who works with returns');
    assert.equal(panel.hidden, true);
    assert.equal(toggle.getAttribute('aria-expanded'), 'false');

    toggle.click();
    assert.equal(panel.hidden, false);
    assert.equal(toggle.getAttribute('aria-expanded'), 'true');
    assert.equal(text(cardEl, 'overdue'), '4', 'the figures were filled in while it was shut');

    toggle.click();
    assert.equal(panel.hidden, true);
    assert.equal(toggle.getAttribute('aria-expanded'), 'false');
});

test('a card for someone the server does not count is never opened', async () => {
    const { cardEl } = await run({ visible: false });
    assert.equal(cardEl.querySelector('[data-rd="panel"]').hidden, true);
});

test('a failed request leaves the bar hidden and opens the card to say the figures could not be loaded', async () => {
    for (const data of [() => ({ ok: false, json: async () => ({}) }), () => { throw new Error('offline'); }, () => ({ ok: true, json: async () => ({ visible: false, error: true }) })]) {
        const { barEl, cardEl } = await run(data);
        assert.equal(barEl.hidden, true);
        assert.equal(cardEl.hidden, false);
        assert.match(text(cardEl, 'sub'), /could not be loaded/);
        assert.equal(cardEl.querySelector('[data-rd="panel"]').hidden, false, 'a problem is not tucked away in a closed card');
        assert.equal(cardEl.querySelector('[data-rd="toggle"]').getAttribute('aria-expanded'), 'true');
    }
});

test('a page with only the card, or only the bar, still makes one request', async () => {
    const cardOnly = await run(summary({ overdue: 2 }), { bar: false });
    assert.equal(cardOnly.requests.length, 1);
    assert.equal(text(cardOnly.cardEl, 'overdue'), '2');
    const barOnly = await run(summary({ overdue: 2 }), { card: false });
    assert.equal(barOnly.requests.length, 1);
    assert.equal(barOnly.barEl.hidden, false);
});

test('the script does nothing the second time it is included on a page', async () => {
    const { document } = page();
    let calls = 0;
    const fetch = async () => { calls += 1; return { ok: true, json: async () => summary({ overdue: 1 }) }; };
    const window = {};
    vm.runInNewContext(source, { window, document, fetch });
    vm.runInNewContext(source, { window, document, fetch });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(calls, 1);
});
