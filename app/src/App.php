<?php

declare(strict_types=1);

namespace Rapord;

use Rapord\Core\Config;
use Rapord\Core\Csrf;
use Rapord\Core\Database;
use Rapord\Core\ServiceFactory;
use Rapord\Core\Session;
use Rapord\Http\AdminController;
use Rapord\Http\ChatController;
use Rapord\Http\Request;
use Rapord\Http\Response;
use Rapord\Http\Router;
use Rapord\Http\View;
use Rapord\Rag\Answerer;
use Rapord\Rag\ChatClient;
use Rapord\Rag\EmbeddingClient;
use Rapord\Rag\ExtractorClient;
use Rapord\Rag\Ingestor;
use Rapord\Rag\Jobs;
use Rapord\Rag\Library;
use Rapord\Rag\OpenRouterClient;
use Rapord\Rag\PromptBuilder;
use Rapord\Rag\Uploads;

/**
 * Composition root: builds the request router and the shared services.
 *
 * Web and CLI share it, so tests can construct the app with in-memory fakes instead of
 * booting PHP-FPM, PostgreSQL or the ml service.
 */
final class App
{
    public function __construct(
        public readonly Router $router,
        public readonly AdminController $admin,
        public readonly ChatController $chat,
        public readonly Jobs $jobs,
        public readonly Library $library,
        public readonly Ingestor $ingestor,
        public readonly ExtractorClient $ml,
        public readonly EmbeddingClient $embeddings,
    ) {
    }

    public static function boot(
        Config $config,
        ?Database $database = null,
        ?ChatClient $llm = null,
        ?ExtractorClient $ml = null,
        ?Session $session = null,
        ?EmbeddingClient $embeddings = null,
    ): self {
        $db = $database ?? Database::fromUrl((string) $config->get('DATABASE_URL'));
        $library = new Library($db);
        $jobs = new Jobs($db);
        $storage = (string) $config->get('STORAGE_PATH');
        $ml ??= ServiceFactory::extractor($config);
        $embeddings ??= ServiceFactory::embeddings($config);
        $llmClient = $llm ?? new OpenRouterClient(
            (string) $config->get('LLM_URL'),
            (string) $config->get('LLM_API_KEY'),
            (string) $config->get('LLM_MODEL'),
            $config->int('LLM_MAX_TOKENS', 1200),
            (float) $config->get('LLM_TIMEOUT', '90'),
            $config->int('LLM_MAX_TOKENS_CAP', 1200),
            $config->bool('LLM_REASONING', false),
        );

        $views = $config->rootPath() . '/resources/views';
        $view = new View($views, $config->rootPath() . '/public');
        $session ??= PHP_SAPI === 'cli'
            ? Session::memory()
            : Session::native(
                43_200,
                $config->get('APP_ENV') === 'production' && str_starts_with((string) $config->get('APP_URL'), 'https'),
                $config->rootPath() . '/var/sessions',
            );
        $csrf = new Csrf($session);

        $admin = new AdminController(
            $library,
            $jobs,
            $ml,
            $llmClient,
            $view,
            $session,
            $csrf,
            (string) $config->get('ADMIN_PASSWORD_HASH', ''),
            (string) $config->get('APP_URL'),
            $storage,
            new Uploads($storage, $config->int('UPLOAD_MAX_MB', 100) * 1024 * 1024),
            (string) $config->get('WS_PUBLIC_URL', ''),
            $config->int('WS_PORT', 0),
            (string) $config->get('WS_SECRET', ''),
            $embeddings,
            (string) $config->get('LIVE_MODE', 'ws'),
            $config->int('SNAPSHOT_INTERVAL_MS', 5000),
        );
        $chat = new ChatController(
            $library,
            new Answerer(
                $library,
                $embeddings,
                $llmClient,
                new PromptBuilder(),
                $config->bool('RAG_GROUNDING_CHECK', true),
                $config->int('RAG_TOP_K', 8),
                $config->float('RAG_MIN_SCORE', 0.2),
                $config->int('RAG_HISTORY_MESSAGES', 6),
            ),
            $view,
            $session,
            $config->int('LINK_QUESTIONS_PER_DAY', 150),
        );
        $ingestor = new Ingestor($library, $ml, $embeddings, $storage);

        $router = new Router();
        $router->get('/', static fn (): Response => Response::redirect('/admin/login'));
        $router->get('/healthz', static fn (): Response => Response::json(['status' => 'ok']));
        $router->get('/admin/login', $admin->loginForm(...));
        $router->post('/admin/login', $admin->login(...));
        $router->post('/admin/logout', $admin->logout(...));
        $router->get('/admin', $admin->dashboard(...));
        $router->get('/admin/ws-token', $admin->wsToken(...));
        $router->get('/admin/snapshot', $admin->snapshot(...));
        $router->post('/admin/links', $admin->createLink(...));
        $router->post('/admin/links/{id}/revoke', $admin->revokeLink(...));
        $router->post('/admin/documents', $admin->uploadDocument(...));
        $router->post('/admin/links/{id}/documents', $admin->updateLinkDocuments(...));
        $router->post('/admin/documents/{id}/delete', $admin->deleteDocument(...));
        $router->post('/admin/documents/{id}/retry', $admin->retryDocument(...));
        $router->get('/chat', static fn (): Response => (new Response(
            'Откройте ссылку на чат, которую выдал администратор. Создать чат может только администратор.',
            200,
        ))->header('Cache-Control', 'no-store'));
        $router->get('/chat/{token}', $chat->page(...));
        $router->post('/chat/{token}/ask', $chat->ask(...));

        return new self($router, $admin, $chat, $jobs, $library, $ingestor, $ml, $embeddings);
    }
}
