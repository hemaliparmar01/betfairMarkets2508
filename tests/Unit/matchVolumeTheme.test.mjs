import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';
import { mountMatchVolumeTheme } from '../../resources/users/js/matchVolumeTheme.js';

function page(values = {}, unavailable = false) {
    const storage = new Map(Object.entries(values)), windowEvents = {}, documentEvents = {}, buttonEvents = {};
    const button = { addEventListener:(name,handler) => buttonEvents[name] = handler, setAttribute:(name,value) => button[name] = value };
    const bodyClasses = new Set();
    const document = { documentElement:{dataset:{},style:{}}, body:{classList:{toggle(name,on){if(on)bodyClasses.add(name);else bodyClasses.delete(name);}}}, getElementById:()=>button, addEventListener:(name,handler) => documentEvents[name] = handler };
    const window = { localStorage:{ getItem(key){if(unavailable)throw Error('Storage disabled');return storage.get(key)??null;}, setItem(key,value){if(unavailable)throw Error('Storage disabled');storage.set(key,value);} }, addEventListener:(name,handler) => windowEvents[name] = handler, matchMedia(){throw Error('System theme must not override the site theme');} };
    mountMatchVolumeTheme(document,window);
    return { document,window,button,storage,bodyClasses,windowEvents,documentEvents,click:()=>buttonEvents.click() };
}
test('shared light wins over the old rating-only dark setting and default is light', () => {
    const state = page({'bf-markets-theme':'light',theme:'dark'});
    assert.equal(state.document.documentElement.dataset.theme,'light');
    assert.equal(state.button['aria-pressed'],'false');
    assert.equal(page({theme:'dark'}).document.documentElement.dataset.theme,'light');
});
test('shared dark is reflected in page styling and toggling writes the project key', () => {
    const state = page({'bf-markets-theme':'dark'});
    assert.equal(state.document.documentElement.dataset.theme,'dark');
    assert.equal(state.bodyClasses.has('dark-mode'),true);
    state.click();
    assert.equal(state.storage.get('bf-markets-theme'),'light');
    assert.equal(state.document.documentElement.style.colorScheme,'light');
    state.click();
    assert.equal(state.storage.get('bf-markets-theme'),'dark');
    assert.equal(state.storage.has('theme'),false);
});
test('cross-tab changes, returning to the page, and clearing storage resync the theme', () => {
    const state = page({'bf-markets-theme':'light'});
    state.storage.set('bf-markets-theme','dark');state.windowEvents.storage({key:'bf-markets-theme'});
    assert.equal(state.document.documentElement.dataset.theme,'dark');
    state.storage.set('bf-markets-theme','light');state.windowEvents.pageshow({persisted:true});
    assert.equal(state.document.documentElement.dataset.theme,'light');
    state.storage.set('bf-markets-theme','dark');state.documentEvents.visibilitychange();
    assert.equal(state.document.documentElement.dataset.theme,'dark');
    state.storage.clear();state.windowEvents.storage({key:null});
    assert.equal(state.document.documentElement.dataset.theme,'light');
});
test('theme toggle remains usable when browser storage is disabled', () => {
    const state = page({},true);state.click();
    assert.equal(state.document.documentElement.dataset.theme,'dark');
    state.windowEvents.pageshow({persisted:true});
    assert.equal(state.document.documentElement.dataset.theme,'dark');
});
for (const locale of ['en','ka']) {
    test(`${locale} sets the shared site theme before CSS paints`, () => {
        const source = readFileSync(new URL(`../../resources/views/users/sports/football/volume-rating-${locale}.blade.php`, import.meta.url),'utf8');
        const early = source.match(/<script>([\s\S]*?)<\/script>/)[1];
        for (const theme of ['light','dark',null]) {
            const document = {documentElement:{dataset:{},style:{}}};
            vm.runInNewContext(early,{document,localStorage:{getItem:key=>key==='bf-markets-theme'?theme:'dark'}});
            assert.equal(document.documentElement.dataset.theme,theme==='dark'?'dark':'light');
        }
        assert.ok(source.indexOf(early)<source.indexOf('<style>'));
    });
}
