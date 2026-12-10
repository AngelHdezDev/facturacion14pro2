(() => {
    const dialog = document.querySelector('#client-chat');
    const opener = document.querySelector('[data-client-chat-open]');
    if (!dialog || !opener) return;

    const find = (selector) => dialog.querySelector(selector);
    const threads = find('[data-chat-threads]');
    const moreThreads = find('[data-chat-more-threads]');
    const log = find('.client-chat-log');
    const form = find('.client-chat-form');
    const input = form.querySelector('textarea');
    const status = find('[data-chat-status]');
    const retry = find('[data-chat-retry]');
    const editRetry = find('[data-chat-edit-retry]');
    const older = find('[data-chat-older]');
    const closeThread = find('[data-chat-close]');
    const reviewThread = find('[data-chat-review]');
    const consent = document.querySelector('#client-chat-review');
    let threadId = '';
    let messages = [];
    let offset = 0;
    let closed = false;
    let reviewAvailable = false;
    let reviewed = false;
    let busy = false;
    let pending = null;

    const requestId = () => Array.from(crypto.getRandomValues(new Uint8Array(16)),
        (byte) => byte.toString(16).padStart(2, '0')).join('');

    async function api(operation, params = {}, post = false) {
        const url = new URL(location.pathname, location.origin);
        url.searchParams.set('chat', operation);
        const options = {headers: {Accept: 'application/json'}, cache: 'no-store'};
        if (post) {
            options.method = 'POST';
            options.body = new URLSearchParams({...params, csrf_token: dialog.dataset.token});
        } else {
            for (const [key, value] of Object.entries(params)) url.searchParams.set(key, value);
        }
        const response = await fetch(url, options);
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.message || 'No fue posible completar la solicitud.');
        return result;
    }

    function controls() {
        threads.disabled = busy || pending !== null;
        moreThreads.disabled = busy || pending !== null;
        form.querySelector('button').disabled = busy || closed || pending !== null;
        input.disabled = closed;
        closeThread.hidden = !threadId || closed;
        closeThread.disabled = busy || pending !== null;
        reviewThread.hidden = !threadId || !reviewAvailable || reviewed;
        reviewThread.disabled = busy || pending !== null;
        older.disabled = busy;
        retry.hidden = busy || pending === null;
        editRetry.hidden = retry.hidden;
    }

    function render(scrollToEnd = true) {
        log.replaceChildren();
        for (const message of messages) {
            const entry = document.createElement('article');
            entry.className = 'client-chat-message';
            entry.dataset.role = message.rol;
            const label = document.createElement('strong');
            label.textContent = message.rol === 'usuario' ? 'Tú' : 'Asistente';
            entry.append(label);
            const content = String(message.contenido);
            if (message.rol === 'usuario') {
                entry.append(content);
            } else {
                const links = /\[(PDF|XML)\]\((\?chat=download&tipo=(?:invoice|complement)_(?:pdf|xml)&id=\d+)\)/g;
                let cursor = 0;
                for (const match of content.matchAll(links)) {
                    entry.append(content.slice(cursor, match.index));
                    const link = document.createElement('a');
                    link.href = match[2];
                    link.textContent = match[1];
                    entry.append(link);
                    cursor = match.index + match[0].length;
                }
                entry.append(content.slice(cursor));
            }
            log.append(entry);
        }
        if (scrollToEnd) log.scrollTop = log.scrollHeight;
        controls();
    }

    async function list(reset) {
        const result = await api('list', {offset: reset ? 0 : offset});
        if (reset) {
            threads.replaceChildren(new Option('Nueva conversación', ''));
            offset = 0;
        }
        for (const thread of result.conversaciones) {
            if (![...threads.options].some((option) => option.value === String(thread.id))) {
                threads.add(new Option(thread.titulo || 'Nueva conversación', thread.id));
            }
        }
        if (threadId && ![...threads.options].some((option) => option.value === threadId)) {
            threads.add(new Option('Conversación actual', threadId));
        }
        threads.value = threadId;
        offset += result.conversaciones.length;
        moreThreads.hidden = !result.hay_mas;
        reviewAvailable = result.revision_disponible;
    }

    function changeThread(thread, id) {
        threadId = id;
        messages = thread?.mensajes || [];
        closed = Boolean(thread?.conversacion.cerrado_en);
        reviewed = Number(thread?.conversacion.revision) === 1;
        older.hidden = !thread?.hay_mas;
        render();
    }

    async function run(task, loading = '') {
        if (busy) return;
        busy = true;
        status.textContent = loading;
        controls();
        try {
            await task();
            status.textContent = '';
        } catch (error) {
            status.textContent = error.message || 'No fue posible completar la solicitud.';
        } finally {
            busy = false;
            controls();
        }
    }

    async function send() {
        await run(async () => {
            if (!threadId) {
                const created = await api('new', {solicitud: pending.createId}, true);
                threadId = String(created.id);
            }
            const result = await api('send', {id: threadId, solicitud: pending.sendId, mensaje: pending.text}, true);
            pending = null;
            changeThread(result, threadId);
            await list(true);
        }, 'Consultando con sistema 14');
        if (!input.disabled && dialog.open) input.focus();
    }

    opener.addEventListener('click', () => {
        dialog.showModal();
        input.focus();
        if (!pending) run(() => list(true));
    });
    find('[data-chat-dismiss]').addEventListener('click', () => dialog.close());
    moreThreads.addEventListener('click', () => run(() => list(false)));
    threads.addEventListener('change', () => run(async () => {
        const selected = threads.value;
        try {
            changeThread(selected ? await api('thread', {id: selected}) : null, selected);
            input.focus();
        } finally {
            threads.value = threadId;
        }
    }));
    older.addEventListener('click', () => run(async () => {
        const top = log.scrollHeight - log.scrollTop;
        const result = await api('thread', {id: threadId, antes: messages[0].id});
        messages = [...result.mensajes, ...messages];
        older.hidden = !result.hay_mas;
        render(false);
        log.scrollTop = log.scrollHeight - top;
    }));
    closeThread.addEventListener('click', () => run(async () => {
        changeThread(await api('close', {id: threadId}, true), threadId);
    }));
    reviewThread.addEventListener('click', () => {
        consent.showModal();
    });
    consent.querySelector('form').addEventListener('submit', (event) => {
        event.preventDefault();
        consent.close();
        if (event.submitter?.value !== 'yes') return;
        run(async () => {
            await api('review', {id: threadId}, true);
            reviewed = true;
        });
    });
    retry.addEventListener('click', send);
    editRetry.addEventListener('click', () => {
        input.value = pending.text;
        pending = null;
        messages.pop();
        status.textContent = '';
        render();
        input.focus();
    });
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        const text = input.value.trim();
        if (!text || closed || busy || pending) return;
        pending = {text, createId: requestId(), sendId: requestId()};
        input.value = '';
        messages.push({rol: 'usuario', contenido: text});
        render();
        send();
    });
    input.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            form.requestSubmit();
        }
    });
})();
