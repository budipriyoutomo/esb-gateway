<?php

/**
 * ERP ESB integration configuration.
 *
 * Base URLs are modelled as named families rather than a single ESB_BASE_URL,
 * because the vendor declares a different host per endpoint group and the same
 * logical environment maps to different hosts per family (ADR-010). See
 * docs/05-api-integration.md for where each value comes from, and
 * docs/esb/*-endpoints.md for which family an endpoint group belongs to.
 *
 * This is the only place that reads ESB environment variables.
 */
return [

    /*
    |---------------------------------------------------------------------
    | Environment
    |---------------------------------------------------------------------
    |
    | Which ESB environment this installation talks to: production, staging,
    | or staging_int. Which one this project is entitled to is still TBD with
    | the ESB team.
    |
    */

    'environment' => env('ESB_ENV', 'staging_int'),

    /*
    |---------------------------------------------------------------------
    | Authentication
    |---------------------------------------------------------------------
    |
    | "static_token" sends a long-lived API key as a bearer token. "login"
    | exchanges a username and password for an access token.
    |
    | The ESB permits only one active session per credential, so the login flow
    | needs a shared, locked token cache to stop concurrent logins invalidating
    | each other (ADR-009). The vendor documents that every Core endpoint takes
    | a Login API token, and a static token was refused on staging, so "login"
    | is the expected choice here (ADR-039).
    |
    */

    'auth' => [
        'mechanism' => env('ESB_AUTH_MECHANISM', 'static_token'),
        'static_token' => env('ESB_STATIC_TOKEN'),
        'username' => env('ESB_USERNAME'),
        'password' => env('ESB_PASSWORD'),

        // Where the login flow authenticates. The vendor documents the auth
        // endpoints under the Core base URLs for both ESB Core and ESB OMS.
        // The settings above are this family's credential.
        'family' => 'core',

        // Every other family's own credential (ADR-039), for the default
        // connection only; a row on the ESB connections screen outranks it,
        // field by field. An empty mechanism means "inherit": the family is
        // sent the credential above, as before ADR-039. The vendor documents a
        // static token from the project PIC for fnb_backend and Basic auth
        // (backend username and password) for pos. "login" is refused here:
        // one session per credential (ADR-009).
        'families' => [
            'fnb_backend' => [
                'mechanism' => env('ESB_AUTH_FNB_BACKEND_MECHANISM'),
                'static_token' => env('ESB_AUTH_FNB_BACKEND_STATIC_TOKEN'),
                'username' => env('ESB_AUTH_FNB_BACKEND_USERNAME'),
                'password' => env('ESB_AUTH_FNB_BACKEND_PASSWORD'),
            ],
            'pos' => [
                'mechanism' => env('ESB_AUTH_POS_MECHANISM'),
                'static_token' => env('ESB_AUTH_POS_STATIC_TOKEN'),
                'username' => env('ESB_AUTH_POS_USERNAME'),
                'password' => env('ESB_AUTH_POS_PASSWORD'),
            ],
            'voucher' => [
                'mechanism' => env('ESB_AUTH_VOUCHER_MECHANISM'),
                'static_token' => env('ESB_AUTH_VOUCHER_STATIC_TOKEN'),
                'username' => env('ESB_AUTH_VOUCHER_USERNAME'),
                'password' => env('ESB_AUTH_VOUCHER_PASSWORD'),
            ],
        ],
    ],

    /*
    |---------------------------------------------------------------------
    | Timeouts
    |---------------------------------------------------------------------
    |
    | Seconds. The vendor documents no server-side timeout budget, so these are
    | our own limits and are marked TBD in docs/05-api-integration.md.
    |
    */

    'timeouts' => [
        'connect' => (int) env('ESB_CONNECT_TIMEOUT', 5),
        'request' => (int) env('ESB_TIMEOUT', 30),
    ],

    /*
    |---------------------------------------------------------------------
    | Retry
    |---------------------------------------------------------------------
    |
    | Reads are retried with exponential backoff from this base delay. Writes
    | are never retried automatically: no idempotency key is documented, so a
    | repeated write can create a duplicate ERP document.
    |
    */

    'retry' => [
        'base_delay_ms' => (int) env('ESB_RETRY_BASE_DELAY_MS', 200),
    ],

    /*
    |---------------------------------------------------------------------
    | Base URLs
    |---------------------------------------------------------------------
    |
    | Transcribed from the vendor documentation. A null entry means the vendor
    | documents no host for that combination; resolving it throws rather than
    | falling back, so an unconfirmed value cannot quietly send staging traffic
    | at production ERP data.
    |
    */

    'families' => [

        'core' => [
            'production' => 'https://services.esb.co.id/core',
            'staging' => 'https://stg7.esb.co.id/core-stg',
            'staging_int' => 'https://stg7.esb.co.id/core-int',
        ],

        'voucher' => [
            'production' => 'https://services.esb.co.id/voucher',
            'staging' => 'https://stg7.esb.co.id/voucher-service-stg',
            'staging_int' => 'https://stg7.esb.co.id/voucher-service',
        ],

        'fnb_backend' => [
            'production' => 'https://core-api.esb.co.id',
            'staging' => 'https://stg7.esb.co.id/api-fnb-backend/web',
            'staging_int' => 'https://stg7.esb.co.id/api-fnb-backend-int/web',
        ],

        'pos' => [
            'production' => 'https://esbcore.co.id',
            'staging' => 'https://int-erp.esb.co.id',
            // TBD -- the vendor documents no staging-int host for this family.
            'staging_int' => null,
        ],

    ],

    /*
    |---------------------------------------------------------------------
    | Base URL overrides
    |---------------------------------------------------------------------
    |
    | Point a single family somewhere else without changing the table above.
    | Takes precedence over the environment lookup.
    |
    */

    /*
    |---------------------------------------------------------------------
    | Retention
    |---------------------------------------------------------------------
    |
    | Days to keep integration_logs rows. Pruned by
    | `php artisan integration-logs:prune`, scheduled daily.
    |
    | Zero disables pruning: a misconfigured or unset retention must not be
    | read as "delete everything". The actual period is still an open business
    | decision (TBD in docs/11-logging-monitoring.md); 90 days is a starting
    | point, not a decision.
    |
    | Audit logs are deliberately not covered here. They are immutable by
    | design (ADR-012) and their retention is a compliance question rather than
    | a volume one.
    |
    */

    'retention' => [
        'integration_logs_days' => (int) env('ESB_INTEGRATION_LOG_RETENTION_DAYS', 90),
    ],

    /*
    |--------------------------------------------------------------------------
    | Validation refusal payloads
    |--------------------------------------------------------------------------
    |
    | When the ESB refuses a call as invalid (EC03100003 and the like) it
    | often names no field, so the only way to see why is the request that was
    | sent and the body that came back. With this on, EsbClient writes both to
    | the application log (never to integration_logs), under the call's
    | correlation ID: secrets redacted, file contents left out, each body cut
    | at 16 KiB. Turn it off where business data must not reach the log file.
    |
    */

    'logging' => [
        'validation_payloads' => (bool) env('ESB_LOG_VALIDATION_PAYLOADS', true),
    ],

    /*
    |---------------------------------------------------------------------
    | Rate limit
    |---------------------------------------------------------------------
    |
    | Per-user requests per minute on routes that reach the ESB.
    |
    | This is our own limit, not the vendor's: the ESB's rate limits are
    | undocumented (TBD in docs/05-api-integration.md), so the gateway must not
    | let its own users discover them the hard way. Revisit once the ESB team
    | confirms their actual throttling.
    |
    */

    'rate_limit' => [
        'per_minute' => (int) env('ESB_RATE_LIMIT_PER_MINUTE', 60),
    ],

    /*
    |---------------------------------------------------------------------
    | Connectivity probes
    |---------------------------------------------------------------------
    |
    | The vendor documents no health endpoint. Rather than invent one, each
    | family names a documented, read-only, cheap GET that stands in for a
    | health check. A null entry means no known-safe probe exists for that
    | family; the connections screen says so rather than showing a fake green
    | light.
    |
    | A probe that fails with an authorization error means the gateway's ESB
    | credential lacks that specific privilege -- the host is still reachable.
    |
    */

    'probes' => [
        'core' => ['path' => '/product/list', 'query' => ['limit' => 1]],
        // OMS Master Menu Category: already read by the menu-category lookup,
        // so the gateway credential is known to hold the privilege. It takes
        // no limit; page 1 is the smallest read it offers.
        'fnb_backend' => ['path' => '/corev1/master/get-menu-category', 'query' => ['page' => 1]],
        // No documented operations on this host since 2026-09-30.
        'voucher' => null,
        // Only POST reads are documented here, and a probe is a GET. TBD with
        // the ESB team.
        'pos' => null,
    ],

    'overrides' => [
        'core' => env('ESB_BASE_URL_CORE'),
        'voucher' => env('ESB_BASE_URL_VOUCHER'),
        'fnb_backend' => env('ESB_BASE_URL_FNB_BACKEND'),
        'pos' => env('ESB_BASE_URL_POS'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Simple manufacturing costing variant ([ESB-056])
    |--------------------------------------------------------------------------
    |
    | The ERP accepts either the standard or the actual-costing create /
    | update of a simple manufacturing entry, depending on the company's
    | "material usage" setting. This is only the form's default: the person
    | can pick the other variant, and the ERP refuses the one it does not
    | allow. "standard" or "actual"; anything else is taken as "standard".
    |
    */

    'simple_manufacturing' => [
        'costing' => env('ESB_SIMPLE_MANUFACTURING_COSTING', 'standard'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Customer contact greetings ([ESB-074])
    |--------------------------------------------------------------------------
    |
    | Every customer contact (PIC) needs a greetingID, and the ERP documents no
    | list of greetings (docs/esb/open-questions.md 2.8). The owner keeps the
    | list here: "id:label" pairs separated by commas, e.g. "1:Bapak,2:Ibu".
    | Only these ids are offered and accepted by the customer form. The
    | master sync copies a contact's greetingID as it is (ADR-036).
    |
    */

    'customer_greetings' => env('ESB_CUSTOMER_GREETINGS', ''),

];
