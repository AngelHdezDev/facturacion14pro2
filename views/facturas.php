        <?php if ($invoiceView === 'provider-upload'): ?>
            <section class="panel provider-upload-panel" aria-labelledby="provider-document-title">
                <?php
                $providerFormAction = '?invoice=provider-upload';
                $providerInDialog = false;
                require __DIR__ . '/provider-upload-form.php';
                ?>
            </section>
        <?php elseif (in_array($invoiceView, ['create', 'edit'], true)): ?>
            <?php
            $isEditingInvoice = $invoiceDraft !== null;
            $invoiceData = invoice_repository()->formData();
            $invoiceReturningFromProvider = ($flash['context'] ?? '') === 'provider-upload';
            $invoiceProviderReceiverId = $invoiceReturningFromProvider ? (int) ($flash['provider_receiver_id'] ?? 0) : 0;
            $invoiceInitialCompanyId = (int) ($invoiceDraft['company_id'] ?? $invoicePaymentPrefill['company_id']
                ?? ($invoiceReturningFromProvider ? ($flash['provider_company_id'] ?? 0) : 0));
            $invoiceInitialClientId = (int) ($invoiceDraft['client_id'] ?? $invoicePaymentPrefill['client_id']
                ?? ($totalInvoice ? ($flash['provider_client_id'] ?? 0) : $clientPortal->walletId));
            $invoiceWalletLocked = $isEditingInvoice || $invoicePaymentPrefill !== null;
            $invoiceOnlyWallet = !$totalInvoice && count($invoiceData['clients']) === 1 ? $invoiceData['clients'][0] : null;
            if ($totalInvoice && $invoicePaymentPrefill !== null) {
                $invoiceData['companies'] = array_filter($invoiceData['companies'],
                    static fn (array $company): bool => (int) $company['id'] === $invoiceInitialCompanyId);
            }
            if (!in_array($invoiceInitialCompanyId, array_map('intval', array_column($invoiceData['companies'], 'id')), true)) {
                $invoiceInitialCompanyId = 0;
            }
            if ($invoiceInitialCompanyId === 0 && !$invoicePaymentPrefill) {
                if (!$totalInvoice) {
                    $invoiceInitialCompanyId = invoice_repository()->compatibleIssuerForReceiver($invoiceInitialClientId, $invoiceProviderReceiverId);
                }
                if ($invoiceInitialCompanyId === 0 && count($invoiceData['companies']) === 1) {
                    $invoiceInitialCompanyId = (int) $invoiceData['companies'][0]['id'];
                }
            }
            ?>
            <?php if ($isEditingInvoice): ?>
                <section class="report-intro">
                    <p>Prefactura <?= e($invoiceDraft['serie'] . '-' . $invoiceDraft['folio']) ?> · Pendiente de timbrado</p>
                    <div class="panel-actions">
                        <a class="button" href="?document=invoice_pre_pdf&amp;id=<?= e($invoiceDraft['id']) ?>">Descargar PDF</a>
                        <button type="button" class="button primary" id="openInvoiceProvider" aria-haspopup="dialog" aria-controls="invoiceProviderDialog">+ Agregar proveedor</button>
                    </div>
                </section>
            <?php else: ?>
                <section class="report-intro">
                    <p>Genera facturas con los catálogos de empresas, clientes, razones sociales, conceptos y claves fiscales de Sistema 14.</p>
                    <a class="button primary" href="?invoice=provider-upload" id="openInvoiceProvider">+ Agregar proveedor</a>
                </section>
            <?php endif; ?>
            <form method="post" id="invoiceForm" data-confirm="<?= $isEditingInvoice ? '¿Guardar los cambios de la prefactura?' : '¿Guardar esta factura y todos sus conceptos?' ?>" data-confirm-title="Confirmar factura"<?= $isEditingInvoice ? ' data-invoice-draft="' . e(json_encode(App\PortalText::repairValues($invoiceDraft), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) . '"' : '' ?>
                  <?= $invoiceReturningFromProvider && !$isEditingInvoice ? 'data-provider-return' : '' ?>
                  <?php if ($invoicePaymentPrefill): ?> data-reconciliation-amount="<?= e($invoicePaymentPrefill['amount']) ?>"<?php endif; ?>
                  <?php if ($invoiceProviderReceiverId > 0): ?> data-provider-receiver="<?= $invoiceProviderReceiverId ?>"<?php endif; ?>>
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="<?= $isEditingInvoice ? 'invoice_update' : 'invoice_create' ?>">
                <?php if ($isEditingInvoice): ?>
                    <input type="hidden" name="revision" value="<?= e($invoiceDraft['revision']) ?>">
                <?php endif; ?>
                <input type="hidden" name="stamp_submission" value="<?= e(bin2hex(random_bytes(16))) ?>">
                <input type="hidden" name="tipo_factura" id="invoiceType" value="sencilla">
                <section class="panel invoice-form-panel">
                    <div class="panel-heading"><div><p class="eyebrow">Datos fiscales</p><h2>Emisor y receptor</h2></div><div class="invoice-heading-actions"><label class="invoice-type-switch"><span><small>Tipo de factura</small><strong id="invoiceTypeLabel">Factura sencilla</strong></span><input type="checkbox" id="invoiceTypeSwitch" role="switch" aria-describedby="invoiceTypeHint"><i aria-hidden="true"></i></label></div></div>
                    <p class="invoice-type-hint" id="invoiceTypeHint">Ingreso en MXN · PUE · G03 · Sin retenciones</p>
                    <div class="form-grid invoice-header-grid">
                        <label class="field"><span>Empresa emisora *</span><select name="company_id" id="invoiceCompany" required<?= $isEditingInvoice ? ' disabled' : '' ?>><option value="">Seleccionar…</option><?php foreach ($invoiceData['companies'] as $item): ?><option value="<?= e($item['id']) ?>" <?= (int) $item['id'] === $invoiceInitialCompanyId ? 'selected' : '' ?>><?= e($item['razon']) ?> · <?= e($item['rfc']) ?></option><?php endforeach; ?></select></label>
                        <?php if ($invoiceOnlyWallet): ?>
                            <input type="hidden" name="client_id" id="invoiceClient" value="<?= e($invoiceOnlyWallet['id']) ?>">
                        <?php else: ?>
                            <?php if ($invoiceWalletLocked): ?><input type="hidden" name="client_id" value="<?= e($invoiceInitialClientId) ?>"><?php endif; ?>
                            <label class="field"><span>Cartera *</span><select name="client_id" id="invoiceClient" required<?= $invoiceWalletLocked ? ' disabled' : '' ?>><option value="">Seleccionar…</option><?php foreach ($invoiceData['clients'] as $item): ?><option value="<?= e($item['id']) ?>" <?= (int) $item['id'] === $invoiceInitialClientId ? 'selected' : '' ?>><?= e($item['nombre']) ?></option><?php endforeach; ?></select></label>
                        <?php endif; ?>
                        <label class="field"><span>Razón social / clave corta</span><select name="receiver_id" id="invoiceReceiver" aria-describedby="invoiceReceiverHint invoiceReceiverCatalogStatus invoiceReceiverRegime" disabled><option value="">Selecciona primero una empresa emisora…</option></select><small id="invoiceReceiverHint">Obligatoria para timbrar.</small><small id="invoiceReceiverCatalogStatus" role="status"></small><small id="invoiceReceiverRegime" aria-live="polite"></small></label>
                        <label class="field" data-invoice-advanced hidden><span>Método de pago *</span><select name="method_id" id="invoiceMethod" required><?php foreach ($invoiceData['methods'] as $item): ?><option value="<?= e($item['id']) ?>" data-code="<?= e(strtoupper(trim((string) $item['clave']))) ?>" <?= strtoupper(trim((string) $item['clave'])) === 'PUE' ? 'selected' : '' ?>><?= e($item['clave']) ?> · <?= e($item['metodo_pago']) ?></option><?php endforeach; ?></select></label>
                        <label class="field" id="invoicePaymentFormField"><span>Forma de pago *</span><select name="form_id" id="invoicePaymentForm" required><option value="">Seleccionar…</option><?php foreach ($invoiceData['forms'] as $item): ?><option value="<?= e($item['id']) ?>" data-code="<?= e(str_pad(trim((string) $item['clave']), 2, '0', STR_PAD_LEFT)) ?>" <?= (int) $item['clave'] === 3 ? 'selected' : '' ?>><?= e(str_pad((string) $item['clave'], 2, '0', STR_PAD_LEFT)) ?> · <?= e($item['forma_pago']) ?></option><?php endforeach; ?></select></label>
                        <input type="hidden" name="form_id" id="invoiceFixedPaymentForm" disabled>
                        <label class="field" data-invoice-advanced hidden>
                            <span>Uso CFDI *</span>
                            <select name="use_id" id="invoiceUse" required>
                                <option value="">Seleccionar…</option>
                                <?php foreach ($invoiceData['uses'] as $item):
                                    $useCode = strtoupper(trim((string) $item['cod_sat']));
                                    $useDescription = trim((string) $item['uso_cfdi']);
                                    if ($useCode !== '') {
                                        $codePrefix = '/^(?:' . preg_quote($useCode, '/') . '(?:[\s·.:–—-]+|$))+/iu';
                                        $useDescription = preg_replace($codePrefix, '', $useDescription) ?? $useDescription;
                                    }
                                    ?>
                                    <option value="<?= e($item['id']) ?>" data-code="<?= e($useCode) ?>"<?= $useCode === 'G03' ? ' selected' : '' ?>><?= e(trim($useCode . ' ' . $useDescription)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="field" data-invoice-advanced hidden><span>Moneda *</span><select name="currency_id" id="invoiceCurrency" required><?php foreach ($invoiceData['currencies'] as $item): $currencyCode = strtoupper(trim((string) $item['clave_moneda'])); ?><option value="<?= e($item['id']) ?>" data-code="<?= e($currencyCode) ?>" <?= $currencyCode === 'MXN' ? 'selected' : '' ?>><?= e($item['clave_moneda']) ?> · <?= e($item['moneda']) ?></option><?php endforeach; ?></select></label>
                        <label class="field" data-invoice-advanced hidden><span>Tipo de comprobante *</span><select name="voucher_type" id="invoiceVoucherType" required><option value="I">Ingreso</option><option value="E">Egreso</option><option value="T">Traslado</option><option value="N">Nómina</option><option value="P">Pago</option></select></label>
                        <label class="field" data-invoice-advanced hidden><span>Estatus de pago</span><select disabled><option>Pagado</option></select></label>
                        <label class="field" data-invoice-advanced hidden><span>Retención de IVA 4%</span><select name="retention" id="invoiceRetention"><option value="No">No</option><option value="Si">Sí</option></select></label>
                        <?php if (!$isEditingInvoice && $invoicePaymentPrefill): ?>
                            <input type="hidden" name="payment_id" value="<?= e($invoicePaymentPrefill['id']) ?>" data-invoice-prefilled-payment="<?= e($invoicePaymentPrefill['company_id']) ?>">
                        <?php elseif (!$isEditingInvoice): ?>
                            <label class="field" data-invoice-associated-payment><span>Pago asociado</span><select name="payment_id" id="invoiceManualPayment" aria-describedby="invoicePaymentCatalogStatus" disabled>
                                <option value="" data-exclude-from-count>Sin movimiento asociado</option>
                            </select><small id="invoicePaymentCatalogStatus" role="status"></small></label>
                        <?php endif; ?>
                    </div>
                    <?php if ($invoicePaymentPrefill): ?><div class="complement-payment-context" role="note" data-invoice-payment-context><span aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 4h14v16H5V4Zm3 4h8M8 12h8m-8 4h5"/></svg></span><div><strong><?= e(payment_movement_label($invoicePaymentPrefill['id'], $invoicePaymentPrefill['tipo_movimiento'], $invoicePaymentPrefill['amount'], $invoicePaymentPrefill['bank_date'])) ?></strong><p>Selecciona una empresa emisora autorizada para tu usuario.</p></div></div><?php endif; ?>
                </section>
                <section class="panel invoice-concepts-panel">
                    <div class="panel-heading"><div><p class="eyebrow">Partidas</p><h2>Conceptos de factura</h2><p class="panel-copy">Aquí se muestra el resumen. La configuración de cada partida se realiza en una ventana independiente.</p></div><div class="panel-actions"><button type="button" class="button" id="importInvoiceCapture" aria-haspopup="dialog" aria-controls="invoiceImportModal" disabled hidden><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 19h14"/></svg><span>Importar captura</span></button><button type="button" class="button primary" id="addInvoiceConcept" aria-haspopup="dialog" aria-controls="invoiceConceptModal" disabled><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg><span>Agregar concepto</span></button></div></div>
                    <div class="table-wrap"><table class="invoice-lines"><thead><tr><th>Concepto / descripción</th><th>Cantidad</th><th>P/U con IVA</th><th>IVA</th><th>Total</th><th>Acciones</th></tr></thead><tbody id="invoiceLines"><tr class="invoice-empty"><td colspan="6" class="empty" role="status"><?= $invoiceInitialCompanyId > 0 ? 'Cargando conceptos de la empresa emisora…' : 'Selecciona primero una empresa emisora.' ?></td></tr></tbody></table></div>
                    <?php if (!$isEditingInvoice): ?>
                        <p class="invoice-movement-total-status" data-invoice-movement-total-status role="status" hidden></p>
                    <?php endif; ?>
                    <div class="invoice-summary"><div><span>Subtotal</span><strong id="invoiceSubtotal">$0.00</strong></div><div><span>IVA trasladado</span><strong id="invoiceTax">$0.00</strong></div><div data-invoice-advanced hidden><span>Retención IVA 4%</span><strong id="invoiceRetainedTax">$0.00</strong></div><div><span>Total</span><strong id="invoiceTotal">$0.00</strong></div>
                        <?php if ($isEditingInvoice): ?>
                            <button type="submit" class="button" data-invoice-submit disabled>Guardar cambios</button>
                            <button type="submit" class="button primary" name="stamp_on_save" value="1" data-invoice-submit disabled>Guardar y timbrar</button>
                        <?php else: ?>
                            <button type="submit" class="button" data-invoice-submit disabled>Guardar factura</button><button type="submit" class="button primary" name="stamp_on_save" value="1" data-invoice-submit disabled>Timbrar</button>
                        <?php endif; ?>
                    </div>
                </section>
            </form>
            <dialog id="invoiceProviderDialog" class="provider-upload-dialog" aria-labelledby="provider-document-title">
                <div class="panel provider-upload-panel">
                    <?php
                    $providerFormRoute = $isEditingInvoice ? '?invoice=edit&id=' . (int) $invoiceDraft['id'] : '?invoice=create';
                    if ($invoicePaymentPrefill) {
                        $providerFormRoute .= '&payment_id=' . (int) $invoicePaymentPrefill['id'];
                    }
                    $providerFormAction = $withMovementReturn($providerFormRoute);
                    $providerInDialog = true;
                    require __DIR__ . '/provider-upload-form.php';
                    ?>
                </div>
            </dialog>
                <div class="glass-modal-backdrop invoice-concept-modal" id="invoiceConceptModal" hidden>
                    <section class="glass-modal invoice-concept-dialog" role="dialog" aria-modal="true" aria-labelledby="invoiceConceptTitle" aria-describedby="invoiceConceptHelp">
                        <header class="invoice-concept-modal-header">
                            <div><p class="eyebrow">Partida de factura</p><h2 id="invoiceConceptTitle">Agregar concepto</h2><p id="invoiceConceptHelp">Selecciona el concepto y configura sus datos antes de incorporarlo al resumen.</p></div>
                            <button type="button" class="invoice-concept-close" id="invoiceConceptClose" aria-label="Cerrar configuración de concepto"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
                        </header>
                        <div class="invoice-concept-form-grid">
                            <label class="field invoice-concept-select"><span>Concepto *</span><select id="invoiceConcept" disabled required><option value="">Selecciona primero una empresa…</option></select><small id="invoiceConceptHint">La cantidad y el total son libres; el precio unitario se calcula automáticamente.</small></label>
                            <label class="field invoice-concept-description"><span>Descripción *</span><textarea id="invoiceConceptDescription" rows="3" maxlength="1000" required></textarea></label>
                            <label class="field"><span>Cantidad *</span><input type="number" id="invoiceConceptQuantity" min="0.000001" step="0.000001" value="1" required></label>
                            <label class="field"><span>Total con IVA *</span><input type="number" id="invoiceConceptPrice" min="0" step="0.01" value="0" aria-describedby="invoiceConceptAmountStatus" required><small id="invoiceConceptAmountStatus" role="status"></small></label>
                            <label class="field"><span>IVA *</span><select id="invoiceConceptTax"><option value="16">16%</option><option value="0">0%</option></select></label>
                            <div class="invoice-concept-preview" aria-live="polite"><span>Precio unitario con IVA</span><strong id="invoiceConceptPreviewTotal">$0.00</strong></div>
                        </div>
                        <div class="glass-modal-actions">
                            <button type="button" class="button" id="invoiceConceptCancel">Cancelar</button>
                            <button type="button" class="button primary" id="saveInvoiceConcept">Agregar al resumen</button>
                        </div>
                    </section>
                </div>
                <div class="glass-modal-backdrop invoice-import-modal" id="invoiceImportModal" hidden>
                    <section class="glass-modal invoice-import-dialog" role="dialog" aria-modal="true" aria-labelledby="invoiceImportTitle" aria-describedby="invoiceImportHelp">
                        <header class="invoice-concept-modal-header">
                            <div><p class="eyebrow">Plantilla de conceptos</p><h2 id="invoiceImportTitle">Importar factura</h2><p id="invoiceImportHelp">Pega el código HTML o copia directamente la tabla de la factura. Se cargarán únicamente los conceptos que existan para la empresa seleccionada.</p></div>
                            <button type="button" class="invoice-concept-close" id="invoiceImportClose" aria-label="Cerrar importación"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
                        </header>
                        <label class="field invoice-import-source"><span>HTML de la factura *</span><textarea id="invoiceImportHtml" rows="12" maxlength="500000" placeholder="Pega aquí el HTML de la factura…" spellcheck="false"></textarea><small>La plantilla debe incluir columnas de descripción, clave SAT, cantidad, unidad, subtotal, IVA y total.</small></label>
                        <div class="invoice-import-status" id="invoiceImportStatus" role="status" aria-live="polite" hidden></div>
                        <div class="glass-modal-actions">
                            <button type="button" class="button" id="invoiceImportCancel">Cancelar</button>
                            <button type="button" class="button primary" id="processInvoiceImport">Importar conceptos</button>
                        </div>
                    </section>
                </div>
        <?php elseif ($invoiceView === 'complements'): ?>
            <?php $invoiceComplements = invoice_repository()->associatedComplements((int) ($id ?? 0)); ?>
            <?php if (!$invoiceComplements): ?>
                <section class="panel"><div class="empty">No se encontró la factura solicitada.</div></section>
            <?php else: ?>
                <section class="panel">
                    <div class="panel-heading"><div><p class="eyebrow">Factura #<?= e($invoiceComplements['id']) ?></p><h2><?= e(($invoiceComplements['serie'] ?? '') . ($invoiceComplements['folio'] ?? '')) ?></h2><p class="panel-copy"><?= e($invoiceComplements['uuid'] ?: 'Factura sin UUID') ?></p></div></div>
                    <dl class="complement-detail-grid">
                        <div><dt>Empresa emisora</dt><dd><?= e($invoiceComplements['empresa']) ?></dd></div><div><dt>Cliente</dt><dd><?= e($invoiceComplements['cliente']) ?></dd></div>
                        <div><dt>Clave corta / receptor</dt><dd><?= e($invoiceComplements['clave_corta']) ?><small><?= e($invoiceComplements['receptor']) ?></small></dd></div><div><dt>Complementos asociados</dt><dd data-complement-sat-count><?= $invoiceComplements['complements'] ? '—' : '0' ?></dd></div>
                        <div><dt>Total de la factura</dt><dd><?= e(report_value($invoiceComplements['total_iva'], 'money')) ?></dd></div>
                        <?php if ((int) $invoiceComplements['metodo_pago'] === 2): ?>
                            <div><dt>Total pagado</dt><dd><?= e(report_value($invoiceComplements['paid'], 'money')) ?></dd></div>
                            <div><dt>Saldo restante</dt><dd><?= e(report_value($invoiceComplements['balance'], 'money')) ?></dd></div>
                        <?php endif; ?>
                    </dl>
                    <div class="table-wrap">
                        <table class="movement-table" data-complement-sat-invoice="<?= e($invoiceComplements['id']) ?>" data-complement-sat-token="<?= e(csrf_token()) ?>">
                            <thead><tr><th>Complemento</th><th>UUID</th><th>Fecha de pago</th><th>Pago / parcialidad</th><th>Saldo restante</th></tr></thead>
                            <tbody>
                            <?php foreach ($invoiceComplements['complements'] as $relation): ?>
                                <tr data-complement-sat-id="<?= e($relation['id_complemento']) ?>" hidden>
                                    <td><a href="?complement=detail&amp;id=<?= e($relation['id_complemento']) ?>">#<?= e($relation['id_complemento']) ?> · <?= e(($relation['serie'] ?? 'P') . ($relation['folio'] ?? '')) ?></a></td><td><?= e($relation['uuid']) ?></td><td><time datetime="<?= e($relation['fecha_pago']) ?>"><?= e(display_date($relation['fecha_pago'], true)) ?></time></td>
                                    <td><span class="movement-cell-main"><?= e(report_value($relation['monto'], 'money')) ?></span><span class="movement-cell-secondary">Parcialidad <?= e($relation['num_pago']) ?></span></td><td><?= e(report_value($relation['restante'], 'money')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                                <tr><td colspan="5" class="empty" data-complement-sat-message role="status"><?= $invoiceComplements['complements'] ? 'Consultando los complementos en el SAT…' : 'Esta factura no tiene complementos asociados vigentes.' ?></td></tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>
        <?php else: ?>
            <?php
            $invoiceSearch = $documentListSearch;
            [$invoiceFrom, $invoiceTo] = filter_date_range($_GET['from'] ?? '', $_GET['to'] ?? '');
            $invoiceTotal = invoice_repository()->countForList($invoiceSearch, $invoiceFrom, $invoiceTo, $invoicePendingOnly, $invoiceAutomaticOnly, $invoicePaymentMethod, $invoicePaymentStatus);
            $invoiceLastPage = max(1, (int) ceil($invoiceTotal / $documentPerPage));
            $invoicePage = min($invoiceLastPage, $documentRequestedPage);
            $invoiceResult = invoice_repository()->page($invoiceSearch, $invoicePage, $documentPerPage, $invoiceFrom, $invoiceTo, $invoicePendingOnly, $invoiceAutomaticOnly, $invoicePaymentMethod, $invoicePaymentStatus);
            $invoiceMonthStart = date('Y-m-01');
            $invoiceFilters = ['invoice' => 'list', 'q' => $invoiceSearch, 'from' => $invoiceFrom, 'to' => $invoiceTo,
                'pending' => $invoicePendingOnly ? '1' : null, 'automatic' => $invoiceAutomaticOnly ? '1' : null,
                'payment_method' => $invoicePaymentMethod === '' ? null : $invoicePaymentMethod,
                'payment_status' => $invoicePaymentStatus === '' ? null : $invoicePaymentStatus,
                'per_page' => $documentPerPage];
            $invoiceClearPending = array_replace($invoiceFilters, ['pending' => null]);
            $invoiceLiquidationUrl = '?' . http_build_query($invoiceFilters + ['page' => $invoicePage]);
            $canExportInvoices = $invoiceSearch !== '' || $invoiceFrom !== '' || $invoiceTo !== '' || $invoicePaymentStatus !== '';
            $invoiceHasSearchFilters = $canExportInvoices || $invoicePaymentMethod !== '';
            ?>
            <section class="panel">
                <div class="panel-heading list-tools">
                    <div>
                        <p class="eyebrow">Facturación</p>
                        <h2><?= $invoicePendingOnly ? 'Facturas pendientes de timbrado' : 'Facturas' ?></h2>
                        <p class="panel-copy"<?= $invoicePendingOnly ? '' : ' data-invoice-page-count' ?>>
                            <?= $invoicePendingOnly
                                ? number_format($invoiceTotal) . ' pendientes de timbrado'
                                : number_format(count($invoiceResult['rows'])) . ' resultados en esta página' ?>
                        </p>
                    </div>
                    <form method="get" id="invoiceListFilters" class="report-filters document-filters">
                        <input type="hidden" name="invoice" value="list">
                        <?php if ($invoicePendingOnly): ?><input type="hidden" name="pending" value="1"><?php endif; ?>
                        <?php if ($invoiceAutomaticOnly): ?><input type="hidden" name="automatic" value="1"><?php endif; ?>
                        <input type="search" name="q" value="<?= e($invoiceSearch) ?>" maxlength="160" placeholder="Folio, UUID, cliente o monto…" aria-label="Buscar facturas">
                        <label><span>Desde</span><input type="date" name="from" value="<?= e($invoiceFrom) ?>"></label>
                        <label><span>Hasta</span><input type="date" name="to" value="<?= e($invoiceTo) ?>"></label>
                        <fieldset class="movement-date-type invoice-payment-filter" data-invoice-payment-filter>
                            <legend>Método de pago</legend>
                            <div>
                                <?php foreach (['' => 'Todas', 'PPD' => 'PPD', 'PUE' => 'PUE'] as $method => $label): ?>
                                    <label><input type="radio" name="payment_method" value="<?= e($method) ?>"<?= $invoicePaymentMethod === $method ? ' checked' : '' ?>><span><?= e($label) ?></span></label>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                        <?php if (!$invoicePendingOnly): ?>
                            <fieldset class="movement-date-type invoice-payment-filter" data-invoice-payment-filter>
                                <legend>Estado de pago</legend>
                                <div>
                                    <?php foreach ($invoicePaymentStatusOptions as $paymentStatus => $label): ?>
                                        <label><input type="radio" name="payment_status" value="<?= e($paymentStatus) ?>"<?= $invoicePaymentStatus === $paymentStatus ? ' checked' : '' ?>><span><?= e($label) ?></span></label>
                                    <?php endforeach; ?>
                                </div>
                            </fieldset>
                        <?php endif; ?>
                        <button class="button document-search-button" type="submit">Buscar</button>
                        <?php if ($invoicePendingOnly): ?><a class="button" href="?<?= e(http_build_query($invoiceClearPending)) ?>">Quitar filtro de pendientes</a><?php endif; ?>
                        <button class="button" type="submit" name="export" value="xlsx" data-document-export<?= $canExportInvoices ? '' : ' disabled' ?>>Exportar a Excel</button>
                    </form>
                </div>
                <?php if ($invoicePendingOnly && $invoiceResult['rows'] !== []): ?>
                    <form method="post" id="prefacturaSelectionForm" class="pagination" action="?invoice=list&amp;pending=1"
                          data-confirm="¿Eliminar las prefacturas seleccionadas?" data-confirm-title="Eliminar prefacturas">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="invoice_delete">
                        <button type="submit" class="button compact" disabled>Eliminar seleccionadas</button>
                    </form>
                <?php endif; ?>
                <div class="table-wrap"><table class="movement-table invoice-table" data-invoice-status-token="<?= e(csrf_token()) ?>"><thead><tr>
                    <?php if ($invoicePendingOnly): ?><th><input type="checkbox" id="prefacturaSelectAll" aria-label="Seleccionar todas las prefacturas de esta página" disabled></th><?php endif; ?>
                    <th class="invoice-id-cell">ID / folio</th><th>Emisor</th><th>Receptor</th><th>Pago</th>
                    <?php if (!$invoicePendingOnly): ?><th>Status</th><?php endif; ?>
                    <th>Total</th><th>Fecha</th>
                    <th<?= $invoicePendingOnly ? '' : ' class="invoice-issued-actions-heading"' ?>>Acciones</th>
                </tr></thead><tbody><?php foreach ($invoiceResult['rows'] as $row): ?>
                <?php
                $invoiceStamped = trim((string) ($row['uuid'] ?? '')) !== '';
                $invoiceIsPending = App\InvoiceRepository::isPendingDocument($row);
                $paymentMethodCode = strtoupper(trim((string) $row['method_code']));
                $isSettled = (int) $row['is_settled'] === 1;
                $invoiceDate = substr(trim((string) $row['fecha']), 0, 10);
                $highlightUnpaidPue = false;
                if (!$invoicePendingOnly && $invoiceStamped && $paymentMethodCode === 'PUE' && !$isSettled
                    && (float) $row['saldo_pendiente'] > 0 && $invoiceDate < $invoiceMonthStart) {
                    $parsedInvoiceDate = DateTimeImmutable::createFromFormat('!Y-m-d', $invoiceDate);
                    $highlightUnpaidPue = $parsedInvoiceDate !== false && $parsedInvoiceDate->format('Y-m-d') === $invoiceDate;
                }
                $invoiceFolio = trim((string) ($row['serie'] . $row['folio'])) ?: ('#' . $row['id']);
                $canDeactivate = $invoiceIsPending && empty($row['has_signed_xml']);
                $invoiceActionUrl = $invoicePendingOnly ? '?invoice=list&pending=1' : '?invoice=list';
                ?>
                <tr<?= $highlightUnpaidPue ? ' class="invoice-overdue-pue"' : '' ?> data-invoice-row<?= $invoicePendingOnly && $invoiceIsPending ? ' data-record-row' : '' ?>
                    <?php if ($invoiceStamped): ?> data-invoice-sat-id="<?= e($row['id']) ?>"<?php endif; ?>>
                    <?php if ($invoicePendingOnly): ?>
                        <td><?php if ($canDeactivate): ?>
                            <input type="checkbox" name="invoice_ids[]" value="<?= e($row['id']) ?>" form="prefacturaSelectionForm" aria-label="Seleccionar prefactura #<?= e($row['id']) ?>">
                        <?php endif; ?></td>
                    <?php endif; ?>
                    <td class="invoice-id-cell"><strong>#<?= e($row['id']) ?></strong><small><?= e(($row['serie'] ?? '') . ($row['folio'] ?? '')) ?></small></td>
                    <td><span class="movement-cell-main invoice-company-name"><?= e($row['empresa']) ?></span><span class="movement-cell-secondary"><?= e($row['usuario']) ?></span></td>
                    <td>
                        <span class="movement-cell-main invoice-company-name"><?= e(trim((string) $row['receptor']) ?: 'Sin razón social') ?></span>
                        <?php if (trim((string) $row['rfc']) !== ''): ?><span class="movement-cell-secondary"><?= e(trim((string) $row['rfc'])) ?></span><?php endif; ?>
                    </td>
                    <td>
                        <?php
                        $paymentMethodLabel = trim((string) $row['metodo_pago']);
                        $paymentMethodNames = ['PUE' => 'Pago en una sola exhibición', 'PPD' => 'Pago en parcialidades o diferido'];
                        $hasPaymentMethodCode = isset($paymentMethodNames[$paymentMethodCode]);
                        if ($hasPaymentMethodCode) {
                            $paymentMethodLabel = preg_replace('/\s*\(' . $paymentMethodCode . '\)$/i', '', $paymentMethodLabel);
                            if ($paymentMethodLabel === '' || strcasecmp($paymentMethodLabel, $paymentMethodCode) === 0) {
                                $paymentMethodLabel = $paymentMethodNames[$paymentMethodCode];
                            }
                        }
                        ?>
                        <?php if ($hasPaymentMethodCode): ?>
                            <span class="invoice-payment-code invoice-payment-code-<?= e(strtolower($paymentMethodCode)) ?>"><?= e($paymentMethodCode) ?></span>
                        <?php endif; ?>
                        <span class="invoice-payment-method"><?= e($paymentMethodLabel ?: '—') ?></span>
                        <span class="movement-cell-secondary"><?= e(implode(' · ', array_filter([$row['forma_pago'], $row['id_pago'] ? 'Pago #' . $row['id_pago'] : '']))) ?></span>
                    </td>
                    <?php if (!$invoicePendingOnly): ?>
                        <td>
                            <span class="operation-badge invoice-status <?= $isSettled ? 'invoice-status-settled' : 'invoice-status-unsettled' ?>"><?= $isSettled ? 'Liquidada' : 'No liquidada' ?></span>
                            <?php if (!$isSettled && $paymentMethodCode !== 'PUE'): ?>
                                <span class="movement-cell-secondary"><?= e(report_value($row['saldo_pendiente'], 'money')) ?></span>
                            <?php endif; ?>
                            <?php $invoicePaymentCount = (int) $row['cantidad_pagos']; ?>
                            <?php if ($invoicePaymentCount > 0): ?>
                                <span class="movement-cell-secondary"><?= $invoicePaymentCount ?> <?= $invoicePaymentCount === 1 ? 'pago' : 'pagos' ?></span>
                            <?php endif; ?>
                        </td>
                    <?php endif; ?>
                    <td><?= e(report_value($row['total_iva'], 'money')) ?></td>
                    <td><time class="invoice-date" datetime="<?= e($row['fecha']) ?>"><?= e(display_date($row['fecha'], true)) ?></time></td>
                    <td>
                        <?php if ($invoiceStamped): ?>
                            <div class="invoice-issued-actions">
                                <a class="button compact" href="?document=invoice_pdf&amp;id=<?= e($row['id']) ?>"
                                   data-invoice-preview="Factura <?= e($invoiceFolio) ?>" target="_blank" rel="noopener">Ver PDF</a>
                                <button type="button" class="button compact"
                                        data-invoice-email-trigger data-invoice-id="<?= e($row['id']) ?>"
                                        data-invoice-folio="<?= e($invoiceFolio) ?>"
                                        data-invoice-email="<?= e($row['cliente_correo'] ?? '') ?>">Enviar PDF y XML por correo</button>
                                <?php if ((int) $row['has_visible_complements'] === 1): ?>
                                    <a class="button compact" href="?invoice=complements&amp;id=<?= e($row['id']) ?>">Complementos asociados</a>
                                <?php endif; ?>
                                <?php if ($paymentMethodCode === 'PUE' && !$isSettled && (int) $row['has_owned_issuer'] === 1): ?>
                                    <form method="post" action="<?= e($invoiceLiquidationUrl) ?>" data-confirm-sweetalert
                                          data-confirm="Al liquidar este movimiento debes de estar muy seguro porque tendra consecuencias contables"
                                          data-confirm-title="Liquidar factura" data-confirm-accept="Sí, liquidar">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="invoice_mark_paid">
                                        <input type="hidden" name="id" value="<?= e($row['id']) ?>">
                                        <input type="hidden" name="confirm_liquidation" value="">
                                        <button type="submit" class="button compact">Liquidar</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php elseif ($invoicePendingOnly && $invoiceIsPending): ?>
                            <button type="button" class="record-menu-trigger" data-record-menu-trigger aria-haspopup="menu"
                                    aria-label="Abrir acciones de la factura #<?= e($row['id']) ?>">•••</button>
                            <div class="record-action-source" hidden>
                                <a data-record-action data-action-icon="document" href="?document=invoice_pdf&amp;id=<?= e($row['id']) ?>"
                                   data-invoice-preview="Prefactura <?= e($invoiceFolio) ?>" target="_blank" rel="noopener">Ver prefactura</a>
                                <?php if (App\InvoiceRepository::supportsPendingEdit($row)): ?>
                                    <a data-record-action data-action-icon="✎" href="?invoice=edit&amp;id=<?= e($row['id']) ?>">Editar prefactura</a>
                                <?php endif; ?>
                                <a data-record-action data-action-icon="↓" href="?document=invoice_pre_pdf&amp;id=<?= e($row['id']) ?>" download>Descargar PDF</a>
                                <?php if ($row['receiver_id'] && $clientPortal->canIssue((int) $row['company_id'])): ?>
                                    <form method="post" action="<?= e($invoiceActionUrl) ?>" data-confirm="¿Timbrar la prefactura #<?= e($row['id']) ?>? Esta operación emitirá el CFDI."
                                          data-confirm-title="Timbrar factura" data-confirm-accept="Confirmar y timbrar">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="invoice_stamp">
                                        <input type="hidden" name="id" value="<?= e($row['id']) ?>">
                                        <button type="submit" data-record-action data-action-icon="✓">Timbrar prefactura</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($canDeactivate): ?>
                                    <form method="post" action="<?= e($invoiceActionUrl) ?>" data-confirm="¿Eliminar la prefactura #<?= e($row['id']) ?>?" data-confirm-title="Eliminar prefactura">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="invoice_delete">
                                        <input type="hidden" name="id" value="<?= e($row['id']) ?>">
                                        <button type="submit" data-record-action data-action-icon="×" data-action-danger>Eliminar prefactura</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php elseif ($invoiceIsPending): ?>
                            <span class="movement-cell-secondary">Pendiente de timbrar</span>
                        <?php else: ?>
                            <span class="movement-cell-secondary">Sin acciones disponibles</span>
                        <?php endif; ?>
                    </td>
                </tr><?php endforeach; ?>
                        <tr data-invoice-empty<?= $invoiceResult['rows'] === [] ? '' : ' hidden' ?>><td colspan="8" class="empty"><?= $invoiceHasSearchFilters
                            ? ($invoicePendingOnly ? 'No se encontraron prefacturas con los filtros activos.' : 'No se encontraron facturas con los filtros activos.')
                            : ($invoicePendingOnly ? 'No hay prefacturas pendientes de timbrado.' : 'No hay facturas para mostrar.') ?></td></tr>
                </tbody></table></div>
                <?php
                $pagination = [
                    'shown' => count($invoiceResult['rows']), 'total' => $invoiceTotal,
                    'page' => $invoicePage, 'lastPage' => $invoiceLastPage,
                    'label' => $invoicePendingOnly ? 'prefacturas' : 'facturas',
                    'form' => 'invoiceListFilters', 'filters' => $invoiceFilters,
                ];
                require __DIR__ . '/document-pagination.php';
                ?>
            </section>
            <dialog id="invoicePdfPreview" class="invoice-pdf-dialog" aria-labelledby="invoicePdfPreviewTitle">
                <header class="invoice-pdf-heading">
                    <h2 id="invoicePdfPreviewTitle">Vista previa del PDF</h2>
                    <div class="invoice-pdf-actions">
                        <a class="button compact" id="invoicePdfExternal" target="_blank" rel="noopener">Abrir en otra pestaña</a>
                        <form method="dialog"><button class="button compact" type="submit" autofocus>Cerrar</button></form>
                    </div>
                </header>
                <p id="invoicePdfLoading" class="invoice-pdf-loading" role="status" hidden>Cargando PDF…</p>
                <iframe id="invoicePdfFrame" title="Vista previa del comprobante en PDF"></iframe>
            </dialog>
        <?php endif; ?>
