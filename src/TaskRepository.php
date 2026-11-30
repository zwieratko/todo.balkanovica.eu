<?php

declare(strict_types=1);

namespace App;

final class TaskRepository
{
    private Db $db;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    /**
     * @return list<array<string, mixed>>|null Null if the list does not exist or belongs to another user.
     */
    public function findAllForList(int $userId, int $listId): ?array
    {
        $ownerCheck = $this->db->query(
            'SELECT id FROM lists WHERE id = :id AND user_id = :uid AND deleted_at IS NULL',
            [':id' => $listId, ':uid' => $userId]
        )->fetchColumn();

        if ($ownerCheck === false) {
            return null;
        }

        $rows = $this->db->query(
            'SELECT t.id, t.list_id, t.title, t.note, t.done, t.done_at, t.due_date, t.position, t.created_at, t.updated_at
             FROM tasks t
             JOIN lists l ON l.id = t.list_id
             WHERE t.list_id = :lid AND l.user_id = :uid AND l.deleted_at IS NULL AND t.deleted_at IS NULL
             ORDER BY t.position ASC, t.id ASC',
            [':lid' => $listId, ':uid' => $userId]
        )->fetchAll();

        return array_map(self::formatRow(...), $rows);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByIdForUser(int $userId, int $taskId, bool $includeDeleted = false): ?array
    {
        $deletedClause = $includeDeleted ? '' : 'AND t.deleted_at IS NULL AND l.deleted_at IS NULL';
        $row = $this->db->query(
            "SELECT t.id, t.list_id, t.title, t.note, t.done, t.done_at, t.due_date, t.position, t.created_at, t.updated_at
             FROM tasks t
             JOIN lists l ON l.id = t.list_id
             WHERE t.id = :id AND l.user_id = :uid {$deletedClause}",
            [':id' => $taskId, ':uid' => $userId]
        )->fetch();

        return is_array($row) ? self::formatRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null Null if list is not found for user.
     */
    public function create(
        int $userId,
        int $listId,
        string $title,
        string $note,
        ?string $dueDate,
        int $maxTasksPerUser
    ): ?array {
        return $this->db->transaction(static function (Db $db) use ($userId, $listId, $title, $note, $dueDate, $maxTasksPerUser): ?array {
            $listExists = $db->query(
                'SELECT id FROM lists WHERE id = :lid AND user_id = :uid AND deleted_at IS NULL',
                [':lid' => $listId, ':uid' => $userId]
            )->fetchColumn();

            if ($listExists === false) {
                return null;
            }

            $totalTasks = (int) $db->query(
                'SELECT COUNT(*)
                 FROM tasks t
                 JOIN lists l ON l.id = t.list_id
                 WHERE l.user_id = :uid AND l.deleted_at IS NULL AND t.deleted_at IS NULL',
                [':uid' => $userId]
            )->fetchColumn();

            if ($totalTasks >= $maxTasksPerUser) {
                throw new HttpException(409, 'task_limit_reached', I18n::t('error.task_limit_reached'));
            }

            $maxPos = $db->query(
                'SELECT MAX(position) FROM tasks WHERE list_id = :lid AND deleted_at IS NULL',
                [':lid' => $listId]
            )->fetchColumn();

            $position = ($maxPos === false || $maxPos === null)
                ? PositionHelper::STEP
                : ((float) $maxPos + PositionHelper::STEP);

            $row = $db->query(
                'INSERT INTO tasks (list_id, title, note, due_date, position)
                 VALUES (:lid, :title, :note, :due_date, :position)
                 RETURNING id, list_id, title, note, done, done_at, due_date, position, created_at, updated_at',
                [
                    ':lid' => $listId,
                    ':title' => $title,
                    ':note' => $note,
                    ':due_date' => $dueDate,
                    ':position' => $position,
                ]
            )->fetch();

            if (!is_array($row)) {
                throw new \RuntimeException('Nepodarilo sa vytvoriť položku.');
            }

            return self::formatRow($row);
        });
    }

    /**
     * @param array{
     *   title?: string,
     *   note?: string,
     *   due_date?: string|null,
     *   has_due_date?: bool,
     *   done?: bool,
     *   list_id?: int,
     *   position?: float,
     *   before_id?: int|null,
     *   after_id?: int|null,
     *   has_reorder?: bool
     * } $changes
     * @return array<string, mixed>|null
     */
    public function update(int $userId, int $taskId, array $changes): ?array
    {
        return $this->db->transaction(function (Db $db) use ($userId, $taskId, $changes): ?array {
            $existing = $db->query(
                'SELECT t.id, t.list_id, t.title, t.note, t.done, t.done_at, t.due_date, t.position
                 FROM tasks t
                 JOIN lists l ON l.id = t.list_id
                 WHERE t.id = :id AND l.user_id = :uid AND l.deleted_at IS NULL AND t.deleted_at IS NULL
                 FOR UPDATE OF t',
                [':id' => $taskId, ':uid' => $userId]
            )->fetch();

            if (!is_array($existing)) {
                return null;
            }

            $targetListId = (int) $existing['list_id'];
            $movedList = false;
            if (array_key_exists('list_id', $changes) && $changes['list_id'] !== $targetListId) {
                $targetCheck = $db->query(
                    'SELECT id FROM lists WHERE id = :lid AND user_id = :uid AND deleted_at IS NULL',
                    [':lid' => $changes['list_id'], ':uid' => $userId]
                )->fetchColumn();

                if ($targetCheck === false) {
                    throw new HttpException(404, 'list_not_found', I18n::t('error.list_not_found'));
                }
                $targetListId = $changes['list_id'];
                $movedList = true;
            }

            $newTitle = array_key_exists('title', $changes) ? $changes['title'] : (string) $existing['title'];
            $newNote = array_key_exists('note', $changes) ? $changes['note'] : (string) $existing['note'];
            $newDueDate = ($changes['has_due_date'] ?? false) === true
                ? ($changes['due_date'] ?? null)
                : ($existing['due_date'] !== null ? (string) $existing['due_date'] : null);

            $wasDone = (bool) $existing['done'];
            $newDone = array_key_exists('done', $changes) ? $changes['done'] : $wasDone;
            $doneAtExpr = 'done_at';
            if ($newDone && !$wasDone) {
                $doneAtExpr = 'now()';
            } elseif (!$newDone && $wasDone) {
                $doneAtExpr = 'NULL';
            }

            $newPosition = (float) $existing['position'];
            if (($changes['has_reorder'] ?? false) === true) {
                $ordered = $this->fetchOrderedPositions($userId, $targetListId);
                $move = PositionHelper::calculateMove(
                    $ordered,
                    $taskId,
                    $changes['before_id'] ?? null,
                    $changes['after_id'] ?? null
                );

                if ($move['needsRenumber']) {
                    $this->renumberTasks($targetListId, $move['newOrder']);
                }
                $newPosition = $move['position'];
            } elseif (array_key_exists('position', $changes)) {
                $newPosition = $changes['position'];
            } elseif ($movedList) {
                $ordered = $this->fetchOrderedPositions($userId, $targetListId);
                $newPosition = PositionHelper::nextPosition($ordered);
            }

            $row = $db->query(
                "UPDATE tasks
                 SET list_id = :lid,
                     title = :title,
                     note = :note,
                     due_date = :due_date,
                     done = :done,
                     done_at = {$doneAtExpr},
                     position = :position,
                     updated_at = now()
                 WHERE id = :id
                 RETURNING id, list_id, title, note, done, done_at, due_date, position, created_at, updated_at",
                [
                    ':lid' => $targetListId,
                    ':title' => $newTitle,
                    ':note' => $newNote,
                    ':due_date' => $newDueDate,
                    ':done' => $newDone ? 'true' : 'false',
                    ':position' => $newPosition,
                    ':id' => $taskId,
                ]
            )->fetch();

            return is_array($row) ? self::formatRow($row) : null;
        });
    }

    public function softDelete(int $userId, int $taskId): bool
    {
        return $this->db->transaction(static function (Db $db) use ($userId, $taskId): bool {
            $row = $db->query(
                'SELECT t.id, t.deleted_at
                 FROM tasks t
                 JOIN lists l ON l.id = t.list_id
                 WHERE t.id = :id AND l.user_id = :uid',
                [':id' => $taskId, ':uid' => $userId]
            )->fetch();

            if (!is_array($row)) {
                return false;
            }

            if ($row['deleted_at'] === null) {
                $db->query(
                    'UPDATE tasks SET deleted_at = now(), updated_at = now() WHERE id = :id',
                    [':id' => $taskId]
                );
            }

            return true;
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function restore(int $userId, int $taskId, int $maxTasksPerUser): ?array
    {
        return $this->db->transaction(function (Db $db) use ($userId, $taskId, $maxTasksPerUser): ?array {
            $row = $db->query(
                'SELECT t.id, t.deleted_at, l.deleted_at AS list_deleted_at
                 FROM tasks t
                 JOIN lists l ON l.id = t.list_id
                 WHERE t.id = :id AND l.user_id = :uid
                 FOR UPDATE OF t',
                [':id' => $taskId, ':uid' => $userId]
            )->fetch();

            if (!is_array($row)) {
                return null;
            }

            if ($row['list_deleted_at'] !== null) {
                throw new HttpException(409, 'parent_list_deleted', I18n::t('error.parent_list_deleted'));
            }

            if ($row['deleted_at'] !== null) {
                $totalTasks = (int) $db->query(
                    'SELECT COUNT(*)
                     FROM tasks t
                     JOIN lists l ON l.id = t.list_id
                     WHERE l.user_id = :uid AND l.deleted_at IS NULL AND t.deleted_at IS NULL',
                    [':uid' => $userId]
                )->fetchColumn();

                if ($totalTasks >= $maxTasksPerUser) {
                    throw new HttpException(409, 'task_limit_reached', I18n::t('error.task_limit_reached'));
                }

                $db->query(
                    'UPDATE tasks SET deleted_at = NULL, updated_at = now() WHERE id = :id',
                    [':id' => $taskId]
                );
            }

            return $this->findByIdForUser($userId, $taskId);
        });
    }

    /**
     * Export all active lists and tasks belonging to the given user.
     *
     * @return array<string, mixed>
     */
    public function exportAllForUser(int $userId, string $username): array
    {
        $listRows = $this->db->query(
            'SELECT id, name, position, created_at, updated_at, deleted_at
             FROM lists
             WHERE user_id = :uid
             ORDER BY position ASC, id ASC',
            [':uid' => $userId]
        )->fetchAll();

        $taskRows = $this->db->query(
            'SELECT t.id, t.list_id, t.title, t.note, t.done, t.done_at, t.due_date, t.position, t.created_at, t.updated_at, t.deleted_at
             FROM tasks t
             JOIN lists l ON l.id = t.list_id
             WHERE l.user_id = :uid
             ORDER BY t.position ASC, t.id ASC',
            [':uid' => $userId]
        )->fetchAll();

        $tasksByList = [];
        $trashedTasks = [];
        foreach ($taskRows as $taskRow) {
            $formatted = self::formatRow($taskRow);
            if ($taskRow['deleted_at'] !== null) {
                $formatted['deleted_at'] = (string) $taskRow['deleted_at'];
                $trashedTasks[] = $formatted;
                continue;
            }
            $tasksByList[(int) $taskRow['list_id']][] = $formatted;
        }

        $activeLists = [];
        $trashedLists = [];
        foreach ($listRows as $listRow) {
            $id = (int) $listRow['id'];
            $entry = [
                'id' => $id,
                'name' => (string) $listRow['name'],
                'position' => (float) $listRow['position'],
                'created_at' => (string) $listRow['created_at'],
                'updated_at' => (string) $listRow['updated_at'],
                'tasks' => $tasksByList[$id] ?? [],
            ];

            if ($listRow['deleted_at'] !== null) {
                $entry['deleted_at'] = (string) $listRow['deleted_at'];
                $trashedLists[] = $entry;
            } else {
                $activeLists[] = $entry;
            }
        }

        return [
            'version' => 1,
            'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'user' => [
                'id' => $userId,
                'username' => $username,
            ],
            'lists' => $activeLists,
            'trash' => [
                'lists' => $trashedLists,
                'tasks' => $trashedTasks,
            ],
        ];
    }

    /**
     * @return list<array{id: int, position: float}>
     */
    private function fetchOrderedPositions(int $userId, int $listId): array
    {
        $rows = $this->db->query(
            'SELECT t.id, t.position
             FROM tasks t
             JOIN lists l ON l.id = t.list_id
             WHERE t.list_id = :lid AND l.user_id = :uid AND l.deleted_at IS NULL AND t.deleted_at IS NULL
             ORDER BY t.position ASC, t.id ASC',
            [':lid' => $listId, ':uid' => $userId]
        )->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'id' => (int) $row['id'],
                'position' => (float) $row['position'],
            ];
        }
        return $result;
    }

    /**
     * @param list<int> $orderedIds
     */
    private function renumberTasks(int $listId, array $orderedIds): void
    {
        foreach ($orderedIds as $idx => $id) {
            $this->db->query(
                'UPDATE tasks SET position = :position WHERE id = :id AND list_id = :lid',
                [
                    ':position' => PositionHelper::STEP * ($idx + 1),
                    ':id' => $id,
                    ':lid' => $listId,
                ]
            );
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function formatRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'list_id' => (int) $row['list_id'],
            'title' => (string) $row['title'],
            'note' => (string) $row['note'],
            'done' => (bool) $row['done'],
            'done_at' => $row['done_at'] !== null ? (string) $row['done_at'] : null,
            'due_date' => $row['due_date'] !== null ? (string) $row['due_date'] : null,
            'position' => (float) $row['position'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }
}
