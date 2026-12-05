<?php

namespace App\Http\Controllers\Api;

use App\Events\SyncTablesChanged;
use App\Exceptions\MissingParentRecordException;
use App\Http\Controllers\Controller;
use App\Models\AppRelease;
use App\Models\CreditNote;
use App\Models\CustomerDebitNote;
use App\Models\Device;
use App\Models\Invoice;
use App\Models\PendingSyncRecord;
use App\Models\StockOversell;
use App\Models\SyncConflict;
use App\Models\SyncCursor;
use App\Models\SyncRecord;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Services\AutoConflictResolver;
use App\Services\DeviceResolver;
use App\Services\SyncProcessor;
use App\Services\Zimra\ZimraSalesService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SyncController extends Controller
{
    public function __construct(private readonly DeviceResolver $deviceResolver) {}

    /** Flutter POS → Server: receive records pushed from device */
    public function push(Request $request, SyncProcessor $processor): JsonResponse
    {
        $data = $request->validate([
            'records' => 'required|array|max:50',
            'records.*.table' => 'required|string',
            // uuid is relaxed to string to support composite keys (e.g. "productId|taxRateId")
            // and numeric IDs (e.g. po_audit_logs). The processor handles each table's key format.
            'records.*.uuid' => 'required|string|max:255',
            'records.*.operation' => 'required|in:insert,update,upsert,delete',
            'records.*.payload' => 'nullable|array',
            'records.*.updated_at' => 'required|date',
        ]);

        $device = $this->deviceResolver->fromRequest($request);
        // The user the device's own bearer token authenticates as — needed
        // to authorize a 'users' role change (see SyncProcessor::syncUser())
        // against who is actually pushing it, not just what it claims.
        $actingUser = $request->user();
        $accepted = [];
        $conflicts = [];
        $autoResolved = [];
        $errors = [];
        $deferred = [];

        foreach ($this->groupPushRecords($data['records']) as $groupRecords) {
            // Version-conflict detection runs first and is recorded independently
            // of the processing transaction below — a conflict row must survive
            // even if a later record in this same group fails to process. (A
            // conflict recorded *inside* that transaction would be rolled back
            // along with everything else if a sibling record threw, leaving the
            // response pointing at a conflict id that no longer exists.)
            $recordsToProcess = [];

            foreach ($groupRecords as $record) {
                // Rewrite any FK this record carries toward a parent-table
                // UUID that a prior duplicate resolution (this same push, or
                // an earlier one — see recordConflict()'s persisted
                // 'accept_server_duplicate' rows) already discarded in favor
                // of a kept winner row. Must run before anything else touches
                // the payload, so every downstream check (ownership, version
                // conflict, processing) sees the live id, not a dead one.
                $record['payload'] = $this->remapDuplicateParentReferences(
                    $record['table'],
                    $record['payload'] ?? []
                );

                // Normalize insert/update to upsert — the processor treats them identically
                if (in_array($record['operation'], ['insert', 'update'])) {
                    $record['operation'] = 'upsert';
                }

                $incomingUpdatedAt = $this->resolveIncomingUpdatedAt($record);

                $existing = SyncRecord::where('business_id', $device?->tenant_id)
                    ->where('table_name', $record['table'])
                    ->where('record_uuid', $record['uuid'])
                    ->latest('synced_at')
                    ->first();

                // Tombstone precedence: once a delete for this uuid has been
                // recorded, no later-arriving edit may resurrect it —
                // regardless of what timestamp the edit claims. Client clocks
                // aren't trusted for this: an offline device's edit can
                // easily carry a timestamp that *looks* newer than a delete
                // that actually happened after it on another device (see the
                // sync audit's clock-skew section). Deletes/voids are a
                // Category-C conflict — always routed to a human, never
                // silently applied OR silently discarded either direction.
                if ($existing?->operation === 'delete' && $record['operation'] !== 'delete') {
                    $conflict = $this->recordConflict(
                        $device,
                        $record,
                        'This record was deleted on another device; the incoming edit was not applied automatically and requires manual review.',
                        'edit_after_delete',
                        $existing->payload
                    );

                    $conflicts[] = [
                        'id' => $conflict->id,
                        'table' => $record['table'],
                        'uuid' => $record['uuid'],
                    ];

                    continue;
                }

                $existingVersion = $existing?->source_updated_at ?? $existing?->synced_at;
                // A product_stock push only races other devices' pushes, never
                // the server's own ledger recomputes: processing it recomputes
                // quantity from the ledger anyway, and the rest of the row
                // (reserved_quantity, in_transit_quantity, threshold, price
                // override) is only ever set by devices. Measured against a
                // recompute, a device's release of reserved stock was lost
                // whenever its own movements in the same push (e.g. Pending
                // Book allocations) had just bumped the row.
                if ($record['table'] === 'product_stock' && $existing !== null && $existing->device_id === null) {
                    $lastDevicePush = SyncRecord::where('business_id', $device?->tenant_id)
                        ->where('table_name', 'product_stock')
                        ->where('record_uuid', $record['uuid'])
                        ->whereNotNull('device_id')
                        ->latest('synced_at')
                        ->first();
                    $existingVersion = $lastDevicePush?->source_updated_at ?? $lastDevicePush?->synced_at;
                }
                if ($existingVersion && $existingVersion->gt($incomingUpdatedAt)) {
                    $merged = $this->attemptFieldLevelMerge($record, $existing);

                    if ($merged !== null) {
                        try {
                            DB::transaction(function () use ($record, $device, $actingUser, $processor, $merged, $incomingUpdatedAt) {
                                $enrichedMerge = array_merge([
                                    'business_id' => $device?->tenant_id,
                                ], $merged);
                                if ($device?->tenant_id) {
                                    $enrichedMerge['business_id'] = $device->tenant_id;
                                }

                                [$resolved, $enrichedMerge] = $this->resolveBarcodes(
                                    $processor,
                                    [...$record, 'operation' => 'upsert', 'payload' => $merged],
                                    $enrichedMerge,
                                );

                                $processor->process($record['table'], $record['uuid'], $resolved['operation'], $enrichedMerge, trusted: false, actingUser: $actingUser);

                                SyncRecord::create([
                                    'business_id' => $device?->tenant_id,
                                    'table_name' => $record['table'],
                                    'record_uuid' => $record['uuid'],
                                    'operation' => $resolved['operation'],
                                    'payload' => $resolved['payload'],
                                    'source_updated_at' => $incomingUpdatedAt,
                                    'synced_at' => now(),
                                    'device_id' => $device?->id,
                                ]);
                            });

                            $conflict = $this->recordConflict(
                                $device,
                                $record,
                                'Disjoint field-level changes merged automatically (fields: '.implode(', ', $record['payload']['_dirty_fields'] ?? []).' vs. '.implode(', ', $existing?->payload['_dirty_fields'] ?? []).').',
                                'version_conflict',
                                $existing?->payload
                            );
                            $conflict->update([
                                'status' => 'resolved',
                                'resolution_action' => 'merged',
                                'resolved_at' => now(),
                            ]);

                            $autoResolved[] = [
                                'id' => $conflict->id,
                                'table' => $record['table'],
                                'uuid' => $record['uuid'],
                            ];
                        } catch (\Throwable $e) {
                            $conflict = $this->recordConflict($device, $record, $e->getMessage(), 'processing_error');
                            $errors[] = [
                                'id' => $conflict->id,
                                'table' => $record['table'],
                                'uuid' => $record['uuid'],
                                'reason' => $e->getMessage(),
                            ];
                        }

                        continue;
                    }

                    $autoResolve = $this->autoResolvesVersionConflict($record['table']);
                    $ledgerSuperseded = ! $autoResolve && $this->isLedgerRecomputeSupersededConflict($record['table'], $existing);
                    // Rule A (identical content): the push carries no value the
                    // server doesn't already hold — same-value race, not a real
                    // divergence. Safe for every table since nothing changes.
                    // Checked first: it is the most precise reason when it hits.
                    $identicalContent = app(AutoConflictResolver::class)->payloadsMatch(
                        $record['payload'] ?? [],
                        $existing?->payload
                    );

                    $conflict = $this->recordConflict(
                        $device,
                        $record,
                        match (true) {
                            $identicalContent => 'Incoming values identical to the server record; auto-resolved by keeping the server record. No action needed.',
                            $ledgerSuperseded => 'Superseded by an authoritative stock_movements ledger recompute — the server quantity already reflects every device\'s sales/receipts, so this device\'s own stale snapshot was discarded automatically. No action needed.',
                            $autoResolve => 'Newer version exists on server; auto-resolved by keeping the server record.',
                            default => 'Newer version exists on server; manual review required.',
                        },
                        'version_conflict',
                        $existing?->payload
                    );

                    if ($autoResolve || $ledgerSuperseded || $identicalContent) {
                        // Last-write-wins: the server row is already newer than this
                        // push, so there's nothing to apply — just record the decision
                        // instead of leaving it pending for a human. Scoped to tables
                        // where a stale full-row overwrite is the only failure mode
                        // (see autoResolvesVersionConflict()); structural conflicts
                        // (invalid transitions, ownership mismatches) are never
                        // auto-resolved because they signal a real bug, not a race.
                        // The ledger-superseded case is narrower still — see
                        // isLedgerRecomputeSupersededConflict()'s own doc comment.
                        $conflict->update([
                            'status' => 'resolved',
                            'resolution_action' => $identicalContent
                                ? 'accept_server_identical'
                                : ($ledgerSuperseded ? 'ledger_recompute_authoritative' : 'accept_server'),
                            'resolved_at' => now(),
                        ]);

                        $autoResolved[] = [
                            'id' => $conflict->id,
                            'table' => $record['table'],
                            'uuid' => $record['uuid'],
                        ];
                    } else {
                        // Left pending for manual review via the conflicts/resolve
                        // endpoint — do not apply or accept the older record yet.
                        $conflicts[] = [
                            'id' => $conflict->id,
                            'table' => $record['table'],
                            'uuid' => $record['uuid'],
                        ];
                    }

                    continue;
                }

                $recordsToProcess[] = ['record' => $record, 'incomingUpdatedAt' => $incomingUpdatedAt];
            }

            if (empty($recordsToProcess)) {
                continue;
            }

            $acceptedInGroup = [];

            try {
                DB::transaction(function () use ($recordsToProcess, $device, $actingUser, $processor, &$acceptedInGroup) {
                    foreach ($recordsToProcess as $item) {
                        $record = $item['record'];
                        $incomingUpdatedAt = $item['incomingUpdatedAt'];

                        // Enrich payload with server-known context so old queued records
                        // (created before clients included all fields) still process correctly.
                        $enrichedPayload = array_merge([
                            'business_id' => $device?->tenant_id,
                        ], $record['payload'] ?? []);

                        // A device is authorized for exactly one tenant — it can never have
                        // a legitimate reason to write into another business_id, whether the
                        // target record already exists or not. assertOwnership() only
                        // catches a mismatch against an *existing* row's owner (this is what
                        // stops a device from hijacking another business's record by
                        // guessing its uuid); it has no way to know the true owner of a
                        // brand-new row, since there's nothing in the database yet to check
                        // against. Without this, a device could plant a fabricated row in
                        // any OTHER business's tenant scope simply by claiming that
                        // business_id on a uuid that doesn't exist yet. Forcing the device's
                        // own tenant_id here — unconditionally, not just when the payload
                        // omits one — closes that regardless of what the payload claims.
                        if ($device?->tenant_id) {
                            $enrichedPayload['business_id'] = $device->tenant_id;
                        }

                        [$record, $enrichedPayload, $barcodeConflict] = $this->resolveBarcodes($processor, $record, $enrichedPayload);
                        if ($barcodeConflict !== null) {
                            $this->recordConflict($device, $record, $barcodeConflict, 'barcode_conflict')->update([
                                'status' => 'resolved',
                                'resolution_action' => 'accept_server',
                                'resolved_at' => now(),
                            ]);
                        }

                        $processor->process(
                            $record['table'],
                            $record['uuid'],
                            $record['operation'],
                            $enrichedPayload,
                            trusted: false,
                            actingUser: $actingUser,
                        );

                        SyncRecord::create([
                            'business_id' => $device?->tenant_id,
                            'table_name' => $record['table'],
                            'record_uuid' => $record['uuid'],
                            'operation' => $record['operation'],
                            'payload' => $record['payload'] ?? [],
                            'source_updated_at' => $incomingUpdatedAt,
                            'synced_at' => now(),
                            'device_id' => $device?->id,
                        ]);

                        $acceptedInGroup[] = [
                            'table' => $record['table'],
                            'uuid' => $record['uuid'],
                        ];
                    }
                });

                $accepted = [...$accepted, ...$acceptedInGroup];
            } catch (MissingParentRecordException $e) {
                // The parent this group depends on hasn't arrived on the
                // server yet — a genuine out-of-order push, not a rejection.
                // Queue the whole group (it was one atomic unit) rather than
                // failing it, so it can be replayed automatically the moment
                // its dependency lands (see resolvePendingRecords()), without
                // requiring the client to notice the failure and retry.
                foreach ($recordsToProcess as $item) {
                    $pending = PendingSyncRecord::firstOrCreate(
                        [
                            'business_id' => $device?->tenant_id,
                            'table_name' => $item['record']['table'],
                            'record_uuid' => $item['record']['uuid'],
                        ],
                        [
                            'device_id' => $device?->id,
                            'acting_user_id' => $actingUser?->id,
                            'operation' => $item['record']['operation'],
                            'payload' => $item['record']['payload'] ?? [],
                            'source_updated_at' => $item['incomingUpdatedAt'],
                            'last_error' => $e->getMessage(),
                            'last_attempt_at' => now(),
                        ]
                    );

                    if (! $pending->wasRecentlyCreated) {
                        $pending->update([
                            'device_id' => $device?->id ?? $pending->device_id,
                            'acting_user_id' => $actingUser?->id ?? $pending->acting_user_id,
                            'payload' => $item['record']['payload'] ?? $pending->payload,
                            'source_updated_at' => $item['incomingUpdatedAt'] ?? $pending->source_updated_at,
                            'last_error' => $e->getMessage(),
                            'last_attempt_at' => now(),
                        ]);
                    }
                    $deferred[] = [
                        'id' => $pending->id,
                        'table' => $item['record']['table'],
                        'uuid' => $item['record']['uuid'],
                        'reason' => $e->getMessage(),
                    ];
                }
            } catch (\Throwable $e) {
                foreach ($recordsToProcess as $item) {
                    // Rule B (equivalent unique-key duplicate): the row the
                    // device tried to insert already exists with identical
                    // business values under a different UUID (every till
                    // seeding its own "piece" unit, etc.). Keeping the
                    // existing row loses nothing — verified unreferenced —
                    // so resolve immediately instead of parking it.
                    $autoDuplicate = $this->tryAutoResolveDuplicate(
                        $device,
                        $item['record'],
                        $e
                    );
                    if ($autoDuplicate !== null) {
                        $autoResolved[] = $autoDuplicate;

                        continue;
                    }
                    $conflict = $this->recordConflict(
                        $device,
                        $item['record'],
                        $e->getMessage(),
                        'processing_error'
                    );
                    $errors[] = [
                        'id' => $conflict->id,
                        'table' => $item['record']['table'],
                        'uuid' => $item['record']['uuid'],
                        'reason' => $e->getMessage(),
                    ];
                }
            }
        }

        if ($device) {
            $device->update(['last_seen_at' => now()]);
        }

        // A dependency this business's pending records were waiting on may
        // have just landed above (in this very push, or an earlier one) —
        // give them a chance to apply now, so a device that later retries a
        // previously-failed push isn't the only path to convergence.
        $resolvedPending = $this->resolvePendingRecords($device?->tenant_id, $processor);

        // Realtime fan-out: every accepted table changed on the server in
        // this push — tell the business's other devices now instead of
        // making them wait for their next periodic poll. Payload carries
        // table names only; devices re-pull through the normal engine.
        // Skipped when nothing was accepted (no state changed) or the
        // tenant is unknown. Polling remains the fallback if the socket
        // is down — see RealtimeService's reconnect catch-up sync.
        $acceptedTables = collect($accepted)
            ->pluck('table')
            ->filter()
            ->unique()
            ->values()
            ->all();
        if ($acceptedTables !== [] && $device?->tenant_id) {
            SyncTablesChanged::dispatch($device->tenant_id, $acceptedTables);
        }

        return response()->json([
            'accepted' => $accepted,
            'conflicts' => $conflicts,
            'auto_resolved' => $autoResolved,
            'errors' => $errors,
            'deferred' => $deferred,
            'resolved_pending' => $resolvedPending,
        ]);
    }

    /**
     * Replays business's queued pending_sync_records (deferred because their
     * parent hadn't arrived yet) now that this push may have just created
     * one. Runs a fixed-point loop — not a single pass — so a chain (e.g. B
     * depends on A, C depends on B) resolves fully in one call once its root
     * dependency lands, rather than needing one push per link in the chain.
     *
     * @return array<int, array{id:int, table:string, uuid:string}>
     */
    private function resolvePendingRecords(?string $businessId, SyncProcessor $processor): array
    {
        if ($businessId === null) {
            return [];
        }

        $resolved = [];
        $maxAttempts = 10;

        do {
            $progressed = false;

            $pending = PendingSyncRecord::where('business_id', $businessId)
                ->where('failed_permanently', false)
                ->orderBy('id')
                ->get();

            foreach ($pending as $row) {
                $actingUser = $row->acting_user_id
                    ? User::find($row->acting_user_id)
                    : null;

                try {
                    DB::transaction(function () use ($row, $processor, $actingUser) {
                        $enrichedPayload = array_merge(['business_id' => $row->business_id], $row->payload ?? []);

                        [$resolved, $enrichedPayload] = $this->resolveBarcodes($processor, [
                            'table' => $row->table_name,
                            'uuid' => $row->record_uuid,
                            'operation' => $row->operation,
                            'payload' => $row->payload ?? [],
                        ], $enrichedPayload);

                        $processor->process(
                            $row->table_name,
                            $row->record_uuid,
                            $resolved['operation'],
                            $enrichedPayload,
                            trusted: false,
                            actingUser: $actingUser,
                        );

                        SyncRecord::create([
                            'business_id' => $row->business_id,
                            'table_name' => $row->table_name,
                            'record_uuid' => $row->record_uuid,
                            'operation' => $resolved['operation'],
                            'payload' => $resolved['payload'],
                            'source_updated_at' => $row->source_updated_at ?? now(),
                            'synced_at' => now(),
                            'device_id' => $row->device_id,
                        ]);
                    });

                    $resolved[] = [
                        'id' => $row->id,
                        'table' => $row->table_name,
                        'uuid' => $row->record_uuid,
                    ];
                    $row->delete();
                    $progressed = true;
                } catch (\Throwable $e) {
                    $attempts = $row->attempts + 1;
                    $row->update([
                        'attempts' => $attempts,
                        'last_error' => $e->getMessage(),
                        'last_attempt_at' => now(),
                        'failed_permanently' => $attempts >= $maxAttempts,
                    ]);

                    if ($attempts >= $maxAttempts) {
                        Log::warning('pending_sync_record permanently failed', [
                            'id' => $row->id,
                            'table' => $row->table_name,
                            'uuid' => $row->record_uuid,
                            'reason' => $e->getMessage(),
                        ]);
                    }
                }
            }
        } while ($progressed);

        return $resolved;
    }

    /** Server → Flutter POS: send changes since device's last pull */
    public function pull(Request $request): JsonResponse
    {
        $request->validate([
            'since' => 'nullable|date',
            // Tie-breaker alongside `since` — see the migration adding
            // last_pulled_id for why synced_at alone silently drops rows.
            'after_id' => 'nullable|integer',
            'tables' => 'nullable|array',
            'tables.*' => 'string',
        ]);

        $device = $this->deviceResolver->fromRequest($request);
        $tables = $request->input('tables', []);
        $serverTime = now();

        // Pulls run every few seconds whether or not the device has anything
        // to push, so they're what makes last_seen_at mean "online now" on
        // the Devices screen. Throttled to keep it to a write per 30s.
        if ($device && (! $device->last_seen_at || $device->last_seen_at->lt($serverTime->copy()->subSeconds(30)))) {
            $device->forceFill(['last_seen_at' => $serverTime])->saveQuietly();
        }

        $reconciliationRequired = $device
            ? $this->detectReconciliationRequired($request, $device, $tables)
            : [];

        $query = SyncRecord::query()
            ->where('business_id', $device?->tenant_id);

        if ($tables) {
            $query->whereIn('table_name', $tables);
        }

        // synced_at has only whole-second precision, so a busy table can
        // have hundreds of rows sharing one exact value — plain `> $since`
        // pagination means whichever tied rows land just past a page
        // boundary get permanently excluded once the cursor moves on to
        // that same synced_at. `after_id` (sync_records.id, a tie-free
        // autoincrement) breaks the tie: also accept anything sharing the
        // boundary synced_at with a strictly greater id.
        if ($request->filled('since')) {
            $sinceAt = $request->input('since');
            $afterId = $request->input('after_id');
            $query->where(function ($q) use ($sinceAt, $afterId) {
                $q->where('synced_at', '>', $sinceAt);
                if ($afterId !== null) {
                    $q->orWhere(function ($q2) use ($sinceAt, $afterId) {
                        $q2->where('synced_at', '=', $sinceAt)->where('id', '>', $afterId);
                    });
                }
            });
        } elseif ($device) {
            $cursorsByTable = SyncCursor::where('device_id', $device->id)
                ->when($tables, fn ($q) => $q->whereIn('table_name', $tables))
                ->get(['table_name', 'last_pulled_at', 'last_pulled_id'])
                ->keyBy('table_name');

            if ($cursorsByTable->isNotEmpty()) {
                // Per-table threshold, not a single global minimum — a
                // realtime quickPullTables() call routinely requests several
                // tables whose cursors have diverged (one advanced by
                // frequent activity, another stale), and a single `synced_at
                // > cursors->min()` bound made the whole query use the
                // oldest one, re-fetching records for the already-current
                // tables that were already pulled and applied. Idempotent
                // (not data corruption) but wasted bandwidth/processing on
                // every such call. A table with no cursor row yet (never
                // pulled before) gets no lower bound, so its full history
                // comes through on the first pull that asks for it.
                //
                // Each table's own threshold is applied tie-safely too, via
                // last_pulled_id — same reasoning as the `since`/`after_id`
                // branch above.
                $query->where(function ($q) use ($cursorsByTable) {
                    foreach ($cursorsByTable as $table => $cursor) {
                        $q->orWhere(function ($qq) use ($table, $cursor) {
                            $qq->where('table_name', $table)->where(function ($q2) use ($cursor) {
                                $q2->where('synced_at', '>', $cursor->last_pulled_at);
                                if ($cursor->last_pulled_id !== null) {
                                    $q2->orWhere(function ($q3) use ($cursor) {
                                        $q3->where('synced_at', '=', $cursor->last_pulled_at)
                                            ->where('id', '>', $cursor->last_pulled_id);
                                    });
                                }
                            });
                        });
                    }
                    $q->orWhereNotIn('table_name', $cursorsByTable->keys()->all());
                });
            }
        }

        // Exclude records that originated from this device to avoid echo
        if ($device) {
            $query->where(function ($q) use ($device) {
                $q->whereNull('device_id')->orWhere('device_id', '!=', $device->id);
            });
        }

        $limit = 500;
        $records = $query->orderBy('synced_at')->orderBy('id')->limit($limit)->get();

        if ($device && $records->isNotEmpty()) {
            foreach ($records->groupBy('table_name') as $table => $tableRecords) {
                // Records arrive pre-sorted by (synced_at, id) from the query
                // above, so the last one in each table's group is already
                // the true max by that compound order — no re-sort needed.
                $last = $tableRecords->last();
                SyncCursor::updateOrCreate(
                    ['device_id' => $device->id, 'table_name' => $table],
                    ['last_pulled_at' => $last->synced_at, 'last_pulled_id' => $last->id]
                );
            }
        }

        return response()->json([
            'records' => $this->withCurrentFiscalResults($this->sanitizeApprovalPayloadJson($records)),
            'has_more' => $records->count() === $limit,
            'server_time' => $serverTime->toIso8601String(),
            // See detectReconciliationRequired() — non-empty means the
            // client's own claimed cursor for one of the requested tables
            // doesn't match anything this server ever actually delivered to
            // it. The client resets ONLY that table's local cursor and lets
            // the ordinary incremental pull mechanism re-fetch its full
            // history next cycle — never a wipe of the whole local database,
            // and the outbox (pending pushes) is untouched either way.
            'reconciliation_required' => $reconciliationRequired,
            // Newest app installer per platform — how devices learn of an
            // update without polling GitHub (see AppRelease).
            'app_releases' => (object) AppRelease::latestByPlatform(),
        ]);
    }

    /**
     * Which of the device's tables have something new to pull — one cheap
     * request instead of a /sync/pull per table. The app asks this every
     * sync cycle and pulls only the tables listed, so a till isn't sending
     * 125 requests a cycle back to back (2026-11-12: that kept an Intel
     * N150 till at 70%+ CPU whenever it was online).
     *
     * `cursors` maps table name → the device's own pull position for it
     * ({since, after_id}, exactly what it would send to /sync/pull; both
     * null for a table it has never pulled). A table is listed when a
     * record from another device sits past that position.
     *
     * Only looks back a day, so the query stays small however stale a
     * rarely-changing table's cursor is. Anything older that a device
     * still lacks (offline for days, a pull that failed) is picked up by
     * the full every-table pull the app still runs at startup and every
     * 30 minutes.
     */
    public function changedTables(Request $request): JsonResponse
    {
        $request->validate([
            'cursors' => 'present|array',
            'cursors.*.since' => 'nullable|date',
            'cursors.*.after_id' => 'nullable|integer',
        ]);

        $device = $this->deviceResolver->fromRequest($request);
        $serverTime = now();

        // Pulls are what keep last_seen_at meaning "online now" (see
        // pull()); a device that finds nothing changed may not pull at all.
        if ($device && (! $device->last_seen_at || $device->last_seen_at->lt($serverTime->copy()->subSeconds(30)))) {
            $device->forceFill(['last_seen_at' => $serverTime])->saveQuietly();
        }

        $cursors = collect($request->input('cursors', []))
            ->map(fn ($cursor) => [
                'since' => isset($cursor['since']) ? Carbon::parse($cursor['since'])->utc() : null,
                'after_id' => isset($cursor['after_id']) ? (int) $cursor['after_id'] : null,
            ]);

        if ($cursors->isEmpty()) {
            return response()->json([
                'tables' => [],
                'server_time' => $serverTime->toIso8601String(),
                'app_releases' => (object) AppRelease::latestByPlatform(),
            ]);
        }

        $floor = $serverTime->copy()->subDay();
        $oldestSince = $cursors->pluck('since')->filter()->min();
        if ($cursors->every(fn ($cursor) => $cursor['since'] !== null) && $oldestSince->gt($floor)) {
            $floor = $oldestSince->copy();
        }

        $latestByTable = SyncRecord::query()
            ->where('business_id', $device?->tenant_id)
            ->whereIn('table_name', $cursors->keys()->all())
            ->where('synced_at', '>=', $floor)
            ->when($device, fn ($q) => $q->where(function ($q) use ($device) {
                $q->whereNull('device_id')->orWhere('device_id', '!=', $device->id);
            }))
            ->groupBy('table_name')
            ->selectRaw('table_name, MAX(synced_at) as latest_at, MAX(id) as latest_id')
            ->get();

        $changed = [];
        foreach ($latestByTable as $row) {
            $cursor = $cursors->get($row->table_name);
            $since = $cursor['since'] ?? null;
            if ($since === null) {
                $changed[] = $row->table_name;

                continue;
            }
            $latestAt = Carbon::parse($row->latest_at, 'UTC');
            // Same rule as pull(): past `since`, or tied on it with a higher
            // id than `after_id`. MAX(id) can only over-report (a harmless
            // extra pull that returns nothing), never miss a record.
            if ($latestAt->timestamp > $since->timestamp
                || ($latestAt->timestamp === $since->timestamp
                    && $cursor['after_id'] !== null
                    && (int) $row->latest_id > $cursor['after_id'])) {
                $changed[] = $row->table_name;
            }
        }

        return response()->json([
            'tables' => $changed,
            'server_time' => $serverTime->toIso8601String(),
            'app_releases' => (object) AppRelease::latestByPlatform(),
        ]);
    }

    /**
     * Fiscal documents whose ZIMRA result the server owns, and the fields it
     * owns on them.
     *
     * @var array<string, class-string<Model>>
     */
    private const FISCAL_TABLES = [
        'transactions' => Transaction::class,
        'invoices' => Invoice::class,
        'credit_notes' => CreditNote::class,
        'customer_debit_notes' => CustomerDebitNote::class,
    ];

    private const FISCAL_FIELDS = ['fiscal_status', 'fiscal_error', 'fiscal_receipt_number', 'fiscal_qr_code'];

    /**
     * Sends every fiscal document out with the ZIMRA result the server holds
     * now, not whatever the stored copy carried. A till's push of a sale is
     * relayed to the other tills as that till sent it, and a till that hadn't
     * yet heard ZIMRA's answer sends none: on 2026-11-16 one such push landed
     * 28 seconds after the server fiscalised a sale, and every till that pulled
     * it wiped the sale's receipt number and QR and raised a false
     * "not confirmed by ZIMRA" alert. Only the server ever learns the result,
     * so its row is the truth; this also mends copies already stored that way.
     *
     * @param  list<array<string, mixed>>  $records
     * @return list<array<string, mixed>>
     */
    private function withCurrentFiscalResults(array $records): array
    {
        $uuidsByTable = [];
        foreach ($records as $record) {
            $table = $record['table_name'] ?? null;
            if (isset(self::FISCAL_TABLES[$table]) && ($record['operation'] ?? null) === 'upsert') {
                $uuidsByTable[$table][] = $record['record_uuid'];
            }
        }

        $current = [];
        foreach ($uuidsByTable as $table => $uuids) {
            $model = self::FISCAL_TABLES[$table];
            $current[$table] = $model::query()
                ->whereIn('id', array_unique($uuids))
                ->get(['id', ...self::FISCAL_FIELDS])
                ->keyBy('id');
        }

        foreach ($records as &$record) {
            $row = ($current[$record['table_name'] ?? ''] ?? null)?->get($record['record_uuid'] ?? '');
            if ($row === null || ! is_array($record['payload'])) {
                continue;
            }
            foreach (self::FISCAL_FIELDS as $field) {
                $record['payload'][$field] = $row->{$field};
            }
        }
        unset($record);

        return $records;
    }

    /**
     * The ZIMRA result the server holds for each document a till asks about.
     * Tills ask about the ones they still see as unconfirmed, so a till that
     * missed or lost the answer (see withCurrentFiscalResults) heals itself
     * without anyone touching it. Unknown ids are left out.
     */
    public function fiscalResults(Request $request): JsonResponse
    {
        $rules = [];
        foreach (array_keys(self::FISCAL_TABLES) as $table) {
            $rules[$table] = 'sometimes|array|max:500';
            $rules[$table.'.*'] = 'string|max:64';
        }
        $data = $request->validate($rules);

        $device = $this->deviceResolver->fromRequest($request);
        if (! $device) {
            return response()->json(['message' => 'Device is not paired to a business.'], 403);
        }

        $results = [];
        foreach (self::FISCAL_TABLES as $table => $model) {
            $ids = array_values(array_unique($data[$table] ?? []));
            $results[$table] = $ids === [] ? [] : $model::query()
                ->where('business_id', $device->tenant_id)
                ->whereIn('id', $ids)
                ->get(['id', ...self::FISCAL_FIELDS])
                ->map(fn ($row) => $row->only(['id', ...self::FISCAL_FIELDS]))
                ->values()
                ->all();
        }

        return response()->json($results);
    }

    /**
     * PHP has no distinct "empty map" type — json_decode('{}', true) and
     * json_decode('[]', true) both produce []. Eloquent's 'array' cast on
     * SyncRecord::payload uses exactly that decode, so an approval_requests
     * record whose nested payload_json started life as an empty JSON
     * *object* comes back out of the cast as an empty PHP array — and
     * re-encoding a PHP array (even one that started as an object) always
     * produces '[]', never '{}'. Every client-side reader of payload_json
     * (every Flutter Approvals screen) decodes it expecting a JSON object
     * and throws on an array — this is what actually reaches the wire, so
     * fixing it has to happen here, after casts have already run and
     * flattened the distinction, not further upstream (ApprovalService
     * still normalizes what it writes too, but that alone can't survive
     * this round-trip). Converts $records to a plain array and re-injects
     * a stdClass for the empty case, since json_encode(object) always
     * renders '{}' regardless of nesting — unlike an array, it can't be
     * collapsed back into a plain array by a later cast.
     *
     * Also heals any row already corrupted this way before this fix
     * existed, since it runs on every read, not just new writes.
     *
     * @param  Collection<int, SyncRecord>  $records
     * @return array<int, array<string, mixed>>
     */
    private function sanitizeApprovalPayloadJson($records): array
    {
        $recordsArray = $records->toArray();

        foreach ($recordsArray as &$record) {
            // A record with nothing in it — notably a server-side delete,
            // stored with an empty payload — would otherwise go out as `[]`,
            // which every app version fails to read as a record and skips
            // for good (2026-10: deleted approval rules and quotation lines
            // stayed on every till). Always send an object.
            if (($record['payload'] ?? null) === [] || ! array_key_exists('payload', $record) || $record['payload'] === null) {
                $record['payload'] = (object) [];

                continue;
            }

            if (($record['table_name'] ?? null) !== 'approval_requests') {
                continue;
            }

            $payload = $record['payload'] ?? null;
            if (is_array($payload) && ($payload['payload_json'] ?? null) === []) {
                $payload['payload_json'] = (object) [];
                $record['payload'] = $payload;
            }
        }
        unset($record);

        return $recordsArray;
    }

    /**
     * A device claiming a pull position (`since`/`after_id`) the server has
     * no record of ever having delivered to it (via this same device's own
     * `sync_cursors` row) means that table's local cursor is untrustworthy —
     * e.g. a local database restored from an unrelated backup/device, a
     * device_identifier collision, or local data tampering/corruption. A
     * device that is simply behind (the ordinary, common case) always
     * claims a position at or behind what the server recorded here, so this
     * never fires for normal lag — only for a cursor the server itself never
     * produced. Only evaluated when the client sent an explicit `since`
     * (a table with no local cursor yet sends none, and gets its full
     * history through the ordinary code path — never flagged, nothing to
     * reconcile).
     *
     * @param  array<int, string>  $tables
     * @return array<int, string>
     */
    private function detectReconciliationRequired(Request $request, Device $device, array $tables): array
    {
        if (! $tables || ! $request->filled('since')) {
            return [];
        }

        $claimedSince = Carbon::parse($request->input('since'));
        $claimedAfterId = (int) $request->input('after_id', 0);

        $serverCursors = SyncCursor::where('device_id', $device->id)
            ->whereIn('table_name', $tables)
            ->get()
            ->keyBy('table_name');

        $flagged = [];
        foreach ($tables as $tableName) {
            $serverCursor = $serverCursors->get($tableName);

            if ($serverCursor === null) {
                // Device claims a pulled-up-to position for a table the
                // server has never recorded serving it anything for.
                $flagged[] = $tableName;

                continue;
            }

            $aheadOfServer = $claimedSince->gt($serverCursor->last_pulled_at)
                || ($claimedSince->eq($serverCursor->last_pulled_at)
                    && $claimedAfterId > (int) ($serverCursor->last_pulled_id ?? 0));

            if ($aheadOfServer) {
                $flagged[] = $tableName;
            }
        }

        return $flagged;
    }

    /** Returns pending sync counts and cursors for this device */
    public function status(Request $request): JsonResponse
    {
        $device = $this->deviceResolver->fromRequest($request);

        $query = SyncRecord::query()
            ->where('business_id', $device?->tenant_id);

        if ($device) {
            $cursors = SyncCursor::where('device_id', $device->id)
                ->pluck('last_pulled_at', 'table_name');

            if ($cursors->isNotEmpty()) {
                $query->where('synced_at', '>', $cursors->min());
            }

            // Exclude own records (already have them)
            $query->where(function ($q) use ($device) {
                $q->whereNull('device_id')->orWhere('device_id', '!=', $device->id);
            });
        }

        $pendingPull = $query->count();

        $cursorMap = $device
            ? SyncCursor::where('device_id', $device->id)
                ->pluck('last_pulled_at', 'table_name')
            : collect();

        return response()->json([
            'pending_pull' => $pendingPull,
            'device_id' => $device?->id,
            'cursors' => $cursorMap,
            // Doubles as the closest thing to a SYNC_HELLO handshake
            // response today (see the startup-sync architecture spec):
            // server_time lets the client detect clock skew, the two
            // version fields let it detect an unsupported build/schema.
            // Deliberately additive to the existing pending_pull/cursors
            // shape used by the app's periodic "Ping Server" check, not a
            // new endpoint — SyncController already owns this concern.
            'server_time' => now()->toIso8601String(),
            'schema_version' => config('sync.schema_version'),
            'minimum_supported_app_version' => config('sync.minimum_supported_app_version'),
        ]);
    }

    /**
     * Unresolved stock shortfalls detected when a movement-ledger recompute
     * (SyncProcessor::recomputeProductStock/recomputeLocationStock) summed
     * below zero — i.e. two or more devices oversold the same product while
     * offline. Read-only visibility for now; resolving one (adjusting stock,
     * cancelling a sale, or accepting the negative) is a manual DB/BackOffice
     * action until a dedicated resolution workflow exists.
     */
    public function oversells(Request $request): JsonResponse
    {
        $device = $this->deviceResolver->fromRequest($request);
        $status = $request->query('status', 'unresolved');
        $limit = max(1, min(200, (int) $request->query('limit', 100)));

        $query = StockOversell::query()
            ->when($device?->tenant_id, fn ($q, $tenantId) => $q->where('business_id', $tenantId))
            ->orderByDesc('detected_at')
            ->limit($limit);

        if ($status === 'unresolved') {
            $query->whereNull('resolved_at');
        } elseif ($status === 'resolved') {
            $query->whereNotNull('resolved_at');
        }

        return response()->json([
            'oversells' => $query->get(),
        ]);
    }

    public function conflicts(Request $request): JsonResponse
    {
        $device = $this->deviceResolver->fromRequest($request);
        $status = $request->query('status', 'pending');
        $limit = max(1, min(200, (int) $request->query('limit', 100)));

        // `before_id` pages back through older conflicts — the list is
        // capped, so without it a device could never see past the newest
        // $limit rows.
        $beforeId = $request->query('before_id');

        $query = SyncConflict::query()
            ->when($device?->tenant_id, fn ($q, $tenantId) => $q->where('business_id', $tenantId))
            ->when(is_numeric($beforeId), fn ($q) => $q->where('id', '<', (int) $beforeId))
            // Newest first by id (insertion order), so `before_id` pages
            // never skip a row.
            ->orderByDesc('id')
            ->limit($limit);

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        return response()->json([
            'conflicts' => $query->get(),
        ]);
    }

    public function resolveConflict(Request $request, int $id, SyncProcessor $processor): JsonResponse
    {
        $device = $this->deviceResolver->fromRequest($request);
        $resolvedBy = $request->user()?->id;
        $data = $request->validate([
            'action' => 'required|in:accept_server,retry_local,merged',
            'merged_payload' => 'nullable|array',
            'updated_at' => 'nullable|date',
        ]);

        $conflict = SyncConflict::query()
            ->where('id', $id)
            ->when($device?->tenant_id, fn ($q, $tenantId) => $q->where('business_id', $tenantId))
            ->firstOrFail();

        if ($conflict->status !== 'pending') {
            return response()->json([
                'message' => 'Conflict already resolved',
                'conflict' => $conflict,
            ]);
        }

        $actingUser = $request->user();

        DB::transaction(function () use ($data, $conflict, $device, $actingUser, $processor, $resolvedBy) {
            $action = $data['action'];

            if ($action === 'retry_local') {
                $payload = $conflict->local_payload ?? [];

                // Enrich payload with server-known context
                $enrichedPayload = array_merge([
                    'business_id' => $device?->tenant_id,
                ], $payload);
                if (empty($enrichedPayload['business_id']) && $device?->tenant_id) {
                    $enrichedPayload['business_id'] = $device->tenant_id;
                }

                [$resolved, $enrichedPayload] = $this->resolveBarcodes($processor, [
                    'table' => $conflict->table_name,
                    'uuid' => $conflict->record_uuid,
                    'operation' => 'upsert',
                    'payload' => $payload,
                ], $enrichedPayload);

                $processor->process($conflict->table_name, $conflict->record_uuid, $resolved['operation'], $enrichedPayload, trusted: false, actingUser: $actingUser);

                SyncRecord::create([
                    'business_id' => $device?->tenant_id,
                    'table_name' => $conflict->table_name,
                    'record_uuid' => $conflict->record_uuid,
                    'operation' => $resolved['operation'],
                    'payload' => $resolved['payload'],
                    'source_updated_at' => isset($data['updated_at'])
                        ? Carbon::parse($data['updated_at'])
                        : now(),
                    'synced_at' => now(),
                    'device_id' => $device?->id,
                ]);
            } elseif ($action === 'merged') {
                $payload = $data['merged_payload'] ?? [];

                // Enrich payload with server-known context
                $enrichedPayload = array_merge([
                    'business_id' => $device?->tenant_id,
                ], $payload);
                if (empty($enrichedPayload['business_id']) && $device?->tenant_id) {
                    $enrichedPayload['business_id'] = $device->tenant_id;
                }

                [$resolved, $enrichedPayload] = $this->resolveBarcodes($processor, [
                    'table' => $conflict->table_name,
                    'uuid' => $conflict->record_uuid,
                    'operation' => 'upsert',
                    'payload' => $payload,
                ], $enrichedPayload);

                $processor->process($conflict->table_name, $conflict->record_uuid, $resolved['operation'], $enrichedPayload, trusted: false, actingUser: $actingUser);

                SyncRecord::create([
                    'business_id' => $device?->tenant_id,
                    'table_name' => $conflict->table_name,
                    'record_uuid' => $conflict->record_uuid,
                    'operation' => $resolved['operation'],
                    'payload' => $resolved['payload'],
                    'source_updated_at' => isset($data['updated_at'])
                        ? Carbon::parse($data['updated_at'])
                        : now(),
                    'synced_at' => now(),
                    'device_id' => $device?->id,
                ]);
            }

            $conflict->update([
                'status' => 'resolved',
                'resolved_by' => $resolvedBy,
                'resolution_action' => $action,
                'resolved_at' => now(),
            ]);
        });

        return response()->json([
            'message' => 'Conflict resolved',
            'conflict' => $conflict->fresh(),
        ]);
    }

    /**
     * Tables whose version conflicts are safe to auto-resolve last-write-wins
     * (keep the server's newer record, drop the stale local push) instead of
     * waiting on manual review. Every 'products' upsert is a full-row replace
     * of simple scalar fields with no cross-record side effects, so an older
     * push losing to a newer server row is a plain race, not a data-loss risk.
     *
     * Deliberately excludes processing_error conflicts (invalid stock_take
     * transitions, ownership mismatches) — those always indicate a real bug
     * and must stay manual.
     *
     * @var list<string>
     */
    private const AUTO_RESOLVE_VERSION_CONFLICT_TABLES = ['products'];

    private function autoResolvesVersionConflict(string $table): bool
    {
        return in_array($table, self::AUTO_RESOLVE_VERSION_CONFLICT_TABLES, true);
    }

    /**
     * Tables whose unique-key duplicates may auto-resolve via Rule B, with
     * the `table.column` pairs that could reference the loser UUID. A table
     * joins this list only after verifying its would-be referrers don't use
     * the UUID (units_of_measure: products store the unit as plain text,
     * proven against the live database) — anything unlisted abstains and
     * stays manual.
     *
     * @var array<string, list<string>>
     */
    private const DUPLICATE_AUTO_RESOLVE_TABLES = [
        'units_of_measure' => [],
        // Note: account_role_mappings was audited as a candidate for this
        // list (the Flutter client mints a fresh uuid on a local-lookup
        // miss, the same shape as the tables below) but verified NOT to
        // need it — SyncProcessor's 'account_role_mappings' case already
        // upserts keyed on (business_id, role), not id, so a colliding push
        // updates the existing row in place (gated by its own owner-only
        // check) and can never raise a raw 1062 duplicate to begin with.
        // approval_rule_sets: the till only ever auto-provisions a rule
        // set's own default RULES (approval_rules.rule_set_id) offline
        // before either has synced — verified live, that's the only FK.
        // remapDuplicateParentReferences() below rewrites any not-yet-
        // processed approval_rules push in this same (or a later) request
        // from the discarded loser id to the kept winner id, so those
        // children don't end up permanently deferred behind a parent that
        // was deliberately never created.
        'approval_rule_sets' => ['approval_rules.rule_set_id'],
        // tills: every till list screen auto-creates "Till 1" for a location
        // with no tills yet, purely from the device's own local (possibly
        // stale/empty) list — two devices onboarding around the same time
        // can each mint one for the same location+register_number. Verified
        // live: these three columns are the only app-level references to a
        // till's id (no DB-level FK exists on any of them).
        'tills' => ['till_cash_movements.till_id', 'till_location_audits.till_id', 'shifts.till_id'],
    ];

    /**
     * Rule B entry point for the push catch-all: returns the auto_resolved
     * entry when the 1062 duplicate is business-equivalent to the existing
     * row, else null (caller parks it as a manual processing_error).
     *
     * @param  array<string, mixed>  $record  Push record shape (table/uuid/operation/payload).
     * @return array{id:int, table:string, uuid:string}|null
     */
    private function tryAutoResolveDuplicate(
        ?Device $device,
        array $record,
        \Throwable $e
    ): ?array {
        $previous = $e;
        $duplicateMessage = null;
        do {
            // MySQL reports driver code 1062; SQLite reports 19 — match the
            // message shape instead so the rule works on both drivers.
            if ($previous instanceof QueryException
                && AutoConflictResolver::uniqueKeyColumns(
                    $record['table'] ?? '',
                    $previous->getMessage()
                ) !== null) {
                $duplicateMessage = $previous->getMessage();
                break;
            }
            $previous = $previous->getPrevious();
        } while ($previous !== null);

        if ($duplicateMessage === null) {
            return null;
        }

        $table = $record['table'] ?? null;
        if (! is_string($table) || ! array_key_exists($table, self::DUPLICATE_AUTO_RESOLVE_TABLES)) {
            return null;
        }

        $payload = array_merge(['business_id' => $device?->tenant_id], $record['payload'] ?? []);
        $existing = app(AutoConflictResolver::class)->findEquivalentRow(
            $table,
            $payload,
            $duplicateMessage,
            $record['uuid'] ?? '',
            self::DUPLICATE_AUTO_RESOLVE_TABLES[$table]
        );
        if ($existing === null) {
            return null;
        }

        $conflict = $this->recordConflict(
            $device,
            $record,
            "Duplicate '{$table}' entry matches the existing row's values; auto-resolved by keeping the existing row (equivalent UUID: ".($existing->id ?? $record['uuid'] ?? '?').'). No action needed.',
            'duplicate_superseded',
            (array) $existing
        );
        $conflict->update([
            'status' => 'resolved',
            'resolution_action' => 'accept_server_duplicate',
            'resolved_at' => now(),
        ]);

        return [
            'id' => $conflict->id,
            'table' => $table,
            'uuid' => $record['uuid'] ?? '',
        ];
    }

    /**
     * Companion to tryAutoResolveDuplicate(): every table in
     * DUPLICATE_AUTO_RESOLVE_TABLES with a non-empty `referencedBy` list has
     * children that hold its id as a foreign key. When Rule B discards a
     * loser row in favor of the server's existing (winner) row, those
     * children — if pushed with the loser's id, whether in this same
     * request (a device syncing a parent + its children together) or a
     * later one (the parent's duplicate was resolved on a previous push) —
     * would otherwise reference an id that was deliberately never created,
     * which (after the TENANT_SCOPED_PARENT_CHECKS fix in SyncProcessor)
     * defers them into pending_sync_records forever instead of erroring
     * loudly. This rewrites the FK to the winner's id before the child is
     * ever processed, using the resolved conflict recordConflict() already
     * persisted — no separate remap table needed, and it works across
     * requests for free since SyncConflict rows survive the request.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function remapDuplicateParentReferences(string $table, array $payload): array
    {
        foreach (self::DUPLICATE_AUTO_RESOLVE_TABLES as $parentTable => $referencedBy) {
            foreach ($referencedBy as $reference) {
                [$refTable, $refColumn] = explode('.', $reference, 2) + [null, null];
                if ($refTable !== $table || $refColumn === null) {
                    continue;
                }

                $loserId = $payload[$refColumn] ?? null;
                if (! $loserId) {
                    continue;
                }

                $resolved = SyncConflict::where('table_name', $parentTable)
                    ->where('record_uuid', $loserId)
                    ->where('resolution_action', 'accept_server_duplicate')
                    ->latest('resolved_at')
                    ->first();
                $winnerId = $resolved?->server_payload['id'] ?? null;

                if ($winnerId !== null && (string) $winnerId !== (string) $loserId) {
                    $payload[$refColumn] = $winnerId;
                }
            }
        }

        return $payload;
    }

    /**
     * A narrower, structurally-provable auto-resolve than
     * AUTO_RESOLVE_VERSION_CONFLICT_TABLES: `product_stock`'s `quantity`
     * column is never the true source of truth — it's a cache recomputed
     * from the `stock_movements` ledger by
     * SyncProcessor::recomputeLocationStock() every time a movement lands
     * (see e.g. two devices independently selling the same product while
     * both offline, master spec section 9). That recompute always writes
     * its result via emitBroadcastSyncRecord() with device_id left null —
     * no device push ever does that — so `$existing->device_id === null`
     * is a precise signal that the server's current winning value already
     * IS the ledger-authoritative number, not just some other device's
     * unverified snapshot that happened to arrive first.
     *
     * A losing product_stock push in that situation is provably stale
     * (its own accompanying stock_movements row, processed moments later
     * in the very same request, is about to trigger the exact same
     * recompute again anyway), so leaving it "pending" only adds noise to
     * the manual conflict queue for something that was never actually in
     * dispute. Every other product_stock conflict — one device's genuine
     * edit racing another's (e.g. low_stock_threshold, price_override) —
     * still falls through to manual review untouched.
     */
    private function isLedgerRecomputeSupersededConflict(string $table, ?SyncRecord $existing): bool
    {
        return $table === 'product_stock' && $existing !== null && $existing->device_id === null;
    }

    /**
     * Tables where a version conflict MAY be auto-merged at the field level
     * instead of colliding as a whole-record conflict, when both the losing
     * push and the server's winning push can prove which fields they
     * actually intended to change (see attemptFieldLevelMerge()).
     *
     * Deliberately excludes every financial/stock/approval/void table per
     * the sync audit's conflict classification — those must never be
     * silently auto-merged even if the fields look disjoint.
     *
     * @var list<string>
     */
    private const FIELD_LEVEL_MERGE_TABLES = ['customers'];

    /**
     * Attempts a safe field-level merge of a losing (older) push against the
     * server's current winning version, returning the merged payload to
     * apply, or null if a merge cannot be safely proven.
     *
     * Why this needs an explicit `_dirty_fields` marker rather than diffing
     * the two payloads directly: every domain-table push from the Flutter
     * client today is a full-row snapshot built from whatever the device
     * last had cached locally (see e.g. customer_form.dart), not a partial
     * patch of only the fields the user actually edited. Two payloads can
     * therefore differ on a field neither side "intended" to change —
     * simply because one device's local cache was stale relative to the
     * other's — and a blind diff would misidentify that as a real edit,
     * either wrongly blocking a safe merge or, worse, wrongly applying one.
     * `_dirty_fields` is an optional array the client can send alongside the
     * full snapshot naming exactly which fields the user touched in this
     * edit; only when BOTH the incoming push and the server's currently
     * recorded winning push carry that marker do we have a real basis for
     * "these two edits touched disjoint fields." No current Flutter code
     * sends `_dirty_fields` yet, so this path is inert (always returns
     * null, falling through to today's whole-record conflict behavior)
     * until the client is updated to track and send it — see the sync
     * audit's gap report for the specific Flutter-side follow-up.
     *
     * @return array<string, mixed>|null
     */
    private function attemptFieldLevelMerge(array $record, ?SyncRecord $existing): ?array
    {
        if (! in_array($record['table'], self::FIELD_LEVEL_MERGE_TABLES, true)) {
            return null;
        }

        if ($existing === null) {
            return null;
        }

        $incomingDirty = $record['payload']['_dirty_fields'] ?? null;
        $serverDirty = $existing->payload['_dirty_fields'] ?? null;

        if (! is_array($incomingDirty) || empty($incomingDirty)
            || ! is_array($serverDirty) || empty($serverDirty)) {
            // Either side is a legacy/untracked full snapshot — we cannot
            // prove which fields it actually intended to change, so we
            // cannot safely tell "disjoint edit" apart from "stale copy".
            return null;
        }

        $incomingDirty = array_values(array_unique($incomingDirty));
        $serverDirty = array_values(array_unique($serverDirty));

        if (array_intersect($incomingDirty, $serverDirty) !== []) {
            // Same field changed on both sides — a real conflict, not a
            // safe merge. Fall through to the existing manual/auto-resolve
            // path unchanged.
            return null;
        }

        // Server's current payload is the base (it already reflects the
        // winning push's own dirty fields); overlay only the fields the
        // losing push explicitly marked as its own intentional edits.
        $merged = $existing->payload ?? [];
        foreach ($incomingDirty as $field) {
            if (array_key_exists($field, $record['payload'])) {
                $merged[$field] = $record['payload'][$field];
            }
        }

        // Union the dirty-field markers so a THIRD conflicting push can
        // still correctly tell which fields are already spoken for.
        $merged['_dirty_fields'] = array_values(array_unique([...$incomingDirty, ...$serverDirty]));

        return $merged;
    }

    private function resolveIncomingUpdatedAt(array $record)
    {
        $payloadUpdatedAt = data_get($record, 'payload.updated_at');
        $raw = $payloadUpdatedAt ?: $record['updated_at'];

        return Carbon::parse($raw);
    }

    // 2026-09-29 sync audit finding C4: 'stock_takes' status:'approved'
    // (case 'stock_takes' in SyncProcessor) blocks while any sibling
    // stock_take_item still needs a recount — but stock_takes and
    // stock_take_items are each their own independent group (below), run in
    // their own DB transaction, in whatever order the RECORDS ARRAY happens
    // to list them. A device that creates, counts (triggering a recount
    // flag), and approves a stock take entirely offline, then syncs
    // everything in one batch, could have its 'stock_takes' approval group
    // processed — and its gate evaluated against the DB — before any of
    // that same stock take's 'stock_take_items' groups have landed, at
    // which point the gate's query finds nothing flagged yet and lets the
    // approval straight through. A stable sort (guaranteed by PHP 8+
    // usort()) moving every stock_take_items record ahead of every
    // stock_takes record — without disturbing relative order otherwise —
    // guarantees a stock take's own items are always fully applied, flags
    // included, before its approval is evaluated, regardless of what order
    // the client originally listed them in.
    private const PUSH_PROCESSING_PRIORITY = [
        'stock_take_items' => -1,
        'stock_takes' => 1,
    ];

    private function groupPushRecords(array $records): array
    {
        usort($records, fn (array $a, array $b) => (self::PUSH_PROCESSING_PRIORITY[$a['table'] ?? ''] ?? 0)
            <=> (self::PUSH_PROCESSING_PRIORITY[$b['table'] ?? ''] ?? 0));

        $groups = [];

        foreach ($records as $record) {
            $table = $record['table'] ?? '';
            $payload = $record['payload'] ?? [];
            $key = match ($table) {
                'transactions' => 'tx:'.$record['uuid'],
                'transaction_items', 'transaction_taxes', 'payments' => 'tx:'.($payload['transaction_id'] ?? $record['uuid']),
                default => $table.':'.$record['uuid'],
            };

            if (! isset($groups[$key])) {
                $groups[$key] = [];
            }
            $groups[$key][] = $record;
        }

        return array_values($groups);
    }

    /**
     * Applies SyncProcessor::resolveBarcodeConflict() to a push record so the
     * SyncRecord stored (and pulled by every device, the pusher included)
     * carries the resolved barcode, not the conflicting one the device sent.
     *
     * @param  array{table: string, uuid: string, operation: string, payload?: array}  $record
     * @param  array<string, mixed>  $enrichedPayload
     * @return array{0: array, 1: array<string, mixed>, 2: ?string}
     */
    private function resolveBarcodes(SyncProcessor $processor, array $record, array $enrichedPayload): array
    {
        $resolved = $processor->resolveBarcodeConflict($record['table'], $record['uuid'], $record['operation'], $enrichedPayload);

        $record['operation'] = $resolved['operation'];
        if ($resolved['operation'] === 'delete') {
            $record['payload'] = [];
        } elseif (array_key_exists('barcode', $resolved['payload'])) {
            $record['payload'] = [...($record['payload'] ?? []), 'barcode' => $resolved['payload']['barcode']];
        }

        return [$record, $resolved['payload'], $resolved['conflict']];
    }

    private function recordConflict(?Device $device, array $record, string $reason, string $type, ?array $serverPayload = null): SyncConflict
    {
        // Truncate reason to avoid DB truncation errors on TEXT or legacy VARCHAR columns.
        // The full error is still surfaced in the JSON response to the device.
        $truncatedReason = mb_substr($reason, 0, 60000);

        return SyncConflict::updateOrCreate(
            [
                'business_id' => $device?->tenant_id,
                'table_name' => $record['table'] ?? '',
                'record_uuid' => mb_substr($record['uuid'] ?? '', 0, 255),
                'status' => 'pending',
            ],
            [
                'device_id' => $device?->id,
                'reason' => $truncatedReason,
                'conflict_type' => $type,
                'local_payload' => $record['payload'] ?? [],
                'server_payload' => $serverPayload,
            ]
        );
    }

    /**
     * Realtime acceleration endpoint: fiscalises a just-pushed transaction immediately
     * so the POS can print a complete fiscal receipt without waiting for background sync polling.
     */
    public function fiscalise(string $transactionId, Request $request, ZimraSalesService $zimraService): JsonResponse
    {
        $device = $this->deviceResolver->fromRequest($request);
        $transaction = Transaction::where('id', $transactionId)
            ->where('business_id', $device?->tenant_id)
            ->first();

        if (! $transaction) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction not found on server',
            ], 404);
        }

        if ($transaction->fiscal_status === 'fiscalised') {
            return response()->json([
                'success' => true,
                'fiscalised' => true,
                'fiscal_status' => 'fiscalised',
                'fiscal_receipt_number' => $transaction->fiscal_receipt_number,
                'fiscal_qr_code' => $transaction->fiscal_qr_code,
            ]);
        }

        if ($stale = $this->staleFiscalSaleResponse($transaction, $request)) {
            return $stale;
        }

        $result = $zimraService->processQueued($transaction);
        $transaction->refresh();

        return response()->json([
            'success' => $result['success'] ?? false,
            'fiscalised' => ($transaction->fiscal_status === 'fiscalised'),
            'fiscal_status' => $transaction->fiscal_status,
            'fiscal_receipt_number' => $transaction->fiscal_receipt_number,
            'fiscal_qr_code' => $transaction->fiscal_qr_code,
            'message' => $result['message'] ?? null,
        ]);
    }

    /**
     * "Fiscalise later" from Sales History or the Fiscal Queue: sends a sale
     * the cashier kept off ZIMRA at checkout (or one that never got a
     * receipt). The till pushes the sale with its VAT restored first.
     */
    public function fiscaliseLater(string $transactionId, Request $request, ZimraSalesService $zimraService): JsonResponse
    {
        $device = $this->deviceResolver->fromRequest($request);
        $transaction = Transaction::where('id', $transactionId)
            ->where('business_id', $device?->tenant_id)
            ->first();

        if (! $transaction) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction not found on server',
            ], 404);
        }

        // An already-fiscalised sale gets the service's own refusal, which
        // says so plainly; only a sale still to be sent is checked here.
        if ($transaction->fiscal_status !== 'fiscalised'
            && ($stale = $this->staleFiscalSaleResponse($transaction, $request))) {
            return $stale;
        }

        $result = $zimraService->fiscaliseLater($transaction, $request->user()?->id);
        $transaction->refresh();

        return response()->json([
            'success' => $result['success'],
            'refused' => $result['refused'] ?? false,
            'fiscalised' => $transaction->fiscal_status === 'fiscalised',
            'fiscal_status' => $transaction->fiscal_status,
            'fiscal_receipt_number' => $transaction->fiscal_receipt_number,
            'fiscal_qr_code' => $transaction->fiscal_qr_code,
            'fiscal_error' => $transaction->fiscal_error,
            'fiscalisation_requested' => (bool) $transaction->fiscalisation_requested,
            'message' => $result['message'],
        ], ($result['refused'] ?? false) ? 422 : 200);
    }

    /**
     * A till asking for a fiscal receipt says what the sale looks like on
     * its side (expected_* fields). ZIMRA must get that sale, not an older
     * copy the server still holds: on 5 Dec 2026 "Fiscalise later" was
     * pressed while the till was mid-sync, the request beat the push that
     * restored the sale's VAT, and three sales went to ZIMRA zero-rated
     * while their lines carried 15.5% VAT.
     *
     * Returns a 409 (nothing sent, nothing changed) when the server's copy
     * differs; the till pushes again and retries. Tills that send no
     * expected_* fields (older versions) are not checked.
     */
    private function staleFiscalSaleResponse(Transaction $transaction, Request $request): ?JsonResponse
    {
        $expected = $request->validate([
            'expected_subtotal' => 'nullable|numeric',
            'expected_tax_total' => 'nullable|numeric',
            'expected_total' => 'nullable|numeric',
            'expected_item_count' => 'nullable|integer|min:0',
            'expected_item_tax_total' => 'nullable|numeric',
        ]);

        $items = TransactionItem::where('transaction_id', $transaction->id);
        $actual = [
            'expected_subtotal' => fn () => (float) $transaction->subtotal,
            'expected_tax_total' => fn () => (float) $transaction->tax_total,
            'expected_total' => fn () => (float) $transaction->total,
            'expected_item_count' => fn () => (clone $items)->count(),
            'expected_item_tax_total' => fn () => (float) (clone $items)->sum('tax_amount'),
        ];

        $differences = [];
        foreach ($actual as $field => $value) {
            if (! isset($expected[$field])) {
                continue;
            }
            $server = $value();
            $till = $field === 'expected_item_count' ? (int) $expected[$field] : (float) $expected[$field];
            $matches = $field === 'expected_item_count'
                ? $server === $till
                : abs($server - $till) < 0.01;
            if (! $matches) {
                $differences[substr($field, strlen('expected_'))] = ['till' => $till, 'server' => $server];
            }
        }

        if ($differences === []) {
            return null;
        }

        Log::info('Fiscalisation held: server copy of the sale is not the till\'s latest', [
            'transaction' => $transaction->id,
            'differences' => $differences,
        ]);

        return response()->json([
            'success' => false,
            'stale' => true,
            'fiscalised' => false,
            'fiscal_status' => $transaction->fiscal_status,
            'differences' => $differences,
            'message' => "The server doesn't have this sale's latest changes yet. Nothing was sent to ZIMRA.",
        ], 409);
    }
}
