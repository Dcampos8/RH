(() => {
    const el = id => document.getElementById(id)
    const editor = el('badge-editor')
    const card = el('gafete')
    const photo = new Image()
    const canvas = document.createElement('canvas')
    canvas.width = 664
    canvas.height = 896
    function crop() {
        if (!photo.naturalWidth) return
        const scale = Math.max(canvas.width/photo.naturalWidth,canvas.height/photo.naturalHeight)
        const width = photo.naturalWidth*scale, height = photo.naturalHeight*scale
        const ctx = canvas.getContext('2d')
        ctx.fillStyle = '#fff'
        ctx.fillRect(0,0,canvas.width,canvas.height)
        ctx.drawImage(photo,(canvas.width-width)/2,(canvas.height-height)*el('crop').value/100,width,height)
        el('portrait').setAttribute('href',canvas.toDataURL('image/jpeg',.96))
    }
    function update() {
        for (const input of editor.querySelectorAll('[data-field]')) {
            const value = input.value.trim().toLocaleUpperCase('es-MX')
            if (input.dataset.field==='area') {
                const letters=Array.from(value)
                const step=Math.min(19.5,274/Math.max(1,letters.length))
                el('vertical').replaceChildren(...letters.map((letter,i)=>{
                    const t=document.createElementNS('http://www.w3.org/2000/svg','text')
                    t.setAttribute('x',68)
                    t.setAttribute('y',248+(i-(letters.length-1)/2)*step)
                    t.setAttribute('font-size',Math.min(16,step*.9))
                    t.textContent=letter
                    return t
                }))
                continue
            }
            const t=card.querySelector('[data-bind="'+input.dataset.field+'"]')
            t.textContent=value
            t.removeAttribute('textLength')
            if (t.getComputedTextLength()>Number(t.dataset.max)) {
                t.setAttribute('lengthAdjust','spacingAndGlyphs')
                t.setAttribute('textLength',t.dataset.max)
            }
        }
        const w=el('width').valueAsNumber,h=el('height').valueAsNumber
        if (w>0 && h>0) {
            card.style.setProperty('--w',w+'mm')
            card.style.setProperty('--h',h+'mm')
            card.style.setProperty('--ratio',w/h)
        }
        card.className=el('print-mode').value
    }
    for (const id of ['photo','logo']) {
        const input=el(id)
        input.onchange=async()=>{
            const file=input.files[0]
            input.setCustomValidity('')
            if (id==='photo') {
                photo.removeAttribute('src')
                el('portrait').removeAttribute('href')
            } else {
                card.querySelectorAll('.tv-art').forEach(g=>g.removeAttribute('visibility'))
                card.querySelectorAll('.tv-logo').forEach(g=>g.setAttribute('visibility','hidden'))
            }
            if (!file) return
            input.setCustomValidity('Espera a que termine de cargar la imagen.')
            try {
                if (!['image/png','image/jpeg','image/webp'].includes(file.type) || file.size>15000000) throw Error()
                const data=await new Promise((resolve,reject)=>{
                    const reader=new FileReader()
                    reader.onload=()=>resolve(reader.result)
                    reader.onerror=reject
                    reader.readAsDataURL(file)
                })
                if (input.files[0]!==file) return
                const img=id==='photo'?photo:new Image()
                img.src=data
                await img.decode()
                if (input.files[0]!==file) return
                if (id==='photo') crop()
                else {
                    card.querySelectorAll('.tv-art').forEach(g=>g.setAttribute('visibility','hidden'))
                    card.querySelectorAll('.tv-logo').forEach(g=>{
                        g.setAttribute('href',data)
                        g.setAttribute('visibility','visible')
                    })
                }
                input.setCustomValidity('')
            } catch {
                if (input.files[0]!==file) return
                input.setCustomValidity('Selecciona una imagen JPG, PNG o WebP válida de hasta 15 MB.')
                input.reportValidity()
            }
        }
    }
    el('crop').oninput=crop
    editor.addEventListener('input',update)
    editor.onsubmit=event=>{
        event.preventDefault()
        update()
        window.print()
    }
    update()
})()
