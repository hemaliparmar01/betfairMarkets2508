import test from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import vm from 'node:vm';

const template = await readFile(new URL('../../resources/views/users/partials/session-access-guard.blade.php',import.meta.url),'utf8');
const script = template.match(/<script>([\s\S]*?)<\/script>/)[1].replaceAll("@json(route('customers.session-status'))", "'/auth/session-status'").replaceAll("@json(route('login'))", "'/login'");
function mount(fetcher, hidden = false) {
    const state = {redirect:null,disconnected:false,hidden};
    const window = {setInterval:callback=>{state.tick=callback;},addEventListener(){},Echo:{disconnect(){state.disconnected=true;}},location:{replace(url){state.redirect=url;}}};
    const document = {get hidden(){return state.hidden;},addEventListener(){}};
    vm.runInNewContext(script,{window,document,fetch:fetcher});
    return state;
}
test('revoked access disconnects live feeds and redirects to login',async()=>{
    for (const status of [401,403,419]) {
        const state=mount(async()=>({status}));
        await state.tick();
        assert.equal(state.redirect,'/login');
        assert.equal(state.disconnected,true);
    }
});
test('network failures and valid sessions do not log customers out',async()=>{
    for (const fetcher of [async()=>({status:200}),async()=>({status:503}),async()=>{throw new Error('offline');}]) {
        const state=mount(fetcher);
        await state.tick();
        assert.equal(state.redirect,null);
    }
});
test('hidden pages and overlapping checks do not send duplicate requests',async()=>{
    let calls=0;
    let finish;
    const state=mount(()=>{calls++;return new Promise(resolve=>{finish=resolve;});},true);
    await state.tick();assert.equal(calls,0);
    state.hidden=false;
    const first=state.tick();await state.tick();assert.equal(calls,1);
    finish({status:200});await first;
});
