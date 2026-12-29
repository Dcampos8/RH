const qrBox = document.getElementById('qr')
const clock = document.getElementById('time')
const calendar = document.getElementById('date')
const notice = document.getElementById('notice')
const namesBox = document.getElementById('names')
const started = Number(document.querySelector('main').dataset.now)
const zone = {timeZone:'America/Mexico_City'}
const timeFormat = new Intl.DateTimeFormat('es-MX',{...zone,hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'})
const dateFormat = new Intl.DateTimeFormat('es-MX',{...zone,dateStyle:'full'})
let offset = started*1000-Date.now()
let slot = Math.floor(started/30)
let latest = []

function draw(value) {
    if (qrBox.dataset.rendered === value && qrBox.querySelector('svg')) return
    if (typeof qrcode !== 'function') {
        qrBox.textContent = 'No se pudo cargar el QR. Recarga la pantalla.'
        return
    }
    const qr = qrcode(0,'M')
    qr.addData(value)
    qr.make()
    qrBox.innerHTML = qr.createSvgTag(8,32)
    qrBox.dataset.rendered = value
}
function tick() {
    const now = Date.now()+offset
    clock.textContent = timeFormat.format(now)
    calendar.textContent = dateFormat.format(now)
    if (Math.floor(now/30000)>slot+1) qrBox.textContent='Sin conexión. Reconectando…'
    latest = latest.filter(item=>now<item.until)
    namesBox.textContent = latest.map(item=>item.name).join(' · ')
    notice.hidden = !latest.length
}
async function refresh() {
    const abort = new AbortController()
    const timeout = setTimeout(()=>abort.abort(),5000)
    try {
        const response = await fetch('?station=1&qr=live',{cache:'no-store',signal:abort.signal})
        if (!response.ok) throw new Error()
        const data = await response.json()
        if (!data || typeof data==='string') return location.reload()
        offset = data.now*1000-Date.now()
        slot = Math.floor(data.now/30)
        draw(data.qr)
        for (const event of data.events) {
            if (event.at<started || event.at+5<=data.now || latest.some(item=>item.id===event.id)) continue
            latest.push({...event,until:(event.at+5)*1000})
        }
        latest = latest.slice(-3)
        tick()
    } catch {
        if (Date.now()+offset>=slot*30000+30000) qrBox.textContent='Sin conexión. Reconectando…'
    } finally {
        clearTimeout(timeout)
        const remaining = (slot+1)*30000-(Date.now()+offset)
        setTimeout(refresh,remaining>0?Math.min(1800,remaining+100):1800)
    }
}
draw(qrBox.dataset.value)
tick()
setInterval(tick,500)
refresh()
document.addEventListener('visibilitychange',()=>{
    if (document.hidden) {
        latest=[]
        namesBox.textContent=''
        notice.hidden=true
    } else tick()
})
