<button type="button" class="client-chat-launcher" data-client-chat-open aria-label="Asistente de cartera"
    title="Asistente de cartera" aria-haspopup="dialog" aria-controls="client-chat">
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor"
        stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M21 15a3 3 0 0 1-3 3H9l-6 4V6a3 3 0 0 1 3-3h12a3 3 0 0 1 3 3zM7 8h10M7 12h7"/>
    </svg>
</button>
<dialog id="client-chat" class="client-chat" aria-labelledby="client-chat-title" data-token="<?= e(csrf_token()) ?>">
    <div class="client-chat-layout">
        <header class="client-chat-header">
            <h2 id="client-chat-title">Asistente de cartera</h2>
            <button type="button" class="button" data-chat-dismiss aria-label="Cerrar asistente">Cerrar</button>
        </header>
        <div class="client-chat-actions">
            <label>Conversación <select data-chat-threads><option value="">Nueva conversación</option></select></label>
            <button type="button" class="button" data-chat-more-threads hidden>Más conversaciones</button>
            <button type="button" class="button" data-chat-close hidden>Cerrar conversación</button>
            <button type="button" class="button" data-chat-review hidden>Enviar a revisión</button>
        </div>
        <div class="client-chat-log" role="log" aria-label="Mensajes"></div>
        <button type="button" class="button" data-chat-older hidden>Ver mensajes anteriores</button>
        <div class="client-chat-status">
            <small role="status" data-chat-status></small>
            <button type="button" class="button" data-chat-retry hidden>Reintentar</button>
            <button type="button" class="button" data-chat-edit-retry hidden>Editar mensaje</button>
        </div>
        <form class="client-chat-form">
            <textarea aria-label="Escribe tu consulta" placeholder="Escribe tu consulta…" maxlength="1600" rows="2" required></textarea>
            <button type="submit" class="button primary">Enviar</button>
        </form>
    </div>
</dialog>
<dialog id="client-chat-review" class="client-chat-consent" aria-labelledby="client-chat-review-title">
    <form method="dialog">
        <h2 id="client-chat-review-title">Enviar a revisión</h2>
        <p>La conversación se enviará a revisión para entrenar el modelo.</p>
        <div class="client-chat-actions">
            <button type="submit" value="no" class="button" autofocus>No</button>
            <button type="submit" value="yes" class="button primary">Sí</button>
        </div>
    </form>
</dialog>
