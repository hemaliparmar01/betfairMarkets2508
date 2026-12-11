import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

test('screen viewer preserves the exact image and alt, traps Tab, closes with Escape, and restores focus', () => {
 const handlers={};
 const classes=()=>{const values=new Set();return {add:v=>values.add(v),remove:v=>values.delete(v),contains:v=>values.has(v)};};
 let returned=0,closeFocused=0;
 const main={inert:false};
 const image={src:'',alt:'',removeAttribute(name){delete this[name];}};
 const closeButton={focus(){closeFocused++;},contains:target=>target===closeButton};
 const entry={id:'analysis-2026-12-10',open:false,classList:classes()};entry.classList.add('analysis-entry');
 const figure={dataset:{screenshot:'/img/market-vectors/2026-12-10/screen2.png',screen:'2'},
   querySelector:()=>({alt:'Pre-match screenshot 2'}),closest:selector=>selector==='.analysis-entry'?entry:figure,focus(){returned++;}};
 const modal={dataset:{},classList:classes(),setAttribute(name,value){this[name]=value;},querySelector:selector=>selector==='img'?image:closeButton};
 const doc={activeElement:figure,body:{classList:classes()},getElementById:id=>id==='modal'?modal:id===entry.id?entry:null,
   querySelector:()=>main,addEventListener:(name,fn)=>handlers[name]=fn,documentElement:{scrollTop:0,clientHeight:100,scrollHeight:1000}};
 const win={location:{origin:'https://example.test',hash:'#analysis-2026-12-10'},dataLayer:[],addEventListener:(name,fn)=>handlers[name]=fn};
 const source=readFileSync(new URL('../../resources/users/js/marketVectorsGuide.js',import.meta.url),'utf8').replace('export function','function').replace('mountMarketVectorsGuide();','globalThis.viewer=mountMarketVectorsGuide(document,window);');
 const context=vm.createContext({document:doc,window:win,URL,Set});vm.runInContext(source,context);
 assert.equal(entry.open,true);
 context.viewer.open(figure);
 assert.equal(image.src,'https://example.test/img/market-vectors/2026-12-10/screen2.png');
 assert.equal(image.alt,'Pre-match screenshot 2');assert.equal(main.inert,true);assert.equal(modal['aria-hidden'],'false');
 assert.equal(win.dataLayer[0].event,'screenshot_view');assert.equal(win.dataLayer[0].analysis_date,'2026-12-10');
 let prevented=0;handlers.keydown({key:'Tab',preventDefault(){prevented++;}});
 assert.equal(prevented,1);assert.equal(closeFocused,2);
 handlers.keydown({key:'Escape',preventDefault(){}});
 assert.equal(main.inert,false);assert.equal(modal['aria-hidden'],'true');assert.equal(returned,1);
 doc.documentElement.scrollTop=900;context.viewer.measureScroll();context.viewer.measureScroll();
 assert.deepEqual(Array.from(win.dataLayer.filter(item=>item.event==='scroll_depth'),item=>item.percent),[25,50,75,100]);
});
