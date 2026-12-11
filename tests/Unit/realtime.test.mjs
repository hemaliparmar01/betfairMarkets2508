import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

test('main page, standalone monitor and popup runtime reuse one authenticated Echo client and reconnect after Back', () => {
    const source=readFileSync(new URL('../../resources/users/js/realtime.js',import.meta.url),'utf8')
        .replace(/^import .*;\n/gm,'').replace('export function getRealtime','function getRealtime').replaceAll('import.meta.env.','env.');
    const handlers={};let instances=0,disconnected=0,connected=0;
    class Echo {
        constructor(options){ instances++;this.options=options; }
        disconnect(){disconnected++;}
        connect(){connected++;}
    }
    const context=vm.createContext({Echo,Pusher:{},env:{VITE_REVERB_APP_KEY:'test',VITE_REVERB_SCHEME:'https'},
        document:{querySelector:selector=>({content:selector.includes('batch')?'/broadcasting/auth/batch':'csrf'})},
        createBroadcastAuthBatch:options=>options,
        window:{addEventListener:(name,handler)=>{(handlers[name]??=[]).push(handler);}}});
    vm.runInContext(source,context);
    const first=context.getRealtime();
    assert.equal(context.getRealtime(),first);
    assert.equal(context.getRealtime(),first);
    assert.equal(instances,1);
    assert.equal(first.options.channelAuthorization.customHandler.endpoint,'/broadcasting/auth/batch');
    handlers.pagehide.forEach(fn=>fn());
    handlers.pageshow.forEach(fn=>fn({persisted:true}));
    assert.equal(disconnected,1);assert.equal(connected,1);
});
