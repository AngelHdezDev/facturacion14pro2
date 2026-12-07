(() => {
    document.querySelector('[data-invoice-payment-filter]')?.addEventListener('change', (event) => {
        if (event.target.matches('input[name="payment_method"]:checked')) {
            event.target.form?.requestSubmit();
        }
    });

    const preview = document.getElementById('invoicePdfPreview');
    if (preview && typeof preview.showModal === 'function') {
        const frame = document.getElementById('invoicePdfFrame');
        const title = document.getElementById('invoicePdfPreviewTitle');
        const loader = document.getElementById('invoicePdfLoading');
        const external = document.getElementById('invoicePdfExternal');
        document.querySelectorAll('[data-invoice-preview]').forEach((link) => {
            link.addEventListener('click', (event) => {
                if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
                event.preventDefault();
                title.textContent = link.dataset.invoicePreview;
                external.href = link.href;
                loader.hidden = false;
                frame.src = link.href;
                preview.showModal();
            });
        });
        frame.addEventListener('load', () => {
            if (preview.open) loader.hidden = true;
        });
        preview.addEventListener('close', () => {
            frame.removeAttribute('src');
            loader.hidden = true;
        });
    }

    const table = document.querySelector('[data-invoice-status-token]');
    if (!table) return;
    const pageCount = document.querySelector('[data-invoice-page-count]');
    const emptyRow = table.querySelector('[data-invoice-empty]');
    const pending = Array.from(table.querySelectorAll('[data-invoice-sat-id]'));
    const refreshStates = async () => {
        let row;
        while ((row = pending.shift())) {
            try {
                const reply = await fetch('?invoice_status=1', {
                    method: 'POST',
                    headers: {'Accept': 'application/json'},
                    body: new URLSearchParams({
                        id: row.dataset.invoiceSatId,
                        csrf_token: table.dataset.invoiceStatusToken,
                    }),
                });
                const result = await reply.json();
                if (!reply.ok || !result.ok || result.cancelada !== true) continue;

                row.remove();
                const remaining = table.querySelectorAll('[data-invoice-row]').length;
                if (pageCount) {
                    pageCount.textContent = remaining === 1 ? '1 resultado en esta página' : remaining + ' resultados en esta página';
                }
                if (emptyRow) emptyRow.hidden = remaining !== 0;
            } catch {
                // La fila se conserva hasta recibir una cancelación confirmada.
            }
        }
    };
    for (let worker = 0, count = Math.min(4, pending.length); worker < count; worker++) {
        void refreshStates();
    }
})();
