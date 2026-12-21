<?php

namespace Tests\Unit\Integrations\ESB;

use App\Integrations\ESB\Auth\EsbAuthMechanism;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The ESB auth mechanisms a family can use (ADR-039).
 */
class EsbAuthMechanismTest extends TestCase
{
    #[Test]
    public function it_keeps_the_stored_values_of_the_two_existing_mechanisms(): void
    {
        // Rows written before ADR-039 hold these strings; they must still parse.
        $this->assertSame(EsbAuthMechanism::Login, EsbAuthMechanism::tryFrom('login'));
        $this->assertSame(EsbAuthMechanism::StaticToken, EsbAuthMechanism::tryFrom('static_token'));
    }

    #[Test]
    public function it_adds_basic_and_inherit(): void
    {
        $this->assertSame(EsbAuthMechanism::Basic, EsbAuthMechanism::tryFrom('basic'));
        $this->assertSame(EsbAuthMechanism::Inherit, EsbAuthMechanism::tryFrom('inherit'));
        $this->assertNull(EsbAuthMechanism::tryFrom('oauth'));
    }

    #[Test]
    public function only_the_auth_family_may_log_in_and_only_other_families_may_inherit(): void
    {
        $this->assertSame(
            ['login', 'static_token'],
            EsbAuthMechanism::valuesFor(authFamily: true),
        );
        $this->assertSame(
            ['inherit', 'static_token', 'basic'],
            EsbAuthMechanism::valuesFor(authFamily: false),
        );
    }
}
