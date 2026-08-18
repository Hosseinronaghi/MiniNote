const CACHE='mininote-shell-v1.4.0';
const SHELL=['./assets/css/app.css','./assets/js/app.js','./assets/app-icon.svg','./manifest.webmanifest','./offline.html'];
self.addEventListener('install',e=>e.waitUntil(caches.open(CACHE).then(c=>c.addAll(SHELL)).catch(()=>{})));
self.addEventListener('activate',e=>e.waitUntil(caches.keys().then(keys=>Promise.all(keys.filter(k=>k!==CACHE).map(k=>caches.delete(k))))));
self.addEventListener('fetch',e=>{
  if(e.request.method!=='GET')return;
  const u=new URL(e.request.url);if(u.origin!==location.origin)return;
  if(/(?:backup\.php|download\.php|media-file\.php|public-file\.php|upload-api\.php)/.test(u.pathname))return;
  e.respondWith(fetch(e.request).then(r=>{const copy=r.clone();if(r.ok&&['style','script','image','font'].includes(e.request.destination))caches.open(CACHE).then(c=>c.put(e.request,copy));return r;}).catch(()=>caches.match(e.request).then(r=>r||(e.request.mode==='navigate'?caches.match('./offline.html'):Response.error()))));
});
