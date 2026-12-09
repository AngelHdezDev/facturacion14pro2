<?php

declare(strict_types=1);

$movementSearch = trim((string) ($_GET['q'] ?? ''));
[$movementFrom, $movementTo] = in_array($movementKey, ['cartera', 'asignados'], true)
    ? filter_date_range($_GET['from'] ?? '', $_GET['to'] ?? '')
    : ['', ''];
$defaultMovementDateType = $movementKey === 'asignados' ? 'assigned' : 'bank';
$requestedMovementDateType = $_GET['date_type'] ?? $defaultMovementDateType;
$movementDateType = in_array($requestedMovementDateType, ['bank', 'assigned'], true)
    ? $requestedMovementDateType : $defaultMovementDateType;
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
