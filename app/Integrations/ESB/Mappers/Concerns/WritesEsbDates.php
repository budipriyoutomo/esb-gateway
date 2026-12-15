<?php

namespace App\Integrations\ESB\Mappers\Concerns;

/**
 * Dates in ESB Core request bodies. The OpenAPI spec documents every date as a
 * YYYY-MM-DD string, but some fields bind to a Go time.Time, which only
 * decodes RFC3339; a bare date there is refused as EC03100003 "invalid JSON
 * syntax please check your payload" with no field named.
 *
 * Confirmed for POST /pricelist's expireDate from the ESB Core web app's own
 * request (2026-12-15): {"priceDate":"2026-12-15","expireDate":"2026-12-15T00:00:00Z",…}.
 */
trait WritesEsbDates
{
    /**
     * A YYYY-MM-DD date as midnight UTC in RFC3339; anything else unchanged.
     */
    private function rfc3339Date(string $date): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date.'T00:00:00Z' : $date;
    }
}
