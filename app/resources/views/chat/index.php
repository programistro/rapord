<?php
/** @var string $title */
/** @var string $csrf */
/** @var string $token */
/** @var list<\Rapord\Rag\Message> $messages */
/** @var list<\Rapord\Rag\Document> $documents */
/** @var string|null $flash */
/** @var int $max_upload */
/** @var array<string, int> $limits */
use Rapord\Core\Support;
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= Support::html($title) ?> · rapord</title>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body class="chat" data-token="<?= Support::html($token) ?>">
<header class="chat-header">
    <div>
        <h1><?= Support::html($title) ?></h1>
        <p class="muted">Отвечаю по общей базе документов. Если ответа нет — так и скажу.</p>
    </div>
    <button type="button" class="ghost" id="toggle-documents">Документы (<?= count($documents) ?>)</button>
</header>

<main class="chat-main">
    <section class="messages" id="messages" aria-live="polite">
        <?php foreach ($messages as $message): ?>
            <article class="msg msg-<?= Support::html($message->role) ?>" data-id="<?= Support::html($message->id) ?>">
                <div class="bubble">
                    <?php if ($message->role === 'assistant'): ?>
                        <?= $message->toArray()['html'] ?>
                    <?php else: ?>
                        <p><?= nl2br(Support::html($message->content)) ?></p>
                    <?php endif; ?>
                </div>
                <?php if ($message->role === 'assistant' && $message->sources !== []): ?>
                    <details class="sources">
                        <summary>Источники (<?= count($message->sources) ?>)</summary>
                        <ol>
                            <?php foreach ($message->sources as $source): ?>
                                <li>
                                    <strong><?= Support::html((string) ($source['document'] ?? '')) ?></strong>
                                    <?php if (!empty($source['heading'])): ?>
                                        <span class="muted">· <?= Support::html((string) $source['heading']) ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($source['page'])): ?>
                                        <span class="muted">· стр. <?= (int) $source['page'] ?></span>
                                    <?php endif; ?>
                                    <p class="snippet"><?= Support::html((string) ($source['snippet'] ?? '')) ?></p>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    </details>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </section>

    <?php if ($flash !== null): ?>
        <div class="alert error" id="flash"><?= Support::html($flash) ?></div>
    <?php endif; ?>

    <form class="composer" id="composer" data-csrf="<?= Support::html($csrf) ?>" autocomplete="off">
        <textarea name="question" id="question" rows="2" maxlength="4000" placeholder="Спросите что-нибудь по документам…" required></textarea>
        <button type="submit" class="primary" id="send">Спросить</button>
    </form>
    <p class="hint muted">Enter — отправить, Shift+Enter — новая строка. Лимит: <?= (int) $limits['questions'] ?> вопросов в день на ссылку.</p>
</main>

<aside class="documents-panel" id="documents-panel">
    <h2>Документы доступны в этом чате</h2>
    <ul id="documents-list">
        <?php foreach ($documents as $document): ?>
            <li data-document-id="<?= Support::html($document->id) ?>">
                <span class="doc-name"><?= Support::html($document->original_name) ?></span>
                <span class="status status-<?= Support::html($document->status) ?>"><?= Support::html($document->statusLabel()) ?></span>
                <?php if ($document->error !== null && $document->error !== ''): ?>
                    <span class="error-text"><?= Support::html($document->error) ?></span>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>

    <p class="muted small" id="scope-note">
        Отвечаю только по документам, которые администратор выбрал для этого чата.
        Не нашли нужный файл — попросите администратора добавить его в этот чат.
    </p>
</aside>

<script src="/assets/chat.js" defer></script>
</body>
</html>
