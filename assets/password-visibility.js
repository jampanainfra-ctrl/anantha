(() => {
    let nextId = 0;
    for (const input of document.querySelectorAll('input[type="password"], input[data-password-visibility]')) {
        if (!input.id) {
            let id;
            do {
                id = `password-visibility-${++nextId}`;
            } while (document.getElementById(id));
            input.id = id;
        }

        const wrapper = document.createElement('span');
        wrapper.className = 'password-visibility';
        input.before(wrapper);
        wrapper.append(input);

        const button = document.createElement('button');
        button.type = 'button';
        button.setAttribute('aria-controls', input.id);
        button.innerHTML = `<svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M2 12s3.6-6 10-6 10 6 10 6-3.6 6-10 6-10-6-10-6Z"/>
            <circle cx="12" cy="12" r="2.5"/>
            <path class="password-visibility-slash" d="m4 4 16 16"/>
        </svg>`;

        const label = input.labels?.[0];
        const fieldName = [...(label?.childNodes ?? [])]
            .filter(node => node.nodeType === Node.TEXT_NODE)
            .map(node => node.textContent.trim())
            .filter(Boolean)
            .join(' ')
            .toLowerCase() || 'password';
        const updateLabel = () => {
            const action = input.type === 'password' ? 'Show' : 'Hide';
            button.setAttribute('aria-label', `${action} ${fieldName}`);
        };
        updateLabel();
        button.addEventListener('click', () => {
            input.type = input.type === 'password' ? 'text' : 'password';
            updateLabel();
        });
        wrapper.append(button);
    }
})();
