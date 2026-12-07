<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * UPGRADE 1/2 - turn the server-side `lis_results` table into the
 * payload LEDGER of the v12 sync architecture.
 *
 * Old model (legacyResult / receiveResults): one row per single test
 * value.  New model: one row per analyzer PAYLOAD (mirrors the lis_cache
 * lis_results ledger), while the individual test values move to the NEW
 * `lis_result_tests` table (migration 2/2).
 *
 * Every column is added only when missing, so this migration is safe to
 * run on a table that already carries some of the ledger columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lis_results')) {
            // Fresh install: create the full ledger table.
            Schema::create('lis_results', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('tenant_id')->nullable();
                $t->uuid('worklist_id')->nullable()->index();
                $t->string('machine_id', 64)->index();
                $t->string('device_model', 100)->nullable();
                $t->string('barcode', 100)->index();
                $t->string('test_code', 50)->nullable();
                $t->string('run_id', 64)->nullable();
                $t->longText('result_data')->nullable();     // payload JSON (verbatim from cache)
                $t->longText('raw_message')->nullable();     // optional wire truth
                $t->string('message_hash', 64)->nullable()->index();
                $t->string('status', 20)->default('completed');
                $t->integer('retry_count')->default(0);
                $t->integer('max_retries')->default(5);
                $t->dateTime('received_at')->nullable();
                $t->dateTime('processed_at')->nullable();
                $t->timestamps();
            });
            Schema::table('lis_results', function (Blueprint $t) {
                $t->unique('run_id', 'uq_lisres_run');
            });
        } else {
            // Existing table: add only what is missing.
            Schema::table('lis_results', function (Blueprint $t) {
                if (! Schema::hasColumn('lis_results', 'device_model')) {
                    $t->string('device_model', 100)->nullable()->after('machine_id');
                }
                if (! Schema::hasColumn('lis_results', 'test_code')) {
                    $t->string('test_code', 50)->nullable()->after('barcode');
                }
                if (! Schema::hasColumn('lis_results', 'run_id')) {
                    $t->string('run_id', 64)->nullable()->after('test_code');
                }
                if (! Schema::hasColumn('lis_results', 'result_data')) {
                    $t->longText('result_data')->nullable()->after('run_id');
                }
                if (! Schema::hasColumn('lis_results', 'raw_message')) {
                    $t->longText('raw_message')->nullable()->after('result_data');
                }
                if (! Schema::hasColumn('lis_results', 'message_hash')) {
                    $t->string('message_hash', 64)->nullable()->after('raw_message');
                }
                if (! Schema::hasColumn('lis_results', 'status')) {
                    $t->string('status', 20)->default('completed')->after('message_hash');
                }
                if (! Schema::hasColumn('lis_results', 'received_at')) {
                    $t->dateTime('received_at')->nullable()->after('status');
                }
                if (! Schema::hasColumn('lis_results', 'processed_at')) {
                    $t->dateTime('processed_at')->nullable()->after('received_at');
                }
            });

            // unique index on run_id = the idempotency guarantee; build it
            // only when it does not exist yet (and duplicates were cleaned).
            $hasRunIdx = collect(DB::select('SHOW INDEX FROM lis_results'))
                ->pluck('Key_name')->contains('uq_lisres_run');
            if (! $hasRunIdx && Schema::hasColumn('lis_results', 'run_id')) {
                Schema::table('lis_results', function (Blueprint $t) {
                    $t->unique('run_id', 'uq_lisres_run');
                });
            }
        }
    }

    public function down(): void
    {
        // Kit v2.0 (audit F22): down() now really rolls back.
        //
        // Fresh-install case: this migration CREATED lis_results - drop it.
        // Existing-table case: drop only the columns this migration adds
        // when they exist. WARNING: result_data / raw_message / run_id
        // carry ledger data - take a backup before rolling back
        // (the columns are what makes replays idempotent).
        if (! Schema::hasTable('lis_results')) {
            return;
        }

        // Heuristic: a table WITHOUT machine_id was created by this
        // migration (fresh install) - drop the whole table.
        if (! Schema::hasColumn('lis_results', 'machine_id')) {
            Schema::dropIfExists('lis_results');

            return;
        }

        // drop the unique index BEFORE its column (MySQL requirement)
        $hasRunIdx = collect(DB::select('SHOW INDEX FROM lis_results'))
            ->pluck('Key_name')->contains('uq_lisres_run');
        if ($hasRunIdx) {
            Schema::table('lis_results', function (Blueprint $t) {
                $t->dropUnique('uq_lisres_run');
            });
        }

        Schema::table('lis_results', function (Blueprint $t) {
            foreach (['processed_at', 'received_at', 'status', 'message_hash',
                'raw_message', 'result_data', 'run_id', 'test_code',
                'device_model'] as $col) {
                if (Schema::hasColumn('lis_results', $col)) {
                    $t->dropColumn($col);
                }
            }
        });
    }
};
