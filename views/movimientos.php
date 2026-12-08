        <?php
        $movementPage = $documentRequestedPage;
        $movementSearch = trim((string) ($_GET['q'] ?? ''));
        [$movementFrom, $movementTo] = in_array($movementKey, ['cartera', 'asignados'], true)
            ? filter_date_range($_GET['from'] ?? '', $_GET['to'] ?? '')
            : ['', ''];
        $defaultMovementDateType = $movementKey === 'asignados' ? 'assigned' : 'bank';
        $requestedMovementDateType = $_GET['date_type'] ?? $defaultMovementDateType;
        $movementDateType = in_array($requestedMovementDateType, ['bank', 'assigned'], true)
            ? $requestedMovementDateType : $defaultMovementDateType;
        $requestedMovementPerPage = is_string($_GET['per_page'] ?? null)
            ? strtolower(trim($_GET['per_page']))
            : '25';
        $movementPerPageValue = '25';
        $movementPerPage = 25;
        $movementDocumentFilterLabels = [
            '' => 'Todos',
            'document' => 'Con documento',
            'none' => 'Sin documento',
        ];
        $movementTypeFilterLabels = [
            '' => 'Todos',
            'deposit' => 'Depósitos',
            'withdrawal' => 'Retiros',
        ];
        $requestedDocumentFilters = $_GET['doc_filter'] ?? ['none'];
        $requestedDocumentFilters = is_array($requestedDocumentFilters)
            ? $requestedDocumentFilters
            : [$requestedDocumentFilters];
        $movementDocumentFilters = $movementKey === 'asignados'
            ? array_values(array_unique(array_intersect(
                array_map('strval', $requestedDocumentFilters),
                ['document', 'none']
            )))
            : [];
        if (in_array('document', $movementDocumentFilters, true)
            && in_array('none', $movementDocumentFilters, true)) {
            $movementDocumentFilters = array_values(array_filter(
                $movementDocumentFilters,
                static fn (string $filter): bool => $filter !== 'none'
            ));
        }
        $requestedMovementTypeFilter = (string) ($_GET['movement_type'] ?? '');
        $movementTypeFilter = $movementKey === 'asignados'
            && array_key_exists($requestedMovementTypeFilter, $movementTypeFilterLabels)
                ? $requestedMovementTypeFilter
                : '';
        if ($movementTypeFilter === 'withdrawal') {
            $movementDocumentFilters = [];
        } elseif ($movementDocumentFilters !== []) {
            $movementTypeFilter = 'deposit';
        }
        $movementCompanies = $movementKey === 'asignados'
            ? movement_repository()->companiesForFilter()
            : [];
        $validMovementCompanyIds = array_map(
            static fn (array $company): int => (int) $company['id'],
            $movementCompanies
        );
        $requestedExcludedCompanies = $_GET['company_exclude'] ?? [];
        $requestedExcludedCompanies = is_array($requestedExcludedCompanies)
            ? $requestedExcludedCompanies
            : [$requestedExcludedCompanies];
        $movementExcludedCompanies = $movementKey === 'asignados'
            ? array_values(array_unique(array_intersect(
                array_map('intval', $requestedExcludedCompanies),
                $validMovementCompanyIds
            )))
            : [];
        $movementListsAll = false;
        $movementSupportsFullPagination = true;
        $movementHasAppliedFilter = $movementSearch !== '' || $movementFrom !== '' || $movementTo !== ''
            || $movementDocumentFilters !== [] || $movementTypeFilter !== ''
            || $movementExcludedCompanies !== [];
        if ($movementKey === 'asignados') {
            $movementPerPage = $documentPerPage;
            $movementPerPageValue = (string) $documentPerPage;
        } elseif ($movementSupportsFullPagination && in_array($requestedMovementPerPage, ['25', '50', '100'], true)) {
            $movementPerPageValue = $requestedMovementPerPage;
            $movementPerPage = (int) $requestedMovementPerPage;
        } elseif ($movementSupportsFullPagination && $requestedMovementPerPage === 'all' && $movementHasAppliedFilter) {
            $movementPerPageValue = 'all';
            $movementPerPage = 0;
        }
        $movementClientId = $clientPortal->walletId;
        $movementClient = $movementClientId ? movement_repository()->client($movementClientId) : null;
        $movementAccess = $movementKey === 'asignados' ? $clientPortal->forAllAuthorizedCompanies() : $clientPortal;
        $movementActionCompanies = array_fill_keys(array_column($movementAccess->companiesInContext(), 'id'), true);
        $movementHasVisibleSearch = in_array($movementKey, ['sin-asignar', 'asignados'], true);
        $movementResult = movement_repository()->page(
            $movementKey,
            $movement,
            $movementListsAll ? '' : $movementSearch,
            $movementPage,
            $movementPerPage,
            $movementClientId,
            $movementDocumentFilters,
            $movementTypeFilter,
            $movementFrom,
            $movementTo,
            $movementDateType,
            $movementExcludedCompanies
        );
        $visibleMovementInvoices = $visibleMovementComplements = [];
        if ($clientPortal !== null) {
            $rows = $movementResult['rows'] ?? [];
            $visibleMovementInvoices = $movementAccess->visibleDocumentCompanies('factura', array_merge(
                array_column($rows, 'id_factura'),
                array_column($rows, 'matched_invoice_id')
            ), $movementKey === 'asignados');
            $visibleMovementComplements = $movementAccess->visibleDocumentCompanies(
                'complemento', array_column($rows, 'id_factura_res'), $movementKey === 'asignados'
            );
        }
        $movementPaginationQuery = [
            'movement' => $movementKey,
            'client' => $movementClient['id'] ?? null,
            'q' => $movementSearch !== '' ? $movementSearch : null,
            'doc_filter' => $movementKey === 'asignados' ? ($movementDocumentFilters[0] ?? '') : null,
            'movement_type' => $movementTypeFilter ?: null,
            'company_exclude' => $movementExcludedCompanies ?: null,
            'from' => $movementFrom ?: null,
            'to' => $movementTo ?: null,
            'date_type' => $movementDateType,
            'per_page' => $movementSupportsFullPagination ? $movementPerPageValue : null,
        ];
        $movementCurrentQuery = $movementPaginationQuery + ['page' => $movementResult['page']];
        $movementReturnQuery = http_build_query($movementCurrentQuery);
        $movementMonthStart = date('Y-m-01');
        $captureMovementId = $movementKey === 'asignados' ? filter_var($_GET['capture_movement'] ?? null, FILTER_VALIDATE_INT) : false;
        $bankCapture = $captureMovementId > 0 ? movement_repository()->bankCaptureForMovement($captureMovementId) : null;
        $movementPageNumbers = [];
        if ($movementKey !== 'asignados' && $movementSupportsFullPagination && $movementPerPageValue !== 'all' && $movementResult) {
            $currentMovementPage = (int) $movementResult['page'];
            $lastMovementPage = (int) $movementResult['lastPage'];
            $firstVisiblePage = max(1, $currentMovementPage - 2);
            $lastVisiblePage = min($lastMovementPage, $currentMovementPage + 2);
            if ($currentMovementPage <= 3) {
                $lastVisiblePage = min($lastMovementPage, 5);
            }
            if ($currentMovementPage >= $lastMovementPage - 2) {
                $firstVisiblePage = max(1, $lastMovementPage - 4);
            }
            $movementPageNumbers = range($firstVisiblePage, $lastVisiblePage);
        }
        ?>
        <section class="report-intro movement-intro">
            <p><?= e($movementClient ? 'Movimientos de la cartera ' . $movementClient['nombre'] . ' (#' . $movementClient['id'] . ').' : $movement['description']) ?></p>
            <?php if ($movementKey === 'asignados'): ?><p>Consulta todas las empresas de la cartera o limita el listado con el filtro Empresas.</p><?php endif; ?>
        </section>

        <?php if ($captureMovementId > 0): ?>
            <section class="panel" id="captura-bancaria">
                <div class="panel-heading">
                    <h2><?= $bankCapture ? 'Captura bancaria #' . e($bankCapture['id']) : 'Captura bancaria no disponible' ?></h2>
                    <a class="button" href="?<?= e($movementReturnQuery) ?>">Volver al listado</a>
                </div>
                <?php if ($bankCapture): ?>
                    <div class="table-wrap"><table class="movement-table">
                        <thead><tr><th>Movimiento</th><th>Empresa</th><th>Banco / cuenta</th><th>Fecha y hora de captura</th><th>Importe</th></tr></thead>
                        <tbody><tr>
                            <td>#<?= e($bankCapture['movement_id']) ?></td>
                            <td><?= e($bankCapture['empresa']) ?></td>
                            <td><?= e($bankCapture['banco']) ?> · <?= e($bankCapture['cuenta']) ?></td>
                            <td><?= e(display_date($bankCapture['fecha'])) ?> <?= e($bankCapture['hora']) ?></td>
                            <td><?= e(report_value($bankCapture['monto'], 'money')) ?></td>
                        </tr></tbody>
                    </table></div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
        <section class="panel movement-panel<?= $movementKey === 'cartera' ? ' movement-panel-cartera' : '' ?>">
            <div class="panel-heading list-tools">
                <div><p class="eyebrow">Movimientos</p><h2><?= number_format((int) $movementResult['total']) ?> movimientos</h2><p class="panel-copy"><?= $movementListsAll ? 'Total de movimientos pendientes' : ($movementSupportsFullPagination ? 'Total de resultados encontrados' : 'Resultados de la página actual') ?></p></div>
                <form method="get" id="movementListFilters" class="search<?= $movementKey === 'asignados' ? ' movement-filter-toolbar' : '' ?>"<?= $movementHasVisibleSearch ? ' data-visible-movement-search' : '' ?><?= $movementListsAll ? ' data-local-movement-search' : '' ?>>
                    <input type="hidden" name="movement" value="<?= e($movementKey) ?>">
                    <?php if ($movementClient): ?><input type="hidden" name="client" value="<?= e($movementClient['id']) ?>"><?php endif; ?>
                    <?php if ($movementKey === 'asignados'): ?><label class="movement-query-filter"><span>Buscar movimientos</span><input type="search" name="q" value="<?= e($movementSearch) ?>" placeholder="Descripción, detalle, monto…"<?= $movementHasVisibleSearch ? ' autocomplete="off" aria-describedby="visibleMovementSearchStatus" data-visible-movement-input' : '' ?>></label><?php else: ?><input type="search" name="q" value="<?= e($movementSearch) ?>" placeholder="Buscar por descripción, detalle, monto…"<?= $movementHasVisibleSearch ? ' autocomplete="off" aria-describedby="visibleMovementSearchStatus" data-visible-movement-input' : '' ?>><?php endif; ?>
                    <fieldset class="movement-date-type">
                        <legend>Filtrar rango por</legend>
                        <div>
                            <label><input type="radio" name="date_type" value="bank" <?= $movementDateType === 'bank' ? 'checked' : '' ?>><span>Fecha de banco</span></label>
                            <label><input type="radio" name="date_type" value="assigned" <?= $movementDateType === 'assigned' ? 'checked' : '' ?>><span>Fecha de asignación</span></label>
                        </div>
                    </fieldset>
                    <label class="movement-date-filter"><span>Desde</span><input type="date" name="from" value="<?= e($movementFrom) ?>"></label>
                    <label class="movement-date-filter"><span>Hasta</span><input type="date" name="to" value="<?= e($movementTo) ?>"></label>
                    <?php if ($movementKey === 'asignados' && $movementCompanies !== []): ?>
                        <?php $selectedMovementCompanyCount = count($movementCompanies) - count($movementExcludedCompanies); ?>
                        <div class="movement-company-filter-group">
                            <span>Empresas</span>
                            <details class="movement-company-filter" data-company-filter>
                                <summary><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20V6h7v14M11 10h9v10M7 9h1m-1 4h1m-1 4h1m7-3h1m-1 3h1"/></svg><span>Seleccionar</span><b data-company-filter-count><?= $selectedMovementCompanyCount === count($movementCompanies) ? 'Todas' : e($selectedMovementCompanyCount . ' de ' . count($movementCompanies)) ?></b></summary>
                                <div class="movement-company-filter-panel">
                                    <header><div><strong>Empresas visibles</strong><small>Desmarca las que no quieras mostrar.</small></div><span data-company-filter-live role="status" aria-live="polite"><?= e($selectedMovementCompanyCount . ' seleccionadas') ?></span></header>
                                    <label class="movement-company-filter-search"><span class="sr-only">Buscar empresa dentro del filtro</span><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg><input type="search" placeholder="Buscar empresa…" autocomplete="off" data-company-filter-search></label>
                                    <div class="movement-company-filter-actions"><button type="button" data-company-filter-all>Marcar todas</button><button type="button" data-company-filter-none>Desmarcar todas</button></div>
                                    <div class="movement-company-filter-options" data-company-filter-options>
                                        <?php foreach ($movementCompanies as $company): ?>
                                            <?php $companyExcluded = in_array((int) $company['id'], $movementExcludedCompanies, true); ?>
                                            <label data-company-filter-option data-company-search="<?= e(mb_strtolower((string) $company['razon']) . ' ' . $company['id']) ?>"><input type="checkbox" value="<?= e($company['id']) ?>" data-company-filter-checkbox <?= $companyExcluded ? '' : 'checked' ?>><span><strong><?= e($company['razon']) ?></strong><small>#<?= e($company['id']) ?></small></span></label>
                                        <?php endforeach; ?>
                                        <p class="movement-company-filter-empty" data-company-filter-empty hidden>No hay empresas que coincidan.</p>
                                    </div>
                                    <footer><button class="button primary" type="submit">Aplicar empresas</button></footer>
                                </div>
                            </details>
                        </div>
                    <?php endif; ?>
                    <?php if ($movementKey === 'asignados'): ?>
                        <fieldset class="movement-date-type movement-document-type">
                            <legend>Documento</legend>
                            <div>
                                <?php foreach ($movementDocumentFilterLabels as $filterValue => $filterLabel): ?>
                                    <label>
                                        <input type="radio" name="doc_filter" value="<?= e($filterValue) ?>"
                                            <?= ($movementDocumentFilters[0] ?? '') === $filterValue ? 'checked' : '' ?>
                                            <?= $filterValue !== '' && $movementTypeFilter === 'withdrawal' ? 'disabled' : '' ?>>
                                        <span><?= e($filterLabel) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <small>Los filtros Con documento y Sin documento se aplican solo a depósitos.</small>
                        </fieldset>
                    <?php endif; ?>
                    <?php if ($movementKey !== 'asignados' && $movementSupportsFullPagination): ?><label class="movement-page-size"><span>Registros</span><select name="per_page"><option value="25" <?= $movementPerPageValue === '25' ? 'selected' : '' ?>>25</option><option value="50" <?= $movementPerPageValue === '50' ? 'selected' : '' ?>>50</option><option value="100" <?= $movementPerPageValue === '100' ? 'selected' : '' ?>>100</option><?php if ($movementHasAppliedFilter): ?><option value="all" <?= $movementPerPageValue === 'all' ? 'selected' : '' ?>>Todos</option><?php endif; ?></select></label><?php endif; ?>
                    <?php if (!$movementListsAll): ?><button class="button<?= $movementKey === 'asignados' ? ' movement-filter-submit' : '' ?>" type="submit">Buscar</button><?php endif; ?>
                    <?php if ($movementKey === 'cartera' && ($movementSearch !== '' || $movementFrom !== '' || $movementTo !== '' || $movementDateType !== 'bank')): ?><a class="button subtle" href="?<?= e(http_build_query(['movement'=>'cartera','client'=>$movementClient['id'] ?? null])) ?>">Limpiar</a><?php endif; ?>
                    <?php if ($movementHasVisibleSearch): ?><small class="movement-visible-search-status" id="visibleMovementSearchStatus" data-visible-movement-status aria-live="polite"><?= number_format(count($movementResult['rows'])) ?> registros visibles. <?= $movementListsAll ? 'Escribe para filtrar todos los movimientos pendientes.' : 'Escribe para filtrar esta página; presiona Enter para buscar en todo el historial.' ?></small><?php endif; ?>
                </form>
            </div>
            <div class="table-wrap">
                <table class="movement-table<?= $movementKey === 'cartera' ? ' movement-table-cartera' : '' ?> has-actions"<?= $movementHasVisibleSearch ? ' data-visible-movement-table' : '' ?>>
                    <thead><tr><?php foreach ($movement['columns'] as $column): ?><th><?= e(is_array($column) ? $column['label'] : $column) ?></th><?php endforeach; ?><th>Acción</th></tr></thead>
                    <tbody<?= $movementHasVisibleSearch ? ' data-visible-movement-body' : '' ?>>
                    <?php foreach ($movementResult['rows'] as $row): ?>
                        <?php
                        $isWithdrawalMovement = strcasecmp(
                            trim((string) ($row['tipo_movimiento'] ?? '')),
                            'Retiro'
                        ) === 0;
                        $movementInvoiceId = App\Movements::invoiceDocumentId($row['id_factura'] ?? null);
                        $rawMovementComplementId = trim((string) ($row['id_factura_res'] ?? ''));
                        $movementComplementId = preg_match('/^[0-9]+$/D', $rawMovementComplementId)
                            && (int) $rawMovementComplementId > 0
                                ? (int) $rawMovementComplementId
                                : 0;
                        $hasStoredMovementDocument = $movementInvoiceId > 0 || $movementComplementId > 0;
                        $matchedMovementInvoiceId = !$hasStoredMovementDocument
                            && (int) ($row['client_id'] ?? 0) === 13
                                ? (int) ($row['matched_invoice_id'] ?? 0)
                                : 0;
                        $displayMovementInvoiceId = $isWithdrawalMovement
                            ? 0
                            : ($movementInvoiceId > 0 ? $movementInvoiceId : $matchedMovementInvoiceId);
                        $movementCompanyIdForRow = (int) ($row['company_id'] ?? 0);
                        $invoiceDocumentCompany = (int) ($visibleMovementInvoices[$displayMovementInvoiceId] ?? 0);
                        $complementDocumentCompany = (int) ($visibleMovementComplements[$movementComplementId] ?? 0);
                        $invoiceViaMovement = $movementKey === 'asignados' && $movementInvoiceId > 0
                            && $invoiceDocumentCompany > 0 && $invoiceDocumentCompany === $movementCompanyIdForRow;
                        $complementViaMovement = $movementKey === 'asignados' && $movementComplementId > 0
                            && $complementDocumentCompany > 0 && $complementDocumentCompany === $movementCompanyIdForRow;
                        if ($clientPortal !== null) {
                            if (!$invoiceViaMovement && !isset($movementActionCompanies[$invoiceDocumentCompany])) {
                                $displayMovementInvoiceId = 0;
                            }
                            if (!$complementViaMovement && !isset($movementActionCompanies[$complementDocumentCompany])) {
                                $movementComplementId = 0;
                            }
                        }
                        $movementPendingInvoiceCount = max(0, (int) ($row['pending_invoice_count'] ?? 0));
                        $movementClientHasPendingInvoices = $movementPendingInvoiceCount > 0;
                        $canAccessMovementCompany = isset($movementActionCompanies[(int) ($row['company_id'] ?? 0)]);
                        $canIssueForMovement = $movementKey === 'asignados'
                            ? (int) ($row['registered_company_id'] ?? 0) > 0
                            : $canIssueFiscalDocuments && $canAccessMovementCompany;
                        $movementDocumentQuery = $movementKey === 'asignados'
                            ? ['return_movement' => $movementReturnQuery]
                            : [];
                        $movementCreateQuery = $movementDocumentQuery + ['payment_id' => (int) $row['id']];
                        if ($movementKey === 'asignados') {
                            $movementCreateQuery['movement_company'] = (int) ($row['company_id'] ?? 0);
                        }
                        ?>
                        <?php $canCreateMovementComplement = $canIssueForMovement
                            && !$isWithdrawalMovement
                            && (string) ($row['status'] ?? '') === 'asignado'
                            && abs((float) ($row['monto'] ?? 0)) > 0.005
                            && (int) ($row['client_id'] ?? 0) > 0
                            && (int) ($row['company_id'] ?? 0) > 0
                            && !$hasStoredMovementDocument
                            && $matchedMovementInvoiceId <= 0; ?>
                        <?php
                        $movementBankDate = substr(trim((string) ($row['fecha_banco'] ?? '')), 0, 10);
                        $bankDate = DateTimeImmutable::createFromFormat('!Y-m-d', $movementBankDate);
                        $movementFromPriorMonth = $movementKey === 'asignados'
                            && $bankDate !== false && $bankDate->format('Y-m-d') === $movementBankDate
                            && $movementBankDate < $movementMonthStart;
                        $canCreateMovementInvoice = $canIssueForMovement
                            && !$movementFromPriorMonth
                            && !$isWithdrawalMovement
                            && (string) ($row['status'] ?? '') === 'asignado'
                            && (int) ($row['client_id'] ?? 0) > 0
                            && (int) ($row['company_id'] ?? 0) > 0
                            && !$hasStoredMovementDocument
                            && $matchedMovementInvoiceId <= 0;
                        $movementComplementUnavailableWithoutDocuments = $canIssueForMovement
                            && !$isWithdrawalMovement
                            && (string) ($row['status'] ?? '') === 'asignado'
                            && abs((float) ($row['monto'] ?? 0)) > 0.005
                            && (int) ($row['client_id'] ?? 0) > 0
                            && (int) ($row['company_id'] ?? 0) > 0
                            && !$hasStoredMovementDocument
                            && $matchedMovementInvoiceId <= 0
                            && !$movementClientHasPendingInvoices;
                        $hasMovementContextMenu = !$isWithdrawalMovement
                            && ($displayMovementInvoiceId > 0
                                || $movementComplementId > 0
                                || $canCreateMovementComplement
                                || $canCreateMovementInvoice); ?>
                        <?php
                        $visibleMovementSearchText = '';
                        if ($movementHasVisibleSearch) {
                            $visibleMovementSearchValues = [];
                            foreach ($movement['columns'] as $searchColumnKey => $searchColumn) {
                                $searchColumnConfig = is_array($searchColumn) ? $searchColumn : [];
                                $searchColumnRaw = $row[$searchColumnKey] ?? '';
                                $visibleMovementSearchValues[] = (string) $searchColumnRaw;
                                $visibleMovementSearchValues[] = display_field_value((string) $searchColumnKey, $searchColumnRaw, $searchColumnConfig['format'] ?? 'text');
                                if (is_array($searchColumn)) {
                                    foreach ((array) ($searchColumn['secondary'] ?? []) as $searchSecondaryKey => $searchSecondaryLabel) {
                                        $searchSecondaryKey = is_int($searchSecondaryKey) ? (string) $searchSecondaryLabel : (string) $searchSecondaryKey;
                                        $searchSecondaryRaw = $row[$searchSecondaryKey] ?? '';
                                        $visibleMovementSearchValues[] = (string) $searchSecondaryRaw;
                                        $visibleMovementSearchValues[] = display_field_value(
                                            $searchSecondaryKey,
                                            $searchSecondaryRaw,
                                            ((array) ($searchColumn['secondaryFormat'] ?? []))[$searchSecondaryKey] ?? 'text'
                                        );
                                    }
                                }
                            }
                            $visibleMovementSearchText = implode(' ', $visibleMovementSearchValues);
                        }
                        ?>
                        <tr<?= $hasMovementContextMenu ? ' data-record-row' : '' ?><?php if ($movementHasVisibleSearch): ?>
                            data-visible-search-row data-visible-search-text="<?= e($visibleMovementSearchText) ?>"
                            data-visible-search-client="<?= e($row['cliente'] ?? '') ?>" data-visible-search-amount="<?= e($row['monto'] ?? '') ?>"
                        <?php endif; ?>>
                            <?php foreach ($movement['columns'] as $columnKey => $column): ?>
                                <?php
                                $columnConfig = is_array($column) ? $column : [];
                                $format = $columnConfig['format'] ?? 'text';
                                $secondaryColumns = (array) ($columnConfig['secondary'] ?? []);
                                $secondaryFormats = (array) ($columnConfig['secondaryFormat'] ?? []);
                                $titleParts = [display_field_value((string) $columnKey, $row[$columnKey] ?? null, $format)];
                                foreach ($secondaryColumns as $secondaryKey => $secondaryLabel) {
                                    if (is_int($secondaryKey)) {
                                        $secondaryKey = (string) $secondaryLabel;
                                        $secondaryLabel = '';
                                    }
                                    if (($row[$secondaryKey] ?? null) !== null && ($row[$secondaryKey] ?? '') !== '') {
                                        $secondaryValue = display_field_value((string) $secondaryKey, $row[$secondaryKey], $secondaryFormats[$secondaryKey] ?? 'text');
                                        $titleParts[] = ($secondaryLabel !== '' ? $secondaryLabel . ': ' : '') . $secondaryValue;
                                    }
                                }
                                ?>
                                <td<?= $movementKey === 'cartera' && $columnKey === 'fecha_banco' ? ' class="movement-date-cell"' : '' ?> title="<?= e(implode(' · ', $titleParts)) ?>">
                                    <span class="movement-cell-main<?= in_array($columnKey, ['detalles', 'detalle', 'descripcion', 'descripcion_detallada'], true) ? ' movement-detail-text' : '' ?>">
                                        <?= e(display_field_value((string) $columnKey, $row[$columnKey] ?? null, $format)) ?>
                                    </span>
                                    <?php foreach ($secondaryColumns as $secondaryKey => $secondaryLabel): ?>
                                        <?php
                                        if (is_int($secondaryKey)) {
                                            $secondaryKey = (string) $secondaryLabel;
                                            $secondaryLabel = '';
                                        }
                                        $secondaryRaw = $row[$secondaryKey] ?? null;
                                        if ($secondaryRaw === null || $secondaryRaw === '') {
                                            continue;
                                        }
                                        ?>
                                        <span class="movement-cell-secondary<?= in_array($secondaryKey, ['detalles', 'detalle', 'descripcion', 'descripcion_detallada'], true) ? ' movement-detail-text' : '' ?>">
                                            <?php if ($secondaryLabel !== ''): ?><b><?= e($secondaryLabel) ?>:</b><?php endif; ?>
                                            <?= e(display_field_value((string) $secondaryKey, $secondaryRaw, $secondaryFormats[$secondaryKey] ?? 'text')) ?>
                                        </span>
                                    <?php endforeach; ?>
                                </td>
                            <?php endforeach; ?>
                                <td class="movement-action">
                                    <?php if ($hasMovementContextMenu): ?>
                                        <button type="button" class="record-menu-trigger" data-record-menu-trigger aria-label="Abrir acciones del movimiento #<?= e($row['id']) ?>">•••</button>
                                        <div class="record-action-source" hidden>
                                            <?php if ($displayMovementInvoiceId > 0 || $movementComplementId > 0): ?>
                                                <?php if ($displayMovementInvoiceId > 0): ?>
                                                    <?php $invoiceLink = ['document' => 'invoice_pdf', 'id' => $displayMovementInvoiceId]; ?>
                                                    <?php if ($movementKey === 'asignados') $invoiceLink['movement_company'] = $visibleMovementInvoices[$displayMovementInvoiceId]; ?>
                                                    <?php if ($invoiceViaMovement) $invoiceLink['payment_id'] = (int) $row['id']; ?>
                                                    <a data-record-action data-action-label="Mostrar factura" data-action-icon="document" href="?<?= e(http_build_query($invoiceLink)) ?>" target="_blank" rel="noopener">Mostrar factura</a>
                                                    <?php if ($invoiceViaMovement && !empty($row['linked_invoice_pending'])): ?>
                                                        <?php $stampLink = ['invoice' => 'list', 'id' => $displayMovementInvoiceId] + $movementCreateQuery; ?>
                                                        <form method="post" action="?<?= e(http_build_query($stampLink)) ?>" data-confirm="¿Timbrar fiscalmente la factura #<?= e($displayMovementInvoiceId) ?>?" data-confirm-title="Timbrar factura">
                                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                                            <input type="hidden" name="action" value="invoice_stamp">
                                                            <input type="hidden" name="id" value="<?= e($displayMovementInvoiceId) ?>">
                                                            <button type="submit" data-record-action data-action-label="Timbrar factura" data-action-icon="✓">Timbrar factura</button>
                                                        </form>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                                <?php if ($movementComplementId > 0): ?>
                                                    <?php $complementLink = ['complement' => 'detail', 'id' => $movementComplementId] + $movementDocumentQuery; ?>
                                                    <?php if ($movementKey === 'asignados') $complementLink['movement_company'] = $visibleMovementComplements[$movementComplementId]; ?>
                                                    <?php if ($complementViaMovement) $complementLink['payment_id'] = (int) $row['id']; ?>
                                                    <a data-record-action data-action-label="Mostrar complemento" data-action-icon="receipt" href="?<?= e(http_build_query($complementLink)) ?>">Mostrar complemento</a>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <?php if ($canCreateMovementInvoice): ?>
                                                    <a data-record-action data-action-label="Hacer factura" data-action-icon="document" href="?<?= e(http_build_query(['invoice' => 'create'] + $movementCreateQuery)) ?>">Hacer factura</a>
                                                <?php endif; ?>
                                                <?php if ($canCreateMovementComplement): ?>
                                                    <a data-record-action data-action-label="Hacer complemento" data-action-icon="receipt" href="?<?= e(http_build_query(['complement' => 'create'] + $movementCreateQuery)) ?>">Hacer complemento</a>
                                                <?php elseif ($movementComplementUnavailableWithoutDocuments): ?>
                                                    <button type="button" disabled data-record-action data-action-disabled data-action-label="Hacer complemento (Sin documentos)" data-action-icon="receipt">Hacer complemento (Sin documentos)</button>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif ($movementKey === 'asignados'): ?>
                                        <?php
                                        $movementActionReason = match (true) {
                                            $isWithdrawalMovement => 'Los retiros no generan facturas ni complementos.',
                                            !$canIssueForMovement => 'El movimiento no tiene una empresa registrada.',
                                            $hasStoredMovementDocument => 'El movimiento ya tiene un documento asociado que no está disponible para tu cuenta.',
                                            $matchedMovementInvoiceId > 0 => 'El movimiento coincide con una factura que no está disponible para tu cuenta.',
                                            (string) ($row['status'] ?? '') !== 'asignado' => 'El movimiento debe estar asignado para facturarlo.',
                                            (int) ($row['client_id'] ?? 0) <= 0 => 'El movimiento no tiene una cartera válida.',
                                            default => 'Tu cuenta no tiene permiso para emitir documentos desde este movimiento.',
                                        };
                                        ?>
                                        <span class="movement-cell-main">Sin acciones disponibles</span>
                                        <span class="movement-cell-secondary"><?= e($movementActionReason) ?></span>
                                    <?php else: ?>
                                        <span aria-hidden="true">—</span>
                                    <?php endif; ?>
                                </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($movementResult['rows'] === []): ?><tr><td colspan="<?= count($movement['columns']) + 1 ?>" class="empty"><?= $movementHasAppliedFilter ? 'No se encontraron movimientos con los filtros activos.' : 'No hay movimientos para mostrar.' ?></td></tr><?php endif; ?>
                    <?php if ($movementHasVisibleSearch && $movementResult['rows'] !== []): ?><tr class="movement-visible-search-empty" data-visible-search-empty hidden><td colspan="<?= count($movement['columns']) + 1 ?>" class="empty"><?= $movementListsAll ? 'Ningún movimiento pendiente coincide con la búsqueda.' : 'Ningún registro visible coincide. Presiona Enter para buscar en todo el historial.' ?></td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($movementKey === 'asignados'): ?>
                <?php
                $pagination = [
                    'shown' => count($movementResult['rows']), 'total' => (int) $movementResult['total'],
                    'page' => (int) $movementResult['page'], 'lastPage' => (int) $movementResult['lastPage'],
                    'label' => 'movimientos', 'form' => 'movementListFilters', 'filters' => $movementPaginationQuery,
                ];
                require __DIR__ . '/document-pagination.php';
                ?>
            <?php else: ?>
            <div class="pagination">
                <span><?php if ($movementSupportsFullPagination && $movementPerPageValue === 'all'): ?><?= number_format((int) $movementResult['total']) ?> resultados<?php elseif ($movementSupportsFullPagination): ?>Página <?= e($movementResult['page']) ?> de <?= e($movementResult['lastPage']) ?> · <?= number_format((int) $movementResult['total']) ?> resultados<?php else: ?>Página <?= e($movementResult['page']) ?><?= $movementResult['hasNext'] ? ' · Hay más resultados' : '' ?><?php endif; ?></span>
                <?php if ($movementSupportsFullPagination && $movementPerPageValue !== 'all'): ?>
                    <nav class="pagination-pages" aria-label="Páginas de movimientos">
                        <?php if ($movementResult['page'] > 1): ?><a class="button pagination-direction" href="?<?= e(http_build_query($movementPaginationQuery + ['page' => $movementResult['page'] - 1])) ?>" rel="prev">← Anterior</a><?php endif; ?>
                        <?php if ($movementPageNumbers !== [] && $movementPageNumbers[0] > 1): ?><a class="button pagination-number" href="?<?= e(http_build_query($movementPaginationQuery + ['page' => 1])) ?>" aria-label="Ir a la página 1">1</a><?php if ($movementPageNumbers[0] > 2): ?><span class="pagination-ellipsis" aria-hidden="true">…</span><?php endif; ?><?php endif; ?>
                        <?php foreach ($movementPageNumbers as $pageNumber): ?><?php if ($pageNumber === (int) $movementResult['page']): ?><span class="button pagination-number is-current" aria-current="page"><?= e($pageNumber) ?></span><?php else: ?><a class="button pagination-number" href="?<?= e(http_build_query($movementPaginationQuery + ['page' => $pageNumber])) ?>" aria-label="Ir a la página <?= e($pageNumber) ?>"><?= e($pageNumber) ?></a><?php endif; ?><?php endforeach; ?>
                        <?php if ($movementPageNumbers !== [] && $movementPageNumbers[count($movementPageNumbers) - 1] < (int) $movementResult['lastPage']): ?><?php if ($movementPageNumbers[count($movementPageNumbers) - 1] < (int) $movementResult['lastPage'] - 1): ?><span class="pagination-ellipsis" aria-hidden="true">…</span><?php endif; ?><a class="button pagination-number" href="?<?= e(http_build_query($movementPaginationQuery + ['page' => $movementResult['lastPage']])) ?>" aria-label="Ir a la página <?= e($movementResult['lastPage']) ?>"><?= e($movementResult['lastPage']) ?></a><?php endif; ?>
                        <?php if ($movementResult['page'] < $movementResult['lastPage']): ?><a class="button pagination-direction" href="?<?= e(http_build_query($movementPaginationQuery + ['page' => $movementResult['page'] + 1])) ?>" rel="next">Siguiente →</a><?php endif; ?>
                    </nav>
                <?php else: ?>
                    <div><?php if ($movementResult['page'] > 1): ?><a class="button" href="?<?= e(http_build_query($movementPaginationQuery + ['page' => $movementResult['page'] - 1])) ?>">← Anterior</a><?php endif; ?><?php if ($movementResult['hasNext']): ?><a class="button" href="?<?= e(http_build_query($movementPaginationQuery + ['page' => $movementResult['page'] + 1])) ?>">Siguiente →</a><?php endif; ?></div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </section>
