import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/views/property/tenant-reviews/setup.blade.php', import.meta.url), 'utf8');
const script = source.match(/<script>([\s\S]*?)<\/script>/)[1];

function page(withReturns = true) {
    class Button {
        constructor(row = null, action = '') { this.row = row; this.type = 'button'; this.dataset = {}; this.remove = action === 'remove'; if (['up', 'down'].includes(action)) this.dataset.move = action; }
        closest(selector) { return selector === 'button' ? this : this.row; }
        hasAttribute(name) { return name === 'data-remove' && this.remove; }
    }
    class Row {
        constructor(role) { this.select = { value: role, name: '' }; this.buttons = { up: new Button(this, 'up'), down: new Button(this, 'down'), remove: new Button(this, 'remove') }; }
        cloneNode() { return new Row(this.select.value); }
        querySelector(selector) { return selector === 'select' ? this.select : selector.includes('up') ? this.buttons.up : selector.includes('down') ? this.buttons.down : this.buttons.remove; }
        get previousElementSibling() { return this.parent.children[this.parent.children.indexOf(this) - 1]; }
        get nextElementSibling() { return this.parent.children[this.parent.children.indexOf(this) + 1]; }
        remove() { this.parent.children.splice(this.parent.children.indexOf(this), 1); }
    }
    class List {
        constructor() { this.children = []; this.append(new Row('zone')); this.append(new Row('audit')); }
        get firstElementChild() { return this.children[0]; }
        append(row) { row.parent = this; this.children.push(row); }
        insertBefore(row, other) { row.remove(); this.children.splice(this.children.indexOf(other), 0, row); }
    }
    const elements = new Map();
    for (const prefix of withReturns ? ['tenant', 'return'] : ['tenant']) {
        const form = { addEventListener(name, callback) { this[name] = callback; } };
        elements.set(`${prefix}-workflow-form`, form);
        elements.set(`${prefix}-workflow-steps`, new List());
        elements.set(`${prefix}-workflow-add`, new Button());
    }
    const document = { getElementById(id) { return elements.get(id); }, addEventListener(name, callback) { callback(); } };
    vm.runInNewContext(script, { document });
    return {
        list(prefix) { return elements.get(`${prefix}-workflow-steps`); },
        add(prefix) { return elements.get(`${prefix}-workflow-add`); },
        click(prefix, button) { elements.get(`${prefix}-workflow-form`).click({ target: button }); },
    };
}

test('returns and tenant editors add and renumber steps independently', () => {
    const p = page();
    p.click('return', p.add('return'));
    assert.equal(p.list('return').children.length, 3);
    assert.equal(p.list('tenant').children.length, 2);
    assert.deepEqual(p.list('return').children.map(row => row.select.name), ['steps[0][role_id]', 'steps[1][role_id]', 'steps[2][role_id]']);
});

test('moving and removing approval roles preserves the submitted order', () => {
    const p = page(), rows = p.list('return').children;
    p.click('return', rows[1].buttons.up);
    assert.deepEqual(rows.map(row => row.select.value), ['audit', 'zone']);
    p.click('return', rows[0].buttons.down);
    assert.deepEqual(rows.map(row => row.select.value), ['zone', 'audit']);
    p.click('return', rows[0].buttons.remove);
    assert.equal(rows[0].select.value, 'audit');
    assert.equal(rows[0].select.name, 'steps[0][role_id]');
    assert.equal(rows[0].buttons.remove.disabled, true);
    p.click('return', rows[0].buttons.remove);
    assert.equal(rows.length, 1);
});

test('setup permits at most eleven approval roles after the fixed field officer', () => {
    const p = page();
    for (let i = 0; i < 15; i++) p.click('return', p.add('return'));
    assert.equal(p.list('return').children.length, 11);
    assert.equal(p.add('return').disabled, true);
    assert.equal(p.list('return').children[10].select.name, 'steps[10][role_id]');
});

test('tenant setup still works when returns setup has not been migrated', () => {
    const p = page(false);
    p.click('tenant', p.add('tenant'));
    assert.equal(p.list('tenant').children.length, 3);
});
