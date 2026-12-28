const qrBox = document.querySelector('#qr')
const statusBox = document.querySelector('[role=status]')
if (qrBox) {
    function draw(value) {
        const qr = qrcode(0, 'M')
        qr.addData(value)
        qr.make()
        qrBox.innerHTML = qr.createSvgTag(6, 24)
    }
    draw(qrBox.dataset.value)
    setInterval(async () => {
        try {
            const value = await (await fetch('?station=1&qr=1',{cache:'no-store'})).json()
            if (value) draw(value)
            else location.reload()
        } catch {
            qrBox.textContent = 'Sin conexión'
        }
    }, 5000)
}

const video = document.querySelector('video')
if (video) {
    const form = video.closest('form')
    const button = form.querySelector('button')
    const mode = form.elements.mode
    const canvas = document.createElement('canvas')
    const ctx = canvas.getContext('2d',{willReadFrequently:true})
    let stream, timer
    function stopCamera() {
        clearTimeout(timer)
        stream?.getTracks().forEach(track => track.stop())
        stream = null
        video.hidden = true
        button.disabled = false
        mode.disabled = false
        button.textContent = 'Abrir cámara'
    }
    function capture() {
        const scale = Math.min(1, 720 / Math.max(video.videoWidth,video.videoHeight))
        canvas.width = Math.floor(video.videoWidth * scale)
        canvas.height = Math.floor(video.videoHeight * scale)
        ctx.drawImage(video,0,0,canvas.width,canvas.height)
    }
    function send(values) {
        stopCamera()
        button.disabled = true
        for (const [name,value] of Object.entries(values)) {
            const input = document.createElement('input')
            Object.assign(input,{type:'hidden',name,value})
            form.append(input)
        }
        form.submit()
    }
    function scan() {
        if (!stream) return
        capture()
        const frame = ctx.getImageData(0,0,canvas.width,canvas.height)
        const code = jsQR(frame.data,canvas.width,canvas.height)
        if (code && /^[a-f0-9]{64}$/.test(code.data)) return send({qr:code.data})
        timer = setTimeout(scan,250)
    }
    stopCamera()
    mode.onchange = stopCamera
    window.addEventListener('pagehide',stopCamera)
    form.onsubmit = async event => {
        event.preventDefault()
        button.disabled = true
        mode.disabled = true
        statusBox.textContent = ''
        try {
            if (!stream) {
                const gps = mode.value === 'gps'
                stream = await navigator.mediaDevices.getUserMedia({video:{facingMode:gps?'user':'environment'}})
                video.srcObject = stream
                video.hidden = false
                await video.play()
                mode.disabled = false
                if (!gps) {
                    statusBox.textContent = 'Apunta al QR de tu sucursal para registrar la checada.'
                    button.textContent = 'Cancelar'
                    button.disabled = false
                    return scan()
                }
                button.textContent = 'Tomar selfie y registrar'
                button.disabled = false
            } else if (mode.value === 'qr') {
                stopCamera()
                statusBox.textContent = ''
            } else {
                capture()
                statusBox.textContent = 'Obteniendo ubicación…'
                const {coords} = await new Promise((resolve,reject) =>
                    navigator.geolocation.getCurrentPosition(resolve,reject,{enableHighAccuracy:true,timeout:15000}))
                send({lat:coords.latitude,lon:coords.longitude,accuracy:coords.accuracy,
                    foto:canvas.toDataURL('image/jpeg',0.8).split(',')[1]})
            }
        } catch {
            stopCamera()
            statusBox.textContent = 'Revisa los permisos de cámara y ubicación e intenta de nuevo.'
        }
    }
}
