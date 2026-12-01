document.querySelectorAll('dialog[data-edit-dialog]').forEach(dialog => {
    if (typeof dialog.showModal !== 'function') return;
    if (dialog.hasAttribute('data-open-edit')) {
        dialog.removeAttribute('open');
        dialog.showModal();
    }
    dialog.querySelector('[data-close-edit]')?.addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', event => {
        const back = dialog.querySelector('a[data-close-edit]');
        if (back) {
            event.preventDefault();
            window.location.assign(back.href);
        }
    });
});
