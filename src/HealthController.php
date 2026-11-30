<?php

declare(strict_types=1);

namespace App;

final class HealthController
{
    private Db $db;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    /**
     * Health check endpoint (/healthz).
     * Returns only ok/error without exposing versions or environment details.
     */
    public function check(): Response
    {
        if ($this->db->ping()) {
            return Response::json(['status' => 'ok'], 200);
        }

        return Response::error(
            'service_unavailable',
            I18n::t('error.service_unavailable'),
            503
        );
    }
}
