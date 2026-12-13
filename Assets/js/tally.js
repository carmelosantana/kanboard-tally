// Send each Tally form once. A second tap on Keep or Cancel would repeat the request with an outdated revision.
(() => {
    const buttons = form => form.querySelectorAll('button');
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.closest('.tally')) return;
        if (form.dataset.tallySent) {
            event.preventDefault();
            return;
        }
        form.dataset.tallySent = '1';
        form.setAttribute('aria-busy', 'true');
        // Disable on the next task: the browser has then already read the pressed button's intent.
        setTimeout(() => buttons(form).forEach(button => { button.disabled = true; }));
    });
    // A page restored by Back should accept taps again.
    addEventListener('pageshow', event => {
        if (!event.persisted) return;
        document.querySelectorAll('.tally form[data-tally-sent]').forEach(form => {
            delete form.dataset.tallySent;
            form.removeAttribute('aria-busy');
            buttons(form).forEach(button => { button.disabled = false; });
        });
    });
})();
