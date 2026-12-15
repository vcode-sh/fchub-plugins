import {test,expect} from '@playwright/test';
import {readFileSync} from 'node:fs';
const fixture = JSON.parse(readFileSync(new URL('./generated/manifest.json',import.meta.url)));
const base = fixture.baseUrl;
const profileForm = page => page.locator('form[data-wp-key="profile::"]');
async function setup(page) {
 const state = {variant:'before',posts:[],errors:[],response:{status:200,body:{message:'Saved'}},failHtml:false,delay:0};
 page.on('pageerror',error=>state.errors.push(error.message));
 await page.route('**/*',async route=>{
  const request=route.request(),url=new URL(request.url());
  if(url.origin!==new URL(base).origin) return route.abort('blockedbyclient');
  if (request.method()==='POST') {
   if (!url.pathname.startsWith('/wp-json/fluent-cart/v2/customer-profile/')) throw Error('Unowned POST '+url);
   if(state.abortPost) return route.abort('failed');
   state.posts.push({url:url.href,body:request.postDataJSON(),headers:request.headers()});
   if(state.delay) await new Promise(resolve=>setTimeout(resolve,state.delay));
   if(state.response.status===200) state.variant='after';
   return route.fulfill({status:state.response.status,contentType:'application/json',body:JSON.stringify(state.response.body)});
  }
  if(fixture.assets[url.pathname]) return route.fulfill({contentType:'text/javascript',body:fixture.assets[url.pathname],headers:{'Access-Control-Allow-Origin':'*'}});
  if(url.pathname.startsWith(new URL(base).pathname)) {
   if(state.failHtml && request.resourceType()!=='document') return route.fulfill({status:503,contentType:'text/plain',body:'Unavailable'});
   const suffix=url.pathname.slice(new URL(base).pathname.length).replace(/\/$/,'');
   let name=suffix==='purchase-history'?'orders':suffix.startsWith('order/')?'detail':suffix==='profile'?'profile':suffix==='subscriptions'?'subscriptions':suffix.startsWith('subscription/')?'subscription':'home';
   if(name==='profile' && url.searchParams.has('fcp_page')) name='profile_query';
   if(name==='orders' && url.searchParams.has('fcp_search')) name='orders_query';
   return route.fulfill({contentType:'text/html',body:fixture.documents[state.variant][name]});
  }
  return route.abort('blockedbyclient');
 });
 return state;
}
async function open(page,path='profile') {
 await page.goto(base+path);
 await expect(page.locator('[data-wp-router-region="fchub-customer-portal"]')).toBeVisible();
 await page.evaluate(async()=>{await import('@wordpress/interactivity');await import('@wordpress/interactivity-router');});
 if(await page.locator('[data-wp-bind--hidden="!context.ready"]').count()) await expect(page.locator('[data-wp-bind--hidden="!context.ready"]').first()).not.toHaveAttribute('hidden');
}
async function editProfile(page,name) {
 const form=profileForm(page);
 await form.evaluate(form=>{form.closest('details').open=true;});
 await form.locator('[name=first_name]').fill(name);
 return form;
}
test('actual Core hydration, router search and history preserve document identity',async({page})=>{
 const state=await setup(page); await open(page,'purchase-history');
 await page.evaluate(()=>window.acceptanceDocument=123);
 const detail=page.locator(`a[href*="/order/${fixture.orderUuid}"]`).first();
 await detail.click(); await expect(page).toHaveURL(new RegExp('/order/'+fixture.orderUuid));
 expect(await page.evaluate(()=>window.acceptanceDocument)).toBe(123);
 await page.goBack(); await expect(page).toHaveURL(/purchase-history/);
 const search=page.locator('[name=fcp_search]'); await search.fill('Contract'); await search.press('Enter');
 await expect(page).toHaveURL(/fcp_search=Contract/); await page.goBack(); await page.goForward();
 await expect(page).toHaveURL(/fcp_search=Contract/);
 expect(state.errors).toEqual([]);
});
test('native profile POST preserves exact body, rejects duplicates and refreshes real server HTML',async({page})=>{
 const state=await setup(page); await open(page); const form=await editProfile(page,'Updated');
 const email=await form.locator('[name=email]').inputValue();
 await page.evaluate(()=>window.acceptanceDocument=document);
 await form.locator('[name=last_name]').fill('Browser'); state.delay=200;
 await form.evaluate(form=>{form.requestSubmit();form.requestSubmit();});
 await expect.poll(()=>state.posts.length).toBe(1);
 await expect(page.locator('.fcp-customer-name')).toHaveText('Updated Browser');
 expect(await page.evaluate(()=>window.acceptanceDocument===document)).toBe(true);
 expect(state.posts).toHaveLength(1);
 expect(state.posts[0].body.email).toBe(email);expect(state.posts[0].body.first_name).toBe('Updated');expect(state.posts[0].body.last_name).toBe('Browser');
 expect(Object.keys(state.posts[0].body).sort()).toEqual(['email','first_name','last_name']);
 const config=JSON.parse(fixture.documents.before.profile.match(/id="wp-script-module-data-@wordpress\/interactivity" type="application\/json">\s*([^<]+)/)[1]);
 expect(state.posts[0].headers['x-wp-nonce']).toBe(config.config['fchub/customer-portal'].nonce);
 expect(state.errors).toEqual([]);
});
test('delayed profile uncertainty preserves two scoped dirty forms and plain reload recovers',async({page})=>{
 const state=await setup(page); await open(page); const form=await editProfile(page,'Retained');
 state.response={status:422,body:{first_name:['Rejected <b>plain</b>']}};
 await form.locator('button[type=submit]').click();
 await expect(form.getByRole('alert').filter({visible:true})).toHaveText('Rejected <b>plain</b>');
 const other=page.locator('form[data-wp-key^="address-edit"][data-wp-key$=":shipping"]').first();
 await other.evaluate(form=>{form.closest('details').open=true;});
 await other.locator('[name=name]').fill('Independent Shipping');
 await other.locator('[name=address_1]').fill('42 Separate Street');
 await other.locator('[name=address_2]').fill('Dirty second line');
 state.response={status:422,body:{message:'Shipping needs its own correction'}};
 await other.locator('button[type=submit]').click();
 await expect(other.getByRole('alert').filter({visible:true})).toHaveText('Shipping needs its own correction');
 await expect(form.getByRole('alert').filter({visible:true})).toHaveText('Rejected <b>plain</b>');
 state.response={status:422,body:{message:'Unknown profile completion'}};state.delay=200;
 await form.locator('button[type=submit]').click();
 await expect(form.locator('a')).toHaveText('Reload this page to continue');
 await expect(form.getByRole('alert').filter({visible:true})).toHaveText('Unknown profile completion');
 await expect(form.locator('[name=first_name]')).toHaveValue('Retained');
 await expect(form.locator('button[type=submit]')).toBeDisabled();
 await expect(form.locator('fieldset')).toHaveAttribute('disabled');
 await expect(form.locator('[name=first_name]')).toBeDisabled();
 await expect(form).toHaveAttribute('aria-busy','false');
 await expect(other.locator('[name=name]')).toHaveValue('Independent Shipping');
 await expect(other.locator('[name=address_1]')).toHaveValue('42 Separate Street');
 await expect(other.locator('[name=address_2]')).toHaveValue('Dirty second line');
 await expect(other.getByRole('alert').filter({visible:true})).toHaveText('Shipping needs its own correction');
 await expect(other.locator('button[type=submit]')).toBeEnabled();
 await expect(other.locator('fieldset')).not.toHaveAttribute('disabled');
 await expect(other.locator('[name=name]')).toBeEnabled();
 await expect(other.locator('a')).not.toBeVisible();
 await expect(other).toHaveAttribute('aria-busy','false');
 await form.evaluate(form=>form.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true})));
 expect(state.posts).toHaveLength(3);
 await Promise.all([page.waitForEvent('load'),form.locator('a').click()]);
 await form.evaluate(form=>{form.closest('details').open=true;});
 await expect(form.locator('[name=first_name]')).toHaveValue('Contract');
 await expect(form.locator('button[type=submit]')).toBeEnabled();
 await expect(form.locator('a')).not.toBeVisible();
 expect(state.posts).toHaveLength(3);expect(state.errors).toEqual([]);
});
test('confirmed write followed by failed HTML refresh retains values and requires reload',async({page})=>{
 const state=await setup(page); await open(page); const form=await editProfile(page,'Retained'); state.failHtml=true;
 await form.locator('button[type=submit]').click();
 await expect(form.getByRole('alert').filter({visible:true})).toContainText('changes were saved');
 await expect(form.locator('[name=first_name]')).toHaveValue('Retained');
 await expect(form.locator('button[type=submit]')).toBeDisabled();expect(state.posts).toHaveLength(1);
});
test('native country datalist ignores stale lookup and applies safe required labels',async({page})=>{
 const state=await setup(page);
 await page.route('**/checkout/get-country-info?*',async route=>{
  const country=new URL(route.request().url()).searchParams.get('country_code');
  if(country==='US') await new Promise(resolve=>setTimeout(resolve,180));
  await route.fulfill({contentType:'application/json',body:JSON.stringify({country_code:country,states:[{value:country==='US'?'CA':'ON',name:'Native suggestion'}],address_locale:{state:{required:true,label:country==='US'?'Old label':'Province <b>literal</b>'},name:{hidden:true,required:false,label:'Contact'}}})});
 });
 await open(page);const form=page.locator('form[data-wp-key^="address-edit"]').first();
 await form.evaluate(form=>{form.closest('details').open=true;});
 const input=form.locator('[name=state]');await input.fill('Preserved free text');
 await form.locator('[name=country]').dispatchEvent('change');await expect(input).toHaveValue('Preserved free text');
 await form.locator('[name=country]').selectOption('US');await expect(input).toHaveValue('');
 await form.locator('[name=country]').selectOption('CA');
 await expect(form.locator('[data-fcp-label=state]')).toHaveText('Province <b>literal</b>');
 await expect(input).toHaveAttribute('required');
 await expect(form.locator('datalist option')).toHaveAttribute('value','ON');
 await page.waitForTimeout(220);await expect(form.locator('datalist option')).toHaveAttribute('value','ON');
 await expect(form.locator('[name=name]')).toHaveAttribute('required');
 await expect(form.locator('[data-fcp-field=name]')).toBeVisible();
 await input.fill('Unknown valid region'); await expect(input).toHaveValue('Unknown valid region');
 expect(state.errors).toEqual([]);
});
test('address create/edit/primary/delete send complete literal payloads with exact owned identities',async({page})=>{
 const state=await setup(page);
 await page.route('**/checkout/get-country-info?*',route=>route.fulfill({contentType:'application/json',body:JSON.stringify({country_code:'GB',states:[],address_locale:{}})}));
 await open(page);state.response={status:422,body:{message:'Synthetic rejection'}};
 for(const type of ['billing','shipping']) {
  for(const operation of ['address-create','address-edit']) {
   const form=page.locator(`form[data-wp-key^="${operation}:"][data-wp-key$=":${type}"]`).first();
   const context=JSON.parse(await form.getAttribute('data-wp-context'));
   expect(context.operation).toBe(operation);expect(context.addressType).toBe(type);
   const editing=operation==='address-edit';
   const expected={label:type==='billing'?'Bill Fixture':'Ship Fixture',name:type==='billing'?'Billing Contact':'Shipping Contact',
    address_1:type==='billing'?'12 Billing Street':'34 Shipping Road',address_2:'',city:type==='billing'?'Billing City':'Shipping City',
    state:type==='billing'?'Billing Region':'Shipping Region',postcode:type==='billing'?'SW1A 1AA':'EH1 1AA',country:'GB',
    phone:type==='billing'?'+442011111111':'',email:type+'@example.invalid',
    company_name:editing?'Browser Fixture Ltd':'',vat_number:editing?'GB901234567':'',legal_registration_id:editing?'BROWSER-42':'',type,status:'active'};
   if(editing) expected.id=Number(context.id);
   await form.evaluate(form=>{form.closest('details').open=true;});
   for(const key of ['label','name','address_1','address_2','city','postcode','phone','email']) await form.locator(`[name=${key}]`).fill(expected[key]);
   await form.locator('[name=country]').selectOption('GB');
   await expect(form.locator('button[type=submit]')).toBeEnabled();
   await form.locator('[name=state]').fill(expected.state);
   await form.locator('button[type=submit]').click();
   await expect(form.getByRole('alert').filter({visible:true})).toHaveText('Synthetic rejection');
   expect(state.posts.at(-1).body).toEqual(expected);
   expect(new URL(state.posts.at(-1).url).pathname).toBe('/wp-json/fluent-cart/v2/customer-profile/'+(editing?'edit-address':'create-address'));
  }
 }
 expect(state.posts).toHaveLength(4);
 const primary=page.locator('form[data-wp-key^="address-primary:"]').first();
 const primaryContext=JSON.parse(await primary.getAttribute('data-wp-context'));
 await primary.locator('button').click();await expect.poll(()=>state.posts.length).toBe(5);
 expect(state.posts[4].body).toEqual({addressId:Number(primaryContext.id),type:primaryContext.addressType});
 expect(new URL(state.posts[4].url).pathname).toBe('/wp-json/fluent-cart/v2/customer-profile/make-primary-address');
 const deletion=page.locator('form[data-wp-key^="address-delete:"]').first();
 const deleteContext=JSON.parse(await deletion.getAttribute('data-wp-context'));
 expect(deleteContext.id).toBe(primaryContext.id);
 page.once('dialog',dialog=>dialog.dismiss());await deletion.locator('button').click();expect(state.posts).toHaveLength(5);
 page.once('dialog',dialog=>dialog.accept());await deletion.locator('button').click();await expect.poll(()=>state.posts.length).toBe(6);
 expect(state.posts[5].body).toEqual({addressId:Number(deleteContext.id)});
 expect(new URL(state.posts[5].url).pathname).toBe('/wp-json/fluent-cart/v2/customer-profile/delete-address');
 expect(state.errors).toEqual([]);
});
test('subscription server flags, action refresh and cancel confirmation use actual store',async({page})=>{
 const state=await setup(page);await open(page,'subscriptions');
 await page.evaluate(()=>window.acceptanceDocument=document);
 await page.locator(`a[href="${base}subscription/${fixture.subscriptionUuid}"]`).click();
 await expect(page.getByRole('button',{name:'Resume subscription'})).toHaveCount(0);
 await page.getByRole('button',{name:'Pause subscription'}).click();
 await expect(page.getByRole('button',{name:'Resume subscription'})).toBeVisible();
 expect(state.posts[0].url).toContain(`/subscriptions/${fixture.subscriptionUuid}/pause`);expect(state.posts[0].body).toEqual({});
 await page.goBack();await expect(page).toHaveURL(base+'subscriptions');
 await expect(page.locator('.fcp-view .fcp-status')).toHaveText('Paused');
 await page.goForward();await expect(page).toHaveURL(base+'subscription/'+fixture.subscriptionUuid);
 await expect(page.locator('.fcp-view > .fcp-status')).toHaveText('Paused');
 await expect(page.getByRole('button',{name:'Resume subscription'})).toBeVisible();
 expect(await page.evaluate(()=>window.acceptanceDocument===document)).toBe(true);
 await page.getByRole('button',{name:'Resume subscription'}).click();await expect.poll(()=>state.posts.length).toBe(2);
 expect(state.posts[1].url).toContain('/resume');
 state.variant='cancel';await page.reload();await expect(page.getByRole('button',{name:'Cancel auto-renewal'})).toBeVisible();
 page.once('dialog',dialog=>dialog.dismiss());await page.getByRole('button',{name:'Cancel auto-renewal'}).click();expect(state.posts).toHaveLength(2);
 state.response={status:422,body:{message:'Cannot cancel'}};page.once('dialog',dialog=>dialog.accept());await page.getByRole('button',{name:'Cancel auto-renewal'}).click();
 await expect(page.getByRole('alert').filter({visible:true})).toHaveText('Cannot cancel');expect(state.posts[2].url).toContain('/cancel-auto-renew');expect(state.errors).toEqual([]);
});
test('early payment rejects unsafe URL and performs intercepted same-origin plain handoff',async({page})=>{
 const state=await setup(page);await open(page,'subscription/'+fixture.subscriptionUuid);
 state.response={status:200,body:{message:'Ready',checkout_url:'https://unowned.invalid/?fluent-cart=early-installment-payment&subscription_hash='+fixture.subscriptionUuid}};
 await page.getByRole('button',{name:'Pay early'}).click();await expect(page.getByRole('alert').filter({visible:true})).toHaveText('Invalid account URL.');
 await expect(page.getByRole('button',{name:'Pay early'})).toBeDisabled();
 state.variant='before';await page.reload();
 const checkout=new URL(base);checkout.pathname='/';checkout.search=new URLSearchParams({'fluent-cart':'early-installment-payment',subscription_hash:fixture.subscriptionUuid}).toString();
 let handoffs=0;await page.route(url=>url.searchParams.get('fluent-cart')==='early-installment-payment',route=>{handoffs++;return route.fulfill({contentType:'text/html',body:'<title>Intercepted handoff</title>Never reached cart handler'});});
 state.response={status:200,body:{message:'Ready',checkout_url:checkout.href}};
 await page.getByRole('button',{name:'Pay early'}).click();await expect(page).toHaveTitle('Intercepted handoff');expect(handoffs).toBe(1);expect(state.errors).toEqual([]);
});
test('visited query documents become fresh after write including Back and Forward',async({page})=>{
 const state=await setup(page);await open(page,'profile?fcp_page=2');
 await page.evaluate(()=>window.acceptanceDocument=321);
 await page.locator('a[data-wp-on--click="actions.navigate"][href*="purchase-history"]').first().click();
 await page.locator('[name=fcp_search]').fill('Contract');await page.locator('[name=fcp_search]').press('Enter');await expect(page).toHaveURL(/fcp_search/);
 await page.locator('a[data-wp-on--click="actions.navigate"][href$="/profile"]').first().click();
 const form=await editProfile(page,'Updated');await form.locator('[name=last_name]').fill('Browser');await form.locator('button[type=submit]').click();
 await expect(page.locator('.fcp-customer-name')).toHaveText('Updated Browser');
 await page.goBack();await expect(page).toHaveURL(/fcp_search/);await expect(page.locator('.fcp-dashboard')).toContainText('Updated');
 await page.goBack();await page.goBack();await expect(page).toHaveURL(/fcp_page=2/);await expect(page.locator('[name=last_name]')).toHaveValue('Browser');
 await page.goForward();expect(await page.evaluate(()=>window.acceptanceDocument)).toBe(321);expect(state.errors).toEqual([]);
});
test('modified links and native stock/custom/download/fragment exits retain browser defaults',async({page})=>{
 const state=await setup(page);await open(page,'purchase-history');
 const results=await page.evaluate(async()=>{
  const link=document.querySelector('a[data-wp-on--click="actions.navigate"][href*="/order/"]');
  const original=link.href,results=[];
  for(const modifiers of [{ctrlKey:true},{metaKey:true},{shiftKey:true},{altKey:true},{button:1}]) {
   let prevented;
   const listener=event=>{prevented=event.defaultPrevented;event.preventDefault();};
   document.addEventListener('click',listener,{once:true});
   link.dispatchEvent(new MouseEvent('click',{bubbles:true,cancelable:true,button:0,...modifiers}));results.push(prevented);
  }
  for(const attributes of [{target:'_blank'},{download:'fixture.txt'},{href:original+'#fragment'}]) {
   for(const [key,value] of Object.entries(attributes))link.setAttribute(key,value);
   let prevented;document.addEventListener('click',event=>{prevented=event.defaultPrevented;event.preventDefault();},{once:true});
   link.dispatchEvent(new MouseEvent('click',{bubbles:true,cancelable:true,button:0}));results.push(prevented);
   link.removeAttribute('target');link.removeAttribute('download');link.href=original;
  }
  return results;
 });
 expect(results).toEqual(Array(8).fill(false));
 await page.goto(base+'subscription/'+fixture.subscriptionUuid);await expect(page.getByRole('link',{name:'Manage subscription'})).not.toHaveAttribute('data-wp-on--click');
 await expect(page.locator('a[href*="logout"]').first()).not.toHaveAttribute('data-wp-on--click');
 await expect(page.getByRole('link',{name:'Browser extension'})).not.toHaveAttribute('data-wp-on--click');
 await page.goto(base+'order/'+fixture.orderUuid);await expect(page.getByRole('link',{name:'Receipt'})).not.toHaveAttribute('data-wp-on--click');
 await page.goto(base);await expect(page.getByRole('link',{name:'Native fragment'})).not.toHaveAttribute('data-wp-on--click');
 await expect(page.getByRole('link',{name:'Saved external child'})).not.toHaveAttribute('data-wp-on--click');
 expect(state.errors).toEqual([]);
});
test('network uncertainty preserves entered values and does not replay; other forms remain usable',async({page})=>{
 const state=await setup(page);await open(page);const form=await editProfile(page,'Network retained');state.abortPost=true;
 await form.locator('button[type=submit]').click();await expect(form.getByRole('alert').filter({visible:true})).toContainText('could not be confirmed');
 await expect(form.locator('[name=first_name]')).toHaveValue('Network retained');await expect(form.locator('button[type=submit]')).toBeDisabled();
 const other=page.locator('form[data-wp-key^="address-create"]').first();await other.evaluate(form=>{form.closest('details').open=true;});
 await expect(other.locator('button[type=submit]')).toBeEnabled();expect(state.errors).toEqual([]);
});
test('open native address form fits a narrow container without page overflow',async({page})=>{
 await setup(page);await page.setViewportSize({width:390,height:844});await open(page);
 await page.locator('.fcp-dashboard').evaluate(root=>{root.style.width='320px';root.style.maxWidth='100%';});
 const form=page.locator('form[data-wp-key^="address-edit"]').first();
 await form.evaluate(form=>{form.closest('details').open=true;});
 await form.locator('[name=state]').focus();await expect(form.locator('[name=state]')).toBeFocused();
 const sizes=await form.evaluate(form=>({page:document.documentElement.scrollWidth,viewport:innerWidth,form:form.getBoundingClientRect().width,
  overflowing:[...form.querySelectorAll('input:not([type=hidden]),select,fieldset')].filter(element=>element.getBoundingClientRect().right>form.getBoundingClientRect().right+1).map(element=>element.tagName+':'+element.getAttribute('name'))}));
 expect(sizes.page).toBeLessThanOrEqual(sizes.viewport);expect(sizes.form).toBeLessThanOrEqual(320);expect(sizes.overflowing).toEqual([]);
});
