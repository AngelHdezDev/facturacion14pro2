(() => {
    document.querySelectorAll('[data-invoice-payment-filter]').forEach((filter) => {
        filter.addEventListener('change', (event) => {
            if (event.target.matches('input[type="radio"]:checked')) {
                event.target.form?.requestSubmit();
            }
        });
    });
    const pageSize = document.querySelector('[data-document-page-size]');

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

    const complementTable = document.querySelector('[data-complement-sat-token]');
    if (complementTable) {
        const rowsById = new Map();
        complementTable.querySelectorAll('[data-complement-sat-id]').forEach((row) => {
            const id = row.dataset.complementSatId;
            if (!rowsById.has(id)) rowsById.set(id, []);
            rowsById.get(id).push(row);
        });
        const remaining = Array.from(rowsById.keys());
        const count = document.querySelector('[data-complement-sat-count]');
        const message = complementTable.querySelector('[data-complement-sat-message]');
        let confirmed = 0;
        let failed = false;
        const checkComplements = async () => {
            let id;
            while ((id = remaining.shift()) !== undefined) {
                try {
                    const reply = await fetch('?associated_complement_status=1', {
                        method: 'POST',
                        headers: {'Accept': 'application/json'},
                        body: new URLSearchParams({
                            invoice_id: complementTable.dataset.complementSatInvoice,
                            complement_id: id,
                            csrf_token: complementTable.dataset.complementSatToken,
                        }),
                    });
                    const result = await reply.json();
                    if (!reply.ok || !result.ok) {
                        failed = true;
                    } else if (result.vigente === true) {
                        rowsById.get(id).forEach((row) => { row.hidden = false; });
                        confirmed++;
                    }
                } catch {
                    failed = true;
                }
            }
        };

        if (remaining.length > 0) {
            Promise.all(Array.from({length: Math.min(4, remaining.length)}, checkComplements)).then(() => {
                count.textContent = confirmed.toLocaleString('es-MX');
                message.textContent = failed ? 'No se pudo confirmar el estado de uno o más complementos en el SAT.'
                    : 'Esta factura no tiene complementos asociados vigentes.';
                message.closest('tr').hidden = !failed && confirmed > 0;
            });
        }
    }

    const table = document.querySelector('[data-invoice-status-token]');
    if (!table) return;
    const pageCount = document.querySelector('[data-invoice-page-count]');
    const shownCount = document.querySelector('[data-document-shown]');
    const totalCount = document.querySelector('[data-document-total]');
    const pageIndicator = document.querySelector('[data-document-current-page]');
    const emptyRow = table.querySelector('[data-invoice-empty]');
    const candidates = Array.from(table.querySelectorAll('[data-invoice-sat-id]'));
    const pending = [];
    let activeWorkers = 0;

    const updatePagination = (remaining) => {
        if (!shownCount || !totalCount || !pageSize || !pageIndicator) return;
        const total = Math.max(0, Number(totalCount.dataset.documentTotal) - 1);
        const current = Number(pageIndicator.dataset.documentCurrentPage);
        const last = Math.max(current, Math.ceil(total / Number(pageSize.value)));
        shownCount.textContent = remaining.toLocaleString('es-MX');
        totalCount.dataset.documentTotal = total;
        totalCount.textContent = total.toLocaleString('es-MX');
        pageIndicator.textContent = current + ' / ' + last;
        const next = document.querySelector('[data-document-next]');
        if (current >= last && next) {
            const disabled = document.createElement('button');
            disabled.type = 'button';
            disabled.className = next.className;
            disabled.disabled = true;
            disabled.textContent = next.textContent;
            next.replaceWith(disabled);
        }
    };

    const refreshStates = async () => {
        activeWorkers++;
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
                updatePagination(remaining);
                if (emptyRow) emptyRow.hidden = remaining !== 0;
            } catch {
                // La fila se conserva hasta recibir una cancelación confirmada.
            }
        }
        activeWorkers--;
    };

    const startWorkers = () => {
        for (let count = Math.min(4 - activeWorkers, pending.length); count > 0; count--) {
            void refreshStates();
        }
    };
    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver((entries) => {
            entries.forEach((entry) => {
                if (!entry.isIntersecting) return;
                observer.unobserve(entry.target);
                pending.push(entry.target);
            });
            startWorkers();
        }, {rootMargin: '120px'});
        candidates.forEach((row) => observer.observe(row));
    } else {
        pending.push(...candidates);
        startWorkers();
    }
})();
