<?php

declare(strict_types=1);

namespace App;

final class ListRepository
{
    private Db $db;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findAllForUser(int $userId): array
    {
        $stmt = $this->db->query(
            'SELECT
                l.id,
                l.name,
                l.position,
                l.created_at,
                l.updated_at,
                COUNT(t.id) FILTER (WHERE t.deleted_at IS NULL AND t.done = false) AS open_count,
                COUNT(t.id) FILTER (WHERE t.deleted_at IS NULL AND t.done = true) AS done_count
             FROM lists l
             LEFT JOIN tasks t ON t.list_id = l.id
             WHERE l.user_id = :uid AND l.deleted_at IS NULL
             GROUP BY l.id
             ORDER BY l.position ASC, l.id ASC',
            [':uid' => $userId]
        );

        $rows = $stmt->fetchAll();
        return array_map(self::formatRow(...), $rows);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByIdForUser(int $userId, int $listId, bool $includeDeleted = false): ?array
    {
        $deletedClause = $includeDeleted ? '' : 'AND l.deleted_at IS NULL';
        $stmt = $this->db->query(
            "SELECT
                l.id,
                l.name,
                l.position,
                l.created_at,
                l.updated_at,
                l.deleted_at,
                COUNT(t.id) FILTER (WHERE t.deleted_at IS NULL AND t.done = false) AS open_count,
                COUNT(t.id) FILTER (WHERE t.deleted_at IS NULL AND t.done = true) AS done_count
             FROM lists l
             LEFT JOIN tasks t ON t.list_id = l.id
             WHERE l.id = :id AND l.user_id = :uid {$deletedClause}
             GROUP BY l.id",
            [':id' => $listId, ':uid' => $userId]
        );

        $row = $stmt->fetch();
        return is_array($row) ? self::formatRow($row) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function create(int $userId, string $name, int $maxLists): array
    {
        return $this->db->transaction(function (Db $db) use ($userId, $name, $maxLists): array {
            $count = (int) $db->query(
                'SELECT COUNT(*) FROM lists WHERE user_id = :uid AND deleted_at IS NULL',
                [':uid' => $userId]
            )->fetchColumn();

            if ($count >= $maxLists) {
                throw new HttpException(409, 'list_limit_reached', I18n::t('error.list_limit_reached'));
            }

            $maxPos = $db->query(
                'SELECT MAX(position) FROM lists WHERE user_id = :uid AND deleted_at IS NULL',
                [':uid' => $userId]
            )->fetchColumn();

            $position = ($maxPos === false || $maxPos === null)
                ? PositionHelper::STEP
                : ((float) $maxPos + PositionHelper::STEP);

            $stmt = $db->query(
                'INSERT INTO lists (user_id, name, position)
                 VALUES (:uid, :name, :position)
                 RETURNING id, name, position, created_at, updated_at',
                [
                    ':uid' => $userId,
                    ':name' => $name,
                    ':position' => $position,
                ]
            );

            $row = $stmt->fetch();
            if (!is_array($row)) {
                throw new \RuntimeException('Nepodarilo sa vytvoriť zoznam.');
            }
            $row['open_count'] = 0;
            $row['done_count'] = 0;

            return self::formatRow($row);
        });
    }

    /**
     * @param array{name?: string, position?: float, before_id?: int|null, after_id?: int|null, has_reorder?: bool} $changes
     * @return array<string, mixed>|null
     */
    public function update(int $userId, int $listId, array $changes): ?array
    {
        return $this->db->transaction(function (Db $db) use ($userId, $listId, $changes): ?array {
            $existing = $db->query(
                'SELECT id, name, position FROM lists WHERE id = :id AND user_id = :uid AND deleted_at IS NULL FOR UPDATE',
                [':id' => $listId, ':uid' => $userId]
            )->fetch();

            if (!is_array($existing)) {
                return null;
            }

            $newName = array_key_exists('name', $changes) ? $changes['name'] : (string) $existing['name'];
            $newPosition = (float) $existing['position'];

            if (($changes['has_reorder'] ?? false) === true) {
                $ordered = $this->fetchOrderedPositions($userId);
                $move = PositionHelper::calculateMove(
                    $ordered,
                    $listId,
                    $changes['before_id'] ?? null,
                    $changes['after_id'] ?? null
                );

                if ($move['needsRenumber']) {
                    $this->renumberLists($userId, $move['newOrder']);
                    $newPosition = $move['position'];
                } else {
                    $newPosition = $move['position'];
                }
            } elseif (array_key_exists('position', $changes)) {
                $newPosition = $changes['position'];
            }

            $db->query(
                'UPDATE lists
                 SET name = :name, position = :position, updated_at = now()
                 WHERE id = :id AND user_id = :uid AND deleted_at IS NULL',
                [
                    ':name' => $newName,
                    ':position' => $newPosition,
                    ':id' => $listId,
                    ':uid' => $userId,
                ]
            );

            return $this->findByIdForUser($userId, $listId);
        });
    }

    public function softDelete(int $userId, int $listId): bool
    {
        return $this->db->transaction(static function (Db $db) use ($userId, $listId): bool {
            $row = $db->query(
                'SELECT id, deleted_at FROM lists WHERE id = :id AND user_id = :uid',
                [':id' => $listId, ':uid' => $userId]
            )->fetch();

            if (!is_array($row)) {
                return false;
            }

            if ($row['deleted_at'] === null) {
                $db->query(
                    'UPDATE lists SET deleted_at = now(), updated_at = now() WHERE id = :id AND user_id = :uid',
                    [':id' => $listId, ':uid' => $userId]
                );
            }

            return true;
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function restore(int $userId, int $listId, int $maxLists): ?array
    {
        return $this->db->transaction(function (Db $db) use ($userId, $listId, $maxLists): ?array {
            $row = $db->query(
                'SELECT id, deleted_at FROM lists WHERE id = :id AND user_id = :uid FOR UPDATE',
                [':id' => $listId, ':uid' => $userId]
            )->fetch();

            if (!is_array($row)) {
                return null;
            }

            if ($row['deleted_at'] !== null) {
                $count = (int) $db->query(
                    'SELECT COUNT(*) FROM lists WHERE user_id = :uid AND deleted_at IS NULL',
                    [':uid' => $userId]
                )->fetchColumn();

                if ($count >= $maxLists) {
                    throw new HttpException(409, 'list_limit_reached', I18n::t('error.list_limit_reached'));
                }

                $db->query(
                    'UPDATE lists SET deleted_at = NULL, updated_at = now() WHERE id = :id AND user_id = :uid',
                    [':id' => $listId, ':uid' => $userId]
                );
            }

            return $this->findByIdForUser($userId, $listId);
        });
    }

    /**
     * @return list<array{id: int, position: float}>
     */
    private function fetchOrderedPositions(int $userId): array
    {
        $rows = $this->db->query(
            'SELECT id, position FROM lists WHERE user_id = :uid AND deleted_at IS NULL ORDER BY position ASC, id ASC',
            [':uid' => $userId]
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
    private function renumberLists(int $userId, array $orderedIds): void
    {
        foreach ($orderedIds as $idx => $id) {
            $this->db->query(
                'UPDATE lists SET position = :position WHERE id = :id AND user_id = :uid',
                [
                    ':position' => PositionHelper::STEP * ($idx + 1),
                    ':id' => $id,
                    ':uid' => $userId,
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
            'name' => (string) $row['name'],
            'position' => (float) $row['position'],
            'open_count' => (int) ($row['open_count'] ?? 0),
            'done_count' => (int) ($row['done_count'] ?? 0),
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }
}
