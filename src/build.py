import base64, json, os, shutil
from PIL import Image, ImageDraw, ImageFont
os.chdir(os.path.dirname(os.path.abspath(__file__)))
F='fonts/plus-jakarta-sans-'
faces=''
ranges={'latin':'U+0000-00FF,U+2000-206F,U+2190-21FF','latin-ext':'U+0100-02BA,U+1E00-1EFF,U+20A0-20CF'}
for sub,rg in ranges.items():
    for w in (500,700,800):
        b=base64.b64encode(open(f'{F}{sub}-{w}-normal.woff2','rb').read()).decode()
        faces+=f"@font-face{{font-family:PJ;font-weight:{w};src:url(data:font/woff2;base64,{b}) format('woff2');unicode-range:{rg}}}\n"
css=open('style.css').read(); js=open('app.js').read()
body=f'<div id="wrap"><main id="app"></main></div><nav id="nav" hidden></nav><div id="toast" role="status"></div>\n<script>\n{js}\n</script>'
head='<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Yatii</title>'
os.makedirs('android/assets',exist_ok=True)
def doc(extra='',tail=''):
    return f'<!doctype html><html lang="en"><head>{head}{extra}<style>{faces}{css}</style></head><body>{body}{tail}</body></html>'
open('android/assets/index.html','w').write(doc())
open('../index.html','w').write(doc('<link rel="manifest" href="manifest.webmanifest"><meta name="theme-color" content="#5b2ee5"><link rel="apple-touch-icon" href="icon-192.png">',
 "<script>if('serviceWorker' in navigator&&location.protocol==='https:')navigator.serviceWorker.register('sw.js')</script>"))
json.dump({"name":"Yatii","short_name":"Yatii","start_url":"./","display":"standalone","background_color":"#3b17b0","theme_color":"#5b2ee5","icons":[{"src":f"icon-{s}.png","sizes":f"{s}x{s}","type":"image/png"} for s in (192,512)]},open('../manifest.webmanifest','w'))
open('../sw.js','w').write("""const C='perkpop-v15';
self.addEventListener('install',e=>e.waitUntil(caches.open(C).then(c=>c.addAll(['./','index.html']))));
self.addEventListener('push',e=>e.waitUntil((async()=>{let d=null;try{const r=await fetch('api.php?a=latest',{cache:'no-store'});d=await r.json()}catch(x){}
if(!d||!d.id)return self.registration.showNotification('New deal on Yatii',{body:'Tap to see it',tag:'deal',icon:'icon-192.png'});
return self.registration.showNotification('New deal: '+d.title,{body:(d.platform||'')+' · ₹'+d.price,tag:'deal-'+d.id,icon:'icon-192.png',badge:'icon-192.png',data:{id:d.id}})})()));
self.addEventListener('notificationclick',e=>{e.notification.close();e.waitUntil(clients.matchAll({type:'window',includeUncontrolled:true}).then(l=>{for(const c of l){if('focus' in c)return c.focus()}return clients.openWindow('./')}))});
self.addEventListener('fetch',e=>{if(e.request.method!=='GET'||e.request.url.includes('api.php'))return;e.respondWith(fetch(e.request).then(r=>{const k=r.clone();caches.open(C).then(c=>c.put(e.request,k));return r}).catch(()=>caches.match(e.request)))});
""")
# icon
def icon(s):
    n=1024; im=Image.new('RGB',(n,n)); d=ImageDraw.Draw(im)
    for y in range(n):
        t=y/n; d.line([(0,y),(n,y)],fill=(int(59+(192-59)*t),int(23+(38-23)*t),int(176+(126-176)*t)))
    font=ImageFont.truetype('/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',560)
    d.text((n/2,n/2),'P',font=font,fill='white',anchor='mm')
    d.ellipse([660,170,860,370],fill=(255,194,60))
    return im.resize((s,s),Image.LANCZOS)
for s in (192,512): icon(s).save(f'../icon-{s}.png')
for d,s in (('mdpi',48),('hdpi',72),('xhdpi',96),('xxhdpi',144),('xxxhdpi',192)):
    os.makedirs(f'android/res/mipmap-{d}',exist_ok=True); icon(s).save(f'android/res/mipmap-{d}/ic_launcher.png')
