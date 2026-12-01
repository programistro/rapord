<?php
/** @var string $csrf */
/** @var list<\Rapord\Rag\ChatLink> $links */
/** @var list<\Rapord\Rag\Document> $documents */
/** @var list<\Rapord\Rag\Document> $ready_documents */
/** @var array<string, int> $jobs */
/** @var array<string, mixed> $ml */
/** @var array<string, mixed> $embeddings */
/** @var array<string, mixed> $llm */
/** @var int $chunks */
/** @var int $ready_count */
/** @var string $app_url */
/** @var string|null $new_token */
/** @var string $ws_url */
/** @var string $live_mode */
/** @var int $snapshot_interval_ms */
use Rapord\Core\Support;

ob_start();
?>
<?php if ($new_token !== null): ?>
    <section class="card highlight">
        <h2>Новая ссылка на чат</h2>
        <p>Отправьте её человеку, который будет задавать вопросы (пересылка даёт доступ).</p>
        <div class="copy-row" data-copy>
            <input type="text" value="<?= Support::html($new_token) ?>" readonly data-copy-input onclick="this.select()">
            <button type="button" class="secondary" data-copy-button>Скопировать</button>
        </div>
    </section>
<?php endif; ?>

<section class="grid">
    <article class="card stat">
        <h3>Документов в базе</h3>
        <p class="big" data-stat="ready-count"><?= $ready_count ?></p>
        <p class="muted"><span data-stat="chunks"><?= $chunks ?></span> фрагментов с векторами</p>
    </article>
    <article class="card stat">
        <h3>Очередь обработки</h3>
        <p class="big" data-stat="jobs-pending"><?= (int) ($jobs['pending'] ?? 0) ?></p>
        <p class="muted">в работе: <span data-stat="jobs-reserved"><?= (int) ($jobs['reserved'] ?? 0) ?></span> · с ошибкой: <span data-stat="jobs-failed"><?= (int) ($jobs['failed'] ?? 0) ?></span></p>
    </article>
    <article class="card stat <?= ($embeddings['status'] ?? '') === 'ok' ? 'ok' : 'warn' ?>">
        <h3>Эмбеддинги (API)</h3>
        <p class="big"><?= Support::html((string) ($embeddings['status'] ?? 'unknown')) ?></p>
        <p class="muted"><?= Support::html((string) ($embeddings['model'] ?? '')) ?> · <?= (int) ($embeddings['dim'] ?? 0) ?>d</p>
        <p class="muted small"><?= Support::html((string) ($embeddings['detail'] ?? '')) ?></p>
    </article>
    <article class="card stat <?= ($ml['status'] ?? '') === 'ok' ? 'ok' : 'warn' ?>">
        <h3>Извлечение текста</h3>
        <p class="big"><?= Support::html((string) ($ml['status'] ?? 'unknown')) ?></p>
        <p class="muted small">PDF · DOCX · OCR</p>
    </article>
    <article class="card stat <?= ($llm['status'] ?? '') === 'ok' ? 'ok' : 'warn' ?>">
        <h3>Модель для ответов</h3>
        <p class="big"><?= ($llm['status'] ?? '') === 'ok' ? 'ключ есть' : 'ошибка' ?></p>
        <p class="muted"><?= Support::html((string) ($llm['model'] ?? '')) ?></p>
        <p class="muted small"><?= Support::html((string) ($llm['detail'] ?? '')) ?></p>
    </article>
</section>

<section class="card" id="create-chat">
    <h2>Создать чат</h2>
    <p class="muted">Чат ответит только по документам, которые вы отметите. Остальная база ему не видна.</p>
    <p class="muted" data-picker-empty<?= $ready_documents === [] ? '' : ' hidden' ?>>Нет готовых документов. Сначала загрузите файл в «Базу знаний» ниже и дождитесь статуса «В базе знаний».</p>
    <form method="post" action="/admin/links" class="stack" data-create-form<?= $ready_documents === [] ? ' hidden' : '' ?>>
        <input type="hidden" name="_token" value="<?= Support::html($csrf) ?>">
        <label>Название чата
            <input type="text" name="label" placeholder="Например: отдел продаж, Иванов" maxlength="120">
        </label>
        <fieldset class="picker">
            <legend>Документы, доступные чату (<span id="new-selected-count">0</span> выбрано)</legend>
            <div class="picker-tools">
                <button type="button" class="link-button" data-select-all="new">выбрать все</button>
                <button type="button" class="link-button" data-select-none="new">снять все</button>
            </div>
            <div class="picker-list" data-picker="new">
                <?php foreach ($ready_documents as $document): ?>
                    <label class="picker-item" data-picker-item="<?= Support::html($document->id) ?>">
                        <input type="checkbox" name="document_ids[]" value="<?= Support::html($document->id) ?>">
                        <span class="doc-name"><?= Support::html($document->original_name) ?></span>
                        <span class="muted small"><?= $document->chunk_count ?> фрагм.</span>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <button type="submit" class="primary">Создать ссылку</button>
    </form>
</section>

<section class="card">
    <h2>Чаты</h2>
    <?php if ($links === []): ?>
        <p class="muted">Пока нет ни одного чата.</p>
    <?php else: ?>
        <table class="table">
            <thead><tr><th>Название</th><th>Ссылка</th><th>Документы</th><th>Сообщений</th><th>Последняя активность</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($links as $link): ?>
                <?php $url = $app_url . '/chat/' . $link->token; ?>
                <tr class="<?= $link->is_active ? '' : 'muted-row' ?>">
                    <td><?= Support::html($link->label !== '' ? $link->label : '—') ?></td>
                    <td>
                        <?php if ($link->is_active): ?>
                            <a href="<?= Support::html($url) ?>" target="_blank" rel="noreferrer noopener">открыть</a>
                        <?php else: ?>
                            <span class="badge">доступ закрыт</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($link->document_count === 0): ?>
                            <span class="status status-failed">нет доступа к документам</span>
                        <?php else: ?>
                            <details class="scope">
                                <summary><?= $link->document_count ?> док.</summary>
                                <form method="post" action="/admin/links/<?= Support::html($link->id) ?>/documents" class="stack" data-picker-form="<?= Support::html($link->id) ?>">
                                    <input type="hidden" name="_token" value="<?= Support::html($csrf) ?>">
                                    <div class="picker-list">
                                        <?php $inScope = array_column($link->documents, 'id'); ?>
                                        <?php foreach ($ready_documents as $document): ?>
                                            <label class="picker-item">
                                                <input type="checkbox" name="document_ids[]" value="<?= Support::html($document->id) ?>"<?= in_array($document->id, $inScope, true) ? ' checked' : '' ?>>
                                                <span class="doc-name"><?= Support::html($document->original_name) ?></span>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                    <button type="submit" class="secondary">Сохранить набор</button>
                                </form>
                            </details>
                        <?php endif; ?>
                    </td>
                    <td><?= $link->message_count ?></td>
                    <td><?= Support::html((string) ($link->last_seen_at ?? '—')) ?></td>
                    <td>
                        <?php if ($link->is_active): ?>
                            <form method="post" action="/admin/links/<?= Support::html($link->id) ?>/revoke" class="inline" onsubmit="return confirm('Закрыть доступ по этой ссылке?');">
                                <input type="hidden" name="_token" value="<?= Support::html($csrf) ?>">
                                <button class="link-button danger" type="submit">закрыть доступ</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<section class="card" id="knowledge">
    <h2>База знаний</h2>
    <p class="muted">Загружать файлы может только администратор. После индексации документ можно добавить в любой чат.</p>
    <form method="post" action="/admin/documents" enctype="multipart/form-data" class="row upload-row">
        <input type="hidden" name="_token" value="<?= Support::html($csrf) ?>">
        <input type="file" name="file" accept=".pdf,.docx,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document" required>
        <button type="submit" class="primary">Загрузить PDF / DOCX</button>
    </form>
    <p class="muted small">Лимит размера файла: из <code>UPLOAD_MAX_MB</code> в <code>.env</code>.</p>
    <p class="muted small" data-live-status hidden></p>
    <div class="doc-search">
        <input type="search" placeholder="Поиск по документам…" data-doc-search autocomplete="off">
        <span class="muted small" data-doc-search-count></span>
    </div>
    <p class="muted" data-docs-empty<?= $documents === [] ? '' : ' hidden' ?>>Файлы ещё не загружали.</p>
    <table class="table" data-docs-table<?= $documents === [] ? ' hidden' : '' ?>>
        <thead><tr><th>Файл</th><th>Статус</th><th>Фрагменты</th><th>Стр.</th><th>Размер</th><th>В чатах</th><th>Загружен</th><th></th></tr></thead>
        <tbody data-docs-body>
        <?php foreach ($documents as $document): ?>
            <tr data-doc-id="<?= Support::html($document->id) ?>" data-doc-status="<?= Support::html($document->status) ?>" data-doc-name="<?= Support::html(mb_strtolower($document->original_name)) ?>">
                <td>
                    <span data-doc-name><?= Support::html($document->original_name) ?></span>
                    <?php if ($document->ocr_used): ?><span class="badge">OCR</span><?php endif; ?>
                    <div class="error-text" data-doc-error<?= ($document->error !== null && $document->error !== '') ? '' : ' hidden' ?>><?= Support::html((string) $document->error) ?></div>
                </td>
                <td><span class="status status-<?= Support::html($document->status) ?>" data-doc-status-label><?= Support::html($document->statusLabel()) ?></span></td>
                <td data-doc-chunks><?= $document->chunk_count ?></td>
                <td data-doc-pages><?= $document->pages ?? '—' ?></td>
                <td data-doc-size><?= Support::html(Support::formatBytes($document->size_bytes)) ?></td>
                <td data-doc-links><?= (int) $document->link_count ?></td>
                <td data-doc-created><?= Support::html($document->created_at) ?></td>
                <td class="actions">
                    <form method="post" action="/admin/documents/<?= Support::html($document->id) ?>/retry" class="inline" data-doc-retry<?= in_array($document->status, ['failed', 'pending'], true) ? '' : ' hidden' ?>>
                        <input type="hidden" name="_token" value="<?= Support::html($csrf) ?>">
                        <button class="link-button" type="submit">повторить</button>
                    </form>
                    <form method="post" action="/admin/documents/<?= Support::html($document->id) ?>/delete" class="inline" data-ajax-delete onsubmit="return confirm('Удалить документ из базы знаний?');">
                        <input type="hidden" name="_token" value="<?= Support::html($csrf) ?>">
                        <button class="link-button danger" type="submit">удалить</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <script type="application/json" data-ws-config><?= json_encode([
        'url' => $ws_url,
        'tokenUrl' => '/admin/ws-token',
        'mode' => $live_mode,
        'snapshotUrl' => '/admin/snapshot',
        'intervalMs' => max(1000, $snapshot_interval_ms),
    ], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
</section>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/../layouts/admin.php';
