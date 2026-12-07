<?php

namespace App\Http\Controllers\Lab\Api;

use App\Http\Controllers\Controller;
use App\Models\LabReceipt;
use App\Models\LabTest;
use App\Models\LegacyResultTemp;
use App\Models\Machine;
use App\Models\TestComponent;
use App\Models\TestReport;
use App\Models\TestSample;
use App\Models\TestSampleItem;
use App\Models\Worklist;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class MirthController extends Controller
{
    /**
     * Handle incoming results from Mirth (Urit BH-5390).
     * Stores raw data in LegacyResultTemp, then processes and inserts into TestReport.
     */
    public function legacyResult(Request $request)
    {
        // 1. Validate input
        $validator = Validator::make($request->all(), [
            'machine_id' => 'required|string',
            'barcode' => 'required|string',
            'api_key' => 'nullable|string',
            'device_model' => 'nullable|string',
            'date' => 'nullable|string',
            'mapping' => 'required|array',
            'results' => 'required|array',
            'results.*.code' => 'required|string',
            'results.*.value' => 'required|string',
            'results.*.unit' => 'nullable|string',
            'results.*.name' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'type' => 'invalid',
                'note' => $validator->messages(),
                'status' => 400,
            ], 200);
        }

        $input = $validator->validated();

        // ============================================
        // FIX: Normalize mapping structure
        // Accepts both nested (from machine_test_mappings.parameters)
        // and flat mapping formats.
        // ============================================
        $rawMapping = $input['mapping'];

        // If nested (has 'mapping' key), extract flat mapping
        if (isset($rawMapping['mapping']) && is_array($rawMapping['mapping'])) {
            $rawMapping = $rawMapping['mapping'];
        }

        // Normalize: string → [string]
        $normalizedMapping = [];
        foreach ($rawMapping as $code => $ids) {
            if (is_array($ids)) {
                $normalizedMapping[$code] = array_values(array_filter($ids));
            } elseif (! empty($ids)) {
                $normalizedMapping[$code] = [$ids];
            }
        }

        // 2. Parse date (expects YYYYMMDDHHMMSS)
        $parsedDate = null;
        if (! empty($input['date']) && is_string($input['date'])) {
            $dateStr = trim($input['date']);
            if (preg_match('/^\d{14}$/', $dateStr)) {
                try {
                    $parsedDate = Carbon::createFromFormat('YmdHis', $dateStr);
                } catch (\Exception $e) {
                    // ignore
                }
            } else {
                try {
                    $parsedDate = new Carbon($dateStr);
                } catch (\Exception $e) {
                    // ignore
                }
            }
        }

        // 3. Store raw data in temp table
        $temp = LegacyResultTemp::create([
            'id' => (string) Str::uuid(),
            'barcode' => $input['barcode'],
            'machine_id' => $input['machine_id'],
            'api_key' => $input['api_key'] ?? null,
            'device_model' => $input['device_model'] ?? null,
            'date' => $parsedDate,
            'mapping' => json_encode($normalizedMapping),
            'results' => json_encode($input['results']),
            'processed' => false,
        ]);

        $errorLog = [];

        // 4. Find LabReceipt via barcode
        $testSample = TestSample::where('barcode', $input['barcode'])->first();

        $labReceipt = $testSample?->labReceipt
            ?? LabReceipt::where('barcode', $input['barcode'])->first();

        if (! $labReceipt) {
            $errorLog[] = "LabReceipt not found for barcode: {$input['barcode']}";
            $temp->update(['processed' => true, 'error_log' => $errorLog]);

            return response()->json([
                'type' => 'fail',
                'note' => 'LabReceipt not found',
                'status' => 404,
            ], 200);
        }

        // 5. Get all test IDs for this receipt
        $labTestIds = $labReceipt->labTest()->pluck('test_id')->toArray();

        // 6. Process each result inside a transaction
        DB::transaction(function () use ($input, $normalizedMapping, $labReceipt, $labTestIds, &$errorLog) {
            foreach ($input['results'] as $result) {
                $code = $result['code'];
                $value = $result['value'];
                $unit = $result['unit'] ?? '';

                $possibleIds = $normalizedMapping[$code] ?? [];
                if (empty($possibleIds)) {
                    $errorLog[] = "No mapping found for code: {$code}";

                    continue;
                }

                // Find component belonging to one of the receipt's tests
                $componentId = null;
                foreach ($possibleIds as $id) {
                    $component = TestComponent::find($id);
                    if ($component && in_array($component->test_id, $labTestIds)) {
                        $componentId = $id;
                        break;
                    }
                }

                if (! $componentId) {
                    $componentId = $possibleIds[0];
                    $errorLog[] = "Using fallback component ID for code {$code}: {$componentId}";
                }

                $component = TestComponent::find($componentId);
                if (! $component) {
                    $errorLog[] = "Component not found for ID: {$componentId} (code: {$code})";

                    continue;
                }

                $labTest = LabTest::where('lab_id', $labReceipt->id)
                    ->where('test_id', $component->test_id)
                    ->first();

                if (! $labTest) {
                    $errorLog[] = "LabTest not found for receipt {$labReceipt->id} and test {$component->test_id} (code: {$code})";

                    continue;
                }

                TestReport::updateOrCreate(
                    [
                        'model_id' => $labTest->id,
                        'model_type' => get_class($labTest),
                        'component_id' => $componentId,
                    ],
                    [
                        'result' => $value,
                        'unit' => $unit,
                        'patient_id' => $labReceipt->patient_id,
                        'test_id' => $component->test_id,
                    ]
                );
            }
        });

        $temp->update([
            'processed' => true,
            'error_log' => $errorLog,
        ]);

        return response()->json([
            'type' => 'success',
            'note' => 'Results processed successfully',
            'status' => 200,
        ], 200);
    }

    // ============================================
    // ENHANCED MIRTH API
    // ============================================

    /**
     * Get pending worklist for a specific machine (Enhanced)
     * GET /api/mirth/worklist
     * Headers: X-Machine-Key: hbh560
     *
     * FIXES:
     * - Removed redundant tube_barcode (barcode IS the tube barcode)
     * - Fixed broken testSample relation
     * - Set pushed_at on fetch (prevents duplicate processing)
     * - Added direction check
     * - Optional ?barcode= filter
     */
    public function getWorklist(Request $request)
    {
        $deviceModel = $request->header('X-Machine-Key');

        if (! $deviceModel) {
            return response()->json(['error' => 'X-Machine-Key header required'], 400);
        }

        $machine = Machine::query()
            ->where('device_model', $deviceModel)
            ->where('is_active', true)
            ->first();

        if (! $machine) {
            return response()->json(['error' => 'Machine not found'], 404);
        }

        // FIX: Direction check
        if (! $machine->canPullWorklist()) {
            Log::warning('Worklist pull rejected — machine cannot pull', [
                'machine_id' => $machine->id,
                'device_model' => $deviceModel,
                'direction' => $machine->direction,
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Machine cannot pull worklists (direction: '.($machine->direction ?? 'unidirectional').')',
            ], 403);
        }

        // Optional barcode filter
        $barcodeFilter = $request->query('barcode') ?? $request->input('barcode');

        $query = Worklist::where('machine_id', $machine->id)
            ->where('status', 'pending')
            ->whereNull('pushed_at')
            ->with(['labReceipt.patient', 'labTest.test'])
            ->orderByRaw("FIELD(priority, 'high', 'routine', 'low')")
            ->orderBy('created_at', 'asc');

        if ($barcodeFilter) {
            $query->where('barcode', $barcodeFilter);
        }

        $worklists = $query->limit(100)->get();

        // FIX: Set pushed_at on fetch (optimistic reservation)
        if ($worklists->isNotEmpty()) {
            Worklist::whereIn('id', $worklists->pluck('id'))
                ->update(['pushed_at' => now()]);
        }

        $machine->update(['last_received_at' => now()]);

        return response()->json([
            'success' => true,
            'machine' => [
                'id' => $machine->id,
                'name' => $machine->display_name,
                'device_model' => $machine->device_model,
                'direction' => $machine->direction,
                'protocol' => $machine->protocol,
            ],
            'total' => $worklists->count(),
            'worklist' => $worklists->map(function ($worklist) {
                return [
                    'worklist_id' => $worklist->id,

                    // barcode IS the tube barcode
                    'barcode' => $worklist->barcode,
                    'receipt_barcode' => $worklist->receipt_barcode,

                    // Tube metadata
                    // REMOVED: 'sample_number' — column dropped; Mirth derives it from tube_sequence
                    'suffix' => $worklist->suffix,   // KEPT (needed)
                    'tube_type' => $worklist->tube_type,
                    'timing' => $worklist->timing,
                    'sample_type' => $worklist->sample_type,

                    // Test metadata
                    'test_code' => $worklist->test_code,
                    'test_name' => $worklist->test_name,

                    // Machine mapping — NEW (was inside parameters JSON)
                    'machine_mapping_id' => $worklist->machine_mapping_id,

                    // Priority & status
                    'priority' => $worklist->priority,
                    'status' => $worklist->status,

                    // Patient
                    'patient_id' => $worklist->patient_id,
                    'patient_name' => $worklist->patient_name,
                    'patient_age' => $worklist->patient_age,
                    'patient_gender' => $worklist->patient_gender,

                    // Dates
                    'collection_date' => $worklist->collection_date?->toISOString(),
                    // REMOVED: 'order_date' and 'parameters' (columns dropped)
                ];
            }),
        ]);
    }

    /**
     * Debug helper — get worklist for first machine (dev only)
     */
    public function getWorklistTest(Request $request)
    {
        $machine = Machine::query()->first();

        if (! $machine) {
            return response()->json(['error' => 'Machine not found'], 404);
        }

        $worklists = Worklist::where('machine_id', $machine->id)
            ->where('status', 'pending')
            ->whereNull('pushed_at')
            ->with(['labReceipt.patient', 'labTest.test'])
            ->orderByRaw("FIELD(priority, 'high', 'routine', 'low')")
            ->orderBy('created_at', 'asc')
            ->limit(100)
            ->get();

        return response()->json([
            'success' => true,
            'machine' => [
                'id' => $machine->id,
                'name' => $machine->display_name,
                'device_model' => $machine->device_model,
            ],
            'total' => $worklists->count(),
            'worklist' => $worklists->map(fn ($w) => [
                'worklist_id' => $w->id,
                'barcode' => $w->barcode,
                'test_code' => $w->test_code,
                'test_name' => $w->test_name,
                'status' => $w->status,
            ]),
        ]);
    }

    /**
     * Receive results with idempotency + direction check
     * POST /api/mirth/results
     */
    /**
     * Receive results with idempotency + direction check
     * POST /api/mirth/results
     */
    public function receiveResults(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'barcode' => 'required|string',
            'test_code' => 'required|string',
            'result_value' => 'required|string',
            'sample_number' => 'nullable|integer',
            'suffix' => 'nullable|string',   // 🟢 NEW: F / R / 2H / PP / C1
            'unit' => 'nullable|string',
            'reference_range' => 'nullable|string',
            'abnormal_flag' => 'nullable|string',
            'raw_message' => 'nullable|string',
            'worklist_id' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()], 400);
        }

        $deviceModel = $request->header('X-Machine-Key');

        if (! $deviceModel) {
            return response()->json(['error' => 'X-Machine-Key header required'], 400);
        }

        $machine = Machine::where('device_model', $deviceModel)
            ->where('is_active', true)
            ->first();

        if (! $machine) {
            return response()->json(['error' => 'Machine not found'], 404);
        }

        // FIX: Only bidirectional machines can submit results
        if (! $machine->canReceiveResults()) {
            Log::warning('Result rejected from non-bidirectional machine', [
                'machine_id' => $machine->id,
                'device_model' => $deviceModel,
                'direction' => $machine->direction,
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Machine cannot submit results (direction: '.($machine->direction ?? 'unidirectional').')',
            ], 403);
        }

        // 🟢 Idempotency hash — now includes suffix so F/R/2H don't collide
        $messageHash = hash('sha256', json_encode([
            'barcode' => $request->barcode,
            'test_code' => $request->test_code,
            'sample_number' => $request->sample_number,
            'suffix' => $request->suffix,
            'date' => date('Y-m-d'),
            'machine_id' => $machine->id,
        ]));

        $existingResult = DB::table('lis_results')
            ->where('message_hash', $messageHash)
            ->first();

        if ($existingResult) {
            Log::info('Duplicate result rejected', [
                'barcode' => $request->barcode,
                'test_code' => $request->test_code,
                'suffix' => $request->suffix,
                'hash' => $messageHash,
            ]);

            return response()->json([
                'success' => true,
                'duplicate' => true,
                'message' => 'Result already processed',
            ]);
        }

        DB::beginTransaction();

        try {
            // ── Find matching worklist ────────────────────────────
            $worklist = null;

            if ($request->worklist_id) {
                $worklist = Worklist::where('id', $request->worklist_id)
                    ->where('machine_id', $machine->id)
                    ->first();
            }

            if (! $worklist) {
                // GLUE-aware lookup: barcode + test_code + machine + suffix
                // REMOVED: sample_number filter — worklists.sample_number column is dropped
                $worklist = Worklist::where('barcode', $request->barcode)
                    ->where('test_code', $request->test_code)
                    ->where('machine_id', $machine->id)
                    ->whereIn('status', ['pending', 'processing'])
                    ->when($request->filled('suffix'), fn ($q) => $q->where('suffix', $request->suffix)
                    )
                    ->orderBy('created_at', 'asc')
                    ->first();
            }

            $resultId = DB::table('lis_results')->insertGetId([
                'id' => (string) Str::uuid7(),
                'worklist_id' => $worklist?->id,
                'machine_id' => $machine->id,
                'barcode' => $request->barcode,
                'test_code' => $request->test_code,
                'result_value' => $request->result_value,
                'result_numeric' => is_numeric($request->result_value) ? $request->result_value : null,
                'unit' => $request->unit,
                'reference_range' => $request->reference_range,
                'abnormal_flag' => $request->abnormal_flag,
                'raw_message' => $request->raw_message,
                'message_hash' => $messageHash,
                'received_at' => now(),
                'created_at' => now(),
            ]);

            if ($worklist) {
                $worklist->status = 'completed';
                $worklist->completed_at = now();
                // REMOVED: $worklist->result_data = array_merge(...) — result lives in lis_results now
                $worklist->latest_result_id = $resultId;   // NEW — point to the lis_results row
                $worklist->result_count = ($worklist->result_count ?? 0) + 1;
                $worklist->save();

                if ($worklist->test_sample_item_id) {
                    TestSampleItem::where('id', $worklist->test_sample_item_id)
                        ->update(['status' => 'completed']);
                }

                if ($worklist->lab_test_id) {
                    LabTest::where('id', $worklist->lab_test_id)
                        ->update([
                            'lab_status' => 'completed',
                            'completed_at' => now(),
                            'has_result' => true,
                        ]);
                }
            }

            DB::commit();

            Log::info('Result stored successfully', [
                'result_id' => $resultId,
                'barcode' => $request->barcode,
                'test_code' => $request->test_code,
                'suffix' => $request->suffix,
                'machine' => $deviceModel,
                'worklist_id' => $worklist?->id,
            ]);

            return response()->json([
                'success' => true,
                'duplicate' => false,
                'result_id' => $resultId,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Result storage failed', [
                'error' => $e->getMessage(),
                'barcode' => $request->barcode,
                'test_code' => $request->test_code,
            ]);

            DB::table('failed_lis_results')->insert([
                'id' => (string) Str::uuid7(),
                'machine_id' => $machine->id,
                'barcode' => $request->barcode,
                'test_code' => $request->test_code,
                'raw_message' => $request->raw_message,
                'error_message' => $e->getMessage(),
                'retry_count' => 0,
                'max_retries' => 5,
                'status' => 'pending',
                'created_at' => now(),
            ]);

            return response()->json(['error' => 'Failed to store result'], 500);
        }
    }

    /**
     * Submit batch results
     * POST /api/mirth/submit-batch
     */
    /**
     * Submit batch results
     * POST /api/mirth/submit-batch
     */
    public function submitBatch(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'results' => 'required|array',
            'results.*.barcode' => 'required|string',
            'results.*.test_code' => 'required|string',
            'results.*.result_value' => 'required|string',
            'results.*.sample_number' => 'nullable|integer',
            'results.*.suffix' => 'nullable|string',   // 🟢 NEW
            'results.*.unit' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()], 400);
        }

        $deviceModel = $request->header('X-Machine-Key');

        if (! $deviceModel) {
            return response()->json(['error' => 'X-Machine-Key header required'], 400);
        }

        $machine = Machine::where('device_model', $deviceModel)
            ->where('is_active', true)
            ->first();

        if (! $machine) {
            return response()->json(['error' => 'Machine not found'], 404);
        }

        if (! $machine->canReceiveResults()) {
            return response()->json([
                'success' => false,
                'error' => 'Machine cannot submit results',
            ], 403);
        }

        $processed = 0;
        $duplicates = 0;

        DB::transaction(function () use ($request, $machine, &$processed, &$duplicates) {
            foreach ($request->results as $result) {
                $suffix = $result['suffix'] ?? null;
                $sampleNumber = $result['sample_number'] ?? null;

                // 🟢 Idempotency hash includes suffix + sample_number
                $messageHash = hash('sha256', json_encode([
                    'barcode' => $result['barcode'],
                    'test_code' => $result['test_code'],
                    'sample_number' => $sampleNumber,
                    'suffix' => $suffix,
                    'date' => date('Y-m-d'),
                    'machine_id' => $machine->id,
                ]));

                $existing = DB::table('lis_results')->where('message_hash', $messageHash)->first();
                if ($existing) {
                    $duplicates++;

                    continue;
                }

                // GLUE-aware match — REMOVED: sample_number filter (column dropped)
                $worklist = Worklist::where('barcode', $result['barcode'])
                    ->where('test_code', $result['test_code'])
                    ->where('machine_id', $machine->id)
                    ->whereIn('status', ['pending', 'processing'])
                    ->when(! empty($suffix), fn ($q) => $q->where('suffix', $suffix))
                    ->orderBy('created_at', 'asc')
                    ->first();

                $resultId = (string) Str::uuid7();

                DB::table('lis_results')->insert([
                    'id' => $resultId,
                    'worklist_id' => $worklist?->id,
                    'machine_id' => $machine->id,
                    'barcode' => $result['barcode'],
                    'test_code' => $result['test_code'],
                    'result_value' => $result['result_value'],
                    'result_numeric' => is_numeric($result['result_value']) ? $result['result_value'] : null,
                    'unit' => $result['unit'] ?? null,
                    'message_hash' => $messageHash,
                    'received_at' => now(),
                    'created_at' => now(),
                ]);

                if ($worklist) {
                    $worklist->status = 'completed';
                    $worklist->completed_at = now();
                    $worklist->latest_result_id = $resultId;   // NEW — point to the lis_results row
                    $worklist->result_count = ($worklist->result_count ?? 0) + 1;
                    $worklist->save();

                    if ($worklist->test_sample_item_id) {
                        TestSampleItem::where('id', $worklist->test_sample_item_id)
                            ->update(['status' => 'completed']);
                    }

                    if ($worklist->lab_test_id) {
                        LabTest::where('id', $worklist->lab_test_id)
                            ->update([
                                'lab_status' => 'completed',
                                'completed_at' => now(),
                                'has_result' => true,
                            ]);
                    }
                }

                $processed++;
            }
        });

        Log::info('Batch results processed', [
            'machine' => $deviceModel,
            'processed' => $processed,
            'duplicates' => $duplicates,
        ]);

        return response()->json([
            'success' => true,
            'processed' => $processed,
            'duplicates' => $duplicates,
        ]);
    }

    /**
     * Get failed results for retry
     * GET /api/mirth/failed-results
     */
    public function getFailedResults(Request $request)
    {
        $deviceModel = $request->header('X-Machine-Key');

        if (! $deviceModel) {
            return response()->json(['error' => 'X-Machine-Key header required'], 400);
        }

        $machine = Machine::where('device_model', $deviceModel)->first();

        if (! $machine) {
            return response()->json(['error' => 'Machine not found'], 404);
        }

        $failedResults = DB::table('failed_lis_results')
            ->where('machine_id', $machine->id)
            ->where('status', 'pending')
            ->whereColumn('retry_count', '<', 'max_retries')
            ->orderBy('created_at', 'asc')
            ->limit(50)
            ->get();

        return response()->json([
            'success' => true,
            'total' => $failedResults->count(),
            'results' => $failedResults,
        ]);
    }

    /**
     * Retry failed result
     * POST /api/mirth/retry-failed/{id}
     */
    public function retryFailed(Request $request, $id)
    {
        $deviceModel = $request->header('X-Machine-Key');

        if (! $deviceModel) {
            return response()->json(['error' => 'X-Machine-Key header required'], 400);
        }

        $machine = Machine::where('device_model', $deviceModel)->first();

        if (! $machine) {
            return response()->json(['error' => 'Machine not found'], 404);
        }

        $failedResult = DB::table('failed_lis_results')
            ->where('id', $id)
            ->where('machine_id', $machine->id)
            ->first();

        if (! $failedResult) {
            return response()->json(['error' => 'Failed result not found'], 404);
        }

        DB::table('failed_lis_results')
            ->where('id', $id)
            ->update([
                'status' => 'pending',
                'retry_count' => $failedResult->retry_count + 1,
            ]);

        Log::info('Failed result retried', [
            'failed_result_id' => $id,
            'machine' => $deviceModel,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Failed result queued for retry',
        ]);
    }

    /**
     * =====================================================================
     * MirthController v2 - THE SERVER SIDE OF THE v12 SYNC ARCHITECTURE
     * ---------------------------------------------------------------------
     * KIT v2.0 SECURITY/DURABILITY PATCH (audit findings F01/F04/F09/F10/F16/F21)
     *   F01  worklists are LEASED (lease_token + leased_until) when served;
     *        they are marked pushed_at only when the cache confirms the save
     *        via POST /api/ack-worklist. A failed pull can no longer lose rows
     *        - the lease expires after 5 minutes and rows are served again.
     *   F04  authentication FAILS CLOSED: a machine row without api_key gets
     *        HTTP 401 (the old warn-and-accept dev fallback needs the explicit
     *        config flag mirth_sync.allow_missing_api_key=true, dev only).
     *   F09  /api/mirth/health now REQUIRES machine_id + api_key and looks the
     *        machine up by id (never by a device_model taken from a header).
     *   F10  api_key is stripped from the payload BEFORE anything is stored
     *        (lis_results.result_data carries no keys; authenticate with the
     *        Bearer header - the payload field is still accepted for legacy
     *        rows but never persisted).
     *   F16  the `since` filter runs on updated_at (re-queued orders are
     *        re-served) and server_time is captured BEFORE the query, so an
     *        order committed mid-query is never skipped by the next cursor.
     *   F21  validation is PER ITEM: one bad value fails only its own item;
     *        the rest of the batch is processed. Batch-level problems answer
     *        with real HTTP status codes (no more 200 with 422 in the body).
     * =====================================================================
     * Better system replacing the legacy `legacyResult` (raw-temp-table)
     * flow. These two endpoints are the ONLY thing the Mirth global sync
     * channel (LIS-ServerSync-v1) talks to:
     *
     *   GET  /api/download-worklist   <- pull loop   (worklists  server -> cache)
     *   POST /api/upload-result       <- push loop   (results    cache  -> server)
     *
     * Why it is better than legacyResult:
     *   1. IDEMPOTENT  - every payload is keyed by run_id (unique on
     *      lis_results). The same batch replayed 10 times files once.
     *   2. NO TEMP TABLE - the payload itself is the raw store
     *      (lis_results.result_data + raw_message). LegacyResultTemp becomes
     *      optional audit, not the source of truth.
     *   3. TARGETS-BASED ROUTING - every component row carries
     *      targets:[{test_id, component_id}] verbatim from the channel
     *      MACHINE_CONFIG, so no code-lookup and no mapping JSON repair.
     *   4. INDIVIDUAL STORAGE - one row per test value in lis_result_tests
     *      (machine_id / test_id / component_id individually, as requested),
     *      while TestReport keeps its versioned model_id/model_type shape.
     *   5. DIRECTION CHECKS - a unidirectional machine can never push a
     *      result and a unidirectional pull is refused, exactly like the
     *      analyzer-channel mode matrix.
     *   6. PER-ITEM OUTCOMES - the reply lists every run_id with
     *      success | duplicate | parked | fail, so the cache push loop knows
     *      row by row what happened (ok/duplicate/parked = synced).
     *
     * Legacy endpoints in this controller stay untouched until cutover.
     * =====================================================================
     */

    /* =================================================================
     * AUTH HELPERS
     * ================================================================= */

    /**
     * Resolve + authorize the machine for a machine_id / api_key pair.
     *
     * Auth contract (all endpoints, FAIL CLOSED since kit v2.0 / F04):
     *   - machine_id identifies the row;
     *   - api_key (Bearer token, or the legacy payload field which is
     *     never persisted) must match the machine's stored key.
     *   - A machine row WITHOUT a stored key is refused with 401. The
     *     old warn-and-accept dev fallback runs only when the config
     *     flag mirth_sync.allow_missing_api_key is explicitly true
     *     (dev/test environments; NEVER in production).
     *
     * @return array{0: ?Machine, 1: ?array} [machine, error] - error is
     *                                       ['status' => int, 'body' => array] when unauthorized.
     */
    private function resolveMachine(?string $machineId, ?string $apiKey, string $action)
    {
        if (empty($machineId)) {
            return [null, ['status' => 400, 'body' => [
                'success' => false, 'error' => 'machine_id required',
            ]]];
        }

        $machine = Machine::find($machineId);
        if (! $machine) {
            Log::warning("Mirth v2: {$action} for unknown machine_id", ['machine_id' => $machineId]);

            return [null, ['status' => 404, 'body' => [
                'success' => false, 'error' => 'Machine not found',
            ]]];
        }

        $hasKeyCol = Schema::hasColumn((new Machine)->getTable(), 'api_key');
        if ($hasKeyCol && ! empty($machine->api_key)) {
            if (empty($apiKey) || ! hash_equals((string) $machine->api_key, (string) $apiKey)) {
                Log::warning("Mirth v2: {$action} api_key mismatch", [
                    'machine_id' => $machineId,
                    'device_model' => $machine->device_model,
                ]);

                return [null, ['status' => 401, 'body' => [
                    'success' => false, 'error' => 'Invalid api key',
                    'type' => 'auth_failed',
                ]]];
            }
        } elseif ((bool) config('mirth_sync.allow_missing_api_key', false)) {
            // explicit dev escape hatch: config('mirth_sync.allow_missing_api_key')
            // must be set true in config/mirth_sync.php or the environment.
            Log::warning("Mirth v2: {$action} accepted WITHOUT api_key check (DEV fallback ".
                "explicitly enabled) - machines.api_key missing/empty for {$machine->device_model}. ".
                'NEVER enable this in production.');
        } else {
            // FAIL CLOSED (kit v2.0, audit F04): no stored key -> refuse.
            Log::warning("Mirth v2: {$action} REFUSED - machines.api_key missing/empty for ".
                "{$machine->device_model} (fail closed). Store the key on the machine row ".
                'or explicitly enable mirth_sync.allow_missing_api_key in dev only.');

            return [null, ['status' => 401, 'body' => [
                'success' => false, 'error' => 'Machine api_key not configured - refusing (fail closed)',
                'type' => 'auth_failed',
            ]]];
        }

        return [$machine, null];
    }

    private function bearerToken(Request $request): ?string
    {
        $h = $request->header('Authorization', '');
        if (preg_match('/^Bearer\s+(.+)$/i', trim($h), $m)) {
            return trim($m[1]);
        }

        return null;
    }

    private function directionAllows(object $machine, string $need, string $action): ?array
    {
        // needs: 'pull' (must be able to receive orders) / 'push' (results)
        $method = $need === 'pull' ? 'canPullWorklist' : 'canReceiveResults';
        if (method_exists($machine, $method) && ! $machine->{$method}()) {
            Log::warning("Mirth v2: {$action} refused by direction check", [
                'device_model' => $machine->device_model,
                'direction' => $machine->direction ?? 'unidirectional',
            ]);

            return [
                'success' => false,
                'error' => "Machine cannot {$action} (direction: ".
                    ($machine->direction ?? 'unidirectional').')',
            ];
        }

        return null;
    }

    /* =================================================================
     * PULL LOOP - worklists server -> cache
     * ================================================================= */

    /**
     * GET /api/download-worklist?machine_id=<uuid>&since=<YYYY-MM-DD HH:MM:SS>
     * Header: Authorization: Bearer <machine api_key>
     *
     * Contract (LIS-ServerSync-v1 Pull Worklists, kit v2.0 lease/ack):
     *   - returns ONLY pending, not-yet-pushed, not-leased worklist rows
     *     of this machine (max 200, priority first);
     *   - fetched rows get a 5-minute LEASE (lease_token + leased_until),
     *     NOT pushed_at (audit F01): pushed_at is stamped only when the
     *     cache confirms the save via POST /api/ack-worklist. If the cache
     *     dies before saving, the lease expires and the rows are served
     *     again - nothing is lost;
     *   - `since` is an optimization filter on updated_at (F16: a re-queued
     *     order is re-served), the pushed_at filter is the real dedupe;
     *   - server_time is captured BEFORE the query (F16: an order
     *     committed while the query runs is picked up by the next pull,
     *     never skipped) and becomes the cache's pull cursor
     *     (lis_sync_state.last_pull_at) only after a successful save.
     */
    public function downloadWorklist(Request $request)
    {
        $machineId = $request->query('machine_id') ?? $request->header('X-Machine-Id');
        $apiKey = $this->bearerToken($request);

        [$machine, $error] = $this->resolveMachine($machineId, $apiKey, 'worklist pull');
        if ($error) {
            return response()->json($error['body'], $error['status']);
        }

        if ($refused = $this->directionAllows($machine, 'pull', 'worklist pull')) {
            return response()->json($refused, 403);
        }

        // cursor BEFORE the query (F16): anything committed after this
        // instant is newer than the cursor and is served on the next pull.
        $cursor = now();

        $query = Worklist::where('machine_id', $machine->id)
            ->where('status', 'pending')
            ->whereNull('pushed_at')
            // skip rows leased to another pull whose lease is still alive
            ->where(function ($q) {
                $q->whereNull('lease_token')
                    ->orWhere('leased_until', '<', now());
            })
            ->with(['labReceipt.patient', 'labTest.test'])
            ->orderByRaw("FIELD(priority, 'high', 'routine', 'low')")
            ->orderBy('created_at', 'asc');

        $since = trim((string) $request->query('since', ''));
        if ($since !== '' && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since)) {
            $query->where('updated_at', '>', $since);   // F16: was created_at
        }
        if ($barcode = $request->query('barcode')) {
            $query->where('barcode', $barcode);
        }

        $worklists = $query->limit(200)->get();

        // LEASE (audit F01): 5 minutes, token rides the reply. The rows
        // stay re-servable until the cache acknowledges the save.
        $leaseToken = (string) Str::uuid();
        if ($worklists->isNotEmpty()) {
            Worklist::whereIn('id', $worklists->pluck('id'))
                ->update(['lease_token' => $leaseToken, 'leased_until' => now()->addMinutes(5)]);
        }
        if (Schema::hasColumn((new Machine)->getTable(), 'last_received_at')) {
            $machine->update(['last_received_at' => now()]);
        }

        return response()->json([
            'success' => true,
            'server_time' => $cursor->format('Y-m-d H:i:s'),
            'lease_token' => $leaseToken,
            'lease_seconds' => 300,
            'machine' => [
                'id' => $machine->id,
                'device_model' => $machine->device_model,
                'direction' => $machine->direction ?? 'unidirectional',
            ],
            'total' => $worklists->count(),
            'worklists' => $worklists->map(fn ($w) => $this->worklistMirror($w))->all(),
        ]);
    }

    /**
     * POST /api/ack-worklist  (NEW in kit v2.0, audit F01)
     * Body: { "machine_id": "<uuid>", "lease_token": "<uuid>", "ids": [ ... ] }
     * Header: Authorization: Bearer <machine api_key>
     *
     * The Mirth pull destination calls this ONLY AFTER its lis_cache
     * transaction has committed. It stamps pushed_at (rows are delivered)
     * and clears the lease. Idempotent: calling it twice with the same
     * token/ids changes nothing the second time. If the ack never arrives,
     * the lease expires after 5 minutes and the rows are served again -
     * the cache upsert (PK = worklist uuid) overwrites with identical
     * data, so a repeat save is harmless.
     */
    public function ackWorklist(Request $request)
    {
        $data = $request->validate([
            'machine_id' => ['required', 'string'],
            'lease_token' => ['required', 'uuid'],
            'ids' => ['required', 'array', 'max:1000'],
            'ids.*' => ['string'],
        ]);

        [$machine, $error] = $this->resolveMachine(
            $data['machine_id'], $this->bearerToken($request), 'worklist ack'
        );
        if ($error) {
            return response()->json($error['body'], $error['status']);
        }

        $acked = Worklist::where('machine_id', $machine->id)
            ->where('lease_token', $data['lease_token'])
            ->whereIn('id', $data['ids'])
            ->update(['pushed_at' => now(), 'lease_token' => null, 'leased_until' => null]);

        Log::info('Mirth v2: worklist pull acknowledged', [
            'machine_id' => $machine->id,
            'lease_token' => $data['lease_token'],
            'acked' => $acked,
        ]);

        return response()->json(['success' => true, 'acked' => $acked]);
    }

    /**
     * The cache mirror row: field names EXACTLY match
     * lis_cache.lis_worklists columns, so the pull destination can upsert
     * without any renaming.
     */
    private function worklistMirror($w): array
    {
        return [
            'id' => (string) $w->id,
            'tenant_id' => $w->tenant_id ?? null,
            'device_model' => $w->device_model,
            'machine_id' => (string) $w->machine_id,
            'machine_mapping_id' => $w->machine_mapping_id ?? null,
            'barcode' => $w->barcode,
            'receipt_barcode' => $w->receipt_barcode ?? null,
            'suffix' => $w->suffix ?? null,
            'lab_receipt_id' => $w->lab_receipt_id ?? null,
            'lab_test_id' => $w->lab_test_id ?? null,
            'test_sample_id' => $w->test_sample_id ?? null,
            'test_sample_item_id' => $w->test_sample_item_id ?? null,
            'test_id' => $w->test_id ?? null,
            'patient_id' => (string) ($w->patient_id ?? ''),
            'patient_name' => $w->patient_name ?? null,
            'patient_age' => $w->patient_age ?? null,
            'patient_gender' => $w->patient_gender ?? null,
            'test_code' => $w->test_code,
            'test_name' => $w->test_name ?? null,
            'sample_type' => $w->sample_type ?? null,
            'tube_type' => $w->tube_type ?? null,
            'timing' => $w->timing ?? null,
            'priority' => $w->priority ?? 'routine',
            'status' => $w->status ?? 'pending',
            'collection_date' => optional($w->collection_date)->format('Y-m-d H:i:s'),
            'created_at' => optional($w->created_at)->format('Y-m-d H:i:s'),
        ];
    }

    /* =================================================================
     * PUSH LOOP - results cache -> server (the better system)
     * ================================================================= */

    /**
     * POST /api/upload-result
     * Body: { "batch_id": "<uuid>", "results": [ <payload>, ... ] }
     *        each payload = the kit contract (machine_id, device_model,
     *        barcode, ..., results: [component rows with targets]).
     *        api_key travels as the Bearer header (preferred since kit
     *        v2.0) or the legacy payload field - it is NEVER stored.
     * Reply: 200 { success, processed, duplicates, parked, failed,
     *              items: [ { run_id, type, note } ] }
     *        401 { type: 'auth_failed' } - cache parks the whole batch.
     *        422 for a structurally invalid BATCH (real status code since
     *        kit v2.0 - no more HTTP 200 with a status inside the body).
     *
     * Per item, in ONE transaction (F21: validation is per item - one bad
     * value fails only its own item, the rest of the batch proceeds):
     *   0. per-item validation -> invalid items answer type "fail";
     *   1. per-item auth (machine_id + key) -> 401 aborts the batch;
     *   2. duplicate check by run_id (unique index on lis_results);
     *   3. insert the ledger row (payload stored WITHOUT api_key, F10);
     *   4. explode lis_result_tests (one row per component per target;
     *      no targets -> one preserved row with NULL test/component);
     *   5. per-test lock worklist completion: a worklist row completes
     *      only when one of ITS OWN tests resulted (test_id match);
     *   6. cascade TestSampleItem / LabTest + TestReport upsert.
     *   Unknown barcode => ledger + lis_result_tests still stored
     *   (item type "parked") - Laravel heals linkage later. NEVER DROP.
     */
    public function uploadResult(Request $request)
    {
        // batch-level validation is STRUCTURAL only (F21): item-level
        // field problems are reported per item, never for the whole batch.
        $validator = Validator::make($request->all(), [
            'batch_id' => 'required|string',
            'results' => 'required|array|min:1',
        ]);

        if ($validator->fails()) {
            // REAL HTTP status (kit v2.0): the cache treats 422 as
            // transient (retry + backoff), not as a silent success.
            return response()->json([
                'success' => false,
                'type' => 'invalid',
                'note' => $validator->messages(),
            ], 422);
        }

        $batchId = (string) $request->input('batch_id');
        $items = $request->input('results');
        $headerKey = $this->bearerToken($request);   // F10: auth via header

        // ---- batch-level auth BEFORE any insert: the push channel groups
        //      each batch per machine_id, so the first item's machine
        //      represents the batch. A failure here returns the REAL HTTP
        //      status (401/404/400) so the cache can park rows as
        //      auth_failed / quarantine per the API contract.
        [$machine, $error] = $this->resolveMachine(
            $items[0]['machine_id'] ?? null,
            $headerKey ?? ($items[0]['api_key'] ?? null),
            'result push (batch)'
        );
        if ($error) {
            return response()->json($error['body'], $error['status']);
        }

        $processed = 0;
        $duplicates = 0;
        $parked = 0;
        $failed = 0;
        $out = [];

        foreach ($items as $item) {
            try {
                // ---- F21: per-item validation (one bad value fails only
                //      its own item; the rest of the batch is processed)
                $itemValidator = Validator::make($item, [
                    'machine_id' => 'required|string',
                    'barcode' => 'required|string',
                    'results' => 'required|array|min:1',
                    'results.*.code' => 'required|string',
                    'results.*.value' => 'required|string',
                ]);
                if ($itemValidator->fails()) {
                    $failed++;
                    $out[] = [
                        'run_id' => (string) ($item['run_id'] ?? ''),
                        'type' => 'fail',
                        'note' => 'item validation: '.
                            $itemValidator->messages()->first(),
                    ];

                    continue;
                }

                $result = DB::transaction(function () use ($item, $headerKey) {
                    return $this->ingestPayload(
                        $item, $headerKey ?? ($item['api_key'] ?? null)
                    );
                });

                if ($result['type'] === 'duplicate') {
                    $duplicates++;
                } elseif ($result['type'] === 'parked') {
                    $parked++;
                } else {
                    $processed++;
                }
                $out[] = $result;
            } catch (HttpException $e) {
                // per-item auth/direction abort: bubble up as a REAL HTTP
                // status (the cache parks the remaining batch accordingly)
                return response()->json([
                    'success' => false,
                    'batch_id' => $batchId,
                    'type' => $e->getStatusCode() === 401 ? 'auth_failed' : 'refused',
                    'error' => $e->getMessage(),
                    'status' => $e->getStatusCode(),
                    'processed' => $processed,
                    'items' => $out,
                ], $e->getStatusCode());
            } catch (\Throwable $e) {
                $failed++;
                Log::error('Mirth v2: payload ingest failed', [
                    'batch_id' => $batchId,
                    'barcode' => $item['barcode'] ?? '?',
                    'error' => $e->getMessage(),
                ]);
                $out[] = [
                    'run_id' => (string) ($item['run_id'] ?? ''),
                    'type' => 'fail',
                    'note' => $e->getMessage(),
                ];
            }
        }

        return response()->json([
            'success' => true,
            'batch_id' => $batchId,
            'processed' => $processed,
            'duplicates' => $duplicates,
            'parked' => $parked,
            'failed' => $failed,
            'items' => $out,
        ], 200);
    }

    /**
     * Ingest one payload inside its transaction. Returns the item
     * outcome row for the reply.
     *
     * @param  ?string  $apiKey  the Bearer header key (or the legacy
     *                           payload field); used for auth, never stored.
     */
    private function ingestPayload(array $item, ?string $apiKey = null): array
    {
        // ---- machine auth (Bearer header preferred; legacy payload
        //      field still accepted for old queued rows, never stored) ----
        [$machine, $error] = $this->resolveMachine(
            $item['machine_id'] ?? null,
            $apiKey,
            'result push'
        );
        if ($error) {
            abort($error['status'] === 401 ? 401 : ($error['status'] === 404 ? 404 : 400),
                $error['body']['error'] ?? 'unauthorized');
        }

        if ($refused = $this->directionAllows($machine, 'push', 'result push')) {
            return ['run_id' => (string) ($item['run_id'] ?? ''), 'type' => 'fail',
                'note' => $refused['error']];
        }

        $barcode = (string) $item['barcode'];
        $runId = (string) ($item['run_id'] ?? '');
        if ($runId === '') {
            // legacy payload without run_id: derive a stable one
            $runId = 'hash-'.substr(hash('sha256', json_encode([
                'barcode' => $barcode,
                'machine_id' => (string) $item['machine_id'],
                'date' => (string) ($item['date'] ?? ''),
                'results' => $item['results'],
            ])), 0, 40);
        }

        // ---- 1. idempotency: replayed payload files exactly once -----
        $existing = DB::table('lis_results')->where('run_id', $runId)->first();
        if ($existing) {
            Log::info('Mirth v2: duplicate payload accepted', [
                'run_id' => $runId, 'barcode' => $barcode,
            ]);

            return ['run_id' => $runId, 'type' => 'duplicate',
                'note' => 'already processed'];
        }

        $componentRows = $item['results'] ?? [];
        $codes = [];
        foreach ($componentRows as $c) {
            if (! empty($c['code'])) {
                $codes[] = (string) $c['code'];
            }
        }
        $testCodeCol = substr(implode(',', array_unique($codes)), 0, 50);

        // normalized analyzer timestamp
        $dateStr = trim((string) ($item['date'] ?? ''));
        $parsedDate = null;
        if (preg_match('/^\d{14}$/', $dateStr)) {
            $parsedDate = Carbon::createFromFormat('YmdHis', $dateStr);
        } elseif ($dateStr !== '') {
            try {
                $parsedDate = new Carbon($dateStr);
            } catch (\Exception $e) {
                $parsedDate = null;
            }
        }

        // ---- 4. per-test lock worklist matching (BEFORE insert so the
        //         ledger row can point at its first matched order) ----
        $targets = [];          // all target pairs of this payload
        $targetTestIds = [];
        foreach ($componentRows as $c) {
            foreach (($c['targets'] ?? []) as $t) {
                $tid = (string) ($t['test_id'] ?? '');
                $cid = (string) ($t['component_id'] ?? '');
                if ($tid !== '') {
                    $targets[] = ['test_id' => $tid, 'component_id' => $cid];
                    $targetTestIds[$tid] = true;
                }
            }
        }

        $worklists = Worklist::where('machine_id', $machine->id)
            ->whereIn('status', ['pending', 'processing'])
            ->where(function ($q) use ($item, $barcode) {
                $q->where('barcode', $barcode);
                // keyed expansion: also accept the original (pre-expansion) id
                if (! empty($item['barcode_original']) && (string) $item['barcode_original'] !== $barcode) {
                    $q->orWhere('barcode', (string) $item['barcode_original']);
                }
            })
            ->orderBy('created_at', 'asc')
            ->get();

        // per-test lock: only rows whose OWN test resulted get completed
        $toComplete = $worklists->filter(function ($w) use ($targetTestIds) {
            $wid = (string) ($w->test_id ?? '');

            // no targets at all => keep the row for healing (never guess)
            return $wid !== '' && isset($targetTestIds[$wid]);
        });
        $firstMatched = $toComplete->first();

        // ---- 2. ledger row ----
        // F10 (kit v2.0): strip api_key BEFORE storing - the key authenticates
        // the request, it must never rest in the database, a dump or a backup.
        $storeItem = $item;
        unset($storeItem['api_key']);

        $ledgerId = (string) Str::uuid7();
        DB::table('lis_results')->insert([
            'id' => $ledgerId,
            'worklist_id' => $firstMatched?->id,
            'machine_id' => (string) $item['machine_id'],
            'device_model' => $item['device_model'] ?? ($machine->device_model ?? null),
            'barcode' => $barcode,
            'test_code' => $testCodeCol,
            'run_id' => $runId,
            'result_data' => json_encode($storeItem),   // F10: key-free payload
            'raw_message' => $item['raw_message'] ?? null,
            'message_hash' => hash('sha256', json_encode([
                'barcode' => $barcode,
                'machine_id' => (string) $item['machine_id'],
                'date' => $dateStr,
                'results' => $componentRows,
            ])),
            'status' => 'completed',
            'received_at' => now(),
            'processed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // receipt context (for TestReport) - from the first matched row
        // or healed from the barcode
        $labReceipt = $firstMatched?->labReceipt
            ?? TestSample::where('barcode', $barcode)->first()?->labReceipt
            ?? LabReceipt::where('barcode', $barcode)->first();

        $labTestIds = $labReceipt
            ? $labReceipt->labTest()->pluck('test_id')->toArray()
            : [];

        // ---- 3. explode lis_result_tests ----
        foreach ($componentRows as $c) {
            $targetsList = ($c['targets'] ?? []);
            if (empty($targetsList)) {
                // preserve unmatched components (never drop a value)
                $this->storeComponentTest($ledgerId, $firstMatched?->id, $machine, $item,
                    $c, null, null, $parsedDate);
            }
            foreach ($targetsList as $t) {
                $this->storeComponentTest($ledgerId, $firstMatched?->id, $machine, $item,
                    $c, (string) ($t['test_id'] ?? null), (string) ($t['component_id'] ?? null),
                    $parsedDate, $toComplete->first()?->id);
            }
        }

        // ---- 4. complete the locked worklist rows + cascade ----
        foreach ($toComplete as $w) {
            $w->status = 'completed';
            $w->completed_at = now();
            $w->latest_result_id = $ledgerId;
            $w->result_count = ($w->result_count ?? 0) + 1;
            $w->save();

            if ($w->test_sample_item_id) {
                DB::table('test_sample_items')
                    ->where('id', $w->test_sample_item_id)
                    ->update(['status' => 'completed', 'updated_at' => now()]);
            }
            if ($w->lab_test_id) {
                DB::table('lab_tests')
                    ->where('id', $w->lab_test_id)
                    ->update([
                        'lab_status' => 'completed',
                        'completed_at' => now(),
                        'has_result' => true,
                        'updated_at' => now(),
                    ]);
            }
        }

        // ---- 5. TestReport versioning per component target ----
        foreach ($componentRows as $c) {
            foreach (($c['targets'] ?? []) as $t) {
                $componentId = (string) ($t['component_id'] ?? '');
                $testId = (string) ($t['test_id'] ?? '');
                if ($componentId === '' || $testId === '' || ! $labReceipt) {
                    continue;
                }
                $component = DB::table('test_components')->where('id', $componentId)->first();
                if (! $component || ! in_array($component->test_id, $labTestIds)) {
                    continue; // component not part of THIS receipt's tests
                }
                $labTest = DB::table('lab_tests')
                    ->where('lab_id', $labReceipt->id)
                    ->where('test_id', $component->test_id)
                    ->first();
                if (! $labTest) {
                    continue;
                }
                // TestReport upsert (same model_id/model_type/version
                // shape legacyResult used - patient reports keep working)
                $existing = DB::table('test_reports')
                    ->where('model_id', $labTest->id)
                    ->where('model_type', LabTest::class)
                    ->where('component_id', $componentId)
                    ->first();
                if ($existing) {
                    DB::table('test_reports')->where('id', $existing->id)->update([
                        'result' => (string) ($c['value'] ?? ''),
                        'unit' => (string) ($c['unit'] ?? ''),
                        'patient_id' => $labReceipt->patient_id,
                        'test_id' => $component->test_id,
                        'updated_at' => now(),
                    ]);
                } else {
                    DB::table('test_reports')->insert([
                        'id' => (string) Str::uuid7(),
                        'model_id' => $labTest->id,
                        'model_type' => LabTest::class,
                        'component_id' => $componentId,
                        'result' => (string) ($c['value'] ?? ''),
                        'unit' => (string) ($c['unit'] ?? ''),
                        'patient_id' => $labReceipt->patient_id,
                        'test_id' => $component->test_id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }

        $type = $toComplete->isNotEmpty() ? 'success' : 'parked';
        if ($type === 'parked') {
            Log::info('Mirth v2: payload parked (no worklist match)', [
                'run_id' => $runId, 'barcode' => $barcode,
            ]);
        }

        return ['run_id' => $runId, 'type' => $type,
            'note' => $type === 'success'
                ? ('completed '.$toComplete->count().' worklist row(s)')
                : 'stored without order match - heal later'];
    }

    /**
     * One lis_result_tests row (per component, per target). Never drops
     * a value: without a target it still stores with NULL test/component.
     */
    private function storeComponentTest(
        string $ledgerId,
        ?string $worklistId,
        $machine,
        array $item,
        array $c,
        ?string $testId,
        ?string $componentId,
        ?Carbon $parsedDate,
        ?string $altWorklistId = null
    ): void {
        $value = (string) ($c['value'] ?? '');
        DB::table('lis_result_tests')->insert([
            'id' => (string) Str::uuid7(),
            'lis_result_id' => $ledgerId,
            'worklist_id' => $worklistId ?? $altWorklistId,
            'machine_id' => (string) $item['machine_id'],
            'device_model' => $item['device_model'] ?? ($machine->device_model ?? null),
            'barcode' => (string) ($item['barcode'] ?? ''),
            'test_code' => (string) ($c['code'] ?? ''),
            'test_id' => $testId,
            'component_id' => $componentId,
            'name' => (string) ($c['name'] ?? ''),
            'value' => $value,
            'value_numeric' => is_numeric($value) ? $value : null,
            'unit' => (string) ($c['unit'] ?? ''),
            'flag' => (string) ($c['flag'] ?? ''),
            'status' => (string) ($c['status'] ?? ''),
            'numeric' => ! empty($c['numeric']) ? 1 : 0,
            'loinc' => (string) ($c['loinc'] ?? ''),
            'completed_at' => $parsedDate,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /* =================================================================
     * KEPT FROM v1 (unchanged behavior, kept until cutover passes)
     * ================================================================= */

    /** POST /api/mirth/acknowledge - mark a served worklist processing. */
    public function acknowledgeWorklist(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'worklist_id' => 'required|string',
            'barcode' => 'required|string',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()], 400);
        }

        $worklist = Worklist::where('id', $request->worklist_id)
            ->where('barcode', $request->barcode)
            ->where('status', 'pending')
            ->first();
        if (! $worklist) {
            return response()->json(['error' => 'Worklist not found'], 404);
        }

        $worklist->status = 'processing';
        $worklist->started_at = now();   // pushed_at set at fetch - untouched
        $worklist->save();

        if ($worklist->test_sample_item_id) {
            DB::table('test_sample_items')
                ->where('id', $worklist->test_sample_item_id)
                ->update(['status' => 'processing', 'updated_at' => now()]);
        }
        if ($worklist->lab_test_id) {
            DB::table('lab_tests')
                ->where('id', $worklist->lab_test_id)
                ->update(['lab_status' => 'processing', 'started_at' => now(),
                    'updated_at' => now()]);
        }

        Log::info('Mirth v2: worklist acknowledged', [
            'worklist_id' => $worklist->id,
            'barcode' => $request->barcode,
        ]);

        return response()->json(['success' => true]);
    }

    /** GET /api/mirth/health - queue depths per machine (monitoring).
     *  Kit v2.0 (audit F09): requires machine_id + api_key and resolves
     *  the machine by ID inside its key - never by a device_model taken
     *  from an unauthenticated header. No key -> 401, no leaks. */
    public function health(Request $request)
    {
        $machineId = $request->query('machine_id') ?? $request->header('X-Machine-Id');
        [$machine, $error] = $this->resolveMachine(
            $machineId, $this->bearerToken($request), 'health'
        );
        if ($error) {
            return response()->json($error['body'], $error['status']);
        }

        return response()->json([
            'status' => 'healthy',
            'timestamp' => now()->toISOString(),
            'version' => '2.2.0',
            'machine' => [
                'id' => $machine->id,
                'device_model' => $machine->device_model,
                'direction' => $machine->direction ?? null,
                'is_active' => $machine->is_active ?? null,
            ],
            'pending_worklists' => Worklist::where('machine_id', $machine->id)->where('status', 'pending')->count(),
            'processing_worklists' => Worklist::where('machine_id', $machine->id)->where('status', 'processing')->count(),
            'completed_today' => Worklist::where('machine_id', $machine->id)
                ->whereDate('completed_at', today())->count(),
        ]);
    }
}
