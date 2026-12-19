import { sameOriginUrl } from './requests.js';
export const regionId = 'fchub-customer-portal';
export const visited = new Set();
let popstateSeq = 0;
function normalizeUrl(value) {
 const url = new URL(value);
 return url.origin+url.pathname+url.search;
}
export function ownedUrl(value,base,current) {
 const url = sameOriginUrl(value,current);
 const root = sameOriginUrl(base,current).pathname.replace(/\/$/,'');
 if (url.pathname !== root && !url.pathname.startsWith(root+'/')) throw new Error('This link is outside the account.');
 return url;
}
export function clickUrl(event,link,base,current) {
 if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || link.hasAttribute('download') || (link.target && link.target !== '_self')) return null;
 try {
  const url = ownedUrl(link.href,base,current);
  if (url.hash) return null;
  return url.href;
 } catch { return null; }
}
export function remember(value) {
 visited.add(normalizeUrl(value));
}
export async function documentHtml(value,current,fetcher = fetch) {
 const url = sameOriginUrl(value,current);
 const response = await fetcher(url.href,{credentials:'same-origin',headers:{Accept:'text/html'}});
 if (response.status !== 200 || !/^text\/html(?:;|$)/i.test(response.headers.get('content-type') || '')) throw new Error('The account page could not be loaded.');
 const finalUrl = sameOriginUrl(response.url || url.href,current);
 const html = await response.text();
 const document = new DOMParser().parseFromString(html,'text/html');
 const regions = document.querySelectorAll(`[data-wp-router-region="${regionId}"]`);
 return {html,url:finalUrl.href,owned:regions.length === 1 && regions[0].getAttribute('data-wp-interactive') === 'fchub/customer-portal'};
}
export async function navigatePage(url,router,current,assign) {
 popstateSeq++;
 const page = await documentHtml(url,current);
 if (!page.owned) { assign(page.url); return false; }
 await router.navigate(url,{html:page.html,force:true});
 remember(url);
 return true;
}
export async function refreshPages(router,current,assign) {
 popstateSeq++;
 const currentUrl = normalizeUrl(current);
 const page = await documentHtml(currentUrl,current);
 if (!page.owned) { assign(page.url); return false; }
 visited.clear();
 await router.navigate(currentUrl,{html:page.html,force:true,replace:true});
 remember(currentUrl);
 return true;
}
export async function refreshPopstate(router,current,assign) {
 const targetUrl = normalizeUrl(current);
 if (visited.has(targetUrl)) return false;
 const seq = ++popstateSeq;
 const page = await documentHtml(targetUrl,current);
 if (seq !== popstateSeq) return false;
 if (!page.owned) { assign(page.url); return false; }
 await router.navigate(targetUrl,{html:page.html,force:true,replace:true});
 if (seq !== popstateSeq) return false;
 remember(targetUrl);
 return true;
}
