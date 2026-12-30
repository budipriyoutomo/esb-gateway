<?php

namespace App\Integrations\ESB\Responses;

use App\Integrations\ESB\ErrorCode;
use Illuminate\Http\Client\Response;

/**
 * The POS host's envelope-less answers (ADR-047), read as an envelope with
 * the HTTP-style codes of the FnB backend so they are classified and logged
 * like any other. Only the documented shapes are read:
 *
 * - success: groups keyed "1", "2"..., each holding a list under one key;
 * - validation: {"errors": {field: [message]}}, whatever the HTTP status;
 * - authentication: HTTP 401, or [{"name": ..., "status": 401}].
 */
final class GroupsResponse
{
    /**
     * Null when the body is none of these: it is then an envelope or malformed.
     */
    public static function tryEnvelope(Response $response, string $groupKey): ?EsbEnvelope
    {
        $body = $response->json();

        if (is_array($body) && isset($body['code'])) {
            return null;
        }

        if ($response->status() === 401 || (is_array($body) && is_array($body[0] ?? null) && (int) ($body[0]['status'] ?? 0) === 401)) {
            return new EsbEnvelope(code: '401', message: 'The POS host refused the credential.');
        }

        if (! is_array($body) || $response->serverError()) {
            return null;
        }

        if (is_array($body['errors'] ?? null) && $body['errors'] !== []) {
            return new EsbEnvelope(code: '400', message: 'The POS host refused the request.', body: ['data' => $body['errors']]);
        }

        if (! $response->successful()) {
            return null;
        }

        foreach ($body as $group) {
            if (! is_array($group) || ! is_array($group[$groupKey] ?? null)) {
                return null;
            }
        }

        return new EsbEnvelope(code: ErrorCode::HTTP_SUCCESS, result: ['data' => array_values($body)]);
    }
}
