import test from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import vm from 'node:vm';
const template=await readFile(new URL('../../resources/views/admin/components/bulk-delete.blade.php',import.meta.url),'utf8');
const script=template.match(/<script>([\s\S]*?)<\/script>/)[1];
function mount() {
 const listeners={};
 const checkbox=(form,all=false)=>({checked:false,indeterminate:false,form,getAttribute:key=>key==='form'?form:null,hasAttribute:key=>all&&key==='data-bulk-all',matches:()=>true});
 const rows=[checkbox('customers'),checkbox('customers'),checkbox('messages')];
 const all=[checkbox('customers',true),checkbox('messages',true)];
 const counts=[{dataset:{selectionCount:'customers'},textContent:'0'},{dataset:{selectionCount:'messages'},textContent:'0'}];
 const state={rows,all,counts,listeners,confirmed:true,confirmations:0};
 const document={addEventListener:(type,callback)=>{listeners[type]=callback;},querySelectorAll:selector=>selector==='[data-bulk-checkbox]'?rows:selector==='[data-bulk-all]'?all:counts};
 class FormData {constructor(form){this.form=form;}getAll(){return rows.filter(row=>row.form===this.form.id&&row.checked);}}
 const window={confirm:()=>{state.confirmations++;return state.confirmed;}};
 vm.runInNewContext(script,{document,window,FormData});
 return state;
}
test('select-all affects only the current table and counts selected records',()=>{
 const state=mount();state.all[0].checked=true;state.listeners.change({target:state.all[0]});
 assert.deepEqual(state.rows.map(row=>row.checked),[true,true,false]);
 assert.equal(state.counts[0].textContent,'2');
 assert.equal(state.counts[1].textContent,'0');
 state.rows[0].checked=false;state.listeners.change({target:state.rows[0]});
 assert.equal(state.all[0].indeterminate,true);
 assert.equal(state.counts[0].textContent,'1');
});
test('empty selection and cancelling confirmation never submit a deletion',()=>{
 const state=mount();let prevented=0;
 const event={target:{id:'customers',dataset:{confirm:'Confirm deletion'},matches:()=>true},preventDefault(){prevented++;}};
 state.listeners.submit(event);assert.equal(prevented,1);assert.equal(state.confirmations,0);
 state.rows[0].checked=true;state.confirmed=false;state.listeners.submit(event);assert.equal(prevented,2);
 state.confirmed=true;state.listeners.submit(event);assert.equal(prevented,2);
});
