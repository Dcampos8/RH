(() => {
    const nav = document.querySelector('.portal-nav')
    const toggle = nav?.querySelector('.nav-toggle')
    if (!toggle) return
    const delay = 2 * 60 * 1000
    const key = 'rh.menu.deadline'
    let deadline = Date.now() + delay
    let timer
    try {
        const saved = sessionStorage.getItem(key)
        if (saved !== null && Number.isFinite(Number(saved))) deadline = Number(saved)
    } catch {}

    function update() {
        clearTimeout(timer)
        const left = deadline - Date.now()
        const compact = left <= 0
        document.body.classList.toggle('nav-compact', compact)
        toggle.hidden = false
        toggle.setAttribute('aria-expanded', String(!compact))
        toggle.title = compact ? 'Expandir menú' : 'Retraer menú'
        toggle.setAttribute('aria-label', toggle.title)
        if (left > 0) timer = setTimeout(update, left)
    }
    function setDeadline(value) {
        deadline = value
        try { sessionStorage.setItem(key, String(value)) } catch {}
        update()
    }
    function activity() {
        if (!document.body.classList.contains('nav-compact')) {
            setDeadline(Date.now() + delay)
        }
    }
    toggle.addEventListener('click', () => {
        setDeadline(document.body.classList.contains('nav-compact') ? Date.now() + delay : 0)
    })
    for (const event of ['wheel', 'keydown', 'pointerdown']) {
        nav.addEventListener(event, activity, {passive:true})
    }
    nav.querySelector('.module-logout')?.addEventListener('submit', () => {
        try { sessionStorage.removeItem(key) } catch {}
    })
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return
        try {
            const saved = sessionStorage.getItem(key)
            if (saved !== null) deadline = Number(saved)
        } catch {}
        update()
    })
    document.addEventListener('visibilitychange', update)
    setDeadline(deadline)
    requestAnimationFrame(() => document.body.classList.add('nav-ready'))
})()
