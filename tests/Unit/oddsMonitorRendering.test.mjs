import test from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import vm from 'node:vm';
import * as model from '../../resources/users/js/oddsMonitorModel.js';

class Element {
    constructor(tag = 'div') { this.tag = tag; this.children = []; this.dataset = {}; this.attributes = {}; this.className = ''; this.textContent = ''; this.parent = null; this.listeners = {}; }
    get firstChild() { return this.children[0] ?? null; }
    get nextSibling() { return this.parent?.children[this.parent.children.indexOf(this) + 1] ?? null; }
    get classList() {
        const change = (name, on) => { const names = new Set(this.className.split(' ').filter(Boolean)); if (on) names.add(name); else names.delete(name); this.className = [...names].join(' '); };
        return {add: name => change(name, true), remove: name => change(name, false), toggle: (name, on) => change(name, on)};
    }
    append(...nodes) { for (const node of nodes) { node.remove(); node.parent = this; this.children.push(node); } }
    remove() { if (this.parent) this.parent.children.splice(this.parent.children.indexOf(this), 1); this.parent = null; }
    replaceChildren(...nodes) { for (const child of [...this.children]) child.remove(); this.append(...nodes); }
    insertBefore(node, cursor) { node.remove(); const index = cursor ? this.children.indexOf(cursor) : this.children.length; assert.ok(index >= 0); this.children.splice(index, 0, node); node.parent = this; }
    setAttribute(key, value) { this.attributes[key] = value; }
    removeAttribute(key) { delete this.attributes[key]; }
    addEventListener(type, callback) { (this.listeners[type] ??= []).push(callback); }
    contains(node) { return this === node || this.children.some(child => child.contains(node)); }
    closest(selector) { if (selector === 'tr' && this.tag === 'tr') return this; if (selector === '.table-wrapper' && this.className.includes('table-wrapper')) return this; return this.parent?.closest(selector) ?? null; }
    querySelector(selector) { return this.querySelectorAll(selector)[0] ?? null; }
    querySelectorAll(selector) {
        const matches = node => selector.startsWith('.') ? node.className.split(' ').includes(selector.slice(1))
            : selector.startsWith('[data-') ? selector.slice(6,-1).replace(/-([a-z])/g, (_, letter) => letter.toUpperCase()) in node.dataset : false;
        return this.children.flatMap(node => [...(matches(node) ? [node] : []), ...node.querySelectorAll(selector)]);
    }
}

const settle = () => new Promise(resolve => setImmediate(resolve));

test('all seven midnight games render and survive refresh with reordered rows', async () => {
    const root = new Element(); root.dataset.source = 'https://example.test/football/betfair-odds/data';
    const wrapper = new Element(); wrapper.className = 'table-wrapper';
    const table = new Element('table'), body = new Element('tbody'), head = new Element('thead');
    body.dataset.tableBody = ''; head.dataset.tableHead = ''; table.append(head, body); wrapper.append(table); root.append(wrapper);
    const nodes = {};
    for (const name of ['feed-state', 'summary', 'theme-toggle', 'back', 'timezone', 'markets']) {
        const node = new Element(); node.dataset[name.replace(/-([a-z])/g, (_, letter) => letter.toUpperCase())] = ''; nodes[name] = node; root.append(node);
    }
    for (const sort of ['time', 'league']) { const node = new Element('button'); node.dataset.sort = sort; root.append(node); }
    const labels = new Element(); labels.textContent = JSON.stringify({time:'Time',match:'Match',markets:'Markets',loading:'Loading',count:'matches',matchOdds:'Match odds',lay:'LAY'});
    const tooltip = new Element(); const now = Date.now()/1000;
    const names = ['Arsenal','Dortmund','LASK','Lens','Liverpool','PSV','Stuttgart'];
    const matches = names.map((home,index) => ({id:String(36364340+index), home,away:'Opponent',time:'01:30',league:'UEFA Champions League',country:index===2?'':'Europe',league_key:index===2?'|UEFA':'Europe|UEFA',remove_at:now+3600,cells:{home:{},draw:{},away:{}}}));
    matches[0].cells.home = {betfair:{from:3,current:3.65},pinnacle:{initial:3,last_from:3.3,current:3.1}};
    let next = {server_time:now,date:'2026-12-10',timezone:'Asia/Kolkata',matches,markets:['match'],feed:{state:'live'}};
    let tick;
    const document = {hidden:false,referrer:'',documentElement:new Element(),createElement:tag=>new Element(tag),getElementById:id=>id==='oddsMonitor'?root:id==='oddsMonitorLabels'?labels:tooltip,addEventListener() {}};
    const source = (await readFile(new URL('../../resources/users/js/odds-monitor.js',import.meta.url),'utf8')).replace(/^import .*;\n/, '').replaceAll('import.meta.env.VITE_REVERB_APP_KEY', 'false');
    vm.runInNewContext(source, {...model,document,window:{addEventListener(){}},location:{origin:'https://example.test'},localStorage:{setItem(){}},Map,Set,URL,Date,JSON,Math,AbortController,setInterval: callback=>{tick=callback;return 1;},clearInterval(){},setTimeout(){return 1;},clearTimeout(){},fetch:async()=>({ok:true,status:200,json:async()=>structuredClone(next)})});
    await settle(); await settle();
    const rendered = () => body.children.filter(node => node.dataset.eventId).map(node=>node.dataset.eventId);
    assert.deepEqual(rendered(),matches.map(match=>match.id));
    assert.match(nodes.summary.textContent,/7 matches/);
    const quoteRows = body.children.find(node=>node.dataset.eventId===matches[0].id).children[2].firstChild.children;
    assert.equal(quoteRows[0].dataset.history,'3.00 → 3.65');
    assert.equal(quoteRows[1].dataset.history,'3.00 → 3.10');
    assert.equal(quoteRows[1].children[2].textContent,'↑');
    assert.equal(quoteRows[1].className.includes('pin-drop'),false);
    next = {...next,matches:[...matches].reverse()};
    tick(); await settle(); await settle();
    assert.deepEqual(rendered(),[...matches].reverse().map(match=>match.id));
    assert.equal(new Set(rendered()).size,7);
});
