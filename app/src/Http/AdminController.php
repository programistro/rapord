<?php

declare(strict_types=1);

namespace Rapord\Http;

use Rapord\Core\Csrf;
use Rapord\Core\Session;
use Rapord\Rag\ChatClient;
use Rapord\Rag\Jobs;
use Rapord\Rag\Library;
use Rapord\Rag\DocumentAlreadyPresent;
use Rapord\Rag\EmbeddingClient;
use Rapord\Rag\ExtractorClient;
use Rapord\Rag\UploadException;
use Rapord\Rag\Uploads;

final class AdminController extends Controller
{
    public function __construct(
        private readonly Library $library,
        private readonly Jobs $jobs,
        private readonly ExtractorClient $ml,
        private readonly ChatClient $llm,
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly string $adminHash,
        private readonly string $appUrl,
        private readonly string $storagePath,
        private readonly Uploads $uploads,
        private readonly string $wsPublicUrl = '',
        private readonly int $wsPort = 0,
        private readonly string $wsSecret = '',
        private readonly ?EmbeddingClient $embeddings = null,
        private readonly string $liveMode = 'ws',
        private readonly int $snapshotIntervalMs = 5000,
    ) {
    }

    public function isAuthenticated(): bool
    {
        return $this->session->get('admin') === true;
    }

    public function loginForm(Request $request): Response
    {
        if ($this->isAuthenticated()) {
            return Response::redirect('/admin');
        }

        return $this->view->render('admin/login', [
            'csrf' => $this->csrf->token(),
            'error' => $this->session->pullFlash('error'),
            'configured' => $this->adminHash !== '',
        ]);
    }

    public function login(Request $request): Response
    {
        if (!$this->csrf->isValid($request->input('_token'))) {
            return Response::redirect('/admin/login');
        }
        $password = $request->inputString('password');
        $hash = $this->adminHash;
        $verified = $hash !== '' && password_verify($password, $hash);
        if (!$verified) {
            usleep(400_000);
            $this->session->flash('error', 'Неверный пароль');

            return Response::redirect('/admin/login');
        }
        $this->session->regenerate();
        $this->session->put('admin', true);
        $this->session->put('admin_id', $this->library->adminId());
        $this->session->put('admin_at', time());

        return Response::redirect('/admin');
    }

    public function logout(Request $request): Response
    {
        if ($this->csrf->isValid($request->input('_token'))) {
            $this->session->destroy();
        }

        return Response::redirect('/admin/login');
    }

    public function dashboard(Request $request): Response
    {
        if (!$this->isAuthenticated()) {
            return Response::redirect('/admin/login');
        }
        $health = $this->ml->health();
        try {
            $embeddings = $this->embeddings?->health() ?? ['status' => 'unknown', 'model' => '', 'detail' => 'клиент не настроен'];
        } catch (\Throwable $exception) {
            error_log('[admin-dashboard] embedding health: ' . $exception->getMessage());
            $embeddings = ['status' => 'error', 'model' => '', 'detail' => 'нет соединения с embedding API'];
        }
        try {
            $llm = $this->llm->health();
        } catch (\Throwable $exception) {
            error_log('[admin-dashboard] llm health: ' . $exception->getMessage());
            $llm = ['status' => 'error', 'model' => '', 'detail' => 'нет соединения с LLM'];
        }

        return $this->view->render('admin/dashboard', [
            'title' => 'Панель администратора',
            'csrf' => $this->csrf->token(),
            'links' => $this->library->links(),
            'documents' => $this->library->documents(),
            'ready_documents' => $this->library->readyDocuments(),
            'jobs' => $this->jobs->stats(),
            'ml' => $health,
            'embeddings' => $embeddings,
            'llm' => $llm,
            'chunks' => $this->library->librarySize(),
            'ready_count' => $this->library->readyDocumentCount(),
            'app_url' => $this->baseUrl($request),
            'ws_url' => $this->liveMode === 'poll' ? '' : $this->wsUrl($request),
            'live_mode' => $this->liveMode,
            'snapshot_interval_ms' => $this->snapshotIntervalMs,
            'flash' => $this->session->pullFlash('message'),
            'error' => $this->session->pullFlash('error'),
            'new_token' => $this->session->pullFlash('new_link'),
        ]);
    }

    public function createLink(Request $request): Response
    {
        if (!$this->isAuthenticated()) {
            return Response::redirect('/admin/login');
        }
        if (!$this->csrf->isValid($request->input('_token'))) {
            return Response::redirect('/admin');
        }
        $label = $request->inputString('label');
        $documentIds = $this->selectedDocuments($request);
        if ($documentIds === []) {
            $this->session->flash('error', 'Выберите хотя бы один документ: чат сможет читать только выбранные файлы.');

            return Response::redirect('/admin#create-chat');
        }
        $link = $this->library->createLink($label !== '' ? $label : 'Чат от ' . date('d.m.Y H:i'));
        $attached = $this->library->attachDocuments($link->id, $documentIds);
        $this->session->flash('new_link', $this->urlFor($link->token, $request));
        $this->session->flash('message', sprintf('Ссылка на чат создана, документов доступно: %d.', $attached));

        return Response::redirect('/admin#chats');
    }

    public function revokeLink(Request $request, string $id): Response
    {
        if (!$this->isAuthenticated()) {
            return Response::redirect('/admin/login');
        }
        if (!$this->csrf->isValid($request->input('_token'))) {
            return Response::redirect('/admin');
        }
        $this->library->revokeLink($id);
        $this->session->flash('message', 'Доступ по ссылке закрыт.');

        return Response::redirect('/admin');
    }

    public function deleteDocument(Request $request, string $id): Response
    {
        $isAjax = strtolower($request->header('x-requested-with') ?? '') === 'xmlhttprequest';
        if (!$this->isAuthenticated()) {
            return $isAjax ? Response::json(['error' => 'unauthorized'], 401) : Response::redirect('/admin/login');
        }
        if (!$this->csrf->isValid($request->input('_token'))) {
            return $isAjax ? Response::json(['error' => 'invalid csrf'], 419) : Response::redirect('/admin');
        }
        $document = $this->library->findDocument($id);
        if ($document !== null) {
            $this->library->deleteDocument($document->id);
            $path = $this->fileFor($document->stored_name);
            if ($path !== null && is_file($path)) {
                @unlink($path);
            }
            if (!$isAjax) {
                $this->session->flash('message', sprintf('Документ «%s» удалён из базы знаний.', $document->original_name));
            }

            return $isAjax ? Response::json(['ok' => true, 'id' => $document->id]) : Response::redirect('/admin');
        }

        return $isAjax ? Response::json(['ok' => false, 'error' => 'not found'], 404) : Response::redirect('/admin');
    }

    public function retryDocument(Request $request, string $id): Response
    {
        if (!$this->isAuthenticated()) {
            return Response::redirect('/admin/login');
        }
        if (!$this->csrf->isValid($request->input('_token'))) {
            return Response::redirect('/admin');
        }
        $document = $this->library->findDocument($id);
        if ($document !== null && in_array($document->status, ['failed', 'pending'], true)) {
            $this->library->setDocumentStatus($document->id, 'pending', ['error' => null]);
            $this->jobs->push('ingest_document', ['document_id' => $document->id]);
            $this->session->flash('message', 'Документ поставлен в обработку заново.');
        }

        return Response::redirect('/admin');
    }

    public function updateLinkDocuments(Request $request, string $id): Response
    {
        if (!$this->isAuthenticated()) {
            return Response::redirect('/admin/login');
        }
        if (!$this->csrf->isValid($request->input('_token'))) {
            return Response::redirect('/admin');
        }
        $link = $this->library->findLinkById($id);
        if ($link === null) {
            return Response::redirect('/admin');
        }
        $documentIds = $this->selectedDocuments($request);
        $attached = $this->library->setLinkDocuments($link->id, $documentIds);
        $this->library->addMessage($link->id, 'system', 'Администратор изменил набор доступных документов.');
        $this->session->flash('message', $attached === 0
            ? 'У чата больше нет доступных документов — на вопросы он будет отвечать «нет в базе».'
            : sprintf('Набор документов обновлён: %d.', $attached));

        return Response::redirect('/admin#chats');
    }

    public function uploadDocument(Request $request): Response
    {
        if (!$this->isAuthenticated()) {
            return Response::redirect('/admin/login');
        }
        if (!$this->csrf->isValid($request->input('_token'))) {
            return Response::redirect('/admin');
        }
        $file = $request->files['file'] ?? null;
        if (!is_array($file)) {
            $this->session->flash('error', 'Файл не выбран.');

            return Response::redirect('/admin#knowledge');
        }
        $accepted = [];
        try {
            $accepted = $this->uploads->accept($file);
        } catch (UploadException $exception) {
            $this->session->flash('error', $exception->getMessage());

            return Response::redirect('/admin#knowledge');
        } catch (\Throwable $exception) {
            error_log(sprintf('[admin-upload] store failed: %s', $exception->getMessage()));
            $this->session->flash('error', 'Не удалось сохранить файл на сервере.');

            return Response::redirect('/admin#knowledge');
        }

        $storedPath = $this->uploads->absolutePath($accepted['stored_name']);
        try {
            ['document' => $document, 'requeued' => $requeued] = $this->library->insertOrRequeueUpload($accepted, $this->adminId());
            $this->jobs->push('ingest_document', ['document_id' => $document->id]);
            $this->session->flash('message', $requeued
                ? sprintf('Файл «%s» поставлен в обработку повторно.', $document->original_name)
                : sprintf('Файл «%s» загружен. Он появится в списке для чатов после индексации.', $document->original_name));
        } catch (DocumentAlreadyPresent $exception) {
            $existing = $exception->document;
            if (!$existing->isReady()) {
                $this->discardUpload($storedPath);
                $this->session->flash('message', sprintf('Файл «%s» уже обрабатывается.', $existing->original_name));

                return Response::redirect('/admin#knowledge');
            }
            // Keep the new copy if the indexed document's old file disappeared from disk.
            if (is_file($this->uploads->absolutePath($existing->stored_name))) {
                $this->discardUpload($storedPath);
            } else {
                $this->library->setDocumentStatus($existing->id, 'ready', ['stored_name' => $accepted['stored_name']]);
            }
            $this->session->flash('message', sprintf('Файл «%s» уже есть в базе знаний.', $existing->original_name));

            return Response::redirect('/admin#knowledge');
        } catch (\Throwable $exception) {
            $this->discardUpload($storedPath);
            error_log(sprintf('[admin-upload] %s: %s: %s', $accepted['original_name'] ?? '-', $exception::class, $exception->getMessage()));
            $this->session->flash('error', 'Не удалось добавить файл в базу знаний. Попробуйте ещё раз.');

            return Response::redirect('/admin#knowledge');
        }

        return Response::redirect('/admin#knowledge');
    }

    private function discardUpload(string $path): void
    {
        clearstatcache(true, $path);
        if (is_file($path) && !@unlink($path)) {
            error_log(sprintf('[admin-upload] could not remove upload %s', $path));
        }
    }

    /**
     * @return list<string>
     */
    private function selectedDocuments(Request $request): array
    {
        $raw = $request->inputList('document_ids');
        $valid = [];
        foreach ($raw as $id) {
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id)) {
                $valid[] = $id;
            }
        }

        return array_values(array_unique($valid));
    }

    /**
     * The session can outlive the row: the database may be recreated while the browser
     * keeps its cookie. Fall back to the current admin row and refresh the session so
     * documents.uploaded_by never points at a missing admins.id.
     */
    private function adminId(): ?string
    {
        $id = $this->session->get('admin_id');
        if (is_string($id) && $id !== '' && $this->library->adminExists($id)) {
            return $id;
        }

        $current = $this->library->adminId();
        if ($current !== null) {
            $this->session->put('admin_id', $current);
        }

        return $current;
    }

    public function urlFor(string $token, ?Request $request = null): string
    {
        return $this->baseUrl($request) . '/chat/' . $token;
    }

    /**
     * Absolute base URL for links. Prefer the host the admin is browsing on; fall back
     * to APP_URL only when the request carries no usable Host header (e.g. CLI).
     */
    private function baseUrl(?Request $request): string
    {
        $fromRequest = $request?->baseUrl() ?? '';
        if ($fromRequest !== '') {
            return $fromRequest;
        }

        return rtrim($this->appUrl, '/');
    }

    /**
     * WebSocket endpoint for live document/job updates. WS_PUBLIC_URL wins (needed when
     * the WS service sits behind a different host/port); otherwise derive it from the
     * current host with the ws/wss scheme and the WS_PORT from config.
     */
    private function wsUrl(Request $request): string
    {
        $configured = trim($this->wsPublicUrl);
        if ($configured !== '') {
            return rtrim($configured, '/');
        }
        $base = $this->baseUrl($request);
        $parts = parse_url($base);
        if ($parts === false || !isset($parts['host'])) {
            return '';
        }
        $scheme = ($parts['scheme'] ?? 'http') === 'https' ? 'wss' : 'ws';
        $host = $parts['host'];
        $port = $this->wsPort > 0 ? ':' . $this->wsPort : '';

        return $scheme . '://' . $host . $port . '/ws';
    }

    /**
     * Short-lived ticket the browser passes to the WS service. The WS service cannot read
     * the PHP session cookie reliably, so it validates this HMAC instead.
     */
    public function wsToken(Request $request): Response
    {
        if (!$this->isAuthenticated()) {
            return Response::json(['error' => 'unauthorized'], 401);
        }
        $expires = time() + 120;
        $nonce = bin2hex(random_bytes(8));
        $payload = $expires . '.' . $nonce;
        $signature = hash_hmac('sha256', $payload, $this->wsSecret);

        return Response::json([
            'ticket' => $payload . '.' . $signature,
            'expires' => $expires,
        ]);
    }

    /**
     * Polling fallback for the admin dashboard (LIVE_MODE=poll).
     *
     * Returns the same snapshot shape the WebSocket service broadcasts, so the
     * front-end applySnapshot() works unchanged. On alwaysdata Free a long-lived
     * process is impossible (idle shutdown after 30 min, SIGKILL on SIGTERM), so
     * the browser asks for a fresh snapshot every few seconds instead.
     */
    public function snapshot(Request $request): Response
    {
        if (!$this->isAuthenticated()) {
            return Response::json(['error' => 'unauthorized'], 401);
        }
        $documents = [];
        foreach ($this->library->documents(200) as $document) {
            if ($document->status === 'deleted') {
                continue;
            }
            $documents[] = $document->toArray();
        }

        return Response::json([
            'type' => 'snapshot',
            'documents' => $documents,
            'stats' => [
                'chunks' => $this->library->librarySize(),
                'ready_count' => $this->library->readyDocumentCount(),
            ],
            'jobs' => $this->jobs->stats(),
            'at' => time(),
        ]);
    }

    private function fileFor(string $storedName): ?string
    {
        if (str_contains($storedName, '..')) {
            return null;
        }

        return $this->storagePath . '/' . $storedName;
    }
}
