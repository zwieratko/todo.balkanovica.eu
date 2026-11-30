<?php

declare(strict_types=1);

namespace App;

final class ExportController
{
    private AuthService $auth;
    private TaskRepository $tasks;

    public function __construct(AuthService $auth, TaskRepository $tasks)
    {
        $this->auth = $auth;
        $this->tasks = $tasks;
    }

    public function export(Request $request): Response
    {
        $session = $this->auth->requireAuthenticated($request);
        $payload = $this->tasks->exportAllForUser($session->userId, $session->username);

        $filename = 'todo-export-' . gmdate('Y-m-d') . '.json';
        $response = Response::json($payload, 200, [
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);

        return $this->auth->attachRefreshedCookie($response, $session);
    }
}
