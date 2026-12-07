<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * UPGRADE 3/3 (kit v2.0, audit F01) - give `worklists` a LEASE.
 *
 * The old pull marked rows `pushed_at = NOW()` the moment they were
 * fetched, BEFORE the lis_cache had saved them: a failed pull lost those
 * orders forever. Since kit v2.0 the pull instead:
 *
 *   1. leases rows   (lease_token + leased_until = now + 5 min);
 *   2. the cache saves them in one transaction;
 *   3. the cache calls POST /api/ack-worklist with the lease_token;
 *   4. ONLY THEN the server stamps pushed_at and clears the lease.
 *
 * If the ack never arrives, the lease expires and the rows are served
 * again - the cache upsert (PK = worklist uuid) is idempotent, so the
 * repeat save is harmless. Nothing can be lost between fetch and save.
 *
 * The columns are additive and nullable: the legacy Laravel pull job and
 * the analyzer channels keep working unchanged during the migration
 * window (they simply ignore the lease columns).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('worklists', function (Blueprint $t) {
            if (! Schema::hasColumn('worklists', 'lease_token')) {
                $t->char('lease_token', 36)->nullable()->index()->after('pushed_at');
            }
            if (! Schema::hasColumn('worklists', 'leased_until')) {
                $t->dateTime('leased_until')->nullable()->after('lease_token');
            }
        });
    }

    public function down(): void
    {
        // Safe rollback: dropping the lease columns returns the flow to
        // the kit-v1.0 behavior (mark pushed_at at fetch). Rows currently
        // leased become immediately re-servable; rows already pushed keep
        // their pushed_at stamp, so nothing is served twice.
        Schema::table('worklists', function (Blueprint $t) {
            if (Schema::hasColumn('worklists', 'leased_until')) {
                $t->dropColumn('leased_until');
            }
            if (Schema::hasColumn('worklists', 'lease_token')) {
                $t->dropColumn('lease_token');
            }
        });
    }
};
