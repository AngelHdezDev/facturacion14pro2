<section class="panel" aria-label="Cambio de contraseña">
    <form class="form-grid" method="post" action="?security=password">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="change_password">
        <label class="field wide">
            <span>Contraseña actual</span>
            <input type="password" name="current_password" autocomplete="current-password" required>
        </label>
        <label class="field">
            <span>Nueva contraseña</span>
            <input type="password" name="new_password" autocomplete="new-password" required>
        </label>
        <label class="field">
            <span>Confirmar nueva contraseña</span>
            <input type="password" name="confirm_password" autocomplete="new-password" required>
        </label>
        <div class="form-actions wide">
            <button class="button primary" type="submit">Guardar contraseña</button>
        </div>
    </form>
</section>
