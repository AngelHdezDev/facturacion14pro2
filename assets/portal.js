(() => {
    const systemLoader = document.getElementById('systemLoader');
    const systemLoaderTitle = document.getElementById('systemLoaderTitle');
    const systemLoaderMessage = document.getElementById('systemLoaderMessage');
    let systemLoaderRevealTimer = null;
    let systemLoaderHideTimer = null;
    const hideSystemLoader = () => {
        window.clearTimeout(systemLoaderRevealTimer);
        window.clearTimeout(systemLoaderHideTimer);
        systemLoader.classList.remove('is-visible');
        document.body.classList.remove('has-system-loader');
        window.setTimeout(() => {
            if (!systemLoader.classList.contains('is-visible')) systemLoader.hidden = true;
        }, 220);
    };
    const showSystemLoader = (title, message, options = {}) => {
        const {delay = 0, autoHide = 0} = options;
        window.clearTimeout(systemLoaderRevealTimer);
        window.clearTimeout(systemLoaderHideTimer);
        const reveal = () => {
            systemLoaderTitle.textContent = title;
            systemLoaderMessage.textContent = message;
            systemLoader.hidden = false;
            document.body.classList.add('has-system-loader');
            window.requestAnimationFrame(() => systemLoader.classList.add('is-visible'));
            if (autoHide > 0) systemLoaderHideTimer = window.setTimeout(hideSystemLoader, autoHide);
        };
        systemLoaderRevealTimer = window.setTimeout(reveal, delay);
    };
    window.addEventListener('pageshow', hideSystemLoader);

    const moduleLoaderCopy = (url) => {
        const params = url.searchParams;
        if (params.has('invoice')) return ['Cargando facturación', 'Consultando facturas, receptores y estado fiscal…'];
        if (params.has('complement')) return ['Cargando complementos', 'Consultando documentos de pago y sus relaciones…'];
        if (params.has('movement')) return ['Cargando movimientos', 'Preparando movimientos, filtros y relaciones bancarias…'];
        return ['Cargando Sistema 14', 'Actualizando la información del panel…'];
    };

    const thirdPartyOperations = {
        invoice_stamp: ['Timbrando factura', 'Conectando con Ultra Sistema 14. Esto puede tardar unos segundos…'],
        invoice_resend: ['Reenviando factura', 'Obteniendo el PDF y el XML para enviarlos al correo del cliente…'],
        complement_stamp: ['Timbrando complemento', 'Construyendo el CFDI, conectando con Iofacturo y guardando PDF/XML localmente…'],
        complement_resend: ['Reenviando complemento', 'Generando el PDF, adjuntando el XML y esperando la respuesta de Mailchimp…'],
        provider_upload: ['Analizando constancia', 'Estamos revisando el documento. Esto puede tardar unos segundos.'],
    };

    document.addEventListener('submit', (event) => {
        if (event.defaultPrevented) return;
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        const submitter = event.submitter;
        const method = (submitter?.getAttribute('formmethod') ?? form.method).toLowerCase();
        if (method === 'dialog') return;
        const action = form.querySelector('[name="action"]')?.value || '';
        const isStampOnSave = ['invoice_create', 'invoice_update', 'complement_create'].includes(action)
            && submitter?.name === 'stamp_on_save' && submitter.value === '1';
        const operationKey = isStampOnSave ? (action === 'complement_create' ? 'complement_stamp' : 'invoice_stamp') : action;
        const operation = thirdPartyOperations[operationKey];
        if (operation) {
            showSystemLoader(operation[0], operation[1], {delay: 80});
            return;
        }
        if (form.target === '_blank' || submitter?.formTarget === '_blank'
            || submitter?.name === 'export' || submitter?.value === 'xlsx') return;
        const target = new URL(form.getAttribute('action') || window.location.href, window.location.href);
        const copy = moduleLoaderCopy(target);
        showSystemLoader(
            method === 'post' ? 'Procesando operación' : copy[0],
            method === 'post' ? 'Validando y guardando la información de forma segura…' : copy[1],
            {delay: 180}
        );
    });

    document.querySelectorAll('[data-document-page-size]').forEach((select) => {
        select.addEventListener('change', () => select.form?.requestSubmit());
    });

    document.querySelectorAll('[data-document-export]').forEach((button) => {
        const fields = ['q', 'from', 'to', 'payment_status'].map((name) => button.form.elements.namedItem(name));
        const updateExportButton = () => {
            button.disabled = !fields.some((field) => field && field.value.trim() !== '');
        };
        button.form.addEventListener('input', updateExportButton);
        button.form.addEventListener('change', updateExportButton);
        window.addEventListener('pageshow', updateExportButton);
        updateExportButton();
    });

    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest('a[href]');
        if (!link || link.hasAttribute('download') || link.target === '_blank') return;
        const rawHref = link.getAttribute('href') || '';
        if (rawHref.startsWith('#') || rawHref.startsWith('javascript:') || rawHref.startsWith('mailto:') || rawHref.startsWith('tel:')) return;
        const target = new URL(link.href, window.location.href);
        if (target.origin !== window.location.origin || target.searchParams.has('export') || target.searchParams.has('document')) return;
        const copy = moduleLoaderCopy(target);
        showSystemLoader(copy[0], copy[1], {delay: 180});
    });

    document.querySelectorAll('a[href*="ultra.sistema14.com"], a[href*="old.sistema14.com"]').forEach((link) => {
        link.addEventListener('click', () => {
            showSystemLoader('Abriendo documento', 'Solicitando el archivo a Sistema 14…', {autoHide: 1200});
        });
    });

    const toastStack = document.querySelector('.toast-stack');
    const portalHeader = document.querySelector('.portal-header');
    if (toastStack && portalHeader) {
        const updateToastPosition = () => toastStack.style.setProperty('--toast-header-height', `${portalHeader.offsetHeight}px`);
        updateToastPosition();
        if ('ResizeObserver' in window) new ResizeObserver(updateToastPosition).observe(portalHeader);
    }

    const bindToast = (toast) => {
        let timer;
        const stopTimer = () => window.clearTimeout(timer);
        const dismiss = () => {
            stopTimer();
            if (toast.classList.contains('is-leaving')) return;
            toast.classList.add('is-leaving');
            window.setTimeout(() => toast.remove(), 240);
        };
        toast.querySelector('.toast-close')?.addEventListener('click', dismiss);
        if (!toast.classList.contains('success')) return;
        const startTimer = () => {
            stopTimer();
            if (!toast.matches(':hover, :focus-within')) timer = window.setTimeout(dismiss, 6500);
        };
        toast.addEventListener('pointerenter', stopTimer);
        toast.addEventListener('focusin', stopTimer);
        toast.addEventListener('pointerleave', startTimer);
        toast.addEventListener('focusout', () => window.requestAnimationFrame(startTimer));
        startTimer();
    };
    toastStack?.querySelectorAll('.glass-toast').forEach(bindToast);
    document.querySelector('[data-provider-notice-close]')?.addEventListener('click', (event) => {
        event.currentTarget.closest('.provider-upload-notice')?.remove();
    });

    const recordContextMenu = document.getElementById('recordContextMenu');
    let activeRecordRow = null;
    const closeRecordMenu = () => {
        recordContextMenu.hidden = true;
        recordContextMenu.replaceChildren();
        activeRecordRow?.classList.remove('has-open-menu');
        activeRecordRow = null;
    };
    const openRecordMenu = (row, x, y) => {
        closeRecordMenu();
        const actions = Array.from(row.querySelectorAll('.record-action-source [data-record-action]'));
        if (actions.length === 0) return;
        actions.forEach((original) => {
            const item = document.createElement('button');
            item.type = 'button';
            item.className = 'record-context-item';
            item.setAttribute('role', 'menuitem');
            if (original.hasAttribute('data-action-danger')) item.classList.add('is-danger');
            const actionDisabled = original.hasAttribute('data-action-disabled') || original.disabled;
            if (actionDisabled) {
                item.disabled = true;
                item.classList.add('is-disabled');
                item.setAttribute('aria-disabled', 'true');
            }
            const icon = document.createElement('span');
            if (original.dataset.actionIcon === 'receipt') {
                icon.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2V3Zm3 5h6m-6 4h6"/></svg>';
            } else if (original.dataset.actionIcon === 'document') {
                icon.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h10l3 3v15H6V3Zm10 0v4h4M9 11h6m-6 4h6m-6 4h4"/></svg>';
            } else if (original.dataset.actionIcon === 'mail') {
                icon.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18v12H3V6Zm1 1 8 6 8-6"/></svg>';
            } else {
                icon.textContent = original.dataset.actionIcon || '•';
            }
            const label = document.createElement('span');
            label.textContent = original.dataset.actionLabel || original.textContent.trim();
            item.append(icon, label);
            if (!actionDisabled) {
                item.addEventListener('click', () => {
                    closeRecordMenu();
                    original.click();
                });
            }
            recordContextMenu.appendChild(item);
        });
        recordContextMenu.hidden = false;
        row.classList.add('has-open-menu');
        activeRecordRow = row;
        const width = Math.max(220, recordContextMenu.offsetWidth);
        const height = recordContextMenu.offsetHeight;
        recordContextMenu.style.left = `${Math.max(8, Math.min(window.innerWidth - width - 8, x))}px`;
        recordContextMenu.style.top = `${Math.max(8, Math.min(window.innerHeight - height - 8, y))}px`;
        recordContextMenu.querySelector('button')?.focus();
    };
    document.querySelectorAll('[data-record-row]').forEach((row) => {
        row.addEventListener('contextmenu', (event) => {
            if (event.target.closest('a, button, input, select, textarea')) return;
            event.preventDefault();
            openRecordMenu(row, event.clientX, event.clientY);
        });
        row.querySelector('[data-record-menu-trigger]')?.addEventListener('click', (event) => {
            const rect = event.currentTarget.getBoundingClientRect();
            openRecordMenu(row, rect.right - 220, rect.bottom + 6);
        });
    });
    document.addEventListener('pointerdown', (event) => {
        if (!recordContextMenu.hidden && !recordContextMenu.contains(event.target)
            && !event.target.closest('[data-record-menu-trigger]')) closeRecordMenu();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !recordContextMenu.hidden) closeRecordMenu();
    });

    const prefacturaSelection = document.getElementById('prefacturaSelectionForm');
    if (prefacturaSelection) {
        const selectAll = document.getElementById('prefacturaSelectAll');
        const choices = Array.from(document.querySelectorAll('input[form="prefacturaSelectionForm"]'));
        const removeSelected = prefacturaSelection.querySelector('button[type="submit"]');
        const syncSelection = () => {
            const count = choices.filter((choice) => choice.checked).length;
            selectAll.checked = count > 0 && count === choices.length;
            selectAll.indeterminate = count > 0 && count < choices.length;
            removeSelected.disabled = count === 0;
        };
        selectAll.disabled = choices.length === 0;
        selectAll.addEventListener('change', () => {
            choices.forEach((choice) => { choice.checked = selectAll.checked; });
            syncSelection();
        });
        choices.forEach((choice) => choice.addEventListener('change', syncSelection));
        syncSelection();
    }
    window.addEventListener('resize', closeRecordMenu);
    document.addEventListener('scroll', closeRecordMenu, true);

    document.querySelectorAll('[data-proxy-action]').forEach((button) => {
        button.addEventListener('click', () => document.getElementById(button.dataset.proxyAction)?.click());
    });

    document.querySelectorAll('[data-copy-uuid]').forEach((button) => {
        button.addEventListener('click', async () => {
            const uuid = button.dataset.copyUuid || '';
            if (!uuid) return;
            try {
                let copied = false;
                if (navigator.clipboard?.writeText) {
                    try {
                        await navigator.clipboard.writeText(uuid);
                        copied = true;
                    } catch (error) {
                        copied = false;
                    }
                }
                if (!copied) {
                    const helper = document.createElement('textarea');
                    helper.value = uuid;
                    helper.style.position = 'fixed';
                    helper.style.opacity = '0';
                    document.body.appendChild(helper);
                    helper.select();
                    copied = document.execCommand('copy');
                    helper.remove();
                }
                if (!copied) throw new Error('No se pudo copiar');
                showToast('UUID copiado al portapapeles.', 'success');
            } catch (error) {
                showToast('No fue posible copiar el UUID al portapapeles.');
            }
        });
    });

    const invoiceEmailModal = document.getElementById('invoiceEmailModal');
    const invoiceEmailForm = document.getElementById('invoiceEmailForm');
    const invoiceEmailRecipient = document.getElementById('invoiceEmailRecipient');
    const invoiceEmailInvoiceId = document.getElementById('invoiceEmailInvoiceId');
    const invoiceEmailFolio = document.getElementById('invoiceEmailFolio');
    const invoiceEmailResult = document.getElementById('invoiceEmailResult');
    const invoiceEmailSend = document.getElementById('invoiceEmailSend');
    const invoiceEmailCancel = document.getElementById('invoiceEmailCancel');
    let invoiceEmailSending = false;

    const closeInvoiceEmailModal = () => {
        if (invoiceEmailSending) return;
        invoiceEmailModal.classList.remove('is-visible');
        document.body.classList.remove('has-invoice-email-modal');
        window.setTimeout(() => {
            if (!invoiceEmailModal.classList.contains('is-visible')) invoiceEmailModal.hidden = true;
        }, 220);
    };

    const openInvoiceEmailModal = (button) => {
        invoiceEmailForm.reset();
        invoiceEmailInvoiceId.value = button.dataset.invoiceId || '';
        invoiceEmailFolio.textContent = button.dataset.invoiceFolio || `#${button.dataset.invoiceId || ''}`;
        invoiceEmailRecipient.value = button.dataset.invoiceEmail || '';
        invoiceEmailResult.hidden = true;
        invoiceEmailResult.className = 'invoice-email-result';
        invoiceEmailResult.textContent = '';
        invoiceEmailSend.disabled = false;
        invoiceEmailSend.querySelector('span').textContent = 'Enviar factura';
        invoiceEmailCancel.disabled = false;
        invoiceEmailCancel.textContent = 'Cancelar';
        invoiceEmailSending = false;
        invoiceEmailModal.hidden = false;
        document.body.classList.add('has-invoice-email-modal');
        window.requestAnimationFrame(() => invoiceEmailModal.classList.add('is-visible'));
        window.setTimeout(() => invoiceEmailRecipient.focus(), 80);
    };

    document.querySelectorAll('[data-invoice-email-trigger]').forEach((button) => {
        button.addEventListener('click', () => openInvoiceEmailModal(button));
    });

    invoiceEmailCancel?.addEventListener('click', closeInvoiceEmailModal);
    invoiceEmailModal?.addEventListener('click', (event) => {
        if (event.target === invoiceEmailModal) closeInvoiceEmailModal();
    });

    invoiceEmailForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (invoiceEmailSending || !invoiceEmailForm.reportValidity()) return;
        invoiceEmailSending = true;
        invoiceEmailSend.disabled = true;
        invoiceEmailCancel.disabled = true;
        invoiceEmailSend.querySelector('span').textContent = 'Esperando respuesta…';
        invoiceEmailResult.hidden = false;
        invoiceEmailResult.className = 'invoice-email-result is-waiting';
        invoiceEmailResult.textContent = 'Generando el PDF y esperando la respuesta de Mailchimp Transactional…';
        try {
            const response = await fetch(invoiceEmailForm.dataset.endpoint, {
                method: 'POST',
                body: new FormData(invoiceEmailForm),
                headers: {'Accept': 'application/json'},
            });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || data.result?.message || 'Mailchimp no aceptó el correo.');
            const status = String(data.result?.status || 'sent');
            invoiceEmailResult.className = `invoice-email-result is-success is-${status}`;
            invoiceEmailResult.textContent = data.result?.message || 'Correo aceptado correctamente.';
            invoiceEmailSend.querySelector('span').textContent = status === 'sent' ? 'Enviado correctamente' : 'Aceptado por Mailchimp';
            invoiceEmailCancel.textContent = 'Cerrar';
            invoiceEmailCancel.disabled = false;
            showToast(invoiceEmailResult.textContent, 'success');
        } catch (error) {
            invoiceEmailResult.className = 'invoice-email-result is-error';
            invoiceEmailResult.textContent = error instanceof Error ? error.message : 'No fue posible confirmar el envío.';
            invoiceEmailSend.disabled = false;
            invoiceEmailSend.querySelector('span').textContent = 'Intentar nuevamente';
            invoiceEmailCancel.disabled = false;
            showToast(invoiceEmailResult.textContent, 'error');
        } finally {
            invoiceEmailSending = false;
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && invoiceEmailModal && !invoiceEmailModal.hidden) closeInvoiceEmailModal();
    });

    const complementEmailModal = document.getElementById('complementEmailModal');
    const complementEmailForm = document.getElementById('complementEmailForm');
    const complementEmailRecipient = document.getElementById('complementEmailRecipient');
    const complementEmailComplementId = document.getElementById('complementEmailComplementId');
    const complementEmailFolio = document.getElementById('complementEmailFolio');
    const complementEmailResult = document.getElementById('complementEmailResult');
    const complementEmailSend = document.getElementById('complementEmailSend');
    const complementEmailCancel = document.getElementById('complementEmailCancel');
    let complementEmailSending = false;

    const closeComplementEmailModal = () => {
        if (complementEmailSending) return;
        complementEmailModal.classList.remove('is-visible');
        document.body.classList.remove('has-invoice-email-modal');
        window.setTimeout(() => {
            if (!complementEmailModal.classList.contains('is-visible')) complementEmailModal.hidden = true;
        }, 220);
    };

    const openComplementEmailModal = (button) => {
        complementEmailForm.reset();
        complementEmailComplementId.value = button.dataset.complementId || '';
        complementEmailFolio.textContent = button.dataset.complementFolio || `#${button.dataset.complementId || ''}`;
        complementEmailRecipient.value = button.dataset.complementEmail || '';
        complementEmailResult.hidden = true;
        complementEmailResult.className = 'invoice-email-result';
        complementEmailResult.textContent = '';
        complementEmailSend.disabled = false;
        complementEmailSend.querySelector('span').textContent = 'Enviar complemento';
        complementEmailCancel.disabled = false;
        complementEmailCancel.textContent = 'Cancelar';
        complementEmailSending = false;
        complementEmailModal.hidden = false;
        document.body.classList.add('has-invoice-email-modal');
        window.requestAnimationFrame(() => complementEmailModal.classList.add('is-visible'));
        window.setTimeout(() => complementEmailRecipient.focus(), 80);
    };

    document.querySelectorAll('[data-complement-email-trigger]').forEach((button) => {
        button.addEventListener('click', () => openComplementEmailModal(button));
    });

    complementEmailCancel?.addEventListener('click', closeComplementEmailModal);
    complementEmailModal?.addEventListener('click', (event) => {
        if (event.target === complementEmailModal) closeComplementEmailModal();
    });

    complementEmailForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (complementEmailSending || !complementEmailForm.reportValidity()) return;
        complementEmailSending = true;
        complementEmailSend.disabled = true;
        complementEmailCancel.disabled = true;
        complementEmailSend.querySelector('span').textContent = 'Esperando respuesta…';
        complementEmailResult.hidden = false;
        complementEmailResult.className = 'invoice-email-result is-waiting';
        complementEmailResult.textContent = 'Generando el PDF, adjuntando el XML y esperando la respuesta de Mailchimp Transactional…';
        try {
            const response = await fetch(complementEmailForm.dataset.endpoint, {
                method: 'POST',
                body: new FormData(complementEmailForm),
                headers: {'Accept': 'application/json'},
            });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || data.result?.message || 'Mailchimp no aceptó el correo.');
            const status = String(data.result?.status || 'sent');
            complementEmailResult.className = `invoice-email-result is-success is-${status}`;
            complementEmailResult.textContent = data.result?.message || 'Correo aceptado correctamente.';
            complementEmailSend.querySelector('span').textContent = status === 'sent' ? 'Enviado correctamente' : 'Aceptado por Mailchimp';
            complementEmailCancel.textContent = 'Cerrar';
            complementEmailCancel.disabled = false;
            showToast(complementEmailResult.textContent, 'success');
        } catch (error) {
            complementEmailResult.className = 'invoice-email-result is-error';
            complementEmailResult.textContent = error instanceof Error ? error.message : 'No fue posible confirmar el envío.';
            complementEmailSend.disabled = false;
            complementEmailSend.querySelector('span').textContent = 'Intentar nuevamente';
            complementEmailCancel.disabled = false;
            showToast(complementEmailResult.textContent, 'error');
        } finally {
            complementEmailSending = false;
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && complementEmailModal && !complementEmailModal.hidden) closeComplementEmailModal();
    });

    const invoiceCompany = document.getElementById('invoiceCompany');
    const invoiceClient = document.getElementById('invoiceClient');
    const invoiceReceiver = document.getElementById('invoiceReceiver');
    const invoiceReceiverRegime = document.getElementById('invoiceReceiverRegime');
    const invoiceConcept = document.getElementById('invoiceConcept');
    const invoiceLines = document.getElementById('invoiceLines');
    const invoiceForm = document.getElementById('invoiceForm');
    const invoiceDraft = invoiceForm?.dataset.invoiceDraft ? JSON.parse(invoiceForm.dataset.invoiceDraft) : null;
    let registeredProviderReceiver = invoiceForm?.dataset.providerReceiver || '';
    let preferredProviderReceiver = registeredProviderReceiver;
    const providerDialog = document.getElementById('invoiceProviderDialog');
    const providerDraftKey = 's14-provider-return-invoice';
    let providerDraft = null;
    if (invoiceForm?.hasAttribute('data-provider-return')) {
        try {
            providerDraft = JSON.parse(sessionStorage.getItem(providerDraftKey) || 'null');
            sessionStorage.removeItem(providerDraftKey);
        } catch {
            // La factura se puede abrir aunque el navegador bloquee el almacenamiento de sesión.
        }
    }
    if (providerDialog && typeof providerDialog.showModal === 'function') {
        document.getElementById('openInvoiceProvider')?.addEventListener('click', (event) => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            providerDialog.showModal();
        });
        const closeProviderDialog = providerDialog.querySelector('[data-provider-dialog-close]');
        closeProviderDialog?.addEventListener('click', () => providerDialog.close());
        const uploadForm = providerDialog.querySelector('form');
        const uploadClient = uploadForm?.elements.namedItem('provider_client_id');
        const uploadStatus = uploadForm?.querySelector('[data-provider-saving]');
        const uploadSubmit = uploadForm?.querySelector('button[type="submit"]');
        providerDialog.addEventListener('cancel', (event) => {
            if (uploadSubmit?.disabled) event.preventDefault();
        });
        uploadForm?.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (uploadSubmit.disabled) return;
            if (uploadClient) {
                uploadClient.value = invoiceClient.value;
                if (!uploadClient.value) {
                    uploadStatus.textContent = 'Selecciona una cartera antes de subir la constancia.';
                    uploadStatus.hidden = false;
                    return;
                }
            }
            uploadForm.elements.namedItem('provider_company_id').value = invoiceCompany.value;
            uploadStatus.textContent = 'Subiendo y analizando la constancia…';
            uploadStatus.setAttribute('data-provider-processing', '');
            uploadStatus.hidden = false;
            uploadSubmit.disabled = true;
            if (closeProviderDialog) closeProviderDialog.disabled = true;
            try {
                // El campo oculto "action" oculta la propiedad del formulario.
                const response = await fetch(uploadForm.getAttribute('action'), {
                    method: 'POST', headers: {'Accept': 'application/json'}, body: new FormData(uploadForm),
                });
                const result = await response.json().catch(() => null);
                if (!response.ok || !result?.ok) {
                    throw new Error(result?.message || 'No se pudo guardar la constancia.');
                }
                if (!result.receiver_id) {
                    uploadStatus.textContent = result.message;
                    return;
                }
                registeredProviderReceiver = String(result.receiver_id);
                preferredProviderReceiver = registeredProviderReceiver;
                const issuerId = String(result.company_id || '');
                if (!invoiceCompany.value && issuerId && Array.from(invoiceCompany.options).some((option) => option.value === issuerId)) {
                    invoiceCompany.value = issuerId;
                    invoiceCompany.dispatchEvent(new Event('change', {bubbles: true}));
                } else if (invoiceCompany.value) {
                    await loadInvoiceCatalog('receivers', invoiceClient.value, invoiceReceiver);
                }
                uploadForm.reset();
                uploadStatus.hidden = true;
                providerDialog.close();
                showToast(result.message, 'success');
            } catch (error) {
                uploadStatus.textContent = error instanceof Error ? error.message : 'No se pudo guardar la constancia.';
            } finally {
                uploadStatus.removeAttribute('data-provider-processing');
                uploadSubmit.disabled = false;
                if (closeProviderDialog) closeProviderDialog.disabled = false;
            }
        });
    }
    const addInvoiceConcept = document.getElementById('addInvoiceConcept');
    const invoiceConceptModal = document.getElementById('invoiceConceptModal');
    const invoiceConceptClose = document.getElementById('invoiceConceptClose');
    const invoiceConceptCancel = document.getElementById('invoiceConceptCancel');
    const saveInvoiceConcept = document.getElementById('saveInvoiceConcept');
    const invoiceConceptTitle = document.getElementById('invoiceConceptTitle');
    const invoiceConceptDescription = document.getElementById('invoiceConceptDescription');
    const invoiceConceptQuantity = document.getElementById('invoiceConceptQuantity');
    const invoiceConceptPrice = document.getElementById('invoiceConceptPrice');
    const invoiceConceptTax = document.getElementById('invoiceConceptTax');
    const invoiceConceptHint = document.getElementById('invoiceConceptHint');
    const invoiceConceptPreviewTotal = document.getElementById('invoiceConceptPreviewTotal');
    const invoiceType = document.getElementById('invoiceType');
    const invoiceTypeSwitch = document.getElementById('invoiceTypeSwitch');
    const invoiceTypeLabel = document.getElementById('invoiceTypeLabel');
    const invoiceTypeHint = document.getElementById('invoiceTypeHint');
    const invoiceMethod = document.getElementById('invoiceMethod');
    const invoicePaymentForm = document.getElementById('invoicePaymentForm');
    const invoicePaymentFormField = document.getElementById('invoicePaymentFormField');
    const invoiceFixedPaymentForm = document.getElementById('invoiceFixedPaymentForm');
    const invoiceUse = document.getElementById('invoiceUse');
    const invoiceCurrency = document.getElementById('invoiceCurrency');
    const invoiceManualPayment = document.getElementById('invoiceManualPayment');
    const invoicePaymentCatalogStatus = document.getElementById('invoicePaymentCatalogStatus');
    const invoicePrefilledPayment = invoiceForm?.querySelector('[data-invoice-prefilled-payment]');
    const invoicePaymentContext = invoiceForm?.querySelector('[data-invoice-payment-context]');
    const invoiceVoucherType = document.getElementById('invoiceVoucherType');
    const invoiceAdvancedFields = Array.from(document.querySelectorAll('[data-invoice-advanced]'));
    const invoiceRetention = document.getElementById('invoiceRetention');
    const importInvoiceCapture = document.getElementById('importInvoiceCapture');
    const invoiceImportModal = document.getElementById('invoiceImportModal');
    const invoiceImportClose = document.getElementById('invoiceImportClose');
    const invoiceImportCancel = document.getElementById('invoiceImportCancel');
    const invoiceImportHtml = document.getElementById('invoiceImportHtml');
    const invoiceImportStatus = document.getElementById('invoiceImportStatus');
    const processInvoiceImport = document.getElementById('processInvoiceImport');
    const invoiceMoney = new Intl.NumberFormat('es-MX', {style: 'currency', currency: 'MXN'});
    let editingInvoiceLine = null;
    let invoiceConceptPreviousFocus = null;
    let invoiceImportPreviousFocus = null;
    const fiscalPageParams = new URLSearchParams(window.location.search);
    const movementCompany = fiscalPageParams.get('movement_company');
    const fiscalFormUrl = (module, data) => {
        const url = new URL(window.location.href);
        url.search = '';
        url.searchParams.set(module, 'create');
        url.searchParams.set('data', data);
        if (movementCompany) {
            url.searchParams.set('movement_company', movementCompany);
            const paymentId = fiscalPageParams.get('payment_id');
            if (paymentId) url.searchParams.set('payment_id', paymentId);
        }
        return url;
    };

    const visibleMovementSearch = document.querySelector('[data-visible-movement-search]');
    const visibleMovementInput = visibleMovementSearch?.querySelector('[data-visible-movement-input]');
    const visibleMovementStatus = visibleMovementSearch?.querySelector('[data-visible-movement-status]');
    const visibleMovementBody = document.querySelector('[data-visible-movement-body]');
    if (visibleMovementSearch && visibleMovementInput && visibleMovementBody) {
        const localOnly = visibleMovementSearch.hasAttribute('data-local-movement-search');
        const visibleMovementRows = Array.from(visibleMovementBody.querySelectorAll('[data-visible-search-row]'));
        const visibleMovementEmpty = visibleMovementBody.querySelector('[data-visible-search-empty]');
        const discardTimers = new Map();
        const foldVisibleSearch = (value) => String(value || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLocaleLowerCase('es-MX');
        const normalizeVisibleSearch = (value) => foldVisibleSearch(value)
            .replace(/\s+/g, ' ')
            .trim();
        const movementSearchAmount = (input) => {
            let amount = input.replace(/[\s$]/g, '');
            if (/^[+-]?\d{1,3}(?:,\d{3})+(?:\.\d+)?$/.test(amount)) {
                amount = amount.replace(/,/g, '');
            } else if (/^[+-]?\d{1,3}(?:\.\d{3})+,\d+$/.test(amount)) {
                amount = amount.replace(/\./g, '').replace(',', '.');
            } else if (/^[+-]?\d+,\d{1,2}$/.test(amount)) {
                amount = amount.replace(',', '.');
            }
            return /^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?$/i.test(amount) && Number.isFinite(Number(amount))
                ? Number(amount) : null;
        };
        visibleMovementRows.forEach((row) => {
            row.dataset.normalizedVisibleSearch = normalizeVisibleSearch(row.dataset.visibleSearchText);
        });

        const showVisibleMovementRow = (row) => {
            window.clearTimeout(discardTimers.get(row));
            discardTimers.delete(row);
            row.classList.remove('is-visible-search-discarded');
            row.removeAttribute('aria-hidden');
            if (row.hidden) {
                row.hidden = false;
                row.classList.add('is-visible-search-restored');
                window.requestAnimationFrame(() => row.classList.remove('is-visible-search-restored'));
            }
        };
        const discardVisibleMovementRow = (row) => {
            window.clearTimeout(discardTimers.get(row));
            if (row.hidden) return;
            row.classList.add('is-visible-search-discarded');
            row.setAttribute('aria-hidden', 'true');
            const timer = window.setTimeout(() => {
                row.hidden = true;
                row.classList.remove('is-visible-search-discarded');
                discardTimers.delete(row);
            }, 170);
            discardTimers.set(row, timer);
        };
        const filterVisibleMovements = () => {
            const input = visibleMovementInput.value.trim();
            const quoted = /^"([^"]*)"$/.exec(input);
            const query = normalizeVisibleSearch(input);
            const terms = query.split(' ').filter(Boolean);
            const clientQuery = quoted ? foldVisibleSearch(quoted[1]) : null;
            const amount = quoted ? null : movementSearchAmount(input);
            const exactAmountRows = new Set();
            let matches = 0;
            visibleMovementRows.forEach((row) => {
                const searchable = row.dataset.normalizedVisibleSearch || '';
                const hasExactAmount = amount !== null && row.dataset.visibleSearchAmount !== ''
                    && Number(row.dataset.visibleSearchAmount) === amount;
                if (hasExactAmount) exactAmountRows.add(row);
                const matchesRow = clientQuery !== null
                    ? foldVisibleSearch(row.dataset.visibleSearchClient).includes(clientQuery)
                    : hasExactAmount || terms.every((term) => searchable.includes(term));
                if (matchesRow) {
                    matches += 1;
                    showVisibleMovementRow(row);
                } else {
                    discardVisibleMovementRow(row);
                }
            });
            const sortedRows = [...exactAmountRows, ...visibleMovementRows.filter((row) => !exactAmountRows.has(row))];
            let nextRow = visibleMovementEmpty;
            for (let index = sortedRows.length - 1; index >= 0; index--) {
                const row = sortedRows[index];
                if (row.nextElementSibling !== nextRow) visibleMovementBody.insertBefore(row, nextRow);
                nextRow = row;
            }
            if (visibleMovementEmpty) visibleMovementEmpty.hidden = matches !== 0;
            if (visibleMovementStatus) {
                visibleMovementStatus.textContent = localOnly
                    ? (query
                        ? `${matches} de ${visibleMovementRows.length} movimientos pendientes coinciden.`
                        : `${visibleMovementRows.length} movimientos pendientes. Escribe para filtrar.`)
                    : query
                    ? `${matches} de ${visibleMovementRows.length} registros visibles coinciden. Presiona Enter para buscar en todo el historial.`
                    : `${visibleMovementRows.length} registros visibles. Escribe para filtrar esta página; presiona Enter para buscar en todo el historial.`;
            }
        };
        visibleMovementInput.addEventListener('input', filterVisibleMovements);
        visibleMovementInput.addEventListener('search', filterVisibleMovements);
        visibleMovementSearch.addEventListener('submit', (event) => {
            if (event.submitter?.name === 'export') return;
            if (localOnly) {
                event.preventDefault();
                filterVisibleMovements();
                return;
            }
            if (visibleMovementStatus) visibleMovementStatus.textContent = 'Buscando en todo el historial…';
            visibleMovementSearch.classList.add('is-searching-history');
        });
        if (localOnly && visibleMovementInput.value) filterVisibleMovements();
    }

    document.querySelectorAll('[data-company-filter]').forEach((filter) => {
        const form = filter.closest('form');
        const checkboxes = Array.from(filter.querySelectorAll('[data-company-filter-checkbox]'));
        const options = Array.from(filter.querySelectorAll('[data-company-filter-option]'));
        const count = filter.querySelector('[data-company-filter-count]');
        const live = filter.querySelector('[data-company-filter-live]');
        const search = filter.querySelector('[data-company-filter-search]');
        const empty = filter.querySelector('[data-company-filter-empty]');
        const normalize = (value) => String(value || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLocaleLowerCase('es-MX')
            .trim();
        const updateCount = () => {
            const selected = checkboxes.filter((checkbox) => checkbox.checked).length;
            count.textContent = selected === checkboxes.length ? 'Todas' : `${selected} de ${checkboxes.length}`;
            live.textContent = `${selected} empresa${selected === 1 ? '' : 's'} seleccionada${selected === 1 ? '' : 's'}`;
        };
        const setAll = (checked) => {
            checkboxes.forEach((checkbox) => { checkbox.checked = checked; });
            updateCount();
        };
        filter.querySelector('[data-company-filter-all]')?.addEventListener('click', () => setAll(true));
        filter.querySelector('[data-company-filter-none]')?.addEventListener('click', () => setAll(false));
        checkboxes.forEach((checkbox) => checkbox.addEventListener('change', updateCount));
        search?.addEventListener('input', () => {
            const query = normalize(search.value);
            let visible = 0;
            options.forEach((option) => {
                const matches = query === '' || normalize(option.textContent).includes(query);
                option.hidden = !matches;
                if (matches) visible++;
            });
            if (empty) empty.hidden = visible !== 0;
        });
        search?.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') event.preventDefault();
        });
        form?.addEventListener('submit', () => {
            form.querySelectorAll('[data-generated-company-exclusion]').forEach((input) => input.remove());
            checkboxes.filter((checkbox) => !checkbox.checked).forEach((checkbox) => {
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'company_exclude[]';
                hidden.value = checkbox.value;
                hidden.dataset.generatedCompanyExclusion = 'true';
                form.appendChild(hidden);
            });
        });
        filter.addEventListener('toggle', () => {
            if (filter.open) window.requestAnimationFrame(() => search?.focus());
        });
        document.addEventListener('pointerdown', (event) => {
            if (filter.open && !filter.contains(event.target)) filter.open = false;
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && filter.open) {
                filter.open = false;
                filter.querySelector('summary')?.focus();
            }
        });
        updateCount();
    });

    const fiscalRegimeNames = {
        '601': 'General de Ley Personas Morales',
        '603': 'Personas Morales con Fines no Lucrativos',
        '605': 'Sueldos y Salarios e Ingresos Asimilados a Salarios',
        '606': 'Arrendamiento',
        '607': 'Régimen de Enajenación o Adquisición de Bienes',
        '608': 'Demás ingresos',
        '609': 'Consolidación',
        '610': 'Residentes en el Extranjero sin Establecimiento Permanente en México',
        '611': 'Ingresos por Dividendos (socios y accionistas)',
        '612': 'Personas Físicas con Actividades Empresariales y Profesionales',
        '614': 'Ingresos por intereses',
        '615': 'Régimen de los ingresos por obtención de premios',
        '616': 'Sin obligaciones fiscales',
        '620': 'Sociedades Cooperativas de Producción que optan por diferir sus ingresos',
        '621': 'Incorporación Fiscal',
        '622': 'Actividades Agrícolas, Ganaderas, Silvícolas y Pesqueras',
        '623': 'Opcional para Grupos de Sociedades',
        '624': 'Coordinados',
        '625': 'Régimen de las Actividades Empresariales con ingresos a través de Plataformas Tecnológicas',
        '626': 'Régimen Simplificado de Confianza',
        '628': 'Hidrocarburos',
        '629': 'De los Regímenes Fiscales Preferentes y de las Empresas Multinacionales',
        '630': 'Enajenación de acciones en bolsa de valores',
    };

    const updateInvoiceReceiverRegime = () => {
        if (!invoiceReceiverRegime) return;
        const option = invoiceReceiver?.options[invoiceReceiver.selectedIndex];
        const regime = String(option?.dataset.regime || '').trim();
        invoiceReceiverRegime.textContent = regime
            ? `Régimen fiscal: ${regime} · ${fiscalRegimeNames[regime] || 'Régimen fiscal registrado'}`
            : (option?.value ? 'Sin régimen fiscal registrado' : '');
    };

    const selectInvoiceCode = (select, code) => {
        const option = Array.from(select?.options || []).find((item) => item.dataset.code === code);
        if (option) select.value = option.value;
    };

    let paymentFormBeforePpd = null;
    const syncInvoicePaymentFields = () => {
        if (!invoicePaymentForm || !invoiceTypeSwitch) return;
        const complete = invoiceTypeSwitch.checked;
        const method = invoiceMethod.selectedOptions[0]?.dataset.code;
        const isDeferred = complete && method === 'PPD';
        if (invoiceManualPayment) {
            invoiceManualPayment.disabled = isDeferred || invoiceManualPayment.options.length <= 1;
            invoiceManualPayment.closest('label').hidden = isDeferred;
            if (isDeferred) invoiceManualPayment.value = '';
        }
        if (invoicePrefilledPayment) {
            invoicePrefilledPayment.disabled = isDeferred || invoicePrefilledPayment.dataset.invoicePrefilledPayment !== invoiceCompany.value;
            if (invoicePaymentContext) invoicePaymentContext.hidden = invoicePrefilledPayment.disabled;
        }
        invoicePaymentForm.disabled = isDeferred;
        invoiceFixedPaymentForm.disabled = !isDeferred;
        if (isDeferred) {
            invoicePaymentFormField.title = 'Las facturas con método PPD solo admiten la forma de pago 99 · Por definir.';
        } else {
            invoicePaymentFormField.removeAttribute('title');
        }
        const options = Array.from(invoicePaymentForm.options);
        options.forEach((option) => {
            const code = option.dataset.code;
            option.disabled = !complete && ['30', '99'].includes(code);
        });
        if (isDeferred) {
            paymentFormBeforePpd ??= invoicePaymentForm.value;
            invoicePaymentForm.value = options.find((option) => option.dataset.code === '99')?.value || '';
            invoiceFixedPaymentForm.value = invoicePaymentForm.value;
            syncInvoiceSubmitActions();
            return;
        }
        if (paymentFormBeforePpd !== null) {
            invoicePaymentForm.value = paymentFormBeforePpd;
            paymentFormBeforePpd = null;
        }
        if (invoicePaymentForm.selectedOptions[0]?.disabled) {
            invoicePaymentForm.value = options.find((option) => option.value && !option.disabled)?.value || '';
        }
        syncInvoiceSubmitActions();
    };

    const syncInvoiceType = () => {
        if (!invoiceTypeSwitch || !invoiceType) return;
        const complete = invoiceTypeSwitch.checked;
        invoiceType.value = complete ? 'completa' : 'sencilla';
        if (invoiceTypeLabel) invoiceTypeLabel.textContent = complete ? 'Factura avanzada' : 'Factura sencilla';
        if (invoiceTypeHint) {
            invoiceTypeHint.textContent = complete
                ? 'Configura los datos fiscales y de pago del comprobante.'
                : 'Ingreso en MXN · PUE · G03 · Sin retenciones';
        }
        invoiceAdvancedFields.forEach((field) => { field.hidden = !complete; });
        if (!complete) {
            selectInvoiceCode(invoiceMethod, 'PUE');
            selectInvoiceCode(invoiceUse, 'G03');
            selectInvoiceCode(invoiceCurrency, 'MXN');
            if (invoiceVoucherType) invoiceVoucherType.value = 'I';
            if (invoiceRetention) invoiceRetention.value = 'No';
        }
        syncInvoicePaymentFields();
        recalculateInvoice();
    };

    const missingInvoiceConceptMessage = 'Agrega al menos un concepto para guardar o timbrar la factura.';
    let invoiceDraftReady = !invoiceDraft;
    let invoiceTotalCents = 0;
    const invoiceMovementTotalStatus = invoiceForm?.querySelector('[data-invoice-movement-total-status]');
    const invoiceMovementAmountCents = () => {
        const amount = invoiceForm?.dataset.reconciliationAmount
            ?? invoiceManualPayment?.selectedOptions[0]?.dataset.amount;
        return amount === undefined ? null : Math.round(Number(amount) * 100);
    };
    const syncInvoiceSubmitActions = () => {
        const hasConcepts = Boolean(invoiceLines?.querySelector('tr[data-invoice-line]'));
        const movementAmount = invoiceMovementAmountCents();
        const amountMismatch = movementAmount !== null && invoiceTotalCents !== movementAmount;
        if (invoiceMovementTotalStatus) {
            invoiceMovementTotalStatus.hidden = !hasConcepts || !amountMismatch;
            invoiceMovementTotalStatus.textContent = amountMismatch
                ? `El total de la factura debe ser igual al importe del movimiento (${invoiceMoney.format(movementAmount / 100)}).`
                : '';
        }
        const canSubmit = invoiceDraftReady && invoiceConcept && !invoiceConcept.disabled && hasConcepts && !amountMismatch;
        const hasReceiver = invoiceReceiver && !invoiceReceiver.disabled && Boolean(invoiceReceiver.value);
        invoiceForm?.querySelectorAll('[data-invoice-submit]').forEach((button) => {
            button.disabled = !canSubmit || (button.name === 'stamp_on_save' && !hasReceiver);
        });
    };

    const invoiceLineAmounts = ({quantity, price, tax}) => {
        const gross = Math.round(quantity * price * 100) / 100;
        const net = Math.round(quantity * (tax > 0 ? price / (1 + tax / 100) : price) * 100) / 100;
        const retained = invoiceRetention?.value === 'Si' && tax > 0
            ? Math.round(net * 0.04 * 1000000) / 1000000 : 0;
        return {gross, net, retained};
    };

    const invoiceRowAmounts = (row) => invoiceLineAmounts({
        quantity: Number(row.querySelector('[name="quantity[]"]').value),
        price: Number(row.querySelector('[name="unit_price[]"]').value),
        tax: Number(row.querySelector('[name="tax_rate[]"]').value),
    });

    const invoiceTotals = (lines) => {
        let subtotal = 0;
        let grossTotal = 0;
        let retainedTax = 0;
        lines.forEach(({gross, net, retained}) => {
            subtotal += net;
            grossTotal += gross;
            retainedTax += retained;
        });
        retainedTax = Math.round(retainedTax * 100) / 100;
        return {subtotal, taxTotal: grossTotal - subtotal, retainedTax, totalCents: Math.round((grossTotal - retainedTax) * 100)};
    };

    const recalculateInvoice = () => {
        if (!invoiceLines) return;
        const lines = Array.from(invoiceLines.querySelectorAll('tr[data-invoice-line]'), (row) => {
            const amounts = invoiceRowAmounts(row);
            row.querySelector('[data-line-total]').textContent = invoiceMoney.format(amounts.gross);
            return amounts;
        });
        const {subtotal, taxTotal, retainedTax, totalCents} = invoiceTotals(lines);
        document.getElementById('invoiceSubtotal').textContent = invoiceMoney.format(subtotal);
        document.getElementById('invoiceTax').textContent = invoiceMoney.format(taxTotal);
        document.getElementById('invoiceRetainedTax').textContent = invoiceMoney.format(-retainedTax);
        invoiceTotalCents = totalCents;
        document.getElementById('invoiceTotal').textContent = invoiceMoney.format(invoiceTotalCents / 100);
        syncInvoiceSubmitActions();
    };

    const setInvoiceConceptAvailability = (available) => {
        if (addInvoiceConcept) addInvoiceConcept.disabled = !available;
        if (importInvoiceCapture) importInvoiceCapture.disabled = !available;
        syncInvoiceSubmitActions();
    };

    const invoiceCatalogRequests = new WeakMap();
    const loadInvoiceCatalog = async (type, id, select) => {
        const isComplementReceiver = type === 'receivers' && select?.id === 'complementReceiver';
        const allowAllComplementReceivers = isComplementReceiver && select.form.hasAttribute('data-total-invoice');
        const isInvoiceReceiver = select === invoiceReceiver;
        const depositPaymentId = isComplementReceiver
            ? document.querySelector('#complementForm[data-prefill-payment-maximum] [name="payment_id"]')?.value : '';
        const companyId = isComplementReceiver ? document.getElementById('complementCompany')?.value : invoiceCompany?.value;
        const status = type === 'concepts'
            ? invoiceLines?.querySelector('.invoice-empty .empty')
            : document.getElementById(isComplementReceiver ? 'complementReceiverCatalogStatus' : 'invoiceReceiverCatalogStatus');
        const showStatus = (message) => {
            if (status) status.textContent = message;
        };
        invoiceCatalogRequests.get(select)?.abort();
        const request = new AbortController();
        invoiceCatalogRequests.set(select, request);
        select.disabled = true;
        if (isInvoiceReceiver) syncInvoiceSubmitActions();
        if (type === 'concepts') {
            setInvoiceConceptAvailability(false);
        }
        select.innerHTML = '<option value="">Cargando…</option>';
        if (type === 'receivers') updateInvoiceReceiverRegime();
        if (!id || (type === 'receivers' && !companyId)) {
            const prerequisite = !id && type === 'receivers' ? 'una cartera' : 'una empresa emisora';
            const message = `Selecciona primero ${prerequisite}.`;
            select.innerHTML = '<option value=""></option>';
            select.options[0].textContent = message;
            showStatus(type === 'concepts' ? message : '');
            if (type === 'receivers') updateInvoiceReceiverRegime();
            return;
        }
        showStatus(type === 'concepts' ? 'Cargando conceptos de la empresa emisora…' : 'Cargando razones sociales…');
        try {
            const parameter = type === 'receivers' ? 'client' : 'company';
            const url = fiscalFormUrl(isComplementReceiver ? 'complement' : 'invoice', type);
            url.searchParams.set(parameter, id);
            if (isComplementReceiver) {
                url.searchParams.set('company_id', companyId);
                if (depositPaymentId) url.searchParams.set('payment_id', depositPaymentId);
            } else if (isInvoiceReceiver) {
                url.searchParams.set('company', companyId);
            }
            const response = await fetch(url, {headers: {'Accept': 'application/json'}, signal: request.signal});
            const result = await response.json().catch(() => null);
            if (request.signal.aborted) return;
            if (!response.ok || !result?.ok || !Array.isArray(result.data)) {
                throw new Error(result?.message || 'No fue posible cargar el catálogo. Recarga la página e inténtalo de nuevo.');
            }
            select.innerHTML = '<option value="">Seleccionar…</option>';
            let liveReceiverGroup = null;
            let unavailableReceiverGroup = null;
            if (isComplementReceiver) {
                liveReceiverGroup = document.createElement('optgroup');
                liveReceiverGroup.label = 'Con facturas PPD disponibles para el RFC';
                unavailableReceiverGroup = document.createElement('optgroup');
                unavailableReceiverGroup.label = 'Sin documentos vivos para el RFC';
                unavailableReceiverGroup.disabled = !allowAllComplementReceivers;
            }
            result.data.forEach((item) => {
                const option = document.createElement('option');
                option.value = item.id;
                if (type === 'receivers') {
                    const hasLiveDocuments = Number(item.documentos_vivos) > 0;
                    const hasMatches = Number(item.coincidencias_sin_saldo) > 0;
                    option.textContent = `${item.rfc} · ${item.razon_social} · ${item.clave_corta}`;
                    option.dataset.regime = item.regimen_fiscal || '';
                    if (isComplementReceiver) {
                        option.disabled = !allowAllComplementReceivers && !hasLiveDocuments && !hasMatches;
                        option.textContent += hasLiveDocuments ? ` · ${Number(item.documentos_vivos)} PPD con saldo`
                            : (hasMatches ? ' · Coincidencias sin saldo · Solo consulta' : ' · Sin documentos para este RFC');
                        option.dataset.documentsLive = String(Math.max(0, Number(item.documentos_vivos) || 0));
                        (hasLiveDocuments || hasMatches ? liveReceiverGroup : unavailableReceiverGroup).appendChild(option);
                        return;
                    }
                } else {
                    option.textContent = `${item.clave_sat} · ${item.concepto}`;
                    option.dataset.description = item.concepto;
                    option.dataset.code = item.clave_sat;
                    option.dataset.unit = item.clave_unidad_medida;
                    option.dataset.tax = item.impuesto;
                    option.dataset.applies = item.aplica_iva;
                }
                select.appendChild(option);
            });
            if (isComplementReceiver) {
                if (liveReceiverGroup.children.length > 0) select.appendChild(liveReceiverGroup);
                if (unavailableReceiverGroup.children.length > 0) select.appendChild(unavailableReceiverGroup);
            }
            select.disabled = isComplementReceiver && !allowAllComplementReceivers
                ? liveReceiverGroup.children.length === 0 : result.data.length === 0;
            const emptyMessage = type === 'concepts'
                ? 'Esta empresa emisora no tiene conceptos registrados. Registra un concepto en su catálogo o selecciona otra empresa.'
                : isComplementReceiver
                    ? (depositPaymentId ? 'Esta empresa no tiene razones sociales con PPD pendientes ni coincidencias por importe.'
                        : 'Esta empresa emisora no tiene razones sociales con facturas PPD pendientes.')
                    : 'Esta empresa emisora no tiene razones sociales o claves cortas disponibles para tu cartera.';
            showStatus(select.disabled ? emptyMessage : type === 'concepts' ? missingInvoiceConceptMessage : '');
            if (type === 'concepts') {
                setInvoiceConceptAvailability(!select.disabled);
            }
            if (select.disabled) {
                select.options[0].textContent = type === 'concepts' ? 'Sin conceptos disponibles' : 'Sin razones sociales disponibles';
            } else if (isInvoiceReceiver) {
                if (preferredProviderReceiver) {
                    if (result.data.some((receiver) => String(receiver.id) === preferredProviderReceiver)) {
                        select.value = preferredProviderReceiver;
                        preferredProviderReceiver = '';
                    } else {
                        select.options[0].textContent = 'El proveedor agregado no está disponible con esta emisora';
                    }
                } else if (!invoiceDraft && !providerDraft && result.data.length === 1) {
                    select.value = String(result.data[0].id);
                }
            }
            if (isInvoiceReceiver) select.dispatchEvent(new Event('change', {bubbles: true}));
        } catch (error) {
            if (request.signal.aborted) return;
            select.disabled = true;
            select.innerHTML = '<option value="">Error al cargar</option>';
            showStatus(type === 'concepts'
                ? 'No se pudo consultar el catálogo de conceptos. Vuelve a seleccionar la empresa o recarga la página.'
                : 'No se pudieron consultar las razones sociales. Vuelve a seleccionar la empresa o recarga la página.');
            if (type === 'concepts') {
                setInvoiceConceptAvailability(false);
            }
            if (type === 'receivers') updateInvoiceReceiverRegime();
            showToast(error instanceof Error ? error.message : 'No fue posible cargar el catálogo.', 'error');
        }
    };

    const loadPaymentMovements = async ({module, select, status, companyId, clientId, preferredPaymentId = ''}) => {
        if (!select) return;
        invoiceCatalogRequests.get(select)?.abort();
        select.options.length = 1;
        select.value = '';
        select.disabled = true;
        if (module === 'invoice') syncInvoiceSubmitActions();
        if (!companyId) {
            status.textContent = 'Selecciona una empresa emisora para consultar sus movimientos.';
            return;
        }
        if (!clientId) {
            status.textContent = 'Selecciona una cartera para consultar sus movimientos.';
            return;
        }
        const request = new AbortController();
        invoiceCatalogRequests.set(select, request);
        status.textContent = 'Cargando movimientos de la empresa emisora…';
        try {
            const url = fiscalFormUrl(module, 'payments');
            url.searchParams.set(module === 'invoice' ? 'company' : 'company_id', companyId);
            url.searchParams.set('client', clientId);
            const response = await fetch(url, {headers: {'Accept': 'application/json'}, signal: request.signal});
            const result = await response.json();
            if (request.signal.aborted) return;
            if (!response.ok || !result?.ok || !Array.isArray(result.data)) {
                throw new Error('No fue posible consultar los movimientos.');
            }
            result.data.forEach(({id, label, amount}) => {
                const option = new Option(label, id);
                if (Number.isFinite(amount)) option.dataset.amount = String(amount);
                select.add(option);
            });
            if (result.data.some(({id}) => String(id) === String(preferredPaymentId))) {
                select.value = String(preferredPaymentId);
            }
            select.disabled = result.data.length === 0;
            status.textContent = select.disabled
                ? 'Esta empresa emisora no tiene movimientos disponibles para asociar.' : '';
            if (module === 'invoice') syncInvoicePaymentFields();
        } catch {
            if (request.signal.aborted) return;
            status.textContent = 'No se pudieron consultar los movimientos. Vuelve a seleccionar la empresa emisora.';
        }
    };

    const loadInvoicePayments = (preferredPaymentId) => {
        if (invoicePrefilledPayment) syncInvoicePaymentFields();
        return loadPaymentMovements({module: 'invoice', select: invoiceManualPayment,
            status: invoicePaymentCatalogStatus, companyId: invoiceCompany.value,
            clientId: invoiceClient.value, preferredPaymentId});
    };

    invoiceClient?.addEventListener('change', () => {
        updateInvoiceReceiverRegime();
        loadInvoiceCatalog('receivers', invoiceClient.value, invoiceReceiver);
        loadInvoicePayments();
    });
    invoiceReceiver?.addEventListener('change', () => {
        updateInvoiceReceiverRegime();
        syncInvoiceSubmitActions();
    });
    invoiceTypeSwitch?.addEventListener('change', syncInvoiceType);
    invoiceManualPayment?.addEventListener('change', syncInvoiceSubmitActions);
    invoiceMethod?.addEventListener('change', syncInvoicePaymentFields);
    invoiceCompany?.addEventListener('change', () => {
        if (invoiceConceptModal && !invoiceConceptModal.hidden) closeInvoiceConceptModal();
        if (invoiceImportModal && !invoiceImportModal.hidden) closeInvoiceImportModal();
        invoiceLines.querySelectorAll('tr[data-invoice-line]').forEach((row) => row.remove());
        if (!invoiceLines.querySelector('.invoice-empty')) {
            const empty = document.createElement('tr');
            empty.className = 'invoice-empty';
            empty.innerHTML = '<td colspan="6" class="empty" role="status"></td>';
            invoiceLines.appendChild(empty);
        }
        loadInvoiceCatalog('concepts', invoiceCompany.value, invoiceConcept);
        loadInvoiceCatalog('receivers', invoiceClient.value, invoiceReceiver);
        loadInvoicePayments();
        recalculateInvoice();
    });

    const invoiceFormState = invoiceDraft || providerDraft;
    if (invoiceFormState) {
        invoiceTypeSwitch.checked = invoiceFormState.tipo_factura === 'completa';
        invoiceMethod.value = String(invoiceFormState.method_id ?? '');
        invoicePaymentForm.value = String(invoiceFormState.form_id ?? '');
        invoiceUse.value = String(invoiceFormState.use_id ?? '');
        invoiceCurrency.value = String(invoiceFormState.currency_id ?? '');
        invoiceVoucherType.value = invoiceFormState.voucher_type || 'I';
        invoiceRetention.value = invoiceFormState.retention === 'Si' ? 'Si' : 'No';
    }
    if (invoiceForm) {
        const loadingReceivers = loadInvoiceCatalog('receivers', invoiceClient.value, invoiceReceiver);
        const loadingConcepts = loadInvoiceCatalog('concepts', invoiceCompany.value, invoiceConcept);
        if (invoiceFormState) {
            Promise.all([loadingReceivers, loadingConcepts]).then(() => {
                if (invoiceDraft && invoiceConcept.disabled) return;
                if (!registeredProviderReceiver && !invoiceReceiver.disabled) {
                    const receiverId = String(invoiceFormState.receiver_id ?? '');
                    invoiceReceiver.value = Array.from(invoiceReceiver.options).some((option) => option.value === receiverId) ? receiverId : '';
                    invoiceReceiver.dispatchEvent(new Event('change', {bubbles: true}));
                }
                const options = new Map(Array.from(invoiceConcept.options, (option) => [option.value, option]));
                if (invoiceFormState.details.some((detail) => !options.has(String(detail.concept_id)))) {
                    showToast('Hay conceptos de la captura que no están disponibles para esta emisora.', 'error');
                    return;
                }
                if (invoiceFormState.details.length) invoiceLines.querySelector('.invoice-empty')?.remove();
                for (const detail of invoiceFormState.details) {
                    const row = document.createElement('tr');
                    invoiceLines.appendChild(row);
                    renderInvoiceLine(row, options.get(String(detail.concept_id)), detail);
                }
                invoiceDraftReady = true;
                syncInvoiceSubmitActions();
            });
        }
    }
    if (invoiceForm) {
        syncInvoiceType();
        loadInvoicePayments(providerDraft?.payment_id);
    }

    const invoiceAmountLimitMessage = (additionalLines, excludedRow = null) => {
        const movementAmount = invoiceMovementAmountCents();
        if (movementAmount === null) return '';
        const lines = Array.from(invoiceLines.querySelectorAll('tr[data-invoice-line]'))
            .filter((row) => row !== excludedRow).map(invoiceRowAmounts);
        const {totalCents} = invoiceTotals(lines.concat(additionalLines.map(invoiceLineAmounts)));
        return totalCents > movementAmount
            ? `El total de la factura no puede superar el importe del movimiento (${invoiceMoney.format(movementAmount / 100)}).`
            : '';
    };

    const formatMoneyDecimal = (value) => {
        const decimalPoint = value.indexOf('.');
        const integer = decimalPoint === -1 ? value : value.slice(0, decimalPoint);
        const fraction = decimalPoint === -1 ? '' : value.slice(decimalPoint);
        return integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + fraction;
    };

    const readMoneyAmount = (value) => {
        const decimal = value.trim();
        if (!/^(?:(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d{0,2})?|\.\d{1,2})$/.test(decimal)) return NaN;
        const amount = Number(decimal.replaceAll(',', ''));
        return Number.isFinite(amount) ? amount : NaN;
    };

    const formatMoneyInput = (event) => {
        const input = event.currentTarget;
        const {value, selectionStart, selectionEnd} = input;
        const replacesAmount = event.data === value && value.length > 1;
        let decimal = value;
        if (replacesAmount) {
            decimal = value.trim();
            if (/^\d+,\d{1,2}$/.test(decimal)) decimal = decimal.replace(',', '.');
            if (decimal.includes(',') && !/^\d{1,3}(?:,\d{3})+(?:\.\d*)?$/.test(decimal)) return;
        } else if (event.data === ',' && selectionStart === value.length && !value.includes('.')) {
            decimal = value.slice(0, -1) + '.';
        }
        const plain = decimal.replaceAll(',', '');
        if (!/^\d*(?:\.\d*)?$/.test(plain)) return;
        const formatted = formatMoneyDecimal(plain);
        if (formatted === value) return;

        // Mantiene la posición según los caracteres del importe, sin contar separadores.
        const caret = (position) => {
            let remaining = decimal.slice(0, position).replaceAll(',', '').length;
            let offset = 0;
            while (remaining > 0 && offset < formatted.length) {
                if (formatted[offset++] !== ',') remaining--;
            }
            if (event.inputType === 'deleteContentForward' && formatted[offset] === ',') offset++;
            return offset;
        };
        input.value = formatted;
        input.setSelectionRange(caret(selectionStart), caret(selectionEnd));
    };

    const updateInvoiceConceptPreview = () => {
        if (!invoiceConceptPreviewTotal) return;
        const quantity = Number(invoiceConceptQuantity?.value) || 0;
        const total = readMoneyAmount(invoiceConceptPrice.value);
        const validAmount = Number.isFinite(total);
        invoiceConceptPreviewTotal.textContent = invoiceMoney.format(quantity > 0 && validAmount ? total / quantity : 0);
        let message = '';
        if (invoiceConceptPrice.value && !validAmount) {
            message = 'Captura un importe válido con hasta dos decimales.';
        } else if (validAmount && quantity > 0 && invoiceConcept?.value) {
            message = invoiceAmountLimitMessage([{quantity, price: (total / quantity).toFixed(6), tax: Number(invoiceConceptTax.value)}], editingInvoiceLine);
        }
        invoiceConceptPrice.setCustomValidity(message);
        const status = document.getElementById('invoiceConceptAmountStatus');
        if (status) status.textContent = message;
    };

    const defaultInvoiceConceptTotal = () => invoiceLines?.querySelector('tr[data-invoice-line]')
        ? '0' : formatMoneyDecimal(String((invoiceMovementAmountCents() ?? 0) / 100));

    const configureInvoiceConcept = (useDefaults = true) => {
        const option = invoiceConcept?.options[invoiceConcept.selectedIndex];
        if (!option?.value) {
            if (useDefaults && invoiceConceptDescription) invoiceConceptDescription.value = '';
            if (invoiceConceptHint) invoiceConceptHint.textContent = 'Selecciona un concepto para capturar la cantidad y el total con IVA.';
            updateInvoiceConceptPreview();
            return;
        }
        if (invoiceConceptQuantity) {
            invoiceConceptQuantity.removeAttribute('max');
            if (useDefaults) invoiceConceptQuantity.value = '1';
        }
        if (useDefaults) invoiceConceptPrice.value = defaultInvoiceConceptTotal();
        if (useDefaults && invoiceConceptDescription) invoiceConceptDescription.value = option.dataset.description || '';
        if (invoiceConceptTax) {
            const appliesTax = String(option.dataset.applies).toLowerCase() !== 'no';
            invoiceConceptTax.disabled = !appliesTax;
            if (!appliesTax) invoiceConceptTax.value = '0';
            else if (useDefaults) invoiceConceptTax.value = option.dataset.tax || '16';
        }
        if (invoiceConceptHint) invoiceConceptHint.textContent = 'El precio unitario se calcula automáticamente con la cantidad y el total capturados.';
        updateInvoiceConceptPreview();
    };

    function closeInvoiceConceptModal() {
        if (!invoiceConceptModal || invoiceConceptModal.hidden) return;
        invoiceConceptModal.classList.remove('is-visible');
        invoiceConceptModal.hidden = true;
        editingInvoiceLine = null;
        if (invoiceConceptPreviousFocus && document.contains(invoiceConceptPreviousFocus)) invoiceConceptPreviousFocus.focus();
    }

    const openInvoiceConceptModal = (row = null) => {
        if (!invoiceConceptModal || !invoiceConcept || invoiceConcept.disabled) {
            showToast('Selecciona una empresa con conceptos disponibles.', 'error');
            return;
        }
        editingInvoiceLine = row;
        invoiceConceptPreviousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : addInvoiceConcept;
        if (row) {
            invoiceConcept.value = row.querySelector('[name="concept_id[]"]')?.value || '';
            configureInvoiceConcept(false);
            invoiceConceptDescription.value = row.querySelector('[name="description[]"]')?.value || '';
            invoiceConceptQuantity.value = row.querySelector('[name="quantity[]"]')?.value || '1';
            const storedQuantity = Number(invoiceConceptQuantity.value) || 0;
            const storedUnitPrice = Number(row.querySelector('[name="unit_price[]"]')?.value) || 0;
            invoiceConceptPrice.value = formatMoneyDecimal(String(Math.round(storedQuantity * storedUnitPrice * 100) / 100));
            invoiceConceptTax.value = row.querySelector('[name="tax_rate[]"]')?.value || '16';
            invoiceConceptTitle.textContent = 'Editar concepto';
            saveInvoiceConcept.textContent = 'Guardar cambios';
        } else {
            const firstConcept = invoicePrefilledPayment
                ? Array.from(invoiceConcept.options).find((option) => option.value && !option.disabled)
                : null;
            invoiceConcept.value = firstConcept?.value ?? '';
            invoiceConceptQuantity.value = '1';
            invoiceConceptPrice.value = defaultInvoiceConceptTotal();
            invoiceConceptTax.value = '16';
            invoiceConceptTitle.textContent = 'Agregar concepto';
            saveInvoiceConcept.textContent = 'Agregar al resumen';
            invoiceConcept.dispatchEvent(new Event('change', {bubbles: true}));
        }
        updateInvoiceConceptPreview();
        invoiceConceptModal.hidden = false;
        window.requestAnimationFrame(() => {
            invoiceConceptModal.classList.add('is-visible');
            invoiceConcept.focus();
        });
    };

    const hiddenInvoiceInput = (name, value) => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        return input;
    };

    const renderInvoiceLine = (row, option, values) => {
        row.replaceChildren();
        row.dataset.invoiceLine = 'true';
        row.dataset.invoiceDetailId ||= String(values.detail_id || 0);
        const conceptCell = document.createElement('td');
        const conceptName = document.createElement('strong');
        conceptName.className = 'invoice-line-title';
        conceptName.textContent = `${option.dataset.code} · ${option.dataset.unit}`;
        const descriptionText = document.createElement('span');
        descriptionText.className = 'invoice-line-description';
        descriptionText.textContent = values.description;
        conceptCell.append(
            hiddenInvoiceInput('detail_id[]', row.dataset.invoiceDetailId),
            hiddenInvoiceInput('concept_id[]', option.value),
            hiddenInvoiceInput('description[]', values.description),
            conceptName,
            descriptionText
        );

        const quantityCell = document.createElement('td');
        quantityCell.append(hiddenInvoiceInput('quantity[]', values.quantity), document.createTextNode(values.quantity));
        const priceCell = document.createElement('td');
        priceCell.append(hiddenInvoiceInput('unit_price[]', values.price), document.createTextNode(invoiceMoney.format(Number(values.price))));
        const taxCell = document.createElement('td');
        taxCell.append(hiddenInvoiceInput('tax_rate[]', values.tax), document.createTextNode(`${values.tax}%`));
        const totalCell = document.createElement('td');
        const total = document.createElement('strong');
        total.dataset.lineTotal = 'true';
        totalCell.appendChild(total);

        const actionCell = document.createElement('td');
        actionCell.className = 'invoice-line-actions';
        const edit = document.createElement('button');
        edit.type = 'button';
        edit.className = 'button compact';
        edit.textContent = 'Editar';
        edit.addEventListener('click', () => openInvoiceConceptModal(row));
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'button danger compact invoice-remove-line';
        remove.textContent = 'Quitar';
        remove.addEventListener('click', () => {
            row.remove();
            if (!invoiceLines.querySelector('tr[data-invoice-line]')) {
                invoiceLines.innerHTML = `<tr class="invoice-empty"><td colspan="6" class="empty" role="status">${missingInvoiceConceptMessage}</td></tr>`;
            }
            recalculateInvoice();
        });
        actionCell.append(edit, remove);
        row.append(conceptCell, quantityCell, priceCell, taxCell, totalCell, actionCell);
        recalculateInvoice();
    };

    const setInvoiceImportStatus = (message = '', type = '') => {
        if (!invoiceImportStatus) return;
        invoiceImportStatus.textContent = message;
        invoiceImportStatus.dataset.type = type;
        invoiceImportStatus.hidden = message === '';
    };

    const normalizeInvoiceImportCode = (value) => String(value || '').replace(/\s+/g, '').toUpperCase();

    const parseInvoiceImportNumber = (value) => {
        let normalized = String(value || '')
            .replace(/\u00a0/g, '')
            .replace(/\s+/g, '')
            .replace(/[^0-9,.-]/g, '');
        if (!normalized) return Number.NaN;
        const comma = normalized.lastIndexOf(',');
        const dot = normalized.lastIndexOf('.');
        if (comma >= 0 && dot >= 0) {
            const decimal = comma > dot ? ',' : '.';
            const thousands = decimal === ',' ? /\./g : /,/g;
            normalized = normalized.replace(thousands, '');
            if (decimal === ',') normalized = normalized.replace(',', '.');
        } else {
            const separator = comma >= 0 ? ',' : (dot >= 0 ? '.' : '');
            if (separator) {
                const parts = normalized.split(separator);
                const last = parts.pop() || '';
                const groupedThousands = separator === ',' && parts.length >= 1 && last.length === 3
                    && parts.every((part, index) => index === 0 ? /^-?\d{1,3}$/.test(part) : /^\d{3}$/.test(part));
                normalized = groupedThousands ? `${parts.join('')}${last}` : `${parts.join('')}.${last}`;
            }
        }
        return Number(normalized);
    };

    function closeInvoiceImportModal() {
        if (!invoiceImportModal || invoiceImportModal.hidden) return;
        invoiceImportModal.classList.remove('is-visible');
        invoiceImportModal.hidden = true;
        if (invoiceImportPreviousFocus && document.contains(invoiceImportPreviousFocus)) invoiceImportPreviousFocus.focus();
    }

    const openInvoiceImportModal = () => {
        if (!invoiceImportModal || !invoiceConcept || invoiceConcept.disabled) {
            showToast('Selecciona una empresa con conceptos disponibles.', 'error');
            return;
        }
        invoiceImportPreviousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : importInvoiceCapture;
        setInvoiceImportStatus();
        invoiceImportModal.hidden = false;
        window.requestAnimationFrame(() => {
            invoiceImportModal.classList.add('is-visible');
            invoiceImportHtml?.focus();
        });
    };

    const invoiceImportRows = (html) => {
        const documentCopy = new DOMParser().parseFromString(html, 'text/html');
        const candidates = Array.from(documentCopy.querySelectorAll('table')).map((table) => ({
            table,
            rows: Array.from(table.rows).filter((row) => row.cells.length >= 9),
        })).map((candidate) => ({
            ...candidate,
            score: candidate.rows.filter((row) => {
                const cells = Array.from(row.cells);
                return /\d{8}/.test(cells[1]?.textContent || '')
                    && Number.isFinite(parseInvoiceImportNumber(cells[2]?.textContent || ''))
                    && Number.isFinite(parseInvoiceImportNumber(cells[8]?.textContent || ''));
            }).length,
        })).filter((candidate) => candidate.rows.length > 0 && candidate.score > 0);
        if (!candidates.length) throw new Error('No se encontró una tabla de conceptos con el formato esperado.');
        candidates.sort((left, right) => right.score - left.score || right.rows.length - left.rows.length);
        return candidates[0].rows;
    };

    const invoiceImportOption = (rawCode) => {
        const normalized = normalizeInvoiceImportCode(rawCode);
        const numericCode = String(rawCode || '').match(/\b\d{8}\b/)?.[0] || '';
        return Array.from(invoiceConcept?.options || []).find((option) => {
            if (!option.value) return false;
            const catalogCode = normalizeInvoiceImportCode(option.dataset.code);
            return catalogCode !== '' && (catalogCode === normalized || catalogCode === numericCode);
        }) || null;
    };

    const importInvoiceConcepts = () => {
        const html = invoiceImportHtml?.value.trim() || '';
        if (!html) {
            setInvoiceImportStatus('Pega primero el HTML de la factura.', 'error');
            invoiceImportHtml?.focus();
            return;
        }
        if (html.length > 500000) {
            setInvoiceImportStatus('El contenido supera el límite permitido de 500 KB.', 'error');
            return;
        }

        let rows;
        try {
            rows = invoiceImportRows(html);
        } catch (error) {
            setInvoiceImportStatus(error instanceof Error ? error.message : 'No fue posible leer la plantilla.', 'error');
            return;
        }

        const imported = [];
        const omitted = [];
        rows.forEach((sourceRow) => {
            const cells = Array.from(sourceRow.cells).map((cell) => cell.textContent?.trim() || '');
            const description = cells[0];
            const rawCode = cells[1];
            const quantity = parseInvoiceImportNumber(cells[2]);
            const total = parseInvoiceImportNumber(cells[8]);
            if (!description || !rawCode || !Number.isFinite(quantity) || quantity <= 0 || !Number.isFinite(total) || total < 0) return;
            const option = invoiceImportOption(rawCode);
            if (!option) {
                omitted.push(rawCode);
                return;
            }
            const appliesTax = String(option.dataset.applies || '').toLowerCase() !== 'no';
            const tax = appliesTax && Number(option.dataset.tax || 16) > 0 ? '16' : '0';
            imported.push({
                option,
                values: {
                    description: description.slice(0, 1000),
                    quantity: String(quantity),
                    price: String(Math.round((total / quantity) * 1000000) / 1000000),
                    tax,
                },
            });
        });

        if (!imported.length) {
            const detail = omitted.length ? ` No se encontraron en el catálogo: ${Array.from(new Set(omitted)).slice(0, 5).join(', ')}.` : '';
            setInvoiceImportStatus(`La plantilla no contiene conceptos válidos para la empresa seleccionada.${detail}`, 'error');
            return;
        }
        const limitMessage = invoiceAmountLimitMessage(imported.map(({values}) => values));
        if (limitMessage) {
            setInvoiceImportStatus(limitMessage, 'error');
            return;
        }

        invoiceLines.querySelector('.invoice-empty')?.remove();
        imported.forEach(({option, values}) => {
            const row = document.createElement('tr');
            renderInvoiceLine(row, option, values);
            invoiceLines.appendChild(row);
        });
        recalculateInvoice();
        invoiceImportHtml.value = '';
        closeInvoiceImportModal();
        const uniqueOmitted = Array.from(new Set(omitted));
        showToast(uniqueOmitted.length
            ? `${imported.length} concepto(s) importados. ${uniqueOmitted.length} clave(s) no se agregaron porque no existen en el catálogo: ${uniqueOmitted.slice(0, 4).join(', ')}.`
            : `${imported.length} concepto(s) importados correctamente.`, 'success');
    };

    addInvoiceConcept?.addEventListener('click', () => openInvoiceConceptModal());
    invoiceRetention?.addEventListener('change', recalculateInvoice);
    importInvoiceCapture?.addEventListener('click', openInvoiceImportModal);
    processInvoiceImport?.addEventListener('click', importInvoiceConcepts);
    invoiceImportClose?.addEventListener('click', closeInvoiceImportModal);
    invoiceImportCancel?.addEventListener('click', closeInvoiceImportModal);
    invoiceImportHtml?.addEventListener('paste', (event) => {
        const clipboardHtml = event.clipboardData?.getData('text/html') || '';
        if (!clipboardHtml) return;
        event.preventDefault();
        invoiceImportHtml.setRangeText(clipboardHtml, invoiceImportHtml.selectionStart, invoiceImportHtml.selectionEnd, 'end');
    });
    invoiceImportModal?.addEventListener('click', (event) => {
        if (event.target === invoiceImportModal) closeInvoiceImportModal();
    });
    invoiceImportModal?.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            closeInvoiceImportModal();
            return;
        }
        if (event.key !== 'Tab') return;
        const focusable = Array.from(invoiceImportModal.querySelectorAll('button:not([disabled]), textarea:not([disabled])'));
        if (!focusable.length) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });
    invoiceConcept?.addEventListener('change', () => configureInvoiceConcept(true));
    invoiceConceptQuantity?.addEventListener('input', updateInvoiceConceptPreview);
    invoiceConceptPrice?.addEventListener('input', (event) => {
        if (event.isComposing) return;
        formatMoneyInput(event);
        updateInvoiceConceptPreview();
    });
    invoiceConceptTax?.addEventListener('change', updateInvoiceConceptPreview);
    invoiceConceptClose?.addEventListener('click', closeInvoiceConceptModal);
    invoiceConceptCancel?.addEventListener('click', closeInvoiceConceptModal);
    invoiceConceptModal?.addEventListener('click', (event) => {
        if (event.target === invoiceConceptModal) closeInvoiceConceptModal();
    });
    invoiceConceptModal?.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            closeInvoiceConceptModal();
            return;
        }
        if (event.key !== 'Tab') return;
        const focusable = Array.from(invoiceConceptModal.querySelectorAll('button:not([disabled]), select:not([disabled]), textarea:not([disabled]), input:not([disabled])'));
        if (!focusable.length) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });
    saveInvoiceConcept?.addEventListener('click', () => {
        const option = invoiceConcept?.options[invoiceConcept.selectedIndex];
        if (!option?.value) {
            invoiceConcept?.focus();
            showToast('Selecciona un concepto.', 'error');
            return;
        }
        updateInvoiceConceptPreview();
        const controls = [invoiceConceptDescription, invoiceConceptQuantity, invoiceConceptPrice];
        const invalid = controls.find((control) => !control?.checkValidity());
        if (invalid) {
            invalid.reportValidity();
            invalid.focus();
            return;
        }
        const description = invoiceConceptDescription.value.trim();
        if (!description) {
            invoiceConceptDescription.setCustomValidity('Captura la descripción del concepto.');
            invoiceConceptDescription.reportValidity();
            invoiceConceptDescription.setCustomValidity('');
            return;
        }
        invoiceLines.querySelector('.invoice-empty')?.remove();
        const row = editingInvoiceLine || document.createElement('tr');
        const quantity = Number(invoiceConceptQuantity.value);
        const totalWithTax = readMoneyAmount(invoiceConceptPrice.value);
        const unitPrice = totalWithTax / quantity;
        renderInvoiceLine(row, option, {
            description,
            quantity: invoiceConceptQuantity.value,
            price: unitPrice.toFixed(6),
            tax: invoiceConceptTax.value,
        });
        if (!editingInvoiceLine) invoiceLines.appendChild(row);
        closeInvoiceConceptModal();
        recalculateInvoice();
    });

    const complementClient = document.getElementById('complementClient');
    const complementCompany = document.getElementById('complementCompany');
    const complementReceiver = document.getElementById('complementReceiver');
    const complementManualPayment = document.getElementById('complementManualPayment');
    const complementPaymentCatalogStatus = document.getElementById('complementPaymentCatalogStatus');
    const complementLines = document.getElementById('complementLines');
    const complementForm = document.getElementById('complementForm');
    const pendingInvoicesPanel = document.getElementById('pendingInvoicesPanel');
    const pendingInvoicesBody = document.getElementById('pendingInvoicesBody');
    const pendingInvoicesStatus = document.getElementById('pendingInvoicesStatus');
    const pendingInvoicesSummary = document.getElementById('pendingInvoicesSummary');
    const complementFromPayment = complementForm?.hasAttribute('data-prefill-payment-maximum') ?? false;
    let complementPaymentMaximum = Number(complementForm?.dataset.prefillPaymentMaximum || 0);
    const complementPaymentRemaining = document.querySelector('[data-complement-payment-remaining]');
    const complementPaymentMaximumValue = document.querySelector('[data-complement-payment-maximum-value]');
    const complementTreatmentLabels = {
        T: 'Típico · IVA 16%',
        T0: 'Tasa 0%',
        SV: 'Sin IVA',
        4: 'Retención 4%',
    };

    const complementAmountFormat = new Intl.NumberFormat('es-MX', {
        minimumFractionDigits: 2, maximumFractionDigits: 2,
    });

    const complementAmountCents = (input) => {
        const amount = readMoneyAmount(input.value);
        return Number.isNaN(amount) ? 0 : Math.round(amount * 100);
    };

    const complementTotalCents = (excludedRow = null) => {
        if (!complementLines) return 0;
        return Array.from(complementLines.querySelectorAll('tr[data-complement-line]'))
            .filter((row) => row !== excludedRow)
            .reduce((sum, row) => sum + complementAmountCents(row.querySelector('[name="amount[]"]')), 0);
    };

    const complementCoversPayment = (appliedCents) =>
        appliedCents > 0 && appliedCents === Math.round(complementPaymentMaximum * 100);

    const complementLineLimitCents = (row, appliedElsewhere) => {
        const balance = Math.round((Number(row.dataset.balance) || 0) * 100);
        if (!complementFromPayment) return Math.max(0, balance);
        const available = Math.round(complementPaymentMaximum * 100) - appliedElsewhere;
        return Math.max(0, Math.min(balance, available));
    };

    const limitComplementAmount = (row, input, appliedElsewhere) => {
        const amount = complementAmountCents(input);
        const limited = Math.max(0, Math.min(amount, complementLineLimitCents(row, appliedElsewhere)));
        if (limited !== amount) input.value = complementAmountFormat.format(limited / 100);
        return limited;
    };

    const syncPendingInvoiceButtons = () => {
        if (!pendingInvoicesBody || !complementLines) return;
        const selected = new Set(Array.from(complementLines.querySelectorAll('tr[data-complement-line]'))
            .filter((row) => row.dataset.validated === 'true')
            .map((row) => row.querySelector('[name="invoice_uuid[]"]').value.trim().toUpperCase()).filter(Boolean));
        const noCapacity = complementFromPayment
            && complementTotalCents() >= Math.round(complementPaymentMaximum * 100);
        pendingInvoicesBody.querySelectorAll('[data-pending-invoice-add]').forEach((button) => {
            const added = selected.has((button.dataset.pendingInvoiceUuid || '').toUpperCase());
            const applying = button.dataset.applying === 'true';
            button.disabled = added || applying || noCapacity;
            button.textContent = added ? 'Agregada' : (applying ? 'Agregando…' : 'Aplicar');
            button.title = noCapacity && !added ? 'El saldo del movimiento ya fue aplicado' : '';
        });
    };

    const recalculateComplement = () => {
        if (!complementLines) return;
        const rows = Array.from(complementLines.querySelectorAll('tr[data-complement-line]'));
        let appliedCents = 0;
        rows.forEach((row) => {
            const input = row.querySelector('[name="amount[]"]');
            const amount = limitComplementAmount(row, input, appliedCents);
            appliedCents += amount;
            const balance = Math.round((Number(row.dataset.balance) || 0) * 100);
            row.querySelector('[data-complement-remaining]').textContent = invoiceMoney.format((balance - amount) / 100);
        });
        const total = appliedCents / 100;
        document.getElementById('complementCount').textContent = String(rows.filter((row) => row.dataset.validated === 'true').length);
        document.getElementById('complementTotal').textContent = invoiceMoney.format(total);
        if (complementPaymentRemaining && complementFromPayment) {
            const remaining = Math.max(0, complementPaymentMaximum - total);
            complementPaymentRemaining.textContent = invoiceMoney.format(remaining);
            complementPaymentRemaining.classList.toggle('is-exceeded', total > complementPaymentMaximum + 0.001);
        }
        syncPendingInvoiceButtons();
    };

    const lookupComplementInvoice = async (row, lookupMode) => {
        const uuidInput = row.querySelector('[name="invoice_uuid[]"]');
        const manualToken = row.querySelector('[name="invoice_manual_token[]"]');
        const uuid = uuidInput.value.trim();
        if (!uuid || !complementClient.value || !complementCompany.value || !complementReceiver.value) {
            showToast('Selecciona emisor, cliente y razón social, y captura el UUID de la factura.');
            return false;
        }
        try {
            const lookupUrl = fiscalFormUrl('complement', 'invoice');
            lookupUrl.searchParams.set('uuid', uuid);
            lookupUrl.searchParams.set('receiver_id', complementReceiver.value);
            lookupUrl.searchParams.set('client', complementClient.value);
            if (lookupMode === 'manual') {
                lookupUrl.searchParams.set('lookup_mode', 'manual');
                lookupUrl.searchParams.set('company_id', complementCompany.value);
            }
            const response = await fetch(lookupUrl, {headers: {'Accept': 'application/json'}, cache: 'no-store'});
            const result = await response.json();
            if (!row.isConnected) return false;
            if (!response.ok || !result.ok || !result.data) {
                throw new Error(result.message || 'No se encontró una factura PPD activa con ese UUID.');
            }
            const invoice = result.data;
            if (String(invoice.client_id) !== complementClient.value) {
                throw new Error('La factura no pertenece a la cartera seleccionada.');
            }
            if (Number(invoice.metodo_pago) !== 2) throw new Error('La factura encontrada no usa el método PPD.');
            if (String(invoice.company_id) !== complementCompany.value) {
                throw new Error('La factura no corresponde a la empresa emisora seleccionada.');
            }
            const manualPaste = lookupMode === 'manual';
            if (manualPaste && !invoice.manual_lookup_token) {
                throw new Error('No fue posible autorizar la relación manual por UUID. Pégalo nuevamente.');
            }
            if (Number(invoice.saldo) <= 0) throw new Error('La factura ya no tiene saldo pendiente.');
            const taxTreatment = String(invoice.tax_treatment || '');
            if (!Object.hasOwn(complementTreatmentLabels, taxTreatment)) {
                throw new Error('No fue posible determinar el tratamiento fiscal de la factura.');
            }
            const inheritedTreatment = Array.from(complementLines.querySelectorAll('tr[data-complement-line][data-validated="true"]'))
                .filter((item) => item !== row)
                .map((item) => item.dataset.taxTreatment || '')
                .find(Boolean);
            if (inheritedTreatment && inheritedTreatment !== taxTreatment) {
                throw new Error(`La factura usa ${complementTreatmentLabels[taxTreatment]}, pero el complemento ya heredó ${complementTreatmentLabels[inheritedTreatment]}. Crea complementos separados.`);
            }
            const duplicate = Array.from(complementLines.querySelectorAll('[name="invoice_uuid[]"]')).some((item) => item !== uuidInput && item.value.trim().toUpperCase() === String(invoice.uuid).toUpperCase());
            if (duplicate) throw new Error('Esta factura ya fue agregada al complemento.');
            uuidInput.value = invoice.uuid;
            manualToken.value = manualPaste ? invoice.manual_lookup_token : '';
            row.dataset.validated = 'true';
            row.dataset.balance = String(invoice.saldo);
            row.dataset.taxTreatment = taxTreatment;
            row.querySelector('[data-complement-invoice]').textContent = `#${invoice.id} · ${(invoice.serie || '')}${invoice.folio || ''} · ${invoice.cliente}`;
            row.querySelector('[data-complement-uuid]').textContent = invoice.uuid;
            row.querySelector('[data-complement-balance]').textContent = invoiceMoney.format(Number(invoice.saldo));
            const amount = row.querySelector('[name="amount[]"]');
            amount.disabled = false;
            const maximumForLine = complementLineLimitCents(row, complementTotalCents(row)) / 100;
            if (maximumForLine <= 0) throw new Error('El monto máximo del movimiento ya fue aplicado en otras facturas.');
            amount.value = complementAmountFormat.format(maximumForLine);
            row.querySelector('[data-complement-installment]').value = String(invoice.siguiente_parcialidad || 1);
            row.querySelector('[data-complement-tax-treatment]').textContent = invoice.tax_treatment_label || complementTreatmentLabels[taxTreatment];
            return true;
        } catch (error) {
            if (row.isConnected) showToast(error instanceof Error ? error.message : 'No fue posible consultar la factura.');
            return false;
        }
    };

    const addComplementLine = async (uuid, lookupMode = 'strict', fromSource = false) => {
        if (!complementLines) return null;
        const duplicate = Array.from(complementLines.querySelectorAll('[name="invoice_uuid[]"]'))
            .some((input) => input.value.toUpperCase() === uuid.toUpperCase());
        if (duplicate) {
            showToast('Esta factura ya está agregada o se está consultando.');
            return null;
        }
        const row = document.createElement('tr');
        row.dataset.complementLine = 'true';
        row.dataset.validated = 'false';
        row.dataset.balance = '0';
        row.hidden = true;
        row.innerHTML = '<td><input type="hidden" name="invoice_uuid[]"><input type="hidden" name="invoice_manual_token[]"><strong data-complement-uuid></strong><small data-complement-invoice></small></td><td data-complement-balance>—</td><td><input type="text" inputmode="decimal" name="amount[]" aria-label="Monto pagado" disabled></td><td><input type="text" data-complement-installment aria-label="Parcialidad calculada" readonly></td><td data-complement-remaining>—</td><td data-complement-tax-treatment>—</td><td><button type="button" class="button danger invoice-remove-line" data-complement-remove>×</button></td>';
        row.querySelector('[name="invoice_uuid[]"]').value = uuid;
        const amount = row.querySelector('[name="amount[]"]');
        amount.addEventListener('input', (event) => {
            if (event.isComposing) return;
            formatMoneyInput(event);
            limitComplementAmount(row, amount, complementTotalCents(row));
            recalculateComplement();
        });
        amount.addEventListener('blur', () => {
            const value = readMoneyAmount(amount.value);
            if (Number.isFinite(value)) amount.value = complementAmountFormat.format(value);
        });
        const remove = row.querySelector('[data-complement-remove]');
        remove.disabled = fromSource;
        remove.addEventListener('click', () => {
            row.remove();
            recalculateComplement();
        });
        complementLines.appendChild(row);
        const added = await lookupComplementInvoice(row, lookupMode);
        if (added) row.hidden = false;
        else row.remove();
        recalculateComplement();
        return added ? row : null;
    };

    const renderPendingInvoices = (invoices) => {
        if (!pendingInvoicesBody || !pendingInvoicesSummary) return;
        pendingInvoicesBody.replaceChildren();
        const amountMatches = invoices.filter((invoice) => invoice.matches_movement_amount).length;
        pendingInvoicesSummary.textContent = `${invoices.length} factura${invoices.length === 1 ? '' : 's'} encontrada${invoices.length === 1 ? '' : 's'} para el RFC seleccionado${amountMatches > 0 ? ` · ${amountMatches} coincide${amountMatches === 1 ? '' : 'n'} con el total del movimiento` : ''}.`;
        if (invoices.length === 0) {
            const row = document.createElement('tr');
            const cell = document.createElement('td');
            cell.colSpan = 6;
            cell.className = 'pending-invoices-empty';
            cell.textContent = complementFromPayment
                ? 'No hay facturas PPD pendientes ni coincidencias por importe para el RFC y el emisor seleccionados.'
                : 'No hay facturas PPD con saldo pendiente para el RFC y el emisor seleccionados.';
            row.appendChild(cell);
            pendingInvoicesBody.appendChild(row);
            return;
        }

        invoices.forEach((invoice) => {
            const row = document.createElement('tr');
            const invoiceCell = document.createElement('td');
            const title = document.createElement('strong');
            title.textContent = `#${invoice.id} · ${(invoice.serie || '')}${invoice.folio || ''}`;
            const uuid = document.createElement('small');
            uuid.textContent = invoice.uuid;
            const party = document.createElement('small');
            party.textContent = `${invoice.cliente || 'Sin cliente'} · ${invoice.rfc || ''} · ${invoice.receptor || ''}`;
            const treatment = document.createElement('small');
            treatment.textContent = `Tratamiento fiscal: ${invoice.tax_treatment_label || complementTreatmentLabels[invoice.tax_treatment] || 'No identificado'}`;
            invoiceCell.append(title, uuid, party, treatment);
            if (invoice.matches_movement_amount) {
                const match = document.createElement('small');
                match.className = 'pending-invoice-amount-match';
                match.textContent = 'Coincide con el total del movimiento';
                invoiceCell.appendChild(match);
            }
            row.appendChild(invoiceCell);
            [
                [invoice.fecha_timbrado ? window.s14DisplayDate(invoice.fecha_timbrado) : 'Sin fecha', ''],
                [invoiceMoney.format(Number(invoice.total_iva)), 'pending-invoice-money'],
                [invoiceMoney.format(Number(invoice.pagado)), 'pending-invoice-money'],
                [invoiceMoney.format(Number(invoice.saldo)), 'pending-invoice-money'],
            ].forEach(([value, className]) => {
                const cell = document.createElement('td');
                cell.textContent = value;
                cell.className = className;
                row.appendChild(cell);
            });

            const actionCell = document.createElement('td');
            row.appendChild(actionCell);
            pendingInvoicesBody.appendChild(row);
            if (Number(invoice.saldo) <= 0.005) {
                actionCell.textContent = 'Sin saldo · Solo consulta';
                return;
            }
            const apply = document.createElement('button');
            apply.type = 'button';
            apply.className = 'button compact';
            apply.dataset.pendingInvoiceAdd = 'true';
            apply.dataset.pendingInvoiceUuid = invoice.uuid;
            apply.textContent = 'Aplicar';
            apply.addEventListener('click', async () => {
                if (!complementClient.value || !complementReceiver.value) {
                    showToast('Conserva seleccionado el cliente y la clave corta del complemento.');
                    return;
                }

                apply.dataset.applying = 'true';
                syncPendingInvoiceButtons();
                const targetRow = await addComplementLine(String(invoice.uuid).trim());
                delete apply.dataset.applying;
                syncPendingInvoiceButtons();
                if (targetRow?.isConnected) {
                    targetRow.scrollIntoView({block: 'center'});
                    targetRow.querySelector('[name="amount[]"]')?.focus();
                }
            });
            actionCell.appendChild(apply);
        });
        syncPendingInvoiceButtons();
    };

    let pendingInvoicesRequest = null;

    const hidePendingInvoices = () => {
        if (!pendingInvoicesPanel) return;
        pendingInvoicesRequest?.abort();
        pendingInvoicesRequest = null;
        pendingInvoicesPanel.hidden = true;
        pendingInvoicesPanel.removeAttribute('aria-busy');
        pendingInvoicesBody?.replaceChildren();
    };

    const loadPendingInvoices = async () => {
        const paymentId = complementFromPayment ? complementForm.querySelector('[name="payment_id"]')?.value : '';
        const companyId = complementCompany?.value || '';
        const receiverId = complementReceiver?.value || '';
        if (!companyId || !complementClient?.value || !receiverId || !pendingInvoicesPanel || !pendingInvoicesBody) return;

        pendingInvoicesRequest?.abort();
        const request = new AbortController();
        pendingInvoicesRequest = request;
        pendingInvoicesPanel.hidden = false;
        pendingInvoicesPanel.setAttribute('aria-busy', 'true');
        pendingInvoicesStatus.textContent = 'Consultando facturas pendientes…';
        pendingInvoicesSummary.textContent = '';
        pendingInvoicesBody.replaceChildren();
        try {
            const url = fiscalFormUrl('complement', 'pending_invoices');
            url.searchParams.set('client', complementClient.value);
            if (paymentId) url.searchParams.set('payment_id', paymentId);
            url.searchParams.set('company_id', companyId);
            url.searchParams.set('receiver_id', receiverId);
            const response = await fetch(url, {headers: {'Accept': 'application/json'}, cache: 'no-store', signal: request.signal});
            const result = await response.json().catch(() => null);
            if (request.signal.aborted) return;
            if (!response.ok || !result?.ok) throw new Error(result?.message || 'No fue posible consultar las facturas pendientes.');
            if (complementFromPayment && typeof result.data.maximum === 'number') {
                complementPaymentMaximum = Math.max(0, result.data.maximum);
            }
            if (complementPaymentMaximumValue) complementPaymentMaximumValue.value = invoiceMoney.format(complementPaymentMaximum);
            renderPendingInvoices(Array.isArray(result.data.invoices) ? result.data.invoices : []);
            recalculateComplement();
            pendingInvoicesStatus.textContent = 'Consulta actualizada.';
        } catch (error) {
            if (request.signal.aborted) return;
            pendingInvoicesStatus.textContent = error instanceof Error ? error.message : 'No fue posible consultar las facturas pendientes.';
        } finally {
            if (pendingInvoicesRequest === request) {
                pendingInvoicesRequest = null;
                pendingInvoicesPanel.removeAttribute('aria-busy');
            }
        }
    };

    const clearComplementLines = () => {
        const sourceInvoice = complementForm?.querySelector('[name="source_invoice_id"]');
        if (sourceInvoice) sourceInvoice.value = '0';
        complementLines?.replaceChildren();
        recalculateComplement();
    };

    const loadComplementPayments = () => loadPaymentMovements({module: 'complement', select: complementManualPayment,
        status: complementPaymentCatalogStatus, companyId: complementCompany.value, clientId: complementClient.value});

    const refreshComplementCatalogs = () => {
        clearComplementLines();
        hidePendingInvoices();
        void loadComplementPayments();
        if (complementReceiver && complementClient) {
            void loadInvoiceCatalog('receivers', complementClient.value, complementReceiver);
        }
    };
    complementCompany?.addEventListener('change', refreshComplementCatalogs);
    complementClient?.addEventListener('change', refreshComplementCatalogs);
    complementReceiver?.addEventListener('change', () => {
        clearComplementLines();
        if (pendingInvoicesPanel && complementCompany.value && complementReceiver.value) {
            void loadPendingInvoices();
        } else {
            hidePendingInvoices();
        }
    });
    if (complementLines) {
        void loadComplementPayments();
        void loadPendingInvoices();
        const prefillUuid = complementForm?.dataset.prefillInvoiceUuid;
        if (prefillUuid && complementReceiver?.value) void addComplementLine(prefillUuid, 'strict', true);

        const capture = document.getElementById('complementUuidCapture');
        const uuid = document.getElementById('complementManualUuid');
        const consult = document.getElementById('complementLookupUuid');
        let pasted = false;
        let pastePending = false;
        uuid.addEventListener('paste', () => { pastePending = true; });
        uuid.addEventListener('input', (event) => {
            pasted = event.inputType === 'insertFromPaste' || pastePending;
            pastePending = false;
        });
        consult.addEventListener('click', async () => {
            consult.disabled = true;
            uuid.readOnly = true;
            try {
                const row = await addComplementLine(uuid.value.trim(), pasted ? 'manual' : 'strict');
                if (row?.isConnected) {
                    uuid.value = '';
                    pasted = false;
                    capture.open = false;
                    row.querySelector('[name="amount[]"]').focus();
                }
            } finally {
                consult.disabled = false;
                uuid.readOnly = false;
            }
        });
        uuid.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter') return;
            event.preventDefault();
            consult.click();
        });
    }
    complementForm?.addEventListener('formdata', ({formData}) => {
        const fields = ['invoice_uuid[]', 'invoice_manual_token[]', 'amount[]'];
        fields.forEach((name) => formData.delete(name));
        complementLines.querySelectorAll('tr[data-complement-line][data-validated="true"]').forEach((row) => {
            fields.forEach((name) => {
                const value = row.querySelector(`[name="${name}"]`).value;
                formData.append(name, name === 'amount[]' ? readMoneyAmount(value).toFixed(2) : value);
            });
        });
    });
    complementForm?.addEventListener('submit', (event) => {
        if (complementFromPayment && !complementCoversPayment(complementTotalCents())) {
            event.preventDefault();
            event.stopImmediatePropagation();
            showToast('Para guardar el complemento, aplica la totalidad del saldo disponible del movimiento.');
            return;
        }
        const rows = Array.from(complementLines.querySelectorAll('tr[data-complement-line]'))
            .filter((row) => row.querySelector('[name="invoice_uuid[]"]').value.trim() !== '');
        if (rows.length === 0 || rows.some((row) => row.dataset.validated !== 'true')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            showToast('Consulta y valida todas las facturas antes de guardar el complemento.');
            return;
        }
        for (const row of rows) {
            const input = row.querySelector('[name="amount[]"]');
            const amount = readMoneyAmount(input.value);
            const balance = Number(row.dataset.balance);
            if (Number.isFinite(amount) && amount >= 0.01 && amount <= balance + 0.001) continue;
            event.preventDefault();
            event.stopImmediatePropagation();
            input.focus();
            showToast(`Captura un monto válido entre 0.01 y ${complementAmountFormat.format(balance)}.`);
            return;
        }
    });

    const backdrop = document.getElementById('confirmationModal');
    const title = document.getElementById('confirmationTitle');
    const message = document.getElementById('confirmationMessage');
    const accept = document.getElementById('confirmationAccept');
    const cancel = document.getElementById('confirmationCancel');
    const details = document.getElementById('confirmationDetails');
    const modal = backdrop.querySelector('.glass-modal');
    let pendingForm = null;
    let pendingDocumentSubmitter = null;
    const money = new Intl.NumberFormat('es-MX', {
        style: 'currency', currency: 'MXN', minimumFractionDigits: 2, maximumFractionDigits: 6
    });

    const showToast = (text, type = 'error') => {
        const toast = document.createElement('div');
        toast.className = `glass-toast ${type}`;
        const icon = document.createElement('span');
        icon.className = 'toast-icon';
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = type === 'success' ? '✓' : '!';
        const copy = document.createElement('div');
        const heading = document.createElement('strong');
        heading.textContent = {success: 'Operación completada', warning: 'Aviso'}[type] || 'No se pudo completar';
        const paragraph = document.createElement('p');
        paragraph.textContent = text;
        copy.append(heading, paragraph);
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'toast-close';
        close.setAttribute('aria-label', 'Cerrar notificación');
        close.textContent = '×';
        toast.append(icon, copy, close);
        toastStack.append(toast);
        bindToast(toast);
    };

    const openModal = () => {
        backdrop.hidden = false;
        window.requestAnimationFrame(() => backdrop.classList.add('is-visible'));
        (accept.disabled ? cancel : accept).focus();
    };

    const closeModal = () => {
        pendingDocumentSubmitter = null;
        accept.disabled = false;
        backdrop.classList.remove('is-visible');
        window.setTimeout(() => { backdrop.hidden = true; }, 220);
    };

    const clearDetails = () => {
        details.replaceChildren();
        details.hidden = true;
        modal.classList.remove('has-commission-preview');
        accept.textContent = 'Confirmar';
    };

    const renderInvoicePreview = (form) => {
        details.replaceChildren();
        details.hidden = false;
        modal.classList.add('has-commission-preview');

        const totals = document.createElement('div');
        totals.className = 'commission-preview-totals';
        const rows = Array.from(form.querySelectorAll('tr[data-invoice-line]'));
        let subtotal = 0;
        let taxTotal = 0;
        let total = 0;
        rows.forEach((row) => {
            const quantity = Number(row.querySelector('[name="quantity[]"]').value) || 0;
            const unitPrice = Number(row.querySelector('[name="unit_price[]"]').value) || 0;
            const taxRate = Number(row.querySelector('[name="tax_rate[]"]').value) || 0;
            const gross = quantity * unitPrice;
            const net = taxRate > 0 ? gross / (1 + taxRate / 100) : gross;
            subtotal += net;
            taxTotal += gross - net;
            total += gross;
        });
        [['Conceptos', rows.length], ['Subtotal', invoiceMoney.format(subtotal)], ['IVA', invoiceMoney.format(taxTotal)], ['Total', invoiceMoney.format(total)]].forEach(([label, value]) => {
            const item = document.createElement('div');
            const small = document.createElement('span');
            const strong = document.createElement('strong');
            small.textContent = label;
            strong.textContent = value;
            item.append(small, strong);
            totals.appendChild(item);
        });
        details.appendChild(totals);

        rows.forEach((row) => {
            const quantity = Number(row.querySelector('[name="quantity[]"]').value) || 0;
            const unitPrice = Number(row.querySelector('[name="unit_price[]"]').value) || 0;
            const taxRate = Number(row.querySelector('[name="tax_rate[]"]').value) || 0;
            const card = document.createElement('article');
            card.className = 'commission-preview-card';
            const heading = document.createElement('div');
            heading.className = 'commission-preview-heading';
            const name = document.createElement('strong');
            name.textContent = row.querySelector('[name="description[]"]').value;
            const amount = document.createElement('span');
            amount.textContent = invoiceMoney.format(quantity * unitPrice);
            heading.append(name, amount);
            const copy = document.createElement('p');
            copy.textContent = `${quantity} × ${invoiceMoney.format(unitPrice)} · IVA ${taxRate}%`;
            card.append(heading, copy);
            details.appendChild(card);
        });
    };

    const submitInvoiceLiquidation = async (form) => {
        const button = form.querySelector('button[type="submit"]');
        const confirmation = form.elements.namedItem('confirm_liquidation');
        button.disabled = true;
        try {
            const response = await fetch(form.getAttribute('action'), {
                method: 'POST', headers: {'Accept': 'application/json'}, body: new FormData(form),
            });
            const result = await response.json().catch(() => null);
            if (!response.ok || !result?.ok || result.pagada_marca !== 1) {
                throw new Error(result?.message || 'No se pudo confirmar la liquidación.');
            }
            if (result.refresh_unsettled_list === true) {
                window.location.reload();
                return;
            }
            const row = form.closest('[data-invoice-row]');
            const status = row.querySelector('.invoice-status');
            row.classList.remove('invoice-overdue-pue');
            status.classList.replace('invoice-status-unsettled', 'invoice-status-settled');
            status.textContent = 'Liquidada';
            form.remove();
            showToast(result.message, 'success');
        } catch (error) {
            confirmation.value = '';
            button.disabled = false;
            showToast(error.message || 'No se pudo confirmar la liquidación.');
        }
    };

    document.querySelectorAll('form[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (form.dataset.confirmed === 'true') {
                delete form.dataset.confirmed;
                if (form.hasAttribute('data-confirm-sweetalert')) {
                    form.elements.namedItem('confirm_liquidation').value = 'yes';
                    event.preventDefault();
                    void submitInvoiceLiquidation(form);
                }
                return;
            }
            event.preventDefault();
            if (form.hasAttribute('data-confirm-sweetalert') && window.Swal) {
                void window.Swal.fire({
                    title: form.dataset.confirmTitle,
                    text: form.dataset.confirm,
                    icon: 'warning',
                    showCancelButton: true,
                    focusCancel: true,
                    confirmButtonText: form.dataset.confirmAccept,
                    cancelButtonText: 'Cancelar',
                    confirmButtonColor: '#c74700',
                }).then(({isConfirmed}) => {
                    if (!isConfirmed) return;
                    form.dataset.confirmed = 'true';
                    form.requestSubmit(event.submitter || undefined);
                });
                return;
            }
            pendingForm = form;
            clearDetails();
            title.textContent = form.dataset.confirmTitle || 'Confirmar operación';
            message.textContent = form.dataset.confirm || '¿Deseas continuar?';
            if (form.dataset.confirmAccept) accept.textContent = form.dataset.confirmAccept;
            const isInvoiceForm = form.id === 'invoiceForm';
            const isComplementForm = form.id === 'complementForm';
            pendingDocumentSubmitter = isInvoiceForm || isComplementForm ? event.submitter : null;
            if (isInvoiceForm) renderInvoicePreview(form);
            if (isInvoiceForm || isComplementForm) {
                if (pendingDocumentSubmitter?.name === 'stamp_on_save' && pendingDocumentSubmitter.value === '1') {
                    title.textContent = isInvoiceForm ? 'Guardar y timbrar factura' : 'Guardar y timbrar complemento';
                    message.textContent = isInvoiceForm
                        ? 'Al confirmar, se guardará la factura y se solicitará el timbrado fiscal del CFDI.'
                        : 'Al confirmar, se guardará el complemento y se solicitará el timbrado fiscal del CFDI.';
                    accept.textContent = 'Confirmar y timbrar';
                } else if (isInvoiceForm) {
                    accept.textContent = 'Aceptar y guardar';
                }
            }
            openModal();
        });
    });

    cancel.addEventListener('click', () => {
        pendingForm = null;
        closeModal();
        clearDetails();
    });

    accept.addEventListener('click', () => {
        if (!pendingForm) return;
        const form = pendingForm;
        const submitter = pendingDocumentSubmitter?.form === form ? pendingDocumentSubmitter : null;
        pendingForm = null;
        closeModal();
        form.dataset.confirmed = 'true';
        if (submitter) form.requestSubmit(submitter);
        else form.requestSubmit();
    });

    backdrop.addEventListener('click', (event) => {
        if (event.target === backdrop) {
            pendingForm = null;
            closeModal();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !backdrop.hidden) {
            pendingForm = null;
            closeModal();
        }
    });
})();
