<?php

namespace App\Integrations\ESB\Auth;

/**
 * How the gateway authenticates to one ESB host family (ADR-039).
 *
 * The vendor documents a different credential per host: Core takes the access
 * token of POST /auth/login, the FnB backend a static token from the project
 * PIC, and the POS host Basic auth with a backend username and password.
 */
enum EsbAuthMechanism: string
{
    /**
     * Exchange a username and password for an access token at /auth/login.
     *
     * Only the auth family (config esb.auth.family) may log in: the ESB allows
     * one session per credential (ADR-009), so a second family logging in
     * with the same account would log the first one out.
     */
    case Login = 'login';

    /** `Authorization: Bearer {static token}`. */
    case StaticToken = 'static_token';

    /** `Authorization: Basic base64(username:password)`. */
    case Basic = 'basic';

    /**
     * Use the same connection's auth-family credential. This is what every
     * family did before ADR-039.
     */
    case Inherit = 'inherit';

    /**
     * The mechanisms a family may store.
     *
     * @return list<string>
     */
    public static function valuesFor(bool $authFamily): array
    {
        $cases = $authFamily
            ? [self::Login, self::StaticToken]
            : [self::Inherit, self::StaticToken, self::Basic];

        return array_map(static fn (self $case): string => $case->value, $cases);
    }
}
