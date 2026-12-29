<?php
$signedUser = current_user();
$showCompanySwitcher = $hasWallet && strtolower(trim((string) ($signedUser['type'] ?? ''))) === 'cliente';
?>
<header class="portal-header">
    <a class="portal-logo" href="<?= e(app_url(PORTAL_HOME)) ?>" aria-label="Ir a Facturas">
        <img src="assets/logo-facturacion14.svg" alt="Facturación14" width="64" height="64">
    </a>
    <div class="portal-header-tools">
        <?php if ($showCompanySwitcher): ?>
            <?php $activeCompany = client_portal_access()->activeCompany(); ?>
            <a class="portal-wallet" href="?company_context=select" title="Cambiar empresa"<?= $companyModule ? ' aria-current="page"' : '' ?>>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><rect x="5" y="6" width="14" height="14" rx="2"/><path d="M9 6V4h6v2m-6 5h6m-6 4h6"/></svg>
                <span><?= e($activeCompany['razon'] ?? 'Todas mis empresas') ?></span>
            </a>
        <?php endif; ?>
        <?php if ($hasWallet): ?>
            <button type="button" class="portal-search" data-global-search-open aria-label="Búsqueda general (Ctrl K)" aria-haspopup="dialog" aria-controls="global-search-dialog">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m16 16 4 4"/></svg>
            </button>
        <?php endif; ?>
        <details class="portal-account">
            <summary>
                <span class="portal-avatar"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 8a7 7 0 0 1 14 0"/></svg></span>
                <span class="portal-account-name"><strong><?= e($signedUser['name'] ?? '') ?></strong><small><?= e($signedUser['type'] ?? '') ?></small></span>
            </summary>
            <div class="portal-account-menu">
                <?php if ($hasWallet): ?><a href="?movement=cartera">Mi cartera</a><?php endif; ?>
                <a href="?security=passkeys">Seguridad</a>
                <form method="post" action="?auth=logout">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <button type="submit">Cerrar sesión</button>
                </form>
            </div>
        </details>
    </div>
</header>
