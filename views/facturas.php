        <?php if ($invoiceView === 'provider-upload'): ?>
            <section class="panel provider-upload-panel" aria-labelledby="provider-document-title">
                <header class="provider-upload-heading">
                    <h2 id="provider-document-title">Documento del proveedor</h2>
                    <p id="provider-document-help">PDF, JPG o PNG · Máximo 10 MB</p>
                </header>
                <form class="provider-upload-form" method="post" action="?invoice=provider-upload" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="provider_upload">
                    <label class="field provider-upload-field">
                        <span>Archivo</span>
                        <input type="file" name="provider_document" accept="application/pdf,image/jpeg,image/png" aria-describedby="provider-document-help" required>
                    </label>
                    <div class="provider-upload-actions">
                        <button type="submit" class="button primary">Guardar documento</button>
                    </div>
                </form>
            </section>
        <?php elseif (in_array($invoiceView, ['create', 'edit'], true)): ?>
            <?php
            $isEditingInvoice = $invoiceDraft !== null;
            $invoiceData = invoice_repository()->formData();
            $invoiceInitialCompanyId = (int) ($invoiceDraft['company_id'] ?? $invoicePaymentPrefill['company_id'] ?? 0);
            $invoiceInitialClientId = (int) ($invoicePaymentPrefill['client_id'] ?? $clientPortal->walletId);
            $invoiceOnlyWallet = count($invoiceData['clients']) === 1 ? $invoiceData['clients'][0] : null;
            if (!$clientPortal->canIssue($invoiceInitialCompanyId)) {
                $invoiceInitialCompanyId = !$invoicePaymentPrefill && count($invoiceData['companies']) === 1 ? (int) $invoiceData['companies'][0]['id'] : 0;
            }
            ?>
            <?php if ($isEditingInvoice): ?>
                <section class="report-intro"><p>Prefactura <?= e($invoiceDraft['serie'] . '-' . $invoiceDraft['folio']) ?> · Pendiente de timbrado</p><a class="button" href="?document=invoice_pre_pdf&amp;id=<?= e($invoiceDraft['id']) ?>">Descargar PDF</a></section>
            <?php else: ?>
                <section class="report-intro"><p>Genera facturas con los catálogos de empresas, clientes, razones sociales, conceptos y claves fiscales de Sistema 14.</p><span class="operation-badge">Guardado transaccional</span></section>
            <?php endif; ?>
            <form method="post" id="invoiceForm" data-confirm="<?= $isEditingInvoice ? '¿Guardar los cambios de la prefactura?' : '¿Guardar esta factura y todos sus conceptos?' ?>" data-confirm-title="Confirmar factura"<?= $isEditingInvoice ? ' data-invoice-draft="' . e(json_encode(App\PortalText::repairValues($invoiceDraft), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) . '"' : '' ?>>
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="<?= $isEditingInvoice ? 'invoice_update' : 'invoice_create' ?>">
                <?php if ($isEditingInvoice): ?>
                    <input type="hidden" name="revision" value="<?= e($invoiceDraft['revision']) ?>">
                <?php endif; ?>
                <input type="hidden" name="stamp_submission" value="<?= e(bin2hex(random_bytes(16))) ?>">
                <input type="hidden" name="tipo_factura" id="invoiceType" value="sencilla">
                <section class="panel invoice-form-panel">
                    <div class="panel-heading"><div><p class="eyebrow">Datos fiscales</p><h2>Emisor y receptor</h2></div><div class="invoice-heading-actions"><label class="invoice-type-switch"><span><small>Tipo de factura</small><strong id="invoiceTypeLabel">Factura sencilla</strong></span><input type="checkbox" id="invoiceTypeSwitch" role="switch" aria-describedby="invoiceTypeHint"><i aria-hidden="true"></i></label><a class="button" href="<?= e($isEditingInvoice ? '?invoice=list&pending=1' : ($movementReturnUrl ?? '?invoice=list')) ?>">Volver</a></div></div>
                    <p class="invoice-type-hint" id="invoiceTypeHint">Ingreso en MXN · PUE · G03 · Sin retenciones</p>
                    <div class="form-grid invoice-header-grid">
                        <label class="field"><span>Empresa emisora *</span><select name="company_id" id="invoiceCompany" required<?= $isEditingInvoice ? ' disabled' : '' ?>><option value="">Seleccionar…</option><?php foreach ($invoiceData['companies'] as $item): ?><option value="<?= e($item['id']) ?>" <?= (int) $item['id'] === $invoiceInitialCompanyId ? 'selected' : '' ?>><?= e($item['razon']) ?> · <?= e($item['rfc']) ?></option><?php endforeach; ?></select></label>
                        <?php if ($invoiceOnlyWallet): ?>
                            <input type="hidden" name="client_id" id="invoiceClient" value="<?= e($invoiceOnlyWallet['id']) ?>">
                        <?php else: ?>
                            <label class="field"><span>Cartera</span><select name="client_id" id="invoiceClient" required><option value="">Seleccionar…</option><?php foreach ($invoiceData['clients'] as $item): ?><option value="<?= e($item['id']) ?>" <?= (int) $item['id'] === $invoiceInitialClientId ? 'selected' : '' ?>><?= e($item['nombre']) ?></option><?php endforeach; ?></select></label>
                        <?php endif; ?>
                        <label class="field"><span>Razón social / clave corta *</span><select name="receiver_id" id="invoiceReceiver" aria-describedby="invoiceReceiverRegime" required disabled><option value="">Selecciona primero una empresa emisora…</option></select><small id="invoiceReceiverRegime" aria-live="polite"></small></label>
                        <label class="field" data-invoice-advanced hidden><span>Método de pago *</span><select name="method_id" id="invoiceMethod" required><?php foreach ($invoiceData['methods'] as $item): ?><option value="<?= e($item['id']) ?>" data-code="<?= e(strtoupper(trim((string) $item['clave']))) ?>" <?= strtoupper(trim((string) $item['clave'])) === 'PUE' ? 'selected' : '' ?>><?= e($item['clave']) ?> · <?= e($item['metodo_pago']) ?></option><?php endforeach; ?></select></label>
                        <label class="field"><span>Forma de pago *</span><select name="form_id" id="invoicePaymentForm" required><option value="">Seleccionar…</option><?php foreach ($invoiceData['forms'] as $item): ?><option value="<?= e($item['id']) ?>" data-code="<?= e(str_pad(trim((string) $item['clave']), 2, '0', STR_PAD_LEFT)) ?>" <?= (int) $item['clave'] === 3 ? 'selected' : '' ?>><?= e(str_pad((string) $item['clave'], 2, '0', STR_PAD_LEFT)) ?> · <?= e($item['forma_pago']) ?></option><?php endforeach; ?></select></label>
                        <label class="field" data-invoice-advanced hidden><span>Uso CFDI *</span><select name="use_id" id="invoiceUse" required><option value="">Seleccionar…</option><?php foreach ($invoiceData['uses'] as $item): ?><option value="<?= e($item['id']) ?>" data-code="<?= e(strtoupper(trim((string) $item['cod_sat']))) ?>" <?= strtoupper(trim((string) $item['cod_sat'])) === 'G03' ? 'selected' : '' ?>><?= e($item['cod_sat']) ?> · <?= e($item['uso_cfdi']) ?></option><?php endforeach; ?></select></label>
                        <label class="field" data-invoice-advanced hidden><span>Moneda *</span><select name="currency_id" id="invoiceCurrency" required><?php foreach ($invoiceData['currencies'] as $item): $currencyCode = strtoupper(trim((string) $item['clave_moneda'])); ?><option value="<?= e($item['id']) ?>" data-code="<?= e($currencyCode) ?>" <?= $currencyCode === 'MXN' ? 'selected' : '' ?>><?= e($item['clave_moneda']) ?> · <?= e($item['moneda']) ?></option><?php endforeach; ?></select></label>
                        <label class="field" data-invoice-advanced hidden><span>Tipo de comprobante *</span><select name="voucher_type" id="invoiceVoucherType" required><option value="I">Ingreso</option><option value="E">Egreso</option><option value="T">Traslado</option><option value="N">Nómina</option><option value="P">Pago</option></select></label>
                        <label class="field" data-invoice-advanced hidden><span>Estatus de pago *</span><select name="status_payment" id="invoicePaymentStatus"><option value="Pagado">Pagado</option><option value="No Pagado">No pagado</option></select></label>
                        <label class="field" data-invoice-advanced hidden><span>Retención de IVA 4%</span><select name="retention" id="invoiceRetention"><option value="No">No</option><option value="Si">Sí</option></select></label>
                        <?php if (!$isEditingInvoice && $invoicePaymentPrefill): ?>
                            <input type="hidden" name="payment_id" value="<?= e($invoicePaymentPrefill['id']) ?>">
                        <?php elseif (!$isEditingInvoice): ?>
                            <label class="field" data-invoice-advanced hidden><span>Pago asociado</span><input type="number" name="payment_id" id="invoiceManualPayment" min="1" placeholder="ID opcional" disabled></label>
                        <?php endif; ?>
                    </div>
                    <?php if ($invoicePaymentPrefill): ?><div class="complement-payment-context" role="note"><span aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 4h14v16H5V4Zm3 4h8M8 12h8m-8 4h5"/></svg></span><div><strong>Movimiento #<?= e($invoicePaymentPrefill['id']) ?> · <?= e(report_value($invoicePaymentPrefill['amount'], 'money')) ?></strong><p>Selecciona una empresa emisora autorizada para tu usuario.</p></div></div><?php endif; ?>
                </section>
                <section class="panel invoice-concepts-panel">
                    <div class="panel-heading"><div><p class="eyebrow">Partidas</p><h2>Conceptos de factura</h2><p class="panel-copy">Aquí se muestra el resumen. La configuración de cada partida se realiza en una ventana independiente.</p></div><div class="panel-actions"><button type="button" class="button" id="importInvoiceCapture" aria-haspopup="dialog" aria-controls="invoiceImportModal" disabled><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 19h14"/></svg><span>Importar captura</span></button><button type="button" class="button primary" id="addInvoiceConcept" aria-haspopup="dialog" aria-controls="invoiceConceptModal" disabled><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg><span>Agregar concepto</span></button></div></div>
                    <div class="table-wrap"><table class="invoice-lines"><thead><tr><th>Concepto / descripción</th><th>Cantidad</th><th>P/U con IVA</th><th>IVA</th><th>Total</th><th>Acciones</th></tr></thead><tbody id="invoiceLines"><tr class="invoice-empty"><td colspan="6" class="empty">Selecciona una empresa y agrega al menos un concepto.</td></tr></tbody></table></div>
                    <div class="invoice-summary"><div><span>Subtotal</span><strong id="invoiceSubtotal">$0.00</strong></div><div><span>IVA trasladado</span><strong id="invoiceTax">$0.00</strong></div><div data-invoice-advanced hidden><span>Retención IVA 4%</span><strong id="invoiceRetainedTax">$0.00</strong></div><div><span>Total</span><strong id="invoiceTotal">$0.00</strong></div>
                        <?php if ($isEditingInvoice): ?>
                            <button type="submit" class="button" data-invoice-draft-submit disabled>Guardar cambios</button>
                            <button type="submit" class="button primary" name="stamp_on_save" value="1" data-invoice-draft-submit disabled>Guardar y timbrar</button>
                        <?php else: ?>
                            <button type="submit" class="button">Guardar factura</button><button type="submit" class="button primary" name="stamp_on_save" value="1">Timbrar</button>
                        <?php endif; ?>
                    </div>
                </section>
            </form>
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
                            <label class="field"><span>Total con IVA *</span><input type="number" id="invoiceConceptPrice" min="0" step="0.01" value="0" required></label>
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
                <section class="panel"><div class="empty">No se encontró la factura PPD solicitada. <a href="?invoice=list">Volver al listado</a></div></section>
            <?php else: ?>
                <section class="report-intro"><p>Complementos de pago aplicados exclusivamente a esta factura PPD.</p><span class="operation-badge"><?= e($invoiceComplements['complement_count']) ?> complemento(s)</span></section>
                <section class="panel">
                    <div class="panel-heading"><div><p class="eyebrow">Factura #<?= e($invoiceComplements['id']) ?></p><h2><?= e(($invoiceComplements['serie'] ?? '') . ($invoiceComplements['folio'] ?? '')) ?></h2><p class="panel-copy"><?= e($invoiceComplements['uuid'] ?: 'Factura sin UUID') ?></p></div><a class="button" href="?invoice=list">Volver a facturas</a></div>
                    <dl class="complement-detail-grid">
                        <div><dt>Empresa emisora</dt><dd><?= e($invoiceComplements['empresa']) ?></dd></div><div><dt>Cliente</dt><dd><?= e($invoiceComplements['cliente']) ?></dd></div>
                        <div><dt>Clave corta / receptor</dt><dd><?= e($invoiceComplements['clave_corta']) ?><small><?= e($invoiceComplements['receptor']) ?></small></dd></div><div><dt>Complementos asociados</dt><dd><?= e($invoiceComplements['complement_count']) ?></dd></div>
                        <div><dt>Total de la factura</dt><dd><?= e(report_value($invoiceComplements['total_iva'], 'money')) ?></dd></div><div><dt>Total pagado</dt><dd><?= e(report_value($invoiceComplements['paid'], 'money')) ?></dd></div>
                        <div><dt>Saldo restante</dt><dd><?= e(report_value($invoiceComplements['balance'], 'money')) ?></dd></div>
                    </dl>
                    <div class="table-wrap"><table class="movement-table"><thead><tr><th>Complemento</th><th>UUID</th><th>Fecha de pago</th><th>Pago / parcialidad</th><th>Saldo restante</th><th>Estado</th></tr></thead><tbody><?php foreach ($invoiceComplements['complements'] as $relation): ?><tr>
                        <td><a href="?complement=detail&amp;id=<?= e($relation['id_complemento']) ?>">#<?= e($relation['id_complemento']) ?> · <?= e(($relation['serie'] ?? 'P') . ($relation['folio'] ?? '')) ?></a></td><td><?= e($relation['uuid'] ?: 'Sin UUID') ?></td><td><time datetime="<?= e($relation['fecha_pago']) ?>"><?= e(display_date($relation['fecha_pago'], true)) ?></time></td>
                        <td><span class="movement-cell-main"><?= e(report_value($relation['monto'], 'money')) ?></span><span class="movement-cell-secondary">Parcialidad <?= e($relation['num_pago']) ?></span></td><td><?= e(report_value($relation['restante'], 'money')) ?></td><td><?= e(trim((string) $relation['uuid']) !== '' ? 'Timbrado' : ($relation['status'] ?: ($relation['status_error'] ?: 'Pendiente'))) ?></td>
                    </tr><?php endforeach; ?><?php if ($invoiceComplements['complements'] === []): ?><tr><td colspan="6" class="empty">Esta factura todavía no tiene complementos asociados.</td></tr><?php endif; ?></tbody></table></div>
                </section>
            <?php endif; ?>
        <?php else: ?>
            <?php
            $invoicePage = max(1, (int) ($_GET['page'] ?? 1));
            $invoiceSearch = trim((string) ($_GET['q'] ?? ''));
            [$invoiceFrom, $invoiceTo] = filter_date_range($_GET['from'] ?? '', $_GET['to'] ?? '');
            $invoiceResult = invoice_repository()->page($invoiceSearch, $invoicePage, 25, $invoiceFrom, $invoiceTo, $invoicePendingOnly, $invoiceAutomaticOnly);
            $invoicePendingCount = invoice_repository()->countPendingStamp($invoiceSearch, $invoiceFrom, $invoiceTo, $invoiceAutomaticOnly);
            $invoiceFilters = ['invoice' => 'list', 'q' => $invoiceSearch, 'from' => $invoiceFrom, 'to' => $invoiceTo,
                'pending' => $invoicePendingOnly ? '1' : null, 'automatic' => $invoiceAutomaticOnly ? '1' : null];
            $invoiceToggleFilters = array_replace($invoiceFilters, ['pending' => $invoicePendingOnly ? null : '1']);
            $invoiceClearSearch = array_replace($invoiceFilters, ['q' => null, 'from' => null, 'to' => null]);
            ?>
            <section class="report-intro"><p>Facturas guardadas en la tabla original, con emisor, receptor, relación de pago y estado fiscal.</p></section>
            <section class="panel">
                <div class="panel-heading list-tools">
                    <div>
                        <p class="eyebrow">Facturación</p>
                        <h2><?= $invoicePendingOnly ? 'Facturas pendientes de timbrado' : 'Facturas' ?></h2>
                        <p class="panel-copy">
                            <?= $invoicePendingOnly
                                ? number_format($invoicePendingCount) . ' pendientes de timbrado'
                                : number_format(count($invoiceResult['rows'])) . ' resultados en esta página' ?>
                        </p>
                    </div>
                    <form method="get" class="report-filters document-filters">
                        <input type="hidden" name="invoice" value="list">
                        <?php if ($invoicePendingOnly): ?><input type="hidden" name="pending" value="1"><?php endif; ?>
                        <?php if ($invoiceAutomaticOnly): ?><input type="hidden" name="automatic" value="1"><?php endif; ?>
                        <input type="search" name="q" value="<?= e($invoiceSearch) ?>" placeholder="Folio, UUID, cliente o monto…" aria-label="Buscar facturas">
                        <label><span>Desde</span><input type="date" name="from" value="<?= e($invoiceFrom) ?>"></label>
                        <label><span>Hasta</span><input type="date" name="to" value="<?= e($invoiceTo) ?>"></label>
                        <button class="button" type="submit">Filtrar</button>
                        <a class="button" href="?<?= e(http_build_query($invoiceToggleFilters)) ?>"><?= $invoicePendingOnly ? 'Quitar filtro de pendientes' : 'Ver prefacturas (' . number_format($invoicePendingCount) . ')' ?></a>
                        <a class="button" href="?<?= e(http_build_query($invoiceFilters + ['export' => 'xlsx'])) ?>">Exportar a Excel</a>
                        <?php if ($invoiceSearch !== '' || $invoiceFrom !== '' || $invoiceTo !== ''): ?><a class="button subtle" href="?<?= e(http_build_query($invoiceClearSearch)) ?>">Limpiar</a><?php endif; ?>
                    </form>
                </div>
                <div class="table-wrap"><table class="movement-table invoice-table"><thead><tr>
                    <th>ID / folio</th><th>Emisor</th><th>Receptor</th><th>Pago</th><th>Total</th><th>Fecha</th>
                    <?php if ($invoicePendingOnly): ?><th>Acciones</th><?php endif; ?>
                    <?php /* <th>Timbrar</th><th>Estado fiscal / acciones</th> */ ?>
                </tr></thead><tbody><?php foreach ($invoiceResult['rows'] as $row): ?>
                <?php /* Preparación y menú contextual de las columnas ocultas.
                <?php
                $invoiceStamped = trim((string) ($row['uuid'] ?? '')) !== '';
                $canStampInvoice = $clientPortal->canIssue((int) $row['company_id']); ?>
                <tr data-record-row data-record-kind="invoice" data-record-id="<?= e($row['id']) ?>">
                <?php */ ?>
                <tr>
                    <td><span class="movement-cell-main">#<?= e($row['id']) ?></span><span class="movement-cell-secondary"><?= e(($row['serie'] ?? '') . ($row['folio'] ?? '')) ?></span></td>
                    <td><span class="movement-cell-main"><?= e($row['empresa']) ?></span><span class="movement-cell-secondary"><?= e($row['usuario']) ?></span></td>
                    <td><span class="movement-cell-main"><?= e($row['cliente']) ?></span><span class="movement-cell-secondary"><?= e($row['rfc']) ?> · <?= e($row['receptor']) ?></span></td>
                    <td><span class="movement-cell-main"><?= e($row['metodo_pago']) ?></span><span class="movement-cell-secondary"><?= e($row['forma_pago']) ?> · <?= e($row['status_pago']) ?><?= $row['id_pago'] ? ' · Pago #' . e($row['id_pago']) : '' ?></span></td>
                    <td><?= e(report_value($row['total_iva'], 'money')) ?></td>
                    <td><time class="movement-cell-main" datetime="<?= e($row['fecha']) ?>"><?= e(display_date($row['fecha'], true)) ?></time></td>
                    <?php if ($invoicePendingOnly): ?>
                        <td>
                            <?php if (App\InvoiceRepository::isPendingDocument($row)): ?>
                                <div class="prefactura-actions">
                                    <?php if (App\InvoiceRepository::supportsPendingEdit($row)): ?>
                                        <a class="button compact" href="?invoice=edit&amp;id=<?= e($row['id']) ?>">Editar</a>
                                    <?php endif; ?>
                                    <a class="button compact" href="?document=invoice_pre_pdf&amp;id=<?= e($row['id']) ?>" download>Descargar PDF</a>
                                    <?php if ($clientPortal->canIssue((int) $row['company_id'])): ?>
                                        <form method="post" action="?invoice=list&amp;pending=1" data-confirm="¿Timbrar la prefactura #<?= e($row['id']) ?>? Esta operación emitirá el CFDI." data-confirm-title="Timbrar factura" data-confirm-accept="Confirmar y timbrar">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="action" value="invoice_stamp">
                                            <input type="hidden" name="id" value="<?= e($row['id']) ?>">
                                            <button type="submit" class="button primary compact">Timbrar</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            <?php else: ?>
                                <span aria-label="Sin acciones disponibles">—</span>
                            <?php endif; ?>
                        </td>
                    <?php endif; ?>
                    <?php /* Columnas de timbrado y acciones fiscales.
                    <td class="document-stamp-cell"><?php if (!$invoiceStamped && $canStampInvoice): ?><form method="post" class="direct-stamp-form" data-confirm="¿Timbrar fiscalmente la factura #<?= e($row['id']) ?>? Esta operación emitirá el CFDI." data-confirm-title="Timbrar factura"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="invoice_stamp"><input type="hidden" name="id" value="<?= e($row['id']) ?>"><button type="submit" class="button primary compact" aria-label="Timbrar factura #<?= e($row['id']) ?>">Timbrar</button></form><?php else: ?><span aria-label="<?= $invoiceStamped ? 'Factura ya timbrada' : 'Emisora sin autorización de timbrado' ?>">—</span><?php endif; ?></td>
                    <td><span class="movement-cell-main"><?= e($row['status'] ?: ($invoiceStamped ? 'Timbrada' : 'Pendiente')) ?></span><span class="movement-cell-secondary"><?= e($row['uuid'] ?: ($row['status_error'] ?: 'Sin UUID')) ?></span>
                        <div class="record-action-controls">
                            <button type="button" class="record-menu-trigger" data-record-menu-trigger aria-label="Abrir acciones de la factura #<?= e($row['id']) ?>">•••</button>
                            <div class="record-action-source" hidden>
                                <?php if ((int) $row['method_id'] === 2): ?>
                                    <?php if ($canStampInvoice): ?><a data-record-action data-action-label="Hacer complemento de pago" data-action-icon="$" href="?complement=create&amp;invoice_id=<?= e($row['id']) ?>" target="_blank" rel="noopener">Hacer complemento de pago</a><?php endif; ?>
                                    <a data-record-action data-action-label="Ver complementos asociados" data-action-icon="⌕" href="?invoice=complements&amp;id=<?= e($row['id']) ?>">Ver complementos asociados</a>
                                <?php endif; ?>
                                <?php if (!$invoiceStamped): ?>
                                    <?php if ($canStampInvoice): ?><form method="post" data-confirm="¿Timbrar fiscalmente la factura #<?= e($row['id']) ?>? Esta operación emitirá el CFDI." data-confirm-title="Timbrar factura"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="invoice_stamp"><input type="hidden" name="id" value="<?= e($row['id']) ?>"><button id="invoiceStamp<?= e($row['id']) ?>" type="submit" data-record-action data-action-label="Timbrar factura" data-action-icon="✓">Timbrar</button></form><?php endif; ?>
                                    <a data-record-action data-action-label="Ver PDF previo" data-action-icon="▧" href="?document=invoice_pdf&amp;id=<?= e($row['id']) ?>" target="_blank" rel="noopener">Ver PDF</a>
                                    <a data-record-action data-action-label="Descargar PRE XML" data-action-icon="&lt;/&gt;" href="?document=invoice_pre_xml&amp;id=<?= e($row['id']) ?>" target="_blank" rel="noopener">PRE XML</a>
                                    <form method="post" data-confirm="¿Eliminar esta factura pendiente y todos sus conceptos?" data-confirm-title="Eliminar factura"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="invoice_delete"><input type="hidden" name="id" value="<?= e($row['id']) ?>"><button type="submit" data-record-action data-action-label="Eliminar pendiente" data-action-icon="×" data-action-danger>Eliminar</button></form>
                                <?php else: ?>
                                    <button type="button" data-record-action data-action-label="Copiar UUID" data-action-icon="⧉" data-copy-uuid="<?= e($row['uuid']) ?>">Copiar UUID</button>
                                    <a data-record-action data-action-label="Ver PDF" data-action-icon="▧" href="?document=invoice_pdf&amp;id=<?= e($row['id']) ?>" target="_blank" rel="noopener">Ver PDF</a>
                                    <a data-record-action data-action-label="Descargar XML" data-action-icon="&lt;/&gt;" href="?document=invoice_xml&amp;id=<?= e($row['id']) ?>" target="_blank" rel="noopener">XML</a>
                                    <form method="post" data-confirm="¿Reenviar al correo principal del cliente el PDF y el XML timbrado?" data-confirm-title="Reenviar factura"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="invoice_resend"><input type="hidden" name="id" value="<?= e($row['id']) ?>"><button type="submit" data-record-action data-action-label="Reenviar por correo" data-action-icon="↗">Reenviar</button></form>
                                <?php endif; ?>
                                <button type="button" data-record-action data-action-label="Enviar a correo" data-action-icon="mail" data-invoice-email-trigger data-invoice-id="<?= e($row['id']) ?>" data-invoice-folio="<?= e(trim((string) (($row['serie'] ?? '') . ($row['folio'] ?? ''))) ?: ('#' . $row['id'])) ?>" data-invoice-email="<?= e($row['cliente_correo'] ?? '') ?>">Enviar a correo</button>
                            </div>
                        </div>
                    </td>
                    <?php */ ?>
                </tr><?php endforeach; ?><?php if ($invoiceResult['rows'] === []): ?><tr><td colspan="<?= $invoicePendingOnly ? 7 : 6 ?>" class="empty">No hay facturas para mostrar.</td></tr><?php endif; ?></tbody></table></div>
                <div class="pagination"><span>Página <?= $invoiceResult['page'] ?><?= $invoiceResult['hasNext'] ? ' · Hay más resultados' : '' ?></span><div><?php if ($invoiceResult['page'] > 1): ?><a class="button" href="?<?= e(http_build_query($invoiceFilters + ['page'=>$invoiceResult['page']-1])) ?>">← Anterior</a><?php endif; ?><?php if ($invoiceResult['hasNext']): ?><a class="button" href="?<?= e(http_build_query($invoiceFilters + ['page'=>$invoiceResult['page']+1])) ?>">Siguiente →</a><?php endif; ?></div></div>
            </section>
        <?php endif; ?>
