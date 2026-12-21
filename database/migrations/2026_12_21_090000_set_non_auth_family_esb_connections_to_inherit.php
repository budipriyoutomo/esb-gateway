<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ESB credentials per host family (ADR-039).
 *
 * Before ADR-039 only the auth family's row ("core") was read for a
 * credential. The auth_mechanism and credentials of every other row were
 * stored but ignored, and those families were sent the Core credential. From
 * now on they are read, so a stale value left in one would change what that
 * family is sent. Setting them to "inherit" keeps exactly the old behavior
 * until an operator gives a family its own credential.
 *
 * The ignored credential is dropped rather than kept: it was never used, and
 * a secret nobody relies on is still a secret to leak.
 */
return new class extends Migration
{
    public function up(): void
    {
        $authFamily = config('esb.auth.family');

        DB::table('esb_connections')
            ->where('family', '!=', is_string($authFamily) && $authFamily !== '' ? $authFamily : 'core')
            ->update(['auth_mechanism' => 'inherit', 'credentials' => null]);
    }

    /**
     * Nothing to undo. Before ADR-039 these values were never read, so any
     * value behaves the same; the dropped credentials cannot be restored.
     */
    public function down(): void {}
};
