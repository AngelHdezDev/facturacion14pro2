<?php
$companySearch = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$authorizedCompanies = $clientPortal->companies();
$companies = array_filter($authorizedCompanies, static fn (array $company): bool =>
    in_array((int) $company['id'], $invoiceCompanyIds, true));
$visibleCompanies = array_filter($companies, static function (array $company) use ($companySearch): bool {
    return $companySearch === '' || mb_stripos(implode(' ', [
        $company['id'], $company['razon'], $company['rfc'], $company['clave_corta'],
    ]), $companySearch) !== false;
});
$activeCompanyId = (int) ($clientPortal->activeCompany()['id'] ?? 0);
?>
<section class="panel portal-company-panel" aria-label="Empresas con facturas en tu cartera">
    <div class="panel-heading list-tools">
        <form class="search" method="get" role="search">
            <input type="hidden" name="company_context" value="select">
            <input type="search" name="q" value="<?= e($companySearch) ?>" placeholder="Buscar empresa, RFC o clave corta…" aria-label="Buscar empresas">
            <button class="button" type="submit">Buscar</button>
            <?php if ($companySearch !== ''): ?><a class="button" href="?company_context=select">Limpiar</a><?php endif; ?>
        </form>
    </div>
    <form action="?company_context=select" method="post">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <div class="table-wrap">
            <table class="movement-table portal-company-table">
                <thead><tr><th scope="col">ID empresa</th><th scope="col">Empresa</th><th scope="col">RFC</th><th scope="col">ID clave</th><th scope="col">Clave corta</th><th scope="col">Acción</th></tr></thead>
                <tbody>
                    <?php if ($authorizedCompanies !== [] && $companySearch === ''): ?>
                        <tr>
                            <td>—</td><td><strong>Todas mis empresas</strong></td><td>—</td><td>—</td><td>—</td>
                            <td><?php if ($activeCompanyId === 0): ?><span class="operation-badge">Vista actual</span><?php else: ?><button class="button compact" type="submit" name="company_id" value="0">Ver todas</button><?php endif; ?></td>
                        </tr>
                    <?php endif; ?>
                    <?php foreach ($visibleCompanies as $company): ?>
                        <?php $isCurrent = (int) $company['id'] === $activeCompanyId; ?>
                        <tr>
                            <td>#<?= e($company['id']) ?></td>
                            <th scope="row"><?php if ($isCurrent): ?><?= e($company['razon']) ?><?php else: ?><button class="portal-company-name" type="submit" name="company_id" value="<?= e($company['id']) ?>"><?= e($company['razon']) ?></button><?php endif; ?></th>
                            <td><?= e($company['rfc'] ?: '—') ?></td>
                            <td><?= $company['receiver_id'] === null ? '—' : '#' . e($company['receiver_id']) ?></td>
                            <td><?= e($company['clave_corta'] ?: '—') ?></td>
                            <td><?php if ($isCurrent): ?><span class="operation-badge">Empresa actual</span><?php else: ?><button class="button compact" type="submit" name="company_id" value="<?= e($company['id']) ?>" aria-label="<?= e('Seleccionar ' . $company['razon']) ?>">Seleccionar</button><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($visibleCompanies === []): ?>
                        <tr><td class="empty" colspan="6"><?= $companies === []
                            ? 'No hay empresas con facturas visibles en tu cartera.'
                            : 'No hay empresas que coincidan con la búsqueda.' ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </form>
</section>
