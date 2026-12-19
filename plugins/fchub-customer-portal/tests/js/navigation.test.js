import test from 'node:test';
import assert from 'node:assert/strict';
import {clickUrl,ownedUrl,remember,visited,refreshPages,refreshPopstate,documentHtml} from '../../blocks/dashboard/navigation.js';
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
test('refresh replaces only the active URL and clears stale visited entries',async()=>{
 parser(); visited.clear();
 for(let page=1;page<=10;page++) remember(base+'/orders?fcp_page='+page);
 const fetched=[]; const calls=[];
 const original=globalThis.fetch;
 globalThis.fetch=async url=>{fetched.push(url);return {status:200,url,headers:new Headers({'content-type':'text/html; charset=UTF-8'}),text:async()=>'<html></html>'};};
 try {
  const ok=await refreshPages({prefetch:async()=>assert.fail('Unexpected prefetch'),navigate:async(url,options)=>calls.push(['navigate',url,options])},current,()=>assert.fail());
  assert.equal(ok,true);
  assert.deepEqual(fetched,[current]);
  assert.deepEqual(calls,[['navigate',current,{html:'<html></html>',force:true,replace:true}]]);
  assert.deepEqual([...visited],[current]);
 } finally {globalThis.fetch=original;}
});
test('refresh falls back to full navigation when active URL is no longer owned',async()=>{
 parser(false); visited.clear();
 remember(base+'/orders?fcp_page=2');
 const assigned=[]; const calls=[];
 const original=globalThis.fetch;
 globalThis.fetch=async url=>({status:200,url:base+'/login',headers:new Headers({'content-type':'text/html'}),text:async()=>'<html></html>'});
 try {
  const ok=await refreshPages({navigate:async(...args)=>calls.push(args)},current,url=>assigned.push(url));
  assert.equal(ok,false);
  assert.deepEqual(assigned,[base+'/login']);
  assert.deepEqual(calls,[]);
 } finally {globalThis.fetch=original;}
});
test('popstate refetches invalidated history entries after write and skips already-fresh URLs',async()=>{
 parser(); visited.clear();
 const staleUrl=base+'/purchase-history?fcp_search=Contract';
 remember(staleUrl);
 remember(current);
 const fetched=[]; const calls=[];
 const original=globalThis.fetch;
 globalThis.fetch=async url=>{fetched.push(url);return {status:200,url,headers:new Headers({'content-type':'text/html; charset=UTF-8'}),text:async()=>'<html>fresh</html>'};};
 try {
  // Write invalidates all other visited URLs
  await refreshPages({navigate:async(url,options)=>calls.push(['navigate',url,options])},current,()=>assert.fail());
  assert.deepEqual(fetched,[current]);
  // Popstate to already-fresh current URL does not double-fetch
  const skipped=await refreshPopstate({navigate:async(...args)=>calls.push(args)},current+'#section',()=>assert.fail());
  assert.equal(skipped,false);
  assert.equal(fetched.length,1);
  // Popstate to invalidated URL fetches fresh HTML and remembers it
  const refreshed=await refreshPopstate({navigate:async(url,options)=>calls.push(['navigate',url,options])},staleUrl,()=>assert.fail());
  assert.equal(refreshed,true);
  assert.deepEqual(fetched,[current,staleUrl]);
  assert.deepEqual(calls.at(-1),['navigate',staleUrl,{html:'<html>fresh</html>',force:true,replace:true}]);
  assert.equal(visited.has(staleUrl),true);
  // Subsequent popstate to the now-fresh URL skips refetching
  const skippedAgain=await refreshPopstate({navigate:async(...args)=>calls.push(args)},staleUrl,()=>assert.fail());
  assert.equal(skippedAgain,false);
  assert.equal(fetched.length,2);
 } finally {globalThis.fetch=original;}
});
test('popstate ignores stale in-flight responses and redirects when unowned',async()=>{
 visited.clear();
 const firstUrl=base+'/orders?fcp_page=1';
 const secondUrl=base+'/orders?fcp_page=2';
 const resolvers=[];
 const calls=[];
 const assigned=[];
 const original=globalThis.fetch;
 parser(true);
 globalThis.fetch=url=>new Promise(resolve=>resolvers.push([url,resolve]));
 try {
  const first=refreshPopstate({navigate:async(url,options)=>calls.push([url,options])},firstUrl,url=>assigned.push(url));
  const second=refreshPopstate({navigate:async(url,options)=>calls.push([url,options])},secondUrl,url=>assigned.push(url));
  resolvers[1][1]({status:200,url:secondUrl,headers:new Headers({'content-type':'text/html'}),text:async()=>'<html>second</html>'});
  assert.equal(await second,true);
  resolvers[0][1]({status:200,url:firstUrl,headers:new Headers({'content-type':'text/html'}),text:async()=>'<html>first</html>'});
  assert.equal(await first,false);
  assert.deepEqual(calls,[[secondUrl,{html:'<html>second</html>',force:true,replace:true}]]);
  assert.equal(visited.has(secondUrl),true);
  assert.equal(visited.has(firstUrl),false);

  // Unowned popstate destination falls back to full navigation
  parser(false);
  globalThis.fetch=async()=>({status:200,url:base+'/login',headers:new Headers({'content-type':'text/html'}),text:async()=>'<html>login</html>'});
  const unowned=await refreshPopstate({navigate:async()=>assert.fail('Unexpected navigate')},firstUrl,url=>assigned.push(url));
  assert.equal(unowned,false);
  assert.deepEqual(assigned,[base+'/login']);
 } finally {globalThis.fetch=original;}
});
test('preflight distinguishes stock output from fetch failure',async()=>{
 parser(false);
 const response={status:200,url:base+'/profile',headers:new Headers({'content-type':'text/html'}),text:async()=>'<html></html>'};
 assert.equal((await documentHtml(base+'/profile',current,async()=>response)).owned,false);
 await assert.rejects(documentHtml(base,current,async()=>({...response,status:503})));
 await assert.rejects(documentHtml(base,current,async()=>({...response,url:'https://evil.test/'})));
});
