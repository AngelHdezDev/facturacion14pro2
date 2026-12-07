(() => {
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
        let badge;
        while ((badge = pending.shift())) {
            badge.setAttribute('aria-busy', 'true');
            try {
                const reply = await fetch('?invoice_status=1', {
                    method: 'POST',
                    headers: {'Accept': 'application/json'},
                    body: new URLSearchParams({
                        id: badge.dataset.invoiceSatId,
                        csrf_token: table.dataset.invoiceStatusToken,
                    }),
                });
                const result = await reply.json();
                if (!reply.ok || !result.ok || !result.estado) {
                    throw new Error(result.message || 'El estado no está disponible.');
                }
                if (result.cancelada) {
                    badge.closest('[data-invoice-row]')?.remove();
                    const remaining = table.querySelectorAll('[data-invoice-row]').length;
                    if (pageCount) {
                        pageCount.textContent = remaining === 1 ? '1 resultado en esta página' : remaining + ' resultados en esta página';
                    }
                    if (emptyRow) emptyRow.hidden = remaining !== 0;
                    continue;
                }
                const state = result.estado.toLocaleLowerCase('es-MX');
                badge.textContent = result.estado;
                badge.classList.remove('is-neutral');
                badge.classList.add(state === 'vigente' ? 'is-success' : 'is-warning');
                badge.title = 'Estado consultado en el SAT';
            } catch (error) {
                badge.title = 'Estado registrado en Sistema 14. ' + error.message;
            } finally {
                badge.removeAttribute('aria-busy');
            }
        }
    };
    for (let worker = 0, count = Math.min(4, pending.length); worker < count; worker++) {
        void refreshStates();
    }
})();
