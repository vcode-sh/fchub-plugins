/** @typedef {'profile'|'address-create'|'address-edit'|'address-primary'|'address-delete'|'cancel-auto-renew'|'pause'|'resume'|'initiate-early-payment'} Operation */
/** @type {Readonly<Record<Operation,string>>} */
const endpoints = Object.freeze({profile:'update','address-create':'create-address','address-edit':'edit-address','address-primary':'make-primary-address','address-delete':'delete-address','cancel-auto-renew':'cancel-auto-renew',pause:'pause',resume:'resume','initiate-early-payment':'initiate-early-payment'});
const addressFields = ['label','name','address_1','address_2','city','state','postcode','country','phone','email','company_name','vat_number','legal_registration_id'];
const subscriptionOperations = new Set(['cancel-auto-renew','pause','resume','initiate-early-payment']);

export function sameOriginUrl(value, current) {
 const url = new URL(value, current);
 if (!['http:','https:'].includes(url.protocol) || url.username || url.password || url.origin !== new URL(current).origin) throw new Error('Invalid account URL.');
 return url;
}

export function endpointUrl(root, suffix, current) {
 const url = sameOriginUrl(root,current);
 if (url.searchParams.has('rest_route')) {
  url.searchParams.set('rest_route',url.searchParams.get('rest_route').replace(/\/$/,'')+'/'+suffix);
 } else url.pathname = url.pathname.replace(/\/$/,'')+'/'+suffix;
 return url.href;
}

export function requestSpec(config, context, values, current) {
 const {operation,id,addressType} = context;
 if (!Object.hasOwn(endpoints,operation) || typeof config.nonce !== 'string' || !config.nonce.trim()) throw new Error('Invalid account request. Reload this page.');
 let body = {};
 let suffix = endpoints[operation];
 if (subscriptionOperations.has(operation)) {
  if (!/^[a-zA-Z0-9-]+$/.test(id || '')) throw new Error('Invalid subscription.');
  suffix = `subscriptions/${encodeURIComponent(id)}/${suffix}`;
 } else if (operation === 'profile') {
  body = Object.fromEntries(['first_name','last_name','email'].map(key=>[key,String(values[key] ?? '')]));
 } else {
  if (operation !== 'address-delete' && !['billing','shipping'].includes(addressType)) throw new Error('Invalid address type.');
  if (operation !== 'address-create' && (!/^[1-9]\d*$/.test(String(id)) || !Number.isSafeInteger(Number(id)))) throw new Error('Invalid address.');
  if (['address-create','address-edit'].includes(operation)) {
   body = Object.fromEntries(addressFields.map(key=>[key,String(values[key] ?? '')]));
   Object.assign(body,{type:addressType,status:'active'});
   if (operation === 'address-edit') body.id = Number(id);
  } else {
   body.addressId = Number(id);
   if (operation === 'address-primary') body.type = addressType;
  }
 }
 return {url:endpointUrl(config.restRoot,suffix,current),body};
}

export function errorMessage(payload) {
 const messages = [];
 if (typeof payload?.message === 'string') messages.push(payload.message);
 for (const [field,value] of Object.entries(payload?.errors || payload || {})) {
  if (field === 'message' || field === 'code' || field === 'data') continue;
  if (typeof value === 'string') messages.push(value);
  else if (Array.isArray(value)) messages.push(...value.filter(item=>typeof item === 'string'));
 }
 return messages.join(' ') || 'The request could not be completed.';
}

// Core can return a generic 422 after saving the customer but failing the WP-user write.
function profileValidation(payload) {
 const fields = Object.entries(payload?.errors || payload || {});
 return fields.length > 0 && fields.every(([key,value]) => ['first_name','last_name','email'].includes(key)
  && Array.isArray(value) && value.length > 0 && value.every(message => typeof message === 'string'));
}

export async function write(config,context,values,current,fetcher = fetch) {
 const spec = requestSpec(config,context,values,current);
 try {
  const response = await fetcher(spec.url,{method:'POST',credentials:'same-origin',redirect:'error',headers:{'Content-Type':'application/json','X-WP-Nonce':config.nonce},body:JSON.stringify(spec.body)});
  let payload;
  try { payload = await response.json(); } catch { return {ok:false,uncertain:response.ok || response.status >= 500 || (context.operation === 'profile' && response.status === 422),message:'The result could not be confirmed. Reload before trying again.'}; }
  if (!response.ok) return {ok:false,uncertain:response.status >= 500 || (context.operation === 'profile' && response.status === 422 && !profileValidation(payload)),message:errorMessage(payload)};
  if (!payload || typeof payload.message !== 'string') return {ok:false,uncertain:true,message:'The result could not be confirmed. Reload before trying again.'};
  return {ok:true,payload,message:payload.message};
 } catch { return {ok:false,uncertain:true,message:'The result could not be confirmed. Reload before trying again.'}; }
}

export function checkoutUrl(value,id,current) {
 const url = sameOriginUrl(value,current);
 if (url.hash || url.searchParams.get('fluent-cart') !== 'early-installment-payment' || url.searchParams.get('subscription_hash') !== id || [...url.searchParams].length !== 2) throw new Error('The payment URL could not be verified. Reload this page.');
 return url.href;
}

export async function countryInfo(config,country,current,fetcher = fetch) {
 const url = sameOriginUrl(config.countryInfoUrl,current);
 url.searchParams.set('country_code',country);
 const response = await fetcher(url.href,{credentials:'same-origin',redirect:'error'});
 if (!response.ok) throw new Error('Address options could not be loaded.');
 const data = await response.json();
 if (data.country_code !== country || !Array.isArray(data.states)) throw new Error('Address options could not be loaded.');
 return data;
}
