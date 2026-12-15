import test from 'node:test';
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';

const boundary={context:{},ref:null,config:{nonce:'nonce',restRoot:'https://shop.test/api/customer-profile/',baseUrl:'https://shop.test/account',countryInfoUrl:'https://shop.test/api/country'}};
globalThis.__portalBoundary=boundary;
const hooks=registerHooks({
 resolve(specifier,context,next){
  if(specifier==='@wordpress/interactivity' || specifier==='@wordpress/interactivity-router') return {url:'portal-mock:'+specifier,shortCircuit:true};
  return next(specifier,context);
 },
 load(url,context,next){
  if(url==='portal-mock:@wordpress/interactivity') return {format:'module',shortCircuit:true,source:`
   const boundary=globalThis.__portalBoundary;
   async function run(generator){let value;for(;;){const step=generator.next(value);if(step.done)return step.value;try{value=await step.value;}catch(error){const failure=generator.throw(error);if(failure.done)return failure.value;value=await failure.value;}}}
   export function store(namespace,definition){boundary.definition=definition;const actions={};for(const [key,value] of Object.entries(definition.actions)){actions[key]=value.constructor.name==='GeneratorFunction'?(...args)=>run(value(...args)):value;}return {actions};}
   export const getContext=()=>boundary.context;
   export const getElement=()=>({ref:boundary.ref});
   export const getConfig=()=>boundary.config;
   export const withSyncEvent=fn=>fn;
  `};
  if(url==='portal-mock:@wordpress/interactivity-router') return {format:'module',shortCircuit:true,source:`export const actions={navigate:async(...args)=>globalThis.__portalBoundary.routerCalls.push(['navigate',...args]),prefetch:async(...args)=>globalThis.__portalBoundary.routerCalls.push(['prefetch',...args])};`};
  return next(url,context);
 }
});
await import('../../blocks/dashboard/view.js');
hooks.deregister();
const actions=boundary.definition.actions;
function setup(operation='profile'){
 boundary.context={operation,id:'uuid-123',busy:false,lookupBusy:false,mustReload:false,error:'',success:'',confirmation:'Confirm this change?',country:'GB'};
 boundary.routerCalls=[];
 boundary.ref={values:{first_name:'Entered',email:'fixture@example.invalid'}};
 globalThis.FormData=class {constructor(form){this.form=form;}*[Symbol.iterator](){yield* Object.entries(this.form.values);}};
 globalThis.window={location:{href:'https://shop.test/account/profile',assign:()=>assert.fail('Unexpected full navigation')},confirm:()=>true};
 return {preventDefault(){this.prevented=true;}};
}
test('declined destructive confirmation sends zero requests and never becomes busy',()=>{
 const event=setup('cancel-auto-renew'); window.confirm=()=>false;
 globalThis.fetch=()=>assert.fail('No request after declining');
 actions.submit(event);
 assert.equal(event.prevented,true);assert.equal(boundary.context.busy,false);
});
test('duplicate writes are blocked and definite rejection preserves form values',async()=>{
 const event=setup();let resolve;let calls=0;
 globalThis.fetch=()=>{calls++;return new Promise(done=>{resolve=done;});};
 const first=actions.submit(event);
 assert.equal(boundary.context.busy,true);
 actions.submit(setupEvent()); assert.equal(calls,1);
 resolve({ok:false,status:422,json:async()=>({first_name:['Name is too long.']})});await first;
 assert.equal(boundary.context.busy,false);assert.equal(boundary.context.error,'Name is too long.');
 assert.equal(boundary.context.mustReload,false);assert.equal(boundary.ref.values.first_name,'Entered');
 boundary.ref.values.first_name='Corrected';
 globalThis.fetch=async()=>{calls++;return {ok:false,status:422,json:async()=>({first_name:['Another correctable validation error.']})};};
 await actions.submit(setupEvent());assert.equal(calls,2);assert.equal(boundary.context.mustReload,false);
 assert.equal(boundary.ref.values.first_name,'Corrected');
 function setupEvent(){return {preventDefault(){}};}
});
test('ambiguous POST disables replay',async()=>{
 const event=setup();let calls=0;
 globalThis.fetch=async()=>{calls++;throw Error('connection lost');};
 await actions.submit(event);await actions.submit(event);
 assert.equal(boundary.context.mustReload,true);assert.equal(calls,1);
});
test('confirmed save with failed document refresh blocks replay with accurate status',async()=>{
 const event=setup();let calls=0;
 globalThis.fetch=async()=>{calls++;if(calls===1)return {ok:true,status:200,json:async()=>({message:'Profile updated successfully'})};throw Error('offline');};
 await actions.submit(event);
 assert.equal(boundary.context.success,'Profile updated successfully');assert.equal(boundary.context.mustReload,true);
 assert.match(boundary.context.error,/were saved/);assert.equal(boundary.context.busy,false);
});
test('country changes discard stale lookup responses and retain free text when unchanged',async()=>{
 const event=setup();const state={value:'Existing free text'};const form={elements:{namedItem:()=>state},querySelectorAll:()=>[]};
 boundary.ref={value:'GB',form};actions.countryChange(event);assert.equal(state.value,'Existing free text');
 const pending=[];globalThis.fetch=()=>new Promise(resolve=>pending.push(resolve));
 boundary.ref.value='US';const first=actions.countryChange(event);assert.equal(state.value,'');
 boundary.ref.value='CA';const second=actions.countryChange(event);
 pending[1]({ok:true,json:async()=>({country_code:'CA',states:[{value:'ON',name:'Ontario'}],address_locale:{state:{required:true}}})});await second;
 pending[0]({ok:true,json:async()=>({country_code:'US',states:[{value:'NY',name:'New York'}]})});await first;
 assert.equal(boundary.context.states[0].value,'ON');assert.equal(boundary.context.lookupBusy,false);assert.equal(boundary.context.stateRequired,true);
});
test('early payment validates action/hash then uses full navigation without refreshing documents',async()=>{
 const event=setup('initiate-early-payment');let destination;let calls=0;
 window.location.assign=url=>{destination=url;};
 globalThis.fetch=async()=>{calls++;return {ok:true,status:200,json:async()=>({message:'Early payment URL generated.',checkout_url:'https://shop.test/?fluent-cart=early-installment-payment&subscription_hash=uuid-123'})};};
 await actions.submit(event);
 assert.equal(calls,1);assert.equal(destination,'https://shop.test/?fluent-cart=early-installment-payment&subscription_hash=uuid-123');
 assert.equal(boundary.routerCalls.length,0);
});
test('pending forms retain separate captured errors and values',async()=>{
 const event=setup();const firstContext=boundary.context;const firstForm=boundary.ref;
 let finish;globalThis.fetch=()=>new Promise(resolve=>{finish=resolve;});
 const pending=actions.submit(event);
 setup();boundary.context.error='Another form needs correction.';boundary.ref.values.first_name='Second form';
 finish({ok:false,status:422,json:async()=>({message:'First form rejected.'})});await pending;
 assert.equal(firstContext.error,'First form rejected.');assert.equal(firstForm.values.first_name,'Entered');
 assert.equal(boundary.context.error,'Another form needs correction.');assert.equal(boundary.ref.values.first_name,'Second form');
});
test('country metadata updates real field controls without hiding mandatory postcode',async()=>{
 const event=setup();const options=[];
 const state={value:'Old',list:{replaceChildren(...nodes){options.push(...nodes);}}};const postcode={required:true};
 const label={textContent:'Postal code',getAttribute:()=> 'Postal code'};
 const wrapper={hidden:false,getAttribute:key=>key==='data-fcp-field'?'postcode':'true',querySelector:()=>label};
 const form={ownerDocument:{createElement:()=>({})},elements:{namedItem:key=>key==='state'?state:postcode},querySelectorAll:()=>[wrapper]};
 boundary.ref={value:'US',form};
 globalThis.fetch=async()=>({ok:true,json:async()=>({country_code:'US',states:[{value:'NY',name:'New York'}],address_locale:{postcode:{label:'ZIP',hidden:true,required:false}}})});
 await actions.countryChange(event);
 assert.equal(postcode.required,true);assert.equal(wrapper.hidden,false);assert.equal(label.textContent,'ZIP');
 assert.deepEqual(options,[{value:'NY',label:'New York'}]);
});

test('changing country clears previous suggestions even when the lookup fails',async()=>{
 const event=setup();const options=[{value:'OLD',label:'Previous country'}];
 const state={value:'Old state',list:{replaceChildren(...nodes){options.splice(0,options.length,...nodes);}}};
 const form={elements:{namedItem:()=>state},querySelectorAll:()=>[]};
 boundary.ref={value:'US',form};
 globalThis.fetch=async()=>{throw Error('Country lookup offline.');};
 await actions.countryChange(event);
 assert.equal(state.value,'');assert.deepEqual(options,[]);
 assert.equal(boundary.context.lookupBusy,false);assert.notEqual(boundary.context.lookupError,'');
});

test('unclassified profile 422 locks replay and exposes the plain reload state',async()=>{
 const event=setup();let calls=0;
 globalThis.fetch=async()=>{calls++;return {ok:false,status:422,json:async()=>({message:'WordPress user update failed.'})};};
 await actions.submit(event);await actions.submit(event);
 assert.equal(boundary.context.mustReload,true);assert.equal(boundary.context.busy,false);
 assert.equal(boundary.definition.state.formLocked,true);assert.equal(boundary.definition.state.actionDisabled,true);
 assert.equal(boundary.context.error,'WordPress user update failed.');assert.equal(boundary.ref.values.first_name,'Entered');assert.equal(calls,1);
});
