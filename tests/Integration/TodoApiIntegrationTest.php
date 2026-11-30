<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\AuthController;
use App\AuthService;
use App\Config;
use App\Db;
use App\ExportController;
use App\ListController;
use App\ListRepository;
use App\Migrator;
use App\RateLimiter;
use App\Request;
use App\Response;
use App\Router;
use App\TaskController;
use App\TaskRepository;
use Tests\TestCase;

final class TodoApiIntegrationTest extends TestCase
{
    private function createTestDb(): Db
    {
        $host = getenv('TODO_TEST_DB_HOST');
        if (!is_string($host) || $host === '') {
            $this->skip('TODO_TEST_DB_HOST nie je nastavené.');
        }

        return new Db([
            'host' => $host,
            'port' => (int) (getenv('TODO_TEST_DB_PORT') ?: 5432),
            'dbname' => (string) (getenv('TODO_TEST_DB_NAME') ?: 'todo_dev'),
            'user' => (string) (getenv('TODO_TEST_DB_USER') ?: 'todo_dev'),
            'password' => (string) (getenv('TODO_TEST_DB_PASSWORD') ?: ''),
            'sslmode' => 'disable',
            'connect_timeout' => 3,
        ], 'test');
    }

    /**
     * @param callable(Db, AuthService, Router): void $callback
     * @param array<string, mixed> $limitOverrides
     */
    private function withFreshSchema(callable $callback, array $limitOverrides = []): void
    {
        $db = $this->createTestDb();
        $pdo = $db->pdo();
        $schema = 'test_todo_' . bin2hex(random_bytes(4));

        $pdo->exec('CREATE SCHEMA ' . $schema);
        try {
            $pdo->exec('SET search_path TO ' . $schema);
            (new Migrator($db, Config::appRoot() . '/migrations'))->migrate();

            $config = new Config([
                'security' => [
                    'secure_cookies' => true,
                    'session_ttl_days' => 60,
                    'min_password_length' => 12,
                ],
                'limits' => array_merge([
                    'max_lists_per_user' => 100,
                    'max_tasks_per_user' => 5000,
                    'max_list_name_length' => 100,
                    'max_task_title_length' => 300,
                    'max_task_note_length' => 10000,
                ], $limitOverrides),
            ]);

            $auth = new AuthService($db, $config, RateLimiter::fromConfig($db, $config));
            $authController = new AuthController($auth);
            $listRepo = new ListRepository($db);
            $taskRepo = new TaskRepository($db);
            $listController = new ListController($auth, $listRepo, $config);
            $taskController = new TaskController($auth, $taskRepo, $config);
            $exportController = new ExportController($auth, $taskRepo);

            $router = new Router();
            $router->add('POST', '/api/login', static fn (Request $req): Response => $authController->login($req));
            $router->add('GET', '/api/lists', static fn (Request $req): Response => $listController->index($req));
            $router->add('POST', '/api/lists', static fn (Request $req): Response => $listController->create($req));
            $router->add('PATCH', '/api/lists/{id}', static fn (Request $req, array $p): Response => $listController->update($req, $p));
            $router->add('DELETE', '/api/lists/{id}', static fn (Request $req, array $p): Response => $listController->delete($req, $p));
            $router->add('POST', '/api/lists/{id}/restore', static fn (Request $req, array $p): Response => $listController->restore($req, $p));
            $router->add('GET', '/api/lists/{id}/tasks', static fn (Request $req, array $p): Response => $taskController->index($req, $p));
            $router->add('POST', '/api/lists/{id}/tasks', static fn (Request $req, array $p): Response => $taskController->create($req, $p));
            $router->add('PATCH', '/api/tasks/{id}', static fn (Request $req, array $p): Response => $taskController->update($req, $p));
            $router->add('DELETE', '/api/tasks/{id}', static fn (Request $req, array $p): Response => $taskController->delete($req, $p));
            $router->add('POST', '/api/tasks/{id}/restore', static fn (Request $req, array $p): Response => $taskController->restore($req, $p));
            $router->add('GET', '/api/export', static fn (Request $req): Response => $exportController->export($req));

            $callback($db, $auth, $router);
        } finally {
            $pdo->exec('SET search_path TO public');
            $pdo->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
        }
    }

    /**
     * @return array{cookie: array<string, string>, csrf: string}
     */
    private function loginUser(AuthService $auth, string $username, string $password): array
    {
        $user = $auth->createUser($username, $password);
        $session = $auth->createSession($user['id'], $user['username'], 'TestAgent/1.0');
        return [
            'cookie' => [AuthService::SECURE_COOKIE_NAME => $session->rawToken],
            'csrf' => $session->csrfToken,
        ];
    }

    /**
     * @param array{cookie: array<string, string>, csrf: string} $session
     * @param array<string, mixed>|null $json
     */
    private function authedCall(Router $router, array $session, string $method, string $path, ?array $json = null, bool $withCsrf = true): Response
    {
        $headers = [
            'Host' => 'todo.example.org',
            'Origin' => 'https://todo.example.org',
        ];
        if ($withCsrf && !in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
            $headers['X-CSRF-Token'] = $session['csrf'];
        }
        $rawBody = '';
        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
            $rawBody = json_encode($json, JSON_THROW_ON_ERROR);
        }

        return $router->dispatch(new Request($method, $path, $headers, [], $rawBody, false, $session['cookie']));
    }

    public function testFullListsTasksCrudReorderRestoreAndExport(): void
    {
        $this->withFreshSchema(function (Db $db, AuthService $auth, Router $router): void {
            $alice = $this->loginUser($auth, 'alice@example.org', 'test-heslo-alfa-0001');

            // Unauthenticated request -> 401
            $this->assertSame(401, $router->dispatch(new Request('GET', '/api/lists'))->status());

            // Mutation without CSRF -> 403
            $noCsrf = $this->authedCall($router, $alice, 'POST', '/api/lists', ['name' => 'Bez CSRF'], false);
            $this->assertSame(403, $noCsrf->status());

            // Create 3 lists
            $l1 = json_decode($this->authedCall($router, $alice, 'POST', '/api/lists', ['name' => 'Práca'])->body(), true, 16, JSON_THROW_ON_ERROR)['list'];
            $l2 = json_decode($this->authedCall($router, $alice, 'POST', '/api/lists', ['name' => 'Nákup'])->body(), true, 16, JSON_THROW_ON_ERROR)['list'];
            $l3 = json_decode($this->authedCall($router, $alice, 'POST', '/api/lists', ['name' => 'Doma'])->body(), true, 16, JSON_THROW_ON_ERROR)['list'];

            // Rename l1 and reorder l3 before l2 -> expected order: [l1, l3, l2]
            $renamed = $this->authedCall($router, $alice, 'PATCH', '/api/lists/' . $l1['id'], ['name' => 'Práca a projekty']);
            $this->assertSame(200, $renamed->status());
            $this->assertSame('Práca a projekty', json_decode($renamed->body(), true, 16, JSON_THROW_ON_ERROR)['list']['name']);

            $reordered = $this->authedCall($router, $alice, 'PATCH', '/api/lists/' . $l3['id'], ['before_id' => $l2['id']]);
            $this->assertSame(200, $reordered->status());

            $allLists = json_decode($this->authedCall($router, $alice, 'GET', '/api/lists')->body(), true, 16, JSON_THROW_ON_ERROR)['lists'];
            $this->assertSame([$l1['id'], $l3['id'], $l2['id']], array_column($allLists, 'id'));

            // Create tasks in l2 with note & due_date
            $t1Res = $this->authedCall($router, $alice, 'POST', '/api/lists/' . $l2['id'] . '/tasks', [
                'title' => 'Chlieb',
                'note' => 'Kváskový',
                'due_date' => '2026-12-05',
            ]);
            $this->assertSame(201, $t1Res->status());
            $t1 = json_decode($t1Res->body(), true, 16, JSON_THROW_ON_ERROR)['task'];
            $this->assertSame('Kváskový', $t1['note']);
            $this->assertSame('2026-12-05', $t1['due_date']);
            $this->assertFalse($t1['done']);
            $this->assertSame(null, $t1['done_at']);

            $t2 = json_decode($this->authedCall($router, $alice, 'POST', '/api/lists/' . $l2['id'] . '/tasks', ['title' => 'Mlieko'])->body(), true, 16, JSON_THROW_ON_ERROR)['task'];
            $t3 = json_decode($this->authedCall($router, $alice, 'POST', '/api/lists/' . $l2['id'] . '/tasks', ['title' => 'Maslo'])->body(), true, 16, JSON_THROW_ON_ERROR)['task'];

            // Reorder t3 before t1 -> [t3, t1, t2]
            $this->assertSame(200, $this->authedCall($router, $alice, 'PATCH', '/api/tasks/' . $t3['id'], ['before_id' => $t1['id']])->status());
            $tasks = json_decode($this->authedCall($router, $alice, 'GET', '/api/lists/' . $l2['id'] . '/tasks')->body(), true, 16, JSON_THROW_ON_ERROR)['tasks'];
            $this->assertSame([$t3['id'], $t1['id'], $t2['id']], array_column($tasks, 'id'));

            // Mark t1 done -> done_at is set; mark undone -> done_at is cleared
            $doneRes = json_decode($this->authedCall($router, $alice, 'PATCH', '/api/tasks/' . $t1['id'], ['done' => true])->body(), true, 16, JSON_THROW_ON_ERROR)['task'];
            $this->assertTrue($doneRes['done']);
            $this->assertTrue(is_string($doneRes['done_at']) && $doneRes['done_at'] !== '');

            // Verify list counts reflect 2 open, 1 done
            $listsAfterDone = json_decode($this->authedCall($router, $alice, 'GET', '/api/lists')->body(), true, 16, JSON_THROW_ON_ERROR)['lists'];
            $l2Row = array_values(array_filter($listsAfterDone, static fn (array $r): bool => $r['id'] === $l2['id']))[0];
            $this->assertSame(2, $l2Row['open_count']);
            $this->assertSame(1, $l2Row['done_count']);

            // Move t2 to list l1 and clear due_date on t1
            $moved = $this->authedCall($router, $alice, 'PATCH', '/api/tasks/' . $t2['id'], ['list_id' => $l1['id']]);
            $this->assertSame(200, $moved->status());
            $this->assertSame($l1['id'], json_decode($moved->body(), true, 16, JSON_THROW_ON_ERROR)['task']['list_id']);

            $clearedDue = json_decode($this->authedCall($router, $alice, 'PATCH', '/api/tasks/' . $t1['id'], ['due_date' => null, 'done' => false])->body(), true, 16, JSON_THROW_ON_ERROR)['task'];
            $this->assertSame(null, $clearedDue['due_date']);
            $this->assertFalse($clearedDue['done']);
            $this->assertSame(null, $clearedDue['done_at']);

            // Soft delete & restore task (idempotent delete)
            $this->assertSame(200, $this->authedCall($router, $alice, 'DELETE', '/api/tasks/' . $t3['id'])->status());
            $this->assertSame(200, $this->authedCall($router, $alice, 'DELETE', '/api/tasks/' . $t3['id'])->status());
            $tasksAfterDel = json_decode($this->authedCall($router, $alice, 'GET', '/api/lists/' . $l2['id'] . '/tasks')->body(), true, 16, JSON_THROW_ON_ERROR)['tasks'];
            $this->assertSame([$t1['id']], array_column($tasksAfterDel, 'id'));

            $this->assertSame(200, $this->authedCall($router, $alice, 'POST', '/api/tasks/' . $t3['id'] . '/restore', [])->status());
            $tasksAfterRestore = json_decode($this->authedCall($router, $alice, 'GET', '/api/lists/' . $l2['id'] . '/tasks')->body(), true, 16, JSON_THROW_ON_ERROR)['tasks'];
            $this->assertSame([$t3['id'], $t1['id']], array_column($tasksAfterRestore, 'id'));

            // Soft delete list -> restoring task in deleted list fails with 409; restoring list succeeds
            $this->assertSame(200, $this->authedCall($router, $alice, 'DELETE', '/api/tasks/' . $t3['id'])->status());
            $this->assertSame(200, $this->authedCall($router, $alice, 'DELETE', '/api/lists/' . $l2['id'])->status());
            $this->assertSame(409, $this->authedCall($router, $alice, 'POST', '/api/tasks/' . $t3['id'] . '/restore', [])->status());

            // Export JSON includes active lists and trash for Alice only
            $exportRes = $this->authedCall($router, $alice, 'GET', '/api/export');
            $this->assertSame(200, $exportRes->status());
            $this->assertSame('no-store', $exportRes->header('Cache-Control'));
            $this->assertContains('attachment; filename="todo-export-', (string) $exportRes->header('Content-Disposition'));
            $exportData = json_decode($exportRes->body(), true, 16, JSON_THROW_ON_ERROR);
            $this->assertSame('alice@example.org', $exportData['user']['username']);
            $this->assertSame(2, count($exportData['lists']));
            $this->assertSame(1, count($exportData['trash']['lists']));
            $this->assertSame(1, count($exportData['trash']['tasks']));

            // Restore list l2
            $this->assertSame(200, $this->authedCall($router, $alice, 'POST', '/api/lists/' . $l2['id'] . '/restore', [])->status());
        });
    }

    public function testStrictDataIsolationBetweenUsersAAndB(): void
    {
        $this->withFreshSchema(function (Db $db, AuthService $auth, Router $router): void {
            $alice = $this->loginUser($auth, 'alice@example.org', 'test-heslo-alfa-0001');
            $bob = $this->loginUser($auth, 'bob@example.org', 'test-heslo-beta-0002');

            $aliceList = json_decode($this->authedCall($router, $alice, 'POST', '/api/lists', ['name' => 'Alicin tajný zoznam'])->body(), true, 16, JSON_THROW_ON_ERROR)['list'];
            $aliceTask = json_decode($this->authedCall($router, $alice, 'POST', '/api/lists/' . $aliceList['id'] . '/tasks', ['title' => 'Alicina úloha'])->body(), true, 16, JSON_THROW_ON_ERROR)['task'];

            $bobList = json_decode($this->authedCall($router, $bob, 'POST', '/api/lists', ['name' => 'Bobov zoznam'])->body(), true, 16, JSON_THROW_ON_ERROR)['list'];
            $bobTask = json_decode($this->authedCall($router, $bob, 'POST', '/api/lists/' . $bobList['id'] . '/tasks', ['title' => 'Bobova úloha'])->body(), true, 16, JSON_THROW_ON_ERROR)['task'];

            // Bob cannot list, read, rename, delete, restore, or add tasks to Alice's list
            $bobLists = json_decode($this->authedCall($router, $bob, 'GET', '/api/lists')->body(), true, 16, JSON_THROW_ON_ERROR)['lists'];
            $this->assertSame([$bobList['id']], array_column($bobLists, 'id'));

            $this->assertSame(404, $this->authedCall($router, $bob, 'GET', '/api/lists/' . $aliceList['id'] . '/tasks')->status());
            $this->assertSame(404, $this->authedCall($router, $bob, 'POST', '/api/lists/' . $aliceList['id'] . '/tasks', ['title' => 'Hack'])->status());
            $this->assertSame(404, $this->authedCall($router, $bob, 'PATCH', '/api/lists/' . $aliceList['id'], ['name' => 'Hacked'])->status());
            $this->assertSame(404, $this->authedCall($router, $bob, 'DELETE', '/api/lists/' . $aliceList['id'])->status());
            $this->assertSame(404, $this->authedCall($router, $bob, 'POST', '/api/lists/' . $aliceList['id'] . '/restore', [])->status());

            // Bob cannot edit, delete, or restore Alice's task, nor move his task into Alice's list
            $this->assertSame(404, $this->authedCall($router, $bob, 'PATCH', '/api/tasks/' . $aliceTask['id'], ['title' => 'Hacked'])->status());
            $this->assertSame(404, $this->authedCall($router, $bob, 'DELETE', '/api/tasks/' . $aliceTask['id'])->status());
            $this->assertSame(404, $this->authedCall($router, $bob, 'POST', '/api/tasks/' . $aliceTask['id'] . '/restore', [])->status());
            $this->assertSame(404, $this->authedCall($router, $bob, 'PATCH', '/api/tasks/' . $bobTask['id'], ['list_id' => $aliceList['id']])->status());

            // Bob's export contains zero Alice data
            $bobExport = $this->authedCall($router, $bob, 'GET', '/api/export')->body();
            $this->assertContains('Bobova úloha', $bobExport);
            $this->assertNotContains('Alicina úloha', $bobExport);
            $this->assertNotContains('Alicin tajný zoznam', $bobExport);
        });
    }

    public function testLimitsValidationAndAutomaticRenumberingInDatabase(): void
    {
        $this->withFreshSchema(function (Db $db, AuthService $auth, Router $router): void {
            $user = $this->loginUser($auth, 'limits@example.org', 'test-heslo-limity-01');

            // List limit = 2
            $l1 = json_decode($this->authedCall($router, $user, 'POST', '/api/lists', ['name' => 'L1'])->body(), true, 16, JSON_THROW_ON_ERROR)['list'];
            $this->assertSame(201, $this->authedCall($router, $user, 'POST', '/api/lists', ['name' => 'L2'])->status());
            $this->assertSame(409, $this->authedCall($router, $user, 'POST', '/api/lists', ['name' => 'L3'])->status());

            // Task limit = 3 & invalid due_date -> 400
            $this->assertSame(400, $this->authedCall($router, $user, 'POST', '/api/lists/' . $l1['id'] . '/tasks', [
                'title' => 'Zly datum',
                'due_date' => '2026-02-30',
            ])->status());

            $t1 = json_decode($this->authedCall($router, $user, 'POST', '/api/lists/' . $l1['id'] . '/tasks', ['title' => 'T1'])->body(), true, 16, JSON_THROW_ON_ERROR)['task'];
            $t2 = json_decode($this->authedCall($router, $user, 'POST', '/api/lists/' . $l1['id'] . '/tasks', ['title' => 'T2'])->body(), true, 16, JSON_THROW_ON_ERROR)['task'];
            $t3 = json_decode($this->authedCall($router, $user, 'POST', '/api/lists/' . $l1['id'] . '/tasks', ['title' => 'T3'])->body(), true, 16, JSON_THROW_ON_ERROR)['task'];
            $this->assertSame(409, $this->authedCall($router, $user, 'POST', '/api/lists/' . $l1['id'] . '/tasks', ['title' => 'T4'])->status());

            // Force tight gap between t1 and t2, then move t3 before t2 -> triggers DB renumbering to 1000, 2000, 3000
            $db->query('UPDATE tasks SET position = 1.0 WHERE id = :id', [':id' => $t1['id']]);
            $db->query('UPDATE tasks SET position = 1.0000001 WHERE id = :id', [':id' => $t2['id']]);

            $this->assertSame(200, $this->authedCall($router, $user, 'PATCH', '/api/tasks/' . $t3['id'], ['before_id' => $t2['id']])->status());
            $ordered = json_decode($this->authedCall($router, $user, 'GET', '/api/lists/' . $l1['id'] . '/tasks')->body(), true, 16, JSON_THROW_ON_ERROR)['tasks'];
            $this->assertSame([$t1['id'], $t3['id'], $t2['id']], array_column($ordered, 'id'));
            $this->assertSame([1000.0, 2000.0, 3000.0], array_map('floatval', array_column($ordered, 'position')));
        }, [
            'max_lists_per_user' => 2,
            'max_tasks_per_user' => 3,
        ]);
    }
}
