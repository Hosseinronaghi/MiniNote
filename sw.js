const PREFIX='mininote-static:'+self.registration.scope+':';
const CACHE=PREFIX+'2.1.0';
const STATIC=['./assets/css/app.css?v=2.1.0','./assets/css/studio.css?v=2.1.0','./assets/js/app.js?v=2.1.0','./assets/js/work-publish.js?v=2.1.0','./assets/js/workspace.js?v=2.1.0','./assets/css/workspace.css?v=2.1.0','./assets/app-icon.svg','./manifest.webmanifest','./offline.html'];
self.addEventListener('install',event=>{self.skipWaiting();event.waitUntil(caches.open(CACHE).then(cache=>cache.addAll(STATIC)).catch(()=>{}));});
self.addEventListener('activate',event=>{event.waitUntil(Promise.all([caches.keys().then(keys=>Promise.all(keys.filter(k=>k!==CACHE&&k.startsWith(PREFIX)).map(k=>caches.delete(k)))),self.clients.claim()]));});
self.addEventListener('fetch',event=>{
  const req=event.request;if(req.method!=='GET')return;
  const url=new URL(req.url);if(url.origin!==self.location.origin)return;
  // Never cache private pages. A generic pre-cached document is used only when
  // a navigation cannot reach the server at all.
  if(req.mode==='navigate'){
    event.respondWith(fetch(req).catch(()=>caches.match('./offline.html')));
    return;
  }
  // Never intercept PHP endpoints, media, shares or private data.
  if(url.pathname.endsWith('.php')||url.pathname.includes('/share/'))return;
  const isStatic=url.href.startsWith(new URL('assets/',self.registration.scope).href)||url.href===new URL('manifest.webmanifest',self.registration.scope).href;
  if(!isStatic)return;
  event.respondWith(caches.match(req).then(hit=>hit||fetch(req).then(resp=>{if(resp.ok){const copy=resp.clone();caches.open(CACHE).then(c=>c.put(req,copy));}return resp;})));
});
