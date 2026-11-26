(() => {
    const body = document.body;
    const token = body.dataset.token;
    const messages = document.getElementById('messages');
    const composer = document.getElementById('composer');
    const question = document.getElementById('question');
    const send = document.getElementById('send');
    const panel = document.getElementById('documents-panel');
    const toggleDocuments = document.getElementById('toggle-documents');

    if (!token) {
        return;
    }

    const scrollDown = (smooth) => {
        window.scrollTo({ top: document.body.scrollHeight, behavior: smooth ? 'smooth' : 'auto' });
    };

    const escapeHtml = (value) => String(value)
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#39;');

    const renderSources = (sources) => {
        if (!Array.isArray(sources) || sources.length === 0) {
            return '';
        }
        const items = sources.map((source) => {
            const heading = source.heading ? ` <span class="muted">· ${escapeHtml(source.heading)}</span>` : '';
            const page = source.page ? ` <span class="muted">· стр. ${escapeHtml(String(source.page))}</span>` : '';
            return `<li><strong>${escapeHtml(source.document || '')}</strong>${heading}${page}` +
                `<p class="snippet">${escapeHtml(source.snippet || '')}</p></li>`;
        }).join('');
        return `<details class="sources" open><summary>Источники (${sources.length})</summary><ol>${items}</ol></details>`;
    };

    const addMessage = (message) => {
        const article = document.createElement('article');
        article.className = `msg msg-${message.role}`;
        article.dataset.id = message.id || '';
        const bubble = document.createElement('div');
        bubble.className = 'bubble';
        if (message.role === 'assistant') {
            bubble.innerHTML = message.html || `<p>${escapeHtml(message.content || '')}</p>`;
        } else {
            bubble.innerHTML = `<p>${escapeHtml(message.content || '').replaceAll('\n', '<br>')}</p>`;
        }
        article.appendChild(bubble);
        if (message.role === 'assistant') {
            article.insertAdjacentHTML('beforeend', renderSources(message.sources));
        }
        messages.appendChild(article);
        scrollDown(true);
        return article;
    };

    const addTyping = () => {
        const article = document.createElement('article');
        article.className = 'msg msg-assistant typing';
        article.id = 'typing';
        article.innerHTML = '<div class="bubble muted">Ищу в документах</div>';
        messages.appendChild(article);
        scrollDown(true);
        return article;
    };

    const autosize = () => {
        question.style.height = 'auto';
        question.style.height = Math.min(question.scrollHeight, 220) + 'px';
    };
    question.addEventListener('input', autosize);
    question.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            composer.requestSubmit();
        }
    });

    composer.addEventListener('submit', async (event) => {
        event.preventDefault();
        const text = question.value.trim();
        if (!text || send.disabled) {
            return;
        }
        send.disabled = true;
        const typing = addTyping();
        const optimistic = { role: 'user', content: text, id: 'pending' };
        typing.remove();
        addMessage(optimistic);
        question.value = '';
        autosize();

        try {
            const response = await fetch(`/chat/${token}/ask`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': composer.dataset.csrf },
                body: JSON.stringify({ question: text }),
            });
            const data = await response.json().catch(() => ({}));
            const pending = messages.querySelector('[data-id="pending"]');
            if (pending) {
                pending.remove();
            }
            if (!response.ok || !data.message) {
                addMessage({ role: 'assistant', content: data.error || 'Не удалось получить ответ. Попробуйте ещё раз.' });
                return;
            }
            if (data.question) {
                addMessage(data.question);
            }
            addMessage(data.message);
        } catch (error) {
            addMessage({ role: 'assistant', content: 'Нет связи с сервером. Проверьте подключение и попробуйте снова.' });
        } finally {
            send.disabled = false;
            question.focus();
        }
    });

    toggleDocuments.addEventListener('click', () => panel.classList.toggle('open'));
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            panel.classList.remove('open');
        }
    });

    scrollDown(false);
    question.focus();
})();
