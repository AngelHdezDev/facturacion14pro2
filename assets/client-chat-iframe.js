(() => {
    const dialog = document.querySelector('#client-chat[data-chat-iframe-url]');
    const opener = document.querySelector('[data-client-chat-open]');
    if (!dialog || !opener) return;

    const chatUrl = new URL(dialog.dataset.chatIframeUrl);
    const ticketUrl = new URL(dialog.dataset.chatTicketUrl, location.href);
    const feedback = dialog.querySelector('[data-chat-frame-feedback]');
    const status = dialog.querySelector('[data-chat-frame-status]');
    const retry = dialog.querySelector('[data-chat-frame-retry]');
    const slot = dialog.querySelector('[data-chat-frame-slot]');
    let connection = null;

    function showStatus(message, canRetry = false) {
        feedback.hidden = false;
        status.textContent = message;
        retry.hidden = !canRetry;
    }

    function disconnect() {
        if (!connection) return;
        clearTimeout(connection.timeout);
        connection.controller.abort();
        connection.frame.remove();
        connection = null;
    }

    function waitForChat(active) {
        clearTimeout(active.timeout);
        active.timeout = setTimeout(() => {
            if (connection !== active) return;
            disconnect();
            showStatus('El asistente no respondió. Intenta nuevamente.', true);
        }, 15000);
    }

    function connect() {
        disconnect();
        if (location.origin !== dialog.dataset.chatPortalOrigin || ticketUrl.origin !== location.origin) {
            showStatus('El asistente no está configurado para el origen de este portal.');
            return;
        }
        showStatus('Conectando con el asistente…');
        const frame = document.createElement('iframe');
        frame.title = 'Asistente de consultas de Sistema 14';
        frame.referrerPolicy = 'no-referrer';
        frame.src = chatUrl.href;
        connection = {frame, controller: new AbortController(), requesting: false, lastTicketAt: 0};
        waitForChat(connection);
        slot.append(frame);
    }

    window.addEventListener('message', async (event) => {
        const active = connection;
        if (!active || event.origin !== chatUrl.origin || event.source !== active.frame.contentWindow
            || !['s14:chat:ready', 's14:chat:auth-required'].includes(event.data?.type)
            || active.requesting || Date.now() - active.lastTicketAt < 2000) return;

        active.requesting = true;
        waitForChat(active);
        showStatus('Autorizando el asistente…');
        try {
            const response = await fetch(ticketUrl, {
                credentials: 'same-origin', cache: 'no-store', signal: active.controller.signal,
                headers: {Accept: 'application/json'},
            });
            if (response.status === 401) {
                if (connection === active) {
                    disconnect();
                    showStatus('Vuelve a iniciar sesión para acceder al asistente.');
                }
                return;
            }
            if (!response.ok) throw new Error('Autorización no disponible');
            const {ticket} = await response.json();
            if (typeof ticket !== 'string' || !ticket) throw new Error('Autorización no disponible');
            if (connection !== active) return;
            active.lastTicketAt = Date.now();
            active.frame.contentWindow.postMessage({type: 's14:chat:authorize', ticket}, chatUrl.origin);
            feedback.hidden = true;
        } catch {
            if (connection === active) {
                disconnect();
                showStatus('No fue posible autorizar el asistente. Intenta nuevamente.', true);
            }
        } finally {
            clearTimeout(active.timeout);
            active.requesting = false;
        }
    });

    opener.addEventListener('click', () => {
        if (!dialog.open) dialog.showModal();
        if (!connection) connect();
    });
    retry.addEventListener('click', connect);
    dialog.querySelector('[data-chat-dismiss]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', disconnect);
})();
