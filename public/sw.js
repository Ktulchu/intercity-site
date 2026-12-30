// No personal responses, credentials or form submissions are cached.
const CACHE='intercity-static-v6';
const ASSETS=['/css/bootstrap.min.css','/css/site.css','/css/public.css','/css/font-awesome.min.css','/css/bankgothic.css','/js/jquery.min.js','/js/bootstrap.min.js','/js/public.js','/icons/icon-192.png','/icons/icon-512.png','/offline.html'];
self.addEventListener('install',event=>event.waitUntil(caches.open(CACHE).then(cache=>cache.addAll(ASSETS)).then(()=>self.skipWaiting())));
self.addEventListener('activate',event=>event.waitUntil(Promise.all([caches.keys().then(keys=>Promise.all(keys.filter(key=>key.startsWith('intercity-static-')&&key!==CACHE).map(key=>caches.delete(key)))),self.clients.claim()])));
self.addEventListener('fetch',event=>{
 const url=new URL(event.request.url);
 if(event.request.method!=='GET'||url.origin!==self.location.origin)return;
 if(event.request.mode==='navigate'){event.respondWith(fetch(event.request,{cache:'no-store'}).catch(()=>caches.match('/offline.html')));return;}
 if(url.search||!ASSETS.includes(url.pathname))return;
 // Revalidate mutable assets online; retain the install cache for offline fallback.
 event.respondWith(fetch(event.request,{cache:'no-cache'}).catch(()=>caches.match(event.request)));
});
