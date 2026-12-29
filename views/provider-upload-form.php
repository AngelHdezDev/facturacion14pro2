<header class="provider-upload-heading">
    <h2 id="provider-document-title">Constancia de situación fiscal</h2>
    <p id="provider-document-help">PDF, JPG o PNG · Máximo 10 MB</p>
    <p id="provider-document-age">La constancia no debe tener más de 2 meses de antigüedad.</p>
</header>
<form class="provider-upload-form" method="post" action="<?= e($providerFormAction) ?>" enctype="multipart/form-data"
      aria-labelledby="provider-document-title">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="provider_upload">
    <?php if ($providerInDialog): ?><input type="hidden" name="provider_company_id" value="<?= $invoiceInitialCompanyId ?>"><?php endif; ?>
    <?php if ($totalInvoice && $providerInDialog): ?>
        <input type="hidden" name="provider_client_id" value="<?= e($invoiceInitialClientId) ?>">
    <?php elseif ($totalInvoice): ?>
        <label class="field"><span>Cartera *</span><select name="provider_client_id" required>
            <option value="">Seleccionar…</option>
            <?php foreach ($clientPortal->walletOptions() as $wallet): ?>
                <option value="<?= e($wallet['id']) ?>"><?= e($wallet['nombre']) ?></option>
            <?php endforeach; ?>
        </select></label>
    <?php endif; ?>
    <label class="field provider-upload-field">
        <span>Archivo</span>
        <input type="file" name="provider_document" accept="application/pdf,image/jpeg,image/png" aria-describedby="provider-document-help provider-document-age" required>
    </label>
    <div class="provider-upload-actions">
        <?php if ($providerInDialog): ?><button type="button" class="button" data-provider-dialog-close>Cancelar</button><?php endif; ?>
        <button type="submit" class="button primary">Subir documento</button>
    </div>
    <?php if ($providerInDialog): ?><p role="status" data-provider-saving hidden></p><?php endif; ?>
</form>
