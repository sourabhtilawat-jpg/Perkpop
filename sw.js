const C='perkpop-v16';
self.addEventListener('install',e=>e.waitUntil(caches.open(C).then(c=>c.addAll(['./','index.html']))));
self.addEventListener('push',e=>e.waitUntil((async()=>{let d=null;try{const r=await fetch('api.php?a=latest',{cache:'no-store'});d=await r.json()}catch(x){}
if(!d||!d.id)return self.registration.showNotification('New deal on Yatii',{body:'Tap to see it',tag:'deal',icon:'icon-192.png'});
return self.registration.showNotification('New deal: '+d.title,{body:(d.platform||'')+' · ₹'+d.price,tag:'deal-'+d.id,icon:'icon-192.png',badge:'icon-192.png',data:{id:d.id}})})()));
self.addEventListener('notificationclick',e=>{e.notification.close();e.waitUntil(clients.matchAll({type:'window',includeUncontrolled:true}).then(l=>{for(const c of l){if('focus' in c)return c.focus()}return clients.openWindow('./')}))});
self.addEventListener('fetch',e=>{if(e.request.method!=='GET'||e.request.url.includes('api.php'))return;e.respondWith(fetch(e.request).then(r=>{const k=r.clone();caches.open(C).then(c=>c.put(e.request,k));return r}).catch(()=>caches.match(e.request)))});
