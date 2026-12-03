(() => {
    const config = document.getElementById('razorpay-checkout-config').dataset;
    const buttons = [...document.querySelectorAll('[data-pay-booking]')];

    async function request(url, data) {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ ...data, checkout: config.checkout, csrf_token: config.csrf }),
        });
        const result = await response.json();
        if (!response.ok || !result.ok) {
            const error = new Error(result.error || 'Checkout is temporarily unavailable.');
            error.paymentPending = result.payment_pending === true;
            error.checkoutUnavailable = result.code === 'razorpay_unavailable';
            error.bookingSupport = error.checkoutUnavailable || result.code === 'razorpay_amount_limit' || Boolean(result.reference);
            throw error;
        }
        return result;
    }

    for (const button of buttons) {
        const region = button.closest('[data-razorpay-checkout]');
        const status = region.querySelector('[data-razorpay-status]');
        const support = region.querySelector('[data-razorpay-support]');
        const amountInput = region.querySelector('[data-razorpay-amount]');
        const expectedDue = Number(button.dataset.amount);
        const paymentAmount = Number(button.dataset.paymentAmount ?? expectedDue);
        const bookingId = Number(button.dataset.payBooking);
        const idleLabel = button.textContent;
        let checkOnly = false;
        const setBusy = (busy) => {
            buttons.forEach((item) => { item.disabled = busy; });
            if (amountInput) amountInput.disabled = busy;
        };
        const showCheckPayment = () => {
            checkOnly = true;
            button.textContent = 'Check payment';
        };
        const paymentRecorded = () => {
            status.textContent = 'Payment verified. Updating your booking…';
            if (config.checkout === 'admin') window.history.replaceState(null, '', '#payments');
            window.location.reload();
        };

        amountInput?.form?.addEventListener('submit', (event) => {
            event.preventDefault();
            button.click();
        });
        button.addEventListener('click', async () => {
            let amount = paymentAmount;
            if (!checkOnly && amountInput) {
                const parts = amountInput.value.match(/^(\d{1,10})(?:\.(\d{1,2}))?$/);
                if (!parts) {
                    status.textContent = 'Enter an amount in rupees with up to two decimal places.';
                    amountInput.focus();
                    return;
                }
                if (!amountInput.reportValidity()) return;
                amount = Number(parts[1]) * 100 + Number((parts[2] || '').padEnd(2, '0'));
            }
            if (!checkOnly && typeof window.Razorpay !== 'function') {
                status.textContent = 'Razorpay could not load. Refresh the page and try again.';
                return;
            }
            setBusy(true);
            if (support) support.hidden = true;
            status.textContent = checkOnly ? 'Checking Razorpay payment…' : 'Checking the saved balance…';
            try {
                const order = await request(config.createUrl, {
                    booking_id: bookingId,
                    amount,
                    expected_due: expectedDue,
                    expected_fee: amount === expectedDue ? Number(button.dataset.fullPaymentFee ?? 0) : 0,
                    check_only: checkOnly,
                });
                if (order.payment_recorded) {
                    paymentRecorded();
                    return;
                }
                if (checkOnly) {
                    status.textContent = 'Razorpay has yet to confirm a captured payment. Check again shortly or review Payment history.';
                    setBusy(false);
                    return;
                }

                let verifying = false;
                const checkout = new window.Razorpay({
                    key: order.key_id,
                    order_id: order.order_id,
                    amount: order.amount,
                    currency: order.currency,
                    name: 'Anantha Event Lawns',
                    description: 'Booking payment',
                    theme: { color: '#14523d' },
                    prefill: order.customer,
                    handler: async ({ razorpay_payment_id, razorpay_order_id, razorpay_signature }) => {
                        verifying = true;
                        status.textContent = 'Verifying your payment…';
                        try {
                            await request(config.verifyUrl, { razorpay_payment_id, razorpay_order_id, razorpay_signature });
                            paymentRecorded();
                        } catch (error) {
                            status.textContent = error.paymentPending || error.checkoutUnavailable
                                ? error.message
                                : 'Payment verification could not be completed. Use Check payment to confirm it before trying again.';
                            if (support && error.checkoutUnavailable) support.hidden = false;
                            showCheckPayment();
                            setBusy(false);
                        }
                    },
                    modal: {
                        ondismiss: () => {
                            if (verifying) return;
                            status.textContent = 'Checkout closed. You can try again.';
                            setBusy(false);
                        },
                    },
                });
                checkout.on('payment.failed', () => {
                    status.textContent = 'Payment could not be completed. You can retry in Razorpay.';
                });
                button.textContent = idleLabel;
                status.textContent = '';
                checkout.open();
            } catch (error) {
                if (error.paymentPending) showCheckPayment();
                if (support && error.bookingSupport) support.hidden = false;
                status.textContent = error instanceof SyntaxError ? 'Checkout is temporarily unavailable.' : error.message;
                setBusy(false);
            }
        });
    }
})();
