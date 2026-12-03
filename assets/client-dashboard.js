(() => {
    function openBooking(hash, focus = false) {
        const match = /^#(booking|payment)-(\d+)$/.exec(hash);
        if (!match) return null;
        const booking = document.getElementById('booking-' + match[2]);
        const details = booking?.querySelector('.client-booking-details');
        if (!details) return null;
        details.open = true;
        const target = match[1] === 'payment' ? document.getElementById(hash.slice(1)) : booking;
        if (focus && target) {
            (target === booking ? details.querySelector('summary') : target).focus({ preventScroll: true });
        }
        return target;
    }

    const followPaymentHash = () => {
        const hash = window.location.hash;
        const target = openBooking(hash);
        if (target && hash.startsWith('#payment-')) target.scrollIntoView({ block: 'start' });
    };
    followPaymentHash();
    window.addEventListener('hashchange', followPaymentHash);
    for (const link of document.querySelectorAll('.client-event-link')) {
        link.addEventListener('click', (event) => {
            if (!event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
                const booking = openBooking(link.hash, true);
                if (!booking) return;
                event.preventDefault();
                if (window.location.hash !== link.hash) window.history.pushState(null, '', link.hash);
                booking.scrollIntoView({ block: 'start' });
            }
        });
    }

    for (const button of document.querySelectorAll('[data-copy-referral]')) {
        const group = button.closest('.client-referral-code');
        const code = group.querySelector('code');
        const status = group.querySelector('[data-copy-status]');
        button.hidden = false;
        button.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(code.textContent.trim());
                status.textContent = 'Referral code copied.';
            } catch {
                const selection = window.getSelection();
                if (selection) {
                    const range = document.createRange();
                    range.selectNodeContents(code);
                    selection.removeAllRanges();
                    selection.addRange(range);
                }
                status.textContent = 'Copy the referral code from the card.';
            }
        });
    }
})();
