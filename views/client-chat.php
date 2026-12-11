<?php /* Botón del chat oculto temporalmente.
<button type="button" class="client-chat-launcher" data-client-chat-open aria-label="Asistente de cartera"
    title="Asistente de cartera" aria-haspopup="dialog" aria-controls="client-chat">
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor"
        stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M21 15a3 3 0 0 1-3 3H9l-6 4V6a3 3 0 0 1 3-3h12a3 3 0 0 1 3 3zM7 8h10M7 12h7"/>
    </svg>
</button>
*/ ?>
<?php if ($useChatIframe ?? false): ?>
<dialog id="client-chat" class="client-chat client-chat-embed"
    aria-label="Asistente de consultas de Sistema 14"
    data-chat-iframe-url="<?= e($chatIframe->url) ?>"
    data-chat-portal-origin="<?= e($chatIframe->portalOrigin) ?>"
    data-chat-ticket-url="<?= e(app_url('api/chat-ticket')) ?>">
    <div class="client-chat-embed-bar">
        <button type="button" class="button compact" data-chat-dismiss>Cerrar</button>
    </div>
    <div class="client-chat-embed-body" data-chat-frame-slot></div>
    <div class="client-chat-embed-feedback" data-chat-frame-feedback>
        <p role="status" data-chat-frame-status></p>
        <button type="button" class="button" data-chat-frame-retry hidden>Reintentar</button>
    </div>
</dialog>
<?php else: ?>
<dialog id="client-chat" class="client-chat" aria-labelledby="client-chat-title" data-token="<?= e(csrf_token()) ?>">
    <header class="client-chat-header">
        <div class="client-chat-brand">
            <span class="client-chat-robot" aria-hidden="true">
                <img src="assets/client-chat-assistant.svg" width="52" height="52" alt="">
            </span>
            <div>
                <h2 id="client-chat-title">Asistente de consultas</h2>
                <p>Facturas, movimientos y reportes · Solo lectura</p>
            </div>
        </div>
        <button type="button" class="button client-chat-dismiss" data-chat-dismiss aria-label="Cerrar asistente">×</button>
    </header>
    <div class="client-chat-layout">
        <details class="client-chat-history" open>
            <summary>Conversaciones</summary>
            <div class="client-chat-history-inner">
                <button type="button" class="button" data-chat-new>Nueva conversación</button>
                <ul class="client-chat-threads" data-chat-threads></ul>
                <button type="button" class="button" data-chat-more-threads hidden>Ver más conversaciones</button>
            </div>
        </details>
        <section class="client-chat-thread" aria-label="Conversación activa">
            <div class="client-chat-toolbar">
                <h3 data-chat-thread-title>Nueva conversación</h3>
                <div class="client-chat-toolbar-actions">
                    <button type="button" class="button compact" data-chat-review hidden>Enviar a revisión</button>
                    <button type="button" class="button compact" data-chat-close hidden>Cerrar conversación</button>
                </div>
            </div>
            <div class="client-chat-scroll" tabindex="0" aria-label="Historial de mensajes">
                <button type="button" class="button" data-chat-older hidden>Ver mensajes anteriores</button>
                <div class="client-chat-empty" data-chat-empty>
                    <h3>¿Qué quieres consultar?</h3>
                    <div class="client-chat-suggestions">
                        <button type="button" class="button" data-chat-suggestion="Buscar factura folio ">Buscar factura</button>
                        <button type="button" class="button" data-chat-suggestion="¿Qué pagos recibí esta semana?" data-chat-submit-suggestion>Pagos de la semana</button>
                        <button type="button" class="button" data-chat-suggestion="Estado de una orden STP con folio ">Estado de una orden STP</button>
                        <button type="button" class="button" data-chat-suggestion="¿Cuánto facturé este mes?" data-chat-submit-suggestion>Facturación mensual</button>
                    </div>
                </div>
                <div class="client-chat-log" role="log" aria-label="Mensajes"></div>
            </div>
            <div class="client-chat-compose">
                <div class="client-chat-feedback">
                    <p class="client-chat-status" role="status" data-chat-status></p>
                    <button type="button" class="button" data-chat-retry hidden>Reintentar</button>
                    <button type="button" class="button" data-chat-edit-retry hidden>Editar mensaje</button>
                </div>
                <form class="client-chat-form">
                    <label for="client-chat-message">Pregunta</label>
                    <div class="client-chat-input">
                        <textarea id="client-chat-message" placeholder="Escribe tu consulta" maxlength="1600" rows="2" required></textarea>
                        <button type="submit" class="button primary">Enviar</button>
                    </div>
                </form>
            </div>
        </section>
    </div>
</dialog>
<dialog id="client-chat-review" class="client-chat-consent" aria-labelledby="client-chat-review-title">
    <form method="dialog">
        <h2 id="client-chat-review-title">Enviar a revisión</h2>
        <p>La conversación se enviará a revisión para entrenar el modelo.</p>
        <div class="client-chat-toolbar-actions">
            <button type="submit" value="no" class="button" autofocus>No</button>
            <button type="submit" value="yes" class="button primary">Sí</button>
        </div>
    </form>
</dialog>
<?php endif; ?>
