<?php

declare(strict_types=1);

namespace App;

final class TaskController
{
    private AuthService $auth;
    private TaskRepository $tasks;
    private Config $config;

    public function __construct(AuthService $auth, TaskRepository $tasks, Config $config)
    {
        $this->auth = $auth;
        $this->tasks = $tasks;
        $this->config = $config;
    }

    /**
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $session = $this->auth->requireAuthenticated($request);
        $listId = InputValidator::positiveIntId($params['id'] ?? null);

        $items = $this->tasks->findAllForList($session->userId, $listId);
        if ($items === null) {
            throw new HttpException(404, 'list_not_found', I18n::t('error.list_not_found'));
        }

        return $this->auth->attachRefreshedCookie(
            Response::json(['tasks' => $items], 200),
            $session
        );
    }

    /**
     * @param array<string, string> $params
     */
    public function create(Request $request, array $params): Response
    {
        $session = $this->auth->requireMutationAuth($request);
        InputValidator::requireJson($request);

        $listId = InputValidator::positiveIntId($params['id'] ?? null);
        $body = $request->jsonBody();

        $title = InputValidator::requiredSingleLineText(
            $body['title'] ?? null,
            $this->config->maxTaskTitleLength(),
            'invalid_task_title',
            'error.invalid_task_title'
        );
        $note = InputValidator::optionalNote(
            $body['note'] ?? '',
            $this->config->maxTaskNoteLength()
        );
        $dueDate = InputValidator::optionalDueDate($body['due_date'] ?? null);

        $created = $this->tasks->create(
            $session->userId,
            $listId,
            $title,
            $note,
            $dueDate,
            $this->config->maxTasksPerUser()
        );

        if ($created === null) {
            throw new HttpException(404, 'list_not_found', I18n::t('error.list_not_found'));
        }

        return $this->auth->attachRefreshedCookie(
            Response::json(['task' => $created], 201),
            $session
        );
    }

    /**
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        $session = $this->auth->requireMutationAuth($request);
        InputValidator::requireJson($request);

        $taskId = InputValidator::positiveIntId($params['id'] ?? null);
        $body = $request->jsonBody();

        $changes = [];
        if (array_key_exists('title', $body)) {
            $changes['title'] = InputValidator::requiredSingleLineText(
                $body['title'],
                $this->config->maxTaskTitleLength(),
                'invalid_task_title',
                'error.invalid_task_title'
            );
        }

        if (array_key_exists('note', $body)) {
            $changes['note'] = InputValidator::optionalNote(
                $body['note'],
                $this->config->maxTaskNoteLength()
            );
        }

        if (array_key_exists('due_date', $body)) {
            $changes['has_due_date'] = true;
            $changes['due_date'] = InputValidator::optionalDueDate($body['due_date']);
        }

        if (array_key_exists('done', $body)) {
            if (!is_bool($body['done'])) {
                throw new HttpException(400, 'validation_error', I18n::t('error.validation'));
            }
            $changes['done'] = $body['done'];
        }

        if (array_key_exists('list_id', $body)) {
            $changes['list_id'] = InputValidator::positiveIntId($body['list_id']);
        }

        $changes = array_merge($changes, InputValidator::parseReorderFields($body));

        if ($changes === []) {
            throw new HttpException(400, 'validation_error', I18n::t('error.validation'));
        }

        $updated = $this->tasks->update($session->userId, $taskId, $changes);
        if ($updated === null) {
            throw new HttpException(404, 'task_not_found', I18n::t('error.task_not_found'));
        }

        return $this->auth->attachRefreshedCookie(
            Response::json(['task' => $updated], 200),
            $session
        );
    }

    /**
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        $session = $this->auth->requireMutationAuth($request);
        $taskId = InputValidator::positiveIntId($params['id'] ?? null);

        $deleted = $this->tasks->softDelete($session->userId, $taskId);
        if (!$deleted) {
            throw new HttpException(404, 'task_not_found', I18n::t('error.task_not_found'));
        }

        return $this->auth->attachRefreshedCookie(
            Response::json(['status' => 'ok', 'id' => $taskId], 200),
            $session
        );
    }

    /**
     * @param array<string, string> $params
     */
    public function restore(Request $request, array $params): Response
    {
        $session = $this->auth->requireMutationAuth($request);
        $taskId = InputValidator::positiveIntId($params['id'] ?? null);

        $restored = $this->tasks->restore($session->userId, $taskId, $this->config->maxTasksPerUser());
        if ($restored === null) {
            throw new HttpException(404, 'task_not_found', I18n::t('error.task_not_found'));
        }

        return $this->auth->attachRefreshedCookie(
            Response::json(['task' => $restored], 200),
            $session
        );
    }
}
