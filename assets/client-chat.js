(() => {
    const dialog = document.querySelector('#client-chat');
    const opener = document.querySelector('[data-client-chat-open]');
    if (!dialog || !opener) return;

    const find = (selector) => dialog.querySelector(selector);
    const history = find('.client-chat-history');
    const threads = find('[data-chat-threads]');
    const newThread = find('[data-chat-new]');
    const threadTitle = find('[data-chat-thread-title]');
    const moreThreads = find('[data-chat-more-threads]');
    const scroll = find('.client-chat-scroll');
    const log = find('.client-chat-log');
    const empty = find('[data-chat-empty]');
    const suggestions = empty.querySelectorAll('[data-chat-suggestion]');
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
    const smallScreen = window.matchMedia('(max-width: 650px)');
    if (smallScreen.matches) history.open = false;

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
        const locked = busy || pending !== null;
        const threadButtons = threads.querySelectorAll('[data-chat-thread]');
        for (const button of threadButtons) {
            button.disabled = locked;
            button.setAttribute('aria-current', String(button.dataset.chatThread === threadId));
        }
        newThread.disabled = locked;
        moreThreads.disabled = locked;
        form.querySelector('button').disabled = locked || closed;
        suggestions.forEach((button) => { button.disabled = locked || closed; });
        input.disabled = closed;
        closeThread.hidden = !threadId || closed;
        closeThread.disabled = locked;
        reviewThread.hidden = !threadId || !reviewAvailable || reviewed;
        reviewThread.disabled = locked;
        older.disabled = busy;
        retry.hidden = busy || pending === null;
        editRetry.hidden = retry.hidden;
    }

    function render(scrollToEnd = true) {
        empty.hidden = messages.length > 0 || closed;
        log.replaceChildren();
        for (const message of messages) {
            const entry = document.createElement('article');
            entry.className = 'client-chat-message';
            entry.dataset.role = message.rol;
            const label = document.createElement('strong');
            label.textContent = message.rol === 'usuario' ? 'Tú' : 'Asistente';
            entry.append(label);
            const body = document.createElement('p');
            const content = String(message.contenido);
            if (message.rol === 'usuario') {
                body.append(content);
            } else {
                const links = /\[(PDF|XML)\]\((\?chat=download&tipo=(?:invoice|complement)_(?:pdf|xml)&id=\d+)\)/g;
                let cursor = 0;
                for (const match of content.matchAll(links)) {
                    body.append(content.slice(cursor, match.index));
                    const link = document.createElement('a');
                    link.href = match[2];
                    link.textContent = match[1];
                    body.append(link);
                    cursor = match.index + match[0].length;
                }
                body.append(content.slice(cursor));
            }
            entry.append(body);
            log.append(entry);
        }
        if (scrollToEnd) scroll.scrollTop = scroll.scrollHeight;
        controls();
    }

    async function list(reset) {
        const result = await api('list', {offset: reset ? 0 : offset});
        if (reset) {
            threads.replaceChildren();
            offset = 0;
        }
        const knownIds = new Set(Array.from(threads.querySelectorAll('[data-chat-thread]'), (button) => button.dataset.chatThread));
        for (const thread of result.conversaciones) {
            const id = String(thread.id);
            if (knownIds.has(id)) continue;
            const item = document.createElement('li');
            const button = document.createElement('button');
            button.type = 'button';
            button.dataset.chatThread = id;
            button.textContent = thread.titulo || 'Nueva conversación';
            item.append(button);
            threads.append(item);
            knownIds.add(id);
        }
        offset += result.conversaciones.length;
        moreThreads.hidden = !result.hay_mas;
        reviewAvailable = result.revision_disponible;
    }

    function changeThread(thread, id) {
        threadId = id;
        threadTitle.textContent = thread?.conversacion.titulo || 'Nueva conversación';
        messages = thread?.mensajes || [];
        closed = Boolean(thread?.conversacion.cerrado_en);
        reviewed = Number(thread?.conversacion.revision) === 1;
        older.hidden = !thread?.hay_mas;
        render();
    }

    async function run(task, loading = '') {
        if (busy) return;
        busy = true;
        if (loading) dialog.dataset.working = 'true';
        delete status.dataset.error;
        status.textContent = loading;
        controls();
        try {
            await task();
            status.textContent = '';
        } catch (error) {
            status.dataset.error = 'true';
            status.textContent = error.message || 'No fue posible completar la solicitud.';
        } finally {
            delete dialog.dataset.working;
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
            delete dialog.dataset.working;
            status.textContent = '';
            changeThread(result, threadId);
            await list(true);
        }, 'Consultando con facturacion14');
        if (!input.disabled && dialog.open) input.focus();
    }

    opener.addEventListener('click', () => {
        dialog.showModal();
        input.focus();
        if (!pending) run(() => list(true));
    });
    find('[data-chat-dismiss]').addEventListener('click', () => dialog.close());
    moreThreads.addEventListener('click', () => run(() => list(false)));
    newThread.addEventListener('click', () => {
        changeThread(null, '');
        input.value = '';
        status.textContent = '';
        if (smallScreen.matches) history.open = false;
        input.focus();
    });
    threads.addEventListener('click', (event) => {
        const button = event.target.closest('[data-chat-thread]');
        if (!button || button.disabled || button.dataset.chatThread === threadId) return;
        run(async () => {
            const selected = button.dataset.chatThread;
            changeThread(await api('thread', {id: selected}), selected);
            input.value = '';
            if (smallScreen.matches) history.open = false;
            (closed ? scroll : input).focus();
        });
    });
    older.addEventListener('click', () => run(async () => {
        const top = scroll.scrollHeight - scroll.scrollTop;
        const result = await api('thread', {id: threadId, antes: messages[0].id});
        messages = [...result.mensajes, ...messages];
        older.hidden = !result.hay_mas;
        render(false);
        scroll.scrollTop = scroll.scrollHeight - top;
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
    suggestions.forEach((button) => button.addEventListener('click', () => {
        input.value = button.dataset.chatSuggestion;
        input.focus();
        input.setSelectionRange(input.value.length, input.value.length);
        if (button.hasAttribute('data-chat-submit-suggestion')) form.requestSubmit();
    }));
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
