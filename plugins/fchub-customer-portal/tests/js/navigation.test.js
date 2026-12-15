import test from 'node:test';
import assert from 'node:assert/strict';
import {clickUrl,ownedUrl,remember,visited,refreshPages,documentHtml} from '../../blocks/dashboard/navigation.js';
const current='https://shop.test/account/orders?fcp_page=1';
const base='https://shop.test/account';
const event={button:0};
const link={href:base+'/profile',target:'',hasAttribute:()=>false};
test('native links retain every exclusion and segment boundary',()=>{
 assert.equal(clickUrl(event,link,base,current),link.href);
 for (const override of [{defaultPrevented:true},{button:1},{ctrlKey:true},{metaKey:true},{shiftKey:true},{altKey:true}]) assert.equal(clickUrl({...event,...override},link,base,current),null);
 for (const href of [base+'-other','https://evil.test/account','javascript:alert(1)',base+'/orders#row']) assert.equal(clickUrl(event,{...link,href},base,current),null);
 assert.equal(clickUrl(event,{...link,target:'_blank'},base,current),null);
 assert.equal(clickUrl(event,{...link,hasAttribute:()=>true},base,current),null);
 assert.throws(()=>ownedUrl('https://user@shop.test/account',base,current));
});
function parser(owned=true) {
 globalThis.DOMParser=class {parseFromString(){return {querySelectorAll:()=>owned?[{getAttribute:()=> 'fchub/customer-portal'}]:[]};}};
}
test('refresh replaces every visited query variant, with at most four fetches and current last',async()=>{
 parser(); visited.clear();
 for(let page=1;page<=10;page++) remember(base+'/orders?fcp_page='+page);
 let active=0,max=0; const calls=[];
 const original=globalThis.fetch;
 globalThis.fetch=async url=>{active++;max=Math.max(max,active);await new Promise(resolve=>setTimeout(resolve,1));active--;return {status:200,url,headers:new Headers({'content-type':'text/html; charset=UTF-8'}),text:async()=>'<html></html>'};};
 try {
  await refreshPages({prefetch:async(url,options)=>calls.push(['prefetch',url,options]),navigate:async(url,options)=>calls.push(['navigate',url,options])},current,()=>assert.fail());
  assert.equal(max,4); assert.equal(calls.length,10);
  assert.deepEqual(calls.at(-1),['navigate',current,{html:'<html></html>',force:true,replace:true}]);
  assert.equal(new Set(calls.map(row=>row[1])).size,10);
 } finally {globalThis.fetch=original;}
});
test('preflight distinguishes stock output from fetch failure',async()=>{
 parser(false);
 const response={status:200,url:base+'/profile',headers:new Headers({'content-type':'text/html'}),text:async()=>'<html></html>'};
 assert.equal((await documentHtml(base+'/profile',current,async()=>response)).owned,false);
 await assert.rejects(documentHtml(base,current,async()=>({...response,status:503})));
 await assert.rejects(documentHtml(base,current,async()=>({...response,url:'https://evil.test/'})));
});
