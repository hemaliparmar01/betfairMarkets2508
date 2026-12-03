import assert from 'node:assert/strict';
import test from 'node:test';
import { preserveLiveLayout } from '../../resources/users/js/liveLayout.js';

function layout() {
    const view = { innerHeight: 800, y: 400, calls: [], scrollBy(change) { this.calls.push(change); this.y += change.top; } };
    const row = (top, height = 100) => ({
        top, height, hidden: false, style: {}, dataset: {},
        getBoundingClientRect() {
            const height = Math.max(this.height, parseFloat(this.style.minHeight) || 0);
            const top = this.top - view.y;
            return { top, bottom: top + height, height };
        },
    });
    const first = row(400); const second = row(500);
    const root = {
        rows: [first, second], width: 900, scrollLeft: 65, scrollTop: 12,
        querySelectorAll() { return this.rows; },
        contains(item) { return this.rows.includes(item); },
        getBoundingClientRect() { return { width: this.width }; },
    };
    return { root, view, first, second, row };
}

test('live insertions/reordering preserve the visible runner and horizontal scroll', () => {
    const { root, view, first } = layout();
    preserveLiveLayout(root, () => { first.top += 180; root.scrollLeft = 0; root.scrollTop = 0; }, { view });
    assert.equal(first.getBoundingClientRect().top, 0);
    assert.equal(root.scrollLeft, 65);
    assert.equal(root.scrollTop, 12);
    assert.deepEqual(view.calls, [{ top: 180, left: 0, behavior: 'instant' }]);
});

test('a removed or hidden first row falls back to a surviving visible row', () => {
    for (const remove of [true, false]) {
        const { root, view, first, second } = layout();
        preserveLiveLayout(root, () => {
            if (remove) root.rows = [second];
            else first.hidden = true;
            second.top -= 100;
        }, { view });
        assert.equal(second.getBoundingClientRect().top, 100);
    }
});

test('runner cards cannot shrink during live mode changes and can resize with the viewport', () => {
    const { root, view, first } = layout();
    first.height = 300;
    preserveLiveLayout(root, () => { first.height = 100; }, { reserveRows: true, view });
    assert.equal(first.style.minHeight, '300px');
    root.width = 500;
    preserveLiveLayout(root, () => {}, { reserveRows: true, view });
    assert.equal(first.style.minHeight, '100px');
});

test('number-only updates do not issue scroll commands or replace the row', () => {
    const { root, view, first } = layout();
    const result = preserveLiveLayout(root, () => { first.amount = 42; return 'updated'; }, { view });
    assert.equal(result, 'updated');
    assert.equal(root.rows[0], first);
    assert.equal(first.amount, 42);
    assert.deepEqual(view.calls, []);
});

test('offscreen content does not pull the reader to a different scroll position', () => {
    const { root, view, first, second } = layout();
    first.top = 2000; second.top = 2100;
    preserveLiveLayout(root, () => { first.top += 100; }, { view });
    assert.deepEqual(view.calls, []);
});

test('restoration still runs when a live update throws', () => {
    const { root, view, first } = layout();
    assert.throws(() => preserveLiveLayout(root, () => { first.top += 50; throw new Error('failed'); }, { view }), /failed/);
    assert.equal(first.getBoundingClientRect().top, 0);
});

test('the actual row patch retains runner, chart and history nodes across quote changes and favourite reordering', async () => {
    const { readFileSync } = await import('node:fs');
    const { runInNewContext } = await import('node:vm');
    class Node {
        constructor(name, attributes = {}, children = [], text = '') {
            this.nodeName = name; this.nodeType = name === '#text' ? 3 : 1;
            this.attrs = { ...attributes }; this.childNodes = children; this.nodeValue = text;
            children.forEach(child => { child.parentNode = this; });
            this.classList = { contains: () => false }; this.scrollTop = 0;
        }
        get id() { return this.attrs.id ?? ''; }
        get attributes() { return Object.entries(this.attrs).map(([name, value]) => ({ name, value })); }
        getAttribute(name) { return this.attrs[name] ?? null; }
        hasAttribute(name) { return name in this.attrs; }
        setAttribute(name, value) { this.attrs[name] = value; }
        removeAttribute(name) { delete this.attrs[name]; }
        matches() { return false; }
        isEqualNode(other) {
            return this.nodeName === other.nodeName && this.nodeValue === other.nodeValue
                && JSON.stringify(this.attrs) === JSON.stringify(other.attrs)
                && this.childNodes.length === other.childNodes.length
                && this.childNodes.every((child, index) => child.isEqualNode(other.childNodes[index]));
        }
        insertBefore(child, next) {
            child.remove();
            const index = next ? this.childNodes.indexOf(next) : this.childNodes.length;
            this.childNodes.splice(index, 0, child); child.parentNode = this;
        }
        remove() {
            if (!this.parentNode) return;
            const index = this.parentNode.childNodes.indexOf(this);
            if (index >= 0) this.parentNode.childNodes.splice(index, 1);
            this.parentNode = null;
        }
    }
    const runner = (id, odds) => new Node('DIV', { 'data-runner-id': id }, [
        new Node('DIV', { 'data-group-key': 'back' }, [
            new Node('#text', {}, [], odds),
            new Node('P', { 'data-odds-history-scroll': id }, [new Node('#text', {}, [], `2.00 → ${odds}`)]),
            new Node('IMG', { src: `/chart/${id}` }),
        ]),
    ]);
    const source = readFileSync(new URL('../../resources/users/js/auth/dom.js', import.meta.url), 'utf8');
    const patch = runInNewContext(source.slice(source.indexOf('const patchFixtureRows =')) + '\npatchFixtureRows;', { flashMarketValue() {} });
    const first = runner('1', '2.00'); const second = runner('2', '3.00');
    const root = new Node('DIV', {}, [first, second]);
    const box = first.childNodes[0]; const history = box.childNodes[1]; const image = box.childNodes[2];
    history.scrollTop = 80;
    patch(root, new Node('DIV', {}, [runner('2', '1.90'), runner('1', '2.20')]));
    assert.equal(root.childNodes[0], second);
    assert.equal(root.childNodes[1], first);
    assert.equal(first.childNodes[0], box);
    assert.equal(box.childNodes[0].nodeValue, '2.20');
    assert.equal(box.childNodes[1], history);
    assert.equal(history.scrollTop, 80);
    assert.equal(box.childNodes[2], image);
    assert.equal(image.getAttribute('src'), '/chart/1');
});
