(() => {
    const apply = () => {
        for (const form of document.querySelectorAll('form[data-staff-readonly]')) {
            for (const control of form.elements) {
                if (control.type === 'hidden') continue;
                control.disabled = true;
                if (control.type === 'submit') {
                    control.classList.add('staff-restricted');
                    control.hidden = true;
                }
            }
        }
    };
    apply();
    document.addEventListener('submit', (event) => {
        if (event.target.matches('form[data-staff-readonly]')) event.preventDefault();
    }, true);
    new MutationObserver((records) => {
        if (records.some(record => [...record.addedNodes].some(node => node instanceof Element && node.matches('tr, form, tbody')))) apply();
    }).observe(document.body, { childList: true, subtree: true });
})();
