import test from 'node:test';
import assert from 'node:assert/strict';
import { requestSpec, write, checkoutUrl } from '../../blocks/dashboard/requests.js';
const config = { restRoot:'https://shop.test/?rest_route=/fluent-cart/v2/customer-profile/', nonce:'nonce' };
test('flat profile and query REST root retain readonly email and exclude identity', () => {
 const spec=requestSpec(config,{operation:'profile'},{first_name:'A',last_name:'B',email:'a@example.invalid',customerId:9},'https://shop.test/account');
 assert.equal(new URL(spec.url).searchParams.get('rest_route'),'/fluent-cart/v2/customer-profile/update');
 assert.deepEqual(spec.body,{first_name:'A',last_name:'B',email:'a@example.invalid'});
});
test('writes carry nonce and ambiguous responses cannot be replayed', async () => {
 let options;
 const result=await write(config,{operation:'pause',id:'uuid-123'}, {}, 'https://shop.test/account', async (_,o)=>{options=o;return {ok:true,status:200,json:async()=>{throw Error();}};});
 assert.equal(result.uncertain,true); assert.equal(options.headers['X-WP-Nonce'],'nonce');
 assert.equal(options.redirect,'error'); assert.equal(options.credentials,'same-origin'); assert.equal(options.body,'{}');
});
test('checkout requires exact action/hash and rejects foreign origin',()=>{
 assert.throws(()=>checkoutUrl('https://evil.test/?fluent-cart=early-installment-payment&subscription_hash=x','x','https://shop.test/'));
 assert.equal(checkoutUrl('/?fluent-cart=early-installment-payment&subscription_hash=x','x','https://shop.test/'),'https://shop.test/?fluent-cart=early-installment-payment&subscription_hash=x');
});
test('address fields are complete, type and ownership identities cannot leak',()=>{
 const edit=requestSpec(config,{operation:'address-edit',id:'42',addressType:'shipping'},{country:'GB',email:'a@example.invalid',customerId:99,is_primary:true},'https://shop.test');
 assert.equal(edit.body.id,42);assert.equal(edit.body.type,'shipping');assert.equal(edit.body.address_2,'');assert.equal(edit.body.legal_registration_id,'');assert.equal(edit.body.status,'active');
 assert.equal('customerId' in edit.body,false);assert.equal('is_primary' in edit.body,false);
 assert.deepEqual(requestSpec(config,{operation:'address-primary',id:42,addressType:'billing'},{},'https://shop.test').body,{addressId:42,type:'billing'});
 assert.deepEqual(requestSpec(config,{operation:'address-delete',id:42},{},'https://shop.test').body,{addressId:42});
 for(const context of [{operation:'unknown'},{operation:'address-edit',id:'../1',addressType:'billing'},{operation:'pause',id:'../x'},{operation:'address-create',addressType:'other'}]) assert.throws(()=>requestSpec(config,context,{},'https://shop.test'));
 assert.throws(()=>requestSpec({...config,nonce:''},{operation:'profile'},{},'https://shop.test'));
 assert.throws(()=>requestSpec({...config,restRoot:'https://evil.test/'},{operation:'profile'},{},'https://shop.test'));
});
test('definite validation failures permit correction; network and server failures demand reload',async()=>{
 const context={operation:'profile'};
 const validation=await write(config,context,{},'https://shop.test',async()=>({ok:false,status:422,json:async()=>({email:['Enter an email.'],first_name:['Too long.']})}));
 assert.equal(validation.uncertain,false);assert.equal(validation.message,'Enter an email. Too long.');
 const server=await write(config,context,{},'https://shop.test',async()=>({ok:false,status:500,json:async()=>({message:'Unavailable'})}));
 assert.equal(server.uncertain,true);
 const network=await write(config,context,{},'https://shop.test',async()=>{throw Error('network');});
 assert.equal(network.uncertain,true);
});

test('unclassified profile 422 may follow a partial save and requires reload',async()=>{
 for(const payload of [{message:'WordPress user update failed.'},{first_name:'Unclassified message'}]) {
  const result=await write(config,{operation:'profile'},{},'https://shop.test',async()=>({ok:false,status:422,json:async()=>payload}));
  assert.equal(result.uncertain,true);
 }
 for(const status of [401,403]) {
  const policy=await write(config,{operation:'profile'},{},'https://shop.test',async()=>({ok:false,status,json:async()=>({code:'policy_denied',message:'Denied',data:{status}})}));
  assert.equal(policy.uncertain,false);
 }
});
