<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * UPGRADE 2/2 - create `lis_result_tests`: the INDIVIDUAL test values of
 * every analyzer payload (one row per component per target), exactly the
 * data the user asked to store "machine_id, test_id, component_id
 * individually".
 *
 *   lis_results      = one row per payload (the ledger / audit layer)
 *   lis_result_tests = one row per test value (the queryable layer)
 *
 * Down migration drops the table only when it is empty (never destroys
 * result data).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lis_result_tests')) {
            return; // idempotent re-run
        }

        Schema::create('lis_result_tests', function (Blueprint $t) {
            $t->uuid('id')->primary()->default(DB::raw('UUID_v7()'));
            $t->uuid('tenant_id')->nullable();
            $t->uuid('lis_result_id')->nullable()->index();   // ledger parent
            $t->uuid('worklist_id')->nullable()->index();     // matched order (NULL = parked)
            $t->string('machine_id', 64)->index();
            $t->string('device_model', 100)->nullable();
            $t->string('barcode', 100)->index();
            $t->string('test_code', 50)->nullable();              // analyzer-side code
            $t->uuid('test_id')->nullable()->index();         // Laravel test
            $t->uuid('component_id')->nullable()->index();    // Laravel test component
            $t->string('name', 255)->nullable();                  // display name
            $t->text('value')->nullable();                        // value AS SENT (string, never invented)
            $t->decimal('value_numeric', 20, 6)->nullable();      // parsed value when numeric
            $t->string('unit', 100)->nullable();
            $t->string('flag', 20)->nullable();                   // H / HH / L / LL ...
            $t->string('status', 20)->nullable();                 // analyzer status letter (N/A/...)
            $t->boolean('numeric')->default(true);                // false => value is a raw string
            $t->string('loinc', 50)->nullable();                  // audit field, rides every row
            $t->dateTime('completed_at')->nullable();             // analyzer run timestamp
            $t->timestamps();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('lis_result_tests')
            && DB::table('lis_result_tests')->count() === 0) {
            Schema::dropIfExists('lis_result_tests');
        }
    }
};
