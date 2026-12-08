<?php

namespace Tests\Feature\Hardening;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Nginx Proxy Manager reads the upstream response headers into a 4k buffer
 * (proxy_buffer_size default). A full page load used to carry a `Link` header
 * naming every Vite chunk the page preloads -- over 3k on /transaction-sync --
 * which with the cookies pushed the headers past that buffer, so NPM answered
 * 502 Bad Gateway while the app logged 200 with a 0-byte body. Inertia visits
 * (JSON, no Blade) were unaffected, which is why clicking through the sidebar
 * worked and typing the URL / refreshing did not.
 *
 * The Blade root template already emits the same <link rel="modulepreload">
 * tags, so the header was redundant.
 */
class NoPreloadLinkHeaderTest extends TestCase
{
    #[Test]
    public function full_page_responses_do_not_carry_a_preload_link_header(): void
    {
        $this->get('/')->assertOk()->assertHeaderMissing('Link');
    }
}
