<?php
/** @var string $csrf */
/** @var list<\Rapord\Rag\ChatLink> $links */
/** @var list<\Rapord\Rag\Document> $documents */
/** @var list<\Rapord\Rag\Document> $ready_documents */
/** @var array<string, int> $jobs */
/** @var array<string, mixed> $ml */
/** @var int $chunks */
/** @var int $ready_count */
/** @var string $app_url */
/** @var string|null $new_token */
use Rapord\Core\Support;

ob_start();
?>
<?php if ($new_token !== null): ?>
    <section class="card highlight">
        <h2>Новая ссылка на чат</h2>
        <p>Отправьте её человеку, который будет задавать вопросы (пересылка даёт доступ).</p>
        <div class="copy-row">
            <input type="text" value="<?= Support::html($new_token) ?>" readonly onclick="this.select()">
            <button type="button" class="secondary" onclick="navigator.clipboard.writeText(this.previousElementSibling.value).catch(()=>{}); this.textContent='Скопировано';">Скопировать</button>
        </div>
    </section>
<?php endif; ?>

<section class="grid">
    <article class="card stat">
        <h3>Документов в базе</h3>
        <p class="big"><?= $ready_count ?></p>
        <p class="muted"><?= $chunks ?> фрагментов с векторами</p>
    </article>
    <article class="card stat">
        <h3>Очередь обработки</h3>
        <p class="big"><?= (int) ($jobs['pending'] ?? 0) ?></p>
        <p class="muted">в работе: <?= (int) ($jobs['reserved'] ?? 0) ?> · с ошибкой: <?= (int) ($jobs['failed'] ?? 0) ?></p>
    </article>
    <article class="card stat <?= ($ml['status'] ?? '') === 'ok' ? 'ok' : 'warn' ?>">
        <h3>Сервис эмбеддингов</h3>
        <p class="big"><?= Support::html((string) ($ml['status'] ?? 'unknown')) ?></p>
        <p class="muted">
            <?php if (($ml['model_loaded'] ?? false)): ?>
                harrier-oss-v1-270m · <?= (int) ($ml['dim'] ?? 0) ?>d
            <?php else: ?>
                <?= Support::html((string) ($ml['detail'] ?? 'модель ещё загружается')) ?>
            <?php endif; ?>
        </p>
    </article>
</section>

<section class="card" id="create-chat">
    <h2>Создать чат</h2>
    <p class="muted">Чат ответит только по документам, которые вы отметите. Остальная база ему не видна.</p>
    <?php if ($ready_documents === []): ?>
        <p class="muted">Нет готовых документов. Сначала загрузите файл в «Базу знаний» ниже и дождитесь статуса «В базе знаний».</p>
    <?php else: ?>
    <form method="post" action="/admin/links" class="stack">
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
                    <label class="picker-item">
                        <input type="checkbox" name="document_ids[]" value="<?= Support::html($document->id) ?>">
                        <span class="doc-name"><?= Support::html($document->original_name) ?></span>
                        <span class="muted small"><?= $document->chunk_count ?> фрагм.</span>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <button type="submit" class="primary">Создать ссылку</button>
    </form>
    <?php endif; ?>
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
    <?php if ($documents === []): ?>
        <p class="muted">Файлы ещё не загружали.</p>
    <?php else: ?>
        <table class="table">
            <thead><tr><th>Файл</th><th>Статус</th><th>Фрагменты</th><th>Стр.</th><th>Размер</th><th>В чатах</th><th>Загружен</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($documents as $document): ?>
                <tr>
                    <td>
                        <?= Support::html($document->original_name) ?>
                        <?php if ($document->ocr_used): ?><span class="badge">OCR</span><?php endif; ?>
                        <?php if ($document->error !== null && $document->error !== ''): ?>
                            <div class="error-text"><?= Support::html($document->error) ?></div>
                        <?php endif; ?>
                    </td>
                    <td><span class="status status-<?= Support::html($document->status) ?>"><?= Support::html($document->statusLabel()) ?></span></td>
                    <td><?= $document->chunk_count ?></td>
                    <td><?= $document->pages ?? '—' ?></td>
                    <td><?= Support::html(Support::formatBytes($document->size_bytes)) ?></td>
                    <td><?= (int) $document->link_count ?></td>
                    <td><?= Support::html($document->created_at) ?></td>
                    <td class="actions">
                        <?php if (in_array($document->status, ['failed', 'pending'], true)): ?>
                            <form method="post" action="/admin/documents/<?= Support::html($document->id) ?>/retry" class="inline">
                                <input type="hidden" name="_token" value="<?= Support::html($csrf) ?>">
                                <button class="link-button" type="submit">повторить</button>
                            </form>
                        <?php endif; ?>
                        <form method="post" action="/admin/documents/<?= Support::html($document->id) ?>/delete" class="inline" onsubmit="return confirm('Удалить документ из базы знаний?');">
                            <input type="hidden" name="_token" value="<?= Support::html($csrf) ?>">
                            <button class="link-button danger" type="submit">удалить</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
<?php
$content = (string) ob_get_clean();
require __DIR__ . '/../layouts/admin.php';
