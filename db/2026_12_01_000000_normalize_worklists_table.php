<?php

// database/migrations/2026_12_01_000000_normalize_worklists_table.php
//
// Normalize worklists (2026-12-01)
//
// - KEEPS : suffix, tube_type, timing — ALL THREE are NEEDED
//           (tube identity + Mirth OML payload). Nothing is dropped.
// - ADDS  : device_model (denormalized analyzer model), locked_by, locked_at,
//           last_synced_at
// - id    : uuid with uuid_v7() default; every column re-commented + re-ordered
// - IDX   : wl_machine_queue, wl_barcode (barcode + suffix), wl_receipt_bc,
//           wl_tenant_status

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('worklists', function (Blueprint $t) {
            $t->string('device_model', 100)->nullable();
            $t->string('locked_by', 100)->nullable();
            $t->timestamp('locked_at')->nullable();
            $t->timestamp('last_synced_at')->nullable();
        });

        Schema::table('worklists', function (Blueprint $t) {
            $t->uuid('id')->default(DB::raw('uuid_v7()'))->comment('Row id')->first()->change();
            $t->uuid('tenant_id')->comment('Tenant scope')->after('id')->change();
            $t->string('device_model', 100)->nullable()->comment('Analyzer model')->after('tenant_id')->change();
            $t->uuid('machine_id')->comment('Machine FK')->after('device_model')->change();
            $t->uuid('machine_mapping_id')->nullable()->comment('Test-machine mapping FK')->after('machine_id')->change();
            $t->string('barcode', 191)->nullable()->comment('Sample/tube barcode')->after('machine_mapping_id')->change();
            $t->string('receipt_barcode', 191)->nullable()->comment('Receipt barcode')->after('barcode')->change();
            $t->string('suffix', 50)->nullable()->comment('Barcode suffix / variant')->after('receipt_barcode')->change();
            $t->uuid('lab_receipt_id')->comment('Lab receipt FK')->after('suffix')->change();
            $t->uuid('lab_test_id')->comment('Lab test FK')->after('lab_receipt_id')->change();
            $t->uuid('test_sample_id')->nullable()->comment('Test sample FK')->after('lab_test_id')->change();
            $t->uuid('test_sample_item_id')->nullable()->comment('Test sample item FK')->after('test_sample_id')->change();
            $t->uuid('test_id')->comment('Test master FK')->after('test_sample_item_id')->change();
            $t->uuid('patient_id')->nullable()->comment('Patient FK')->after('test_id')->change();
            $t->string('patient_name', 255)->comment('Patient name')->after('patient_id')->change();
            $t->integer('patient_age')->nullable()->comment('Age')->after('patient_name')->change();
            $t->string('patient_gender', 20)->comment('Gender')->after('patient_age')->change();
            $t->string('test_code', 100)->comment('Analyzer test code')->after('patient_gender')->change();
            $t->string('test_name', 255)->comment('Test name')->after('test_code')->change();
            $t->string('sample_type', 100)->default('Serum')->comment('Specimen type')->after('test_name')->change();
            $t->string('tube_type', 100)->nullable()->comment('Tube type')->after('sample_type')->change();
            $t->string('timing', 20)->nullable()->comment('Collection timing')->after('tube_type')->change();
            $t->string('priority', 20)->default('routine')->comment('routine|stat')->after('timing')->change();
            $t->string('status', 20)->default('pending')->comment('Worklist status')->after('priority')->change();
            $t->string('cancelled_reason', 255)->nullable()->comment('Cancel reason')->after('status')->change();
            $t->timestamp('collection_date')->nullable()->comment('Sample collection time')->after('cancelled_reason')->change();
            $t->uuid('latest_result_id')->nullable()->comment('Latest result FK')->after('collection_date')->change();
            $t->integer('result_count')->default(0)->comment('Results received')->after('latest_result_id')->change();
            $t->string('source', 20)->default('fanout')->comment('fanout|manual|mirth|recheck')->after('result_count')->change();
            $t->string('locked_by', 100)->nullable()->comment('Lock owner (channel/worker)')->after('source')->change();
            $t->timestamp('locked_at')->nullable()->comment('Lock time')->after('locked_by')->change();
            $t->timestamp('started_at')->nullable()->comment('Processing start')->after('locked_at')->change();
            $t->timestamp('completed_at')->nullable()->comment('Result complete')->after('started_at')->change();
            $t->timestamp('pushed_at')->nullable()->comment('Pushed to analyzer')->after('completed_at')->change();
            $t->timestamp('last_synced_at')->nullable()->comment('Last LIS sync')->after('pushed_at')->change();
            $t->timestamp('created_at')->nullable()->after('last_synced_at')->change();
            $t->timestamp('updated_at')->nullable()->after('created_at')->change();
        });

        $want = [
            'wl_machine_queue' => ['machine_id', 'status', 'priority', 'created_at'],
            'wl_barcode' => ['barcode', 'suffix'],
            'wl_receipt_bc' => ['receipt_barcode'],
            'wl_tenant_status' => ['tenant_id', 'status'],
        ];
        Schema::table('worklists', function (Blueprint $t) use ($want) {
            foreach ($want as $name => $cols) {
                if (! Schema::hasIndex('worklists', $name)) {
                    $t->index($cols, $name);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('worklists', function (Blueprint $t) {
            $t->dropIndex('wl_machine_queue');
            $t->dropIndex('wl_barcode');
            $t->dropIndex('wl_receipt_bc');
            $t->dropIndex('wl_tenant_status');
            $t->dropColumn(['device_model', 'locked_by', 'locked_at', 'last_synced_at']);
            $t->char('machine_mapping_id', 36)->nullable()->change();
            $t->char('latest_result_id', 36)->nullable()->change();
        });
    }
};
