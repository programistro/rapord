<?php

declare(strict_types=1);

namespace Rapord\Http;

use Rapord\Core\Csrf;
use Rapord\Core\Session;
use Rapord\Rag\Answerer;
use Rapord\Rag\ChatLink;
use Rapord\Rag\Library;
use Rapord\Rag\LlmException;

final class ChatController extends Controller
{
    public function __construct(
        private readonly Library $library,
        private readonly Answerer $answerer,
        private readonly View $view,
        private readonly Session $session,
        private readonly int $questionsPerDay,
    ) {
    }

    public function page(Request $request, string $token): Response
    {
        $link = $this->library->findLink($token);
        if ($link === null) {
            return $this->notFound();
        }
        if (!$link->is_active) {
            return $this->view->render('chat/closed', [
                'title' => 'Доступ закрыт',
                'message' => 'Администратор закрыл доступ по этой ссылке. Попросите новую ссылку.',
            ])->header('Cache-Control', 'no-store');
        }
        $this->library->touchLink($link->id);

        return $this->view->render('chat/index', [
            'title' => $link->label !== '' ? $link->label : 'Чат с базой знаний',
            'csrf' => $link->token,
            'token' => $link->token,
            'link_id' => $link->id,
            'messages' => $this->library->messages($link->id),
            'documents' => $this->library->documentsForLink($link->id),
            'flash' => $this->session->pullFlash('chat_error'),
            'limits' => [
                'questions' => $this->questionsPerDay,
            ],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function ask(Request $request, string $token): Response
    {
        $link = $this->activeLink($token);
        if ($link instanceof Response) {
            return $link;
        }
        if (!Csrf::matchesLink($link->token, $request->header('x-csrf-token') ?? $request->input('_csrf'))) {
            return Response::json(['error' => 'Страница устарела — обновите её (F5) и попробуйте снова.'], 419);
        }
        $question = $request->isJson() ? (string) (($request->json()['question'] ?? '') ?: '') : $request->inputString('question');
        $question = mb_substr(trim($question), 0, 4000);
        if ($question === '') {
            return Response::json(['error' => 'Введите вопрос.'], 422);
        }
        if ($this->overLimit($link, 'question', $this->questionsPerDay)) {
            return Response::json(['error' => sprintf('Достигнут дневной лимит вопросов (%d). Попробуйте завтра.', $this->questionsPerDay)], 429);
        }

        $this->library->recordEvent($link->id, 'question');
        $userMessage = $this->library->addMessage($link->id, 'user', $question);
        error_log(sprintf('[ask] link=%s question=%s', $link->id, mb_substr($question, 0, 80)));

        try {
            $result = $this->answerer->answer($link->id, $question);
        } catch (LlmException $exception) {
            error_log(sprintf('[ask] llm error: %s %s', $exception->getMessage(), json_encode($exception->diagnostics, JSON_UNESCAPED_UNICODE)));
            if ($exception->diagnostics !== []) {
                return $this->llmFailure($exception, ['message' => $userMessage->toArray()]);
            }

            return Response::json([
                'message' => $userMessage->toArray(),
                'error' => $exception->getMessage(),
            ], 502);
        } catch (\Throwable $exception) {
            error_log('answer failed: ' . $exception->getMessage());

            return Response::json([
                'message' => $userMessage->toArray(),
                'error' => 'Не удалось получить ответ. Попробуйте ещё раз.',
            ], 503);
        }

        error_log(sprintf('[ask] link=%s found=%d relevant=%d model=%s', $link->id, $result['chunks_found'], count($result['sources']), $result['model']));
        $assistant = $this->library->addMessage(
            $link->id,
            'assistant',
            $result['answer'],
            $result['sources'],
            $result['model'],
            $result['latency_ms'],
        );
        $this->library->touchLink($link->id);

        return Response::json([
            'message' => $assistant->toArray(),
            'question' => $userMessage->toArray(),
            'meta' => [
                'chunks_found' => $result['chunks_found'],
                'latency_ms' => $result['latency_ms'],
                'model' => $result['model'],
            ],
        ]);
    }

    /**
     * @return ChatLink|Response
     */
    /**
     * @return ChatLink|Response
     */
    private function activeLink(string $token): ChatLink|Response
    {
        $link = $this->library->findLink($token);
        if ($link === null) {
            return $this->notFound();
        }
        if (!$link->is_active) {
            return Response::json(['error' => 'Доступ по ссылке закрыт.'], 410);
        }

        return $link;
    }

    private function overLimit(ChatLink $link, string $kind, int $limit): bool
    {
        if ($limit <= 0) {
            return false;
        }
        $since = new \DateTimeImmutable('today 00:00:00');

        return $this->library->countEvents($link->id, $kind, $since) >= $limit;
    }

    private function notFound(): Response
    {
        return $this->view->render('chat/closed', [
            'title' => 'Ссылка не найдена',
            'message' => 'Такой ссылки на чат не существует или она была удалена.',
        ])->header('Cache-Control', 'no-store');
    }
}
