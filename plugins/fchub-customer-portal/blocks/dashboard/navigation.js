import { sameOriginUrl } from './requests.js';
export const regionId = 'fchub-customer-portal';
export const visited = new Set();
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
 const url = new URL(value);
 visited.add(url.origin+url.pathname+url.search);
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
 const page = await documentHtml(url,current);
 if (!page.owned) { assign(page.url); return false; }
 await router.navigate(url,{html:page.html,force:true});
 remember(url);
 return true;
}
export async function refreshPages(router,current,assign) {
 const currentUrl = new URL(current); currentUrl.hash = '';
 const urls = [...visited].filter(url=>url !== currentUrl.href);
 for (let index=0;index<urls.length;index+=4) {
  const pages = await Promise.all(urls.slice(index,index+4).map(async url=>({...await documentHtml(url,current),requestedUrl:url})));
  for (const page of pages) {
   if (!page.owned) { assign(page.url); return false; }
   await router.prefetch(page.requestedUrl,{html:page.html,force:true});
  }
 }
 const page = await documentHtml(currentUrl.href,current);
 if (!page.owned) { assign(page.url); return false; }
 await router.navigate(currentUrl.href,{html:page.html,force:true,replace:true});
 remember(currentUrl.href);
 return true;
}
