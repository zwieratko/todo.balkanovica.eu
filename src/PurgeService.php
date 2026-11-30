<?php

declare(strict_types=1);

namespace App;

final class PurgeService
{
    private Db $db;
    private int $retentionDays;

    public function __construct(Db $db, int $retentionDays = 30)
    {
        $this->db = $db;
        $this->retentionDays = max(1, $retentionDays);
    }

    /**
     * Permanently purge expired sessions, old login attempts, and soft-deleted lists/tasks past retention.
     *
     * @return array{sessions: int, login_attempts: int, tasks: int, lists: int}
     */
    public function purge(): array
    {
        return $this->db->transaction(function (Db $db): array {
            $sessions = $db->query('DELETE FROM sessions WHERE expires_at <= now()')->rowCount();

            $attempts = $db->query(
                'DELETE FROM login_attempts WHERE attempted_at < now() - make_interval(days => :days)',
                [':days' => $this->retentionDays]
            )->rowCount();

            $tasks = $db->query(
                'DELETE FROM tasks WHERE deleted_at IS NOT NULL AND deleted_at < now() - make_interval(days => :days)',
                [':days' => $this->retentionDays]
            )->rowCount();

            $lists = $db->query(
                'DELETE FROM lists WHERE deleted_at IS NOT NULL AND deleted_at < now() - make_interval(days => :days)',
                [':days' => $this->retentionDays]
            )->rowCount();

            return [
                'sessions' => $sessions,
                'login_attempts' => $attempts,
                'tasks' => $tasks,
                'lists' => $lists,
            ];
        });
    }
}
