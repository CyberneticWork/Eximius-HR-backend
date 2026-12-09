<?php

namespace App\Services\Hikvision;

use App\Http\Controllers\TimeCardController;
use App\Models\employee;
use App\Models\HikvisionDevice;
use App\Models\HikvisionEventLog;
use App\Models\over_time;
use App\Models\time_card;
use App\Models\time_card_audit;
use App\Services\TimeCardAuditService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class HikvisionAttendanceService
{
    public function __construct(
        private HikvisionIsapiClient $client,
        private HikvisionEventParser $parser,
    ) {
    }

    /**
     * @param bool $replace When true, device-sourced time cards for every employee/day the device
     *                      returned are replaced by the device's times (manual/approved cards are kept).
     */
    public function syncDevice(HikvisionDevice $device, ?Carbon $from = null, ?Carbon $to = null, bool $replace = false): array
    {
        if (!$device->is_active) {
            return ['ok' => false, 'imported' => 0, 'skipped' => 0, 'errors' => ['Device is inactive']];
        }

        if (!$device->polling_enabled && !$this->client->shouldUseCloudBridge($device)) {
            return ['ok' => false, 'imported' => 0, 'skipped' => 0, 'errors' => ['Polling disabled']];
        }

        $from = $from ?? ($device->last_sync_at
            ? $device->last_sync_at->copy()->subMinutes(2)
            : now()->subDays(7));
        $to = $to ?? now();

        $pull = $this->client->fetchAllAccessEvents($device, $from, $to);

        // Cloud bridge mode: no LAN pull — return notice (bridge posts punches separately)
        if (($pull['mode'] ?? null) === 'cloud-bridge') {
            $device->update(['last_sync_at' => now(), 'last_error' => null]);
            return $pull;
        }

        $deviceReadFailed = !($pull['ok'] ?? false);
        if ($deviceReadFailed && ($replace || empty($pull['events']))) {
            $message = $pull['message'] ?? ($pull['errors'][0] ?? 'Sync failed');
            if ($replace) {
                $message .= ' Nothing was replaced because the device did not return the full range.';
            }
            $device->update(['last_error' => $message]);

            return [
                'ok' => false,
                'incomplete' => true,
                'mode' => 'lan',
                'lan_mode' => true,
                'imported' => 0,
                'skipped' => 0,
                'unrostered' => 0,
                'replaced' => 0,
                'protected' => 0,
                'errors' => $pull['errors'] ?: [$message],
                'message' => $message,
                'raw_events' => count($pull['events'] ?? []),
            ];
        }

        $imported = 0;
        $skipped = 0;
        $unrostered = 0;
        $rejects = [];
        $maxSerial = (int) ($device->last_serial_no ?? 0);

        $parsedList = [];
        foreach ($pull['events'] as $rawEvent) {
            $parsed = $this->parser->parseAccessEvent($rawEvent);
            if (!$parsed) {
                $skipped++;
                continue;
            }
            $parsedList[] = $parsed;
        }
        // Chronological order keeps IN/OUT pairing correct (device returns one list per event type).
        $parsedList = $this->sortChronologically($parsedList);

        $replaceStats = ['replaced' => 0, 'protected' => 0, 'logs_cleared' => 0];
        if ($replace && $parsedList) {
            $replaceStats = $this->replaceDevicePunches($device, $parsedList);
        }

        foreach ($parsedList as $parsed) {
            $outcome = $this->processPunch($device, $parsed, 'sync');
            $this->tallyOutcome($outcome, $parsed, $imported, $skipped, $unrostered, $rejects);

            if (!empty($parsed['serial_no']) && $parsed['serial_no'] > $maxSerial) {
                $maxSerial = $parsed['serial_no'];
            }
        }

        $errors = $this->summarizeRejects($rejects);

        $rawCount = (int) ($pull['raw_events'] ?? count($pull['events']));
        $replaceNote = $replace
            ? " Replaced {$replaceStats['replaced']} existing device time card(s)"
                . ($replaceStats['protected'] > 0 ? ", kept {$replaceStats['protected']} edited/approved card(s)" : '')
                . '.'
            : '';
        $msg = $this->describeSync($rawCount, $imported, $skipped, $unrostered, $replaceNote);
        if ($errors) {
            $msg .= ' Some punches were rejected — see details.';
        }
        if ($deviceReadFailed) {
            $readError = $pull['message'] ?? 'The fingerprint device did not return the full date range.';
            array_unshift($errors, $readError);
            $msg = $readError.' '.$msg;
        }

        $reviewNote = $unrostered > 0
            ? "{$unrostered} punch(es) need HR review (no roster)."
            : null;
        $lastError = $deviceReadFailed
            ? ($errors[0] ?? $msg)
            : ($errors ? implode('; ', array_slice($errors, 0, 3)) : $reviewNote);
        if (!$deviceReadFailed && $imported === 0 && $rawCount === 0 && $unrostered === 0) {
            $lastError = $msg;
        }

        $device->update([
            'last_sync_at' => $deviceReadFailed ? $device->last_sync_at : now(),
            'last_serial_no' => $maxSerial,
            'last_event_at' => ($imported > 0 || $unrostered > 0) ? now() : $device->last_event_at,
            'last_error' => $lastError,
        ]);

        return [
            'ok' => !$deviceReadFailed,
            'incomplete' => $deviceReadFailed,
            'mode' => 'lan',
            'lan_mode' => true,
            'imported' => $imported,
            'skipped' => $skipped,
            'unrostered' => $unrostered,
            'raw_events' => $rawCount,
            'replaced' => $replaceStats['replaced'],
            'protected' => $replaceStats['protected'],
            'errors' => array_slice($errors, 0, 10),
            'message' => $msg,
        ];
    }

    public function handleWebhook(HikvisionDevice $device, Request $request): array
    {
        if (!$device->is_active || !$device->webhook_enabled) {
            return ['imported' => 0, 'skipped' => 0, 'message' => 'Webhook disabled'];
        }

        $events = $this->parser->parseWebhookPayload($request);

        return $this->importParsedEvents($device, $events, 'webhook');
    }

    /** Office bridge agent: { punches: [ { empNo, date, time, serialNo? } ] } */
    public function handleAgentPunches(HikvisionDevice $device, Request $request): array
    {
        if (!$device->is_active) {
            return ['imported' => 0, 'skipped' => 0, 'message' => 'Device inactive'];
        }

        $events = $this->parser->parseWebhookPayload($request);

        // Replace mode is only used by an explicit date-range sync from the HR app.
        // The bridge sends every punch of a day in one request so a day is never purged twice.
        $replace = $request->boolean('replace');

        return $this->importParsedEvents($device, $events, 'bridge', $replace);
    }

    private function importParsedEvents(HikvisionDevice $device, array $events, string $source, bool $replace = false): array
    {
        $imported = 0;
        $skipped = 0;
        $unrostered = 0;
        $rejects = [];

        $events = $this->sortChronologically($events);

        $replaceStats = ['replaced' => 0, 'protected' => 0, 'logs_cleared' => 0];
        if ($replace && $events) {
            $replaceStats = $this->replaceDevicePunches($device, $events);
        }

        foreach ($events as $parsed) {
            $outcome = $this->processPunch($device, $parsed, $source);
            $this->tallyOutcome($outcome, $parsed, $imported, $skipped, $unrostered, $rejects);
        }

        $errors = $this->summarizeRejects($rejects);
        $device->update([
            'last_event_at' => ($imported > 0 || $unrostered > 0) ? now() : $device->last_event_at,
            'last_error' => $errors
                ? implode('; ', array_slice($errors, 0, 3))
                : ($unrostered > 0 ? "{$unrostered} punch(es) need HR review (no roster)." : null),
        ]);

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'unrostered' => $unrostered,
            'replaced' => $replaceStats['replaced'],
            'protected' => $replaceStats['protected'],
            'errors' => array_slice($errors, 0, 50),
        ];
    }

    private function tallyOutcome(array $outcome, array $parsed, int &$imported, int &$skipped, int &$unrostered, array &$rejects): void
    {
        if (($outcome['status'] ?? '') === 'imported') {
            $imported++;
            return;
        }
        if (($outcome['status'] ?? '') === 'unrostered') {
            $unrostered++;
            return;
        }
        $skipped++;
        if (($outcome['status'] ?? '') === 'error' && !empty($outcome['message'])) {
            $this->noteReject($rejects, (string) $outcome['message'], $parsed);
        }
    }

    private function describeSync(int $rawCount, int $imported, int $skipped, int $unrostered, string $replaceNote): string
    {
        if ($rawCount === 0) {
            return 'Device connected, but no events in range. Put thumb again, wait 2–3 seconds, then Sync now.';
        }

        if ($imported > 0) {
            $msg = "Synced {$imported} new punch(es)";
            if ($skipped > 0) {
                $msg .= " ({$skipped} already imported or rejected)";
            }
            $msg .= '.';
        } elseif ($unrostered > 0 && $skipped === 0) {
            $msg = "Found {$rawCount} event(s) on device.";
        } else {
            $msg = "Found {$rawCount} event(s) on device — none were new.";
        }

        if ($unrostered > 0) {
            $msg .= " {$unrostered} punch(es) kept for HR review (no roster on that date).";
        }

        return $msg.$replaceNote;
    }

    /** Oldest first, so IN/OUT pairing follows the real order of the punches. */
    private function sortChronologically(array $events): array
    {
        $events = array_values(array_filter($events));
        $ts = static fn (array $e): int => $e['event_at'] instanceof Carbon
            ? $e['event_at']->getTimestamp()
            : (int) strtotime((string) $e['event_at']);

        usort($events, static function (array $a, array $b) use ($ts): int {
            return [$ts($a), (int) ($a['serial_no'] ?? 0)] <=> [$ts($b), (int) ($b['serial_no'] ?? 0)];
        });

        return $events;
    }

    /** Group rejected punches by reason so the user sees WHY days are missing (e.g. no roster, unknown employee). */
    private function noteReject(array &$rejects, string $reason, array $parsed): void
    {
        $reason = trim($reason) !== '' ? trim($reason) : 'Attendance rejected';
        $rejects[$reason][] = 'ID ' . ($parsed['employee_no'] ?? '?') . ' on ' . ($parsed['date'] ?? '?');
    }

    /** @return string[] */
    private function summarizeRejects(array $rejects): array
    {
        $lines = [];
        foreach ($rejects as $reason => $items) {
            $unique = array_values(array_unique($items));
            $sample = implode(', ', array_slice($unique, 0, 6));
            $more = count($unique) > 6 ? ' …' : '';
            $lines[] = mb_substr("{$reason} — " . count($items) . " punch(es), e.g. {$sample}{$more}", 0, 480);
        }

        return $lines;
    }

    /**
     * Replace mode: for every employee/day present in the device data, remove the time cards that
     * the fingerprint device created before (and their event logs), so the device times are imported fresh.
     *
     * Kept untouched: manual / Excel / mobile entries, cards that were edited, adjusted, approved or
     * rejected by a person, and cards whose overtime is already approved.
     * Days the device has no data for are never touched.
     *
     * @return array{replaced:int,protected:int,logs_cleared:int}
     */
    public function replaceDevicePunches(HikvisionDevice $device, array $parsedEvents): array
    {
        $groups = [];
        foreach ($parsedEvents as $p) {
            if (!$p || empty($p['employee_no']) || empty($p['date'])) {
                continue;
            }
            $groups[$p['employee_no'] . '|' . $p['date']] = [(string) $p['employee_no'], (string) $p['date']];
        }

        $replaced = 0;
        $protected = 0;
        $logsCleared = 0;
        $hasSource = Schema::hasColumn('time_cards', 'entry_source');

        foreach ($groups as [$empNo, $date]) {
            $protectedIds = [];
            $employee = $this->resolveEmployee($empNo);

            if ($employee) {
                // Cards this device created (entry_source) plus cards referenced by this device's event logs.
                $loggedIds = HikvisionEventLog::where('device_id', $device->id)
                    ->where('employee_no', $empNo)
                    ->whereDate('event_time', $date)
                    ->whereNotNull('time_card_id')
                    ->pluck('time_card_id')
                    ->all();

                $cards = time_card::where('employee_id', $employee->id)
                    ->where('date', $date)
                    ->where(function ($q) use ($hasSource, $loggedIds) {
                        if ($hasSource) {
                            $q->where('entry_source', 'device');
                        }
                        if ($loggedIds) {
                            $hasSource ? $q->orWhereIn('id', $loggedIds) : $q->whereIn('id', $loggedIds);
                        }
                        if (!$hasSource && !$loggedIds) {
                            $q->whereRaw('1 = 0');
                        }
                    })
                    ->get();

                foreach ($cards as $card) {
                    if ($this->isProtectedCard($card)) {
                        $protectedIds[] = $card->id;
                        $protected++;
                        continue;
                    }

                    TimeCardAuditService::log(
                        $card,
                        'deleted',
                        'Replaced by fingerprint device re-sync',
                        TimeCardAuditService::snapshot($card),
                        null,
                        'device'
                    );
                    over_time::where('time_cards_id', $card->id)
                        ->whereNull('deleted_at')
                        ->update(['deleted_at' => now()]);
                    $card->delete();
                    $replaced++;
                }
            }

            // Clear this day's logs (keep logs of protected cards) so the same punches can be imported again.
            $logs = HikvisionEventLog::where('device_id', $device->id)
                ->where('employee_no', $empNo)
                ->whereDate('event_time', $date);
            if ($protectedIds) {
                $logs->where(function ($q) use ($protectedIds) {
                    $q->whereNull('time_card_id')->orWhereNotIn('time_card_id', $protectedIds);
                });
            }
            $logsCleared += (int) $logs->delete();
        }

        return ['replaced' => $replaced, 'protected' => $protected, 'logs_cleared' => $logsCleared];
    }

    private function isProtectedCard(time_card $card): bool
    {
        if (Schema::hasTable('time_card_audits')
            && time_card_audit::where('time_card_id', $card->id)
                ->whereIn('action', ['updated', 'adjusted', 'approved', 'rejected'])
                ->exists()
        ) {
            return true;
        }

        return over_time::where('time_cards_id', $card->id)
            ->whereNull('deleted_at')
            ->whereNotNull('status')
            ->where('status', '!=', 'pending')
            ->exists();
    }

    /** Same matching rules as TimeCardController::attendance (device IDs may be zero-padded). */
    private function resolveEmployee(string $rawEmpNo): ?employee
    {
        $rawEmpNo = trim($rawEmpNo);
        if ($rawEmpNo === '') {
            return null;
        }

        $employee = employee::where('attendance_employee_no', $rawEmpNo)->first();

        if (!$employee && ctype_digit($rawEmpNo)) {
            $unpadded = ltrim($rawEmpNo, '0');
            if ($unpadded !== '') {
                $employee = employee::whereRaw("TRIM(LEADING '0' FROM TRIM(attendance_employee_no)) = ?", [$unpadded])->first();
            }
        }

        if (!$employee && ctype_digit($rawEmpNo)) {
            $employee = employee::find((int) $rawEmpNo);
        }

        return $employee;
    }

    public function processPunch(HikvisionDevice $device, array $parsed, string $source, ?int $retryLogId = null): array
    {
        $eventAt = $parsed['event_at'] instanceof Carbon
            ? $parsed['event_at']
            : Carbon::parse($parsed['event_at']);

        // DB unique key is (device_id, serial_no). Error and unrostered rows are retried.
        if (!empty($parsed['serial_no'])) {
            $existing = HikvisionEventLog::where('device_id', $device->id)
                ->where('serial_no', $parsed['serial_no'])
                ->first();

            if ($existing && !in_array($existing->status, HikvisionEventLog::RETRYABLE_STATUSES, true)) {
                return ['status' => 'duplicate', 'message' => 'Event already processed'];
            }
            if ($existing) {
                $retryLogId = $retryLogId ?: $existing->id;
            }
        } elseif ($retryLogId) {
            $existing = HikvisionEventLog::where('device_id', $device->id)->find($retryLogId);
            if ($existing && !in_array($existing->status, HikvisionEventLog::RETRYABLE_STATUSES, true)) {
                return ['status' => 'duplicate', 'message' => 'Event already processed'];
            }
        }

        // Soft duplicate within 5 seconds for same employee on device
        $recent = HikvisionEventLog::where('device_id', $device->id)
            ->where('employee_no', $parsed['employee_no'])
            ->where('status', 'imported')
            ->whereBetween('event_time', [
                $eventAt->copy()->subSeconds(5),
                $eventAt->copy()->addSeconds(5),
            ])
            ->exists();

        if ($recent) {
            $this->rememberEventLog(
                $device,
                $parsed,
                $eventAt,
                $source,
                'skipped',
                'Duplicate within 5 seconds',
                null,
                $retryLogId
            );

            return ['status' => 'duplicate', 'message' => 'Duplicate within 5 seconds'];
        }

        $request = Request::create('/api/attendance', 'POST', [
            'empno' => $parsed['employee_no'],
            'date' => $parsed['date'],
            'time' => $parsed['time'],
        ]);

        try {
            $response = app(TimeCardController::class)->attendance($request);
            $statusCode = $response->getStatusCode();
            $payload = json_decode($response->getContent(), true);

            if ($statusCode === 201) {
                $timeCardId = $payload['data']['id'] ?? null;

                $this->rememberEventLog(
                    $device,
                    $parsed,
                    $eventAt,
                    $source,
                    'imported',
                    $payload['message'] ?? null,
                    $timeCardId,
                    $retryLogId
                );

                if (!empty($parsed['serial_no']) && $parsed['serial_no'] > (int) $device->last_serial_no) {
                    $device->update([
                        'last_serial_no' => $parsed['serial_no'],
                        'last_event_at' => now(),
                    ]);
                } else {
                    $device->update(['last_event_at' => now()]);
                }

                return ['status' => 'imported', 'time_card_id' => $timeCardId];
            }

            if ($statusCode === 409) {
                $this->rememberEventLog(
                    $device,
                    $parsed,
                    $eventAt,
                    $source,
                    'skipped',
                    $payload['message'] ?? 'Duplicate within 5 minutes',
                    null,
                    $retryLogId
                );

                return ['status' => 'duplicate', 'message' => $payload['message'] ?? null];
            }

            if ($this->isUnrosteredRejection($statusCode, is_array($payload) ? $payload : [])) {
                $messageText = (string) ($payload['message'] ?? 'No roster assigned for this employee on this date');
                $this->rememberEventLog(
                    $device,
                    $parsed,
                    $eventAt,
                    $source,
                    HikvisionEventLog::STATUS_UNROSTERED,
                    $messageText,
                    null,
                    $retryLogId
                );

                Log::info('Hikvision punch kept for review (no roster)', [
                    'device_id' => $device->id,
                    'employee_no' => $parsed['employee_no'],
                    'date' => $parsed['date'] ?? null,
                    'message' => $messageText,
                ]);

                return ['status' => 'unrostered', 'message' => $messageText];
            }

            $message = $payload['message'] ?? ($payload['errors'] ?? 'Attendance rejected');
            $messageText = is_array($message) ? json_encode($message) : (string) $message;

            $this->rememberEventLog(
                $device,
                $parsed,
                $eventAt,
                $source,
                'error',
                $messageText,
                null,
                $retryLogId
            );

            Log::info('Hikvision punch rejected', [
                'device_id' => $device->id,
                'employee_no' => $parsed['employee_no'],
                'message' => $messageText,
            ]);

            return ['status' => 'error', 'message' => $messageText];
        } catch (\Throwable $e) {
            Log::error('Hikvision punch failed', [
                'device_id' => $device->id,
                'employee_no' => $parsed['employee_no'],
                'error' => $e->getMessage(),
            ]);

            try {
                $this->rememberEventLog(
                    $device,
                    $parsed,
                    $eventAt,
                    $source,
                    'error',
                    $e->getMessage(),
                    null,
                    $retryLogId
                );
            } catch (\Throwable) {
                // ignore secondary log failure
            }

            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    /**
     * Upsert by (device_id, serial_no) — matches the unique index and lets error punches retry.
     */
    private function rememberEventLog(
        HikvisionDevice $device,
        array $parsed,
        Carbon $eventAt,
        string $source,
        string $status,
        ?string $message,
        ?int $timeCardId = null,
        ?int $retryLogId = null
    ): void {
        $attrs = [
            'employee_no' => $parsed['employee_no'] ?? null,
            'event_time' => $eventAt,
            'source' => $source,
            'time_card_id' => $timeCardId,
            'status' => $status,
            'message' => $message,
        ];

        $serial = $parsed['serial_no'] ?? null;
        if ($serial !== null && $serial !== '') {
            HikvisionEventLog::updateOrCreate(
                [
                    'device_id' => $device->id,
                    'serial_no' => (int) $serial,
                ],
                $attrs
            );

            return;
        }

        if ($retryLogId) {
            $existing = HikvisionEventLog::where('device_id', $device->id)->find($retryLogId);
            if ($existing) {
                $existing->fill($attrs)->save();

                return;
            }
        }

        HikvisionEventLog::create(array_merge([
            'device_id' => $device->id,
            'serial_no' => null,
        ], $attrs));
    }

    private function isUnrosteredRejection(int $statusCode, array $payload): bool
    {
        if ($statusCode !== 422) {
            return false;
        }
        $message = $payload['message'] ?? '';

        return is_string($message) && str_contains($message, 'No roster assigned');
    }

    /**
     * Punches the device recorded on a day with no roster, grouped by employee and date.
     *
     * @param  array{device_id?:int,employee_no?:string,employee_id?:int,from_date?:string,to_date?:string,ids?:array}  $filters
     */
    public function listUnrostered(array $filters = []): array
    {
        $logs = $this->unrosteredQuery($filters)
            ->with('device:id,name')
            ->orderBy('event_time')
            ->orderBy('id')
            ->get();

        $employees = $this->employeesByDeviceNumber($logs->pluck('employee_no')->filter()->unique()->all());

        $groups = [];
        foreach ($logs as $log) {
            $when = $log->event_time instanceof Carbon
                ? $log->event_time->copy()->timezone(config('app.timezone'))
                : Carbon::parse($log->event_time)->timezone(config('app.timezone'));
            $date = $when->toDateString();
            $empNo = (string) $log->employee_no;
            $key = $empNo.'|'.$date;
            if (!isset($groups[$key])) {
                $employee = $this->employeeForDeviceNumber($employees, $empNo);
                $groups[$key] = [
                    'employee_no' => $empNo,
                    'employee_id' => $employee?->id,
                    'employee_name' => $employee?->full_name,
                    'date' => $date,
                    'punch_count' => 0,
                    'punches' => [],
                ];
            }
            $groups[$key]['punch_count']++;
            $groups[$key]['punches'][] = [
                'id' => $log->id,
                'device_id' => $log->device_id,
                'device_name' => $log->device->name ?? null,
                'serial_no' => $log->serial_no,
                'time' => $when->format('H:i:s'),
                'event_time' => $when->toIso8601String(),
                'status' => $log->status,
                'message' => $log->message,
                'source' => $log->source,
            ];
        }

        return [
            'data' => array_values($groups),
            'total_punches' => $logs->count(),
            'total_days' => count($groups),
        ];
    }

    /**
     * Try unrostered punches again. A day that now has a roster becomes a time card.
     *
     * @param  array{device_id?:int,employee_no?:string,employee_id?:int,from_date?:string,to_date?:string,ids?:array}  $filters
     */
    public function reprocessUnrostered(array $filters = []): array
    {
        $logs = $this->unrosteredQuery($filters)
            ->with('device')
            ->orderBy('event_time')
            ->orderBy('serial_no')
            ->orderBy('id')
            ->get();

        $imported = 0;
        $still = 0;
        $skipped = 0;
        $failed = 0;
        $errors = [];

        foreach ($logs as $log) {
            $device = $log->device;
            if (!$device) {
                $failed++;
                $this->keepUnrosteredAfterFailedReprocess($log, 'Device missing');
                $still++;
                continue;
            }
            $eventAt = $log->event_time instanceof Carbon
                ? $log->event_time->copy()->timezone(config('app.timezone'))
                : Carbon::parse($log->event_time)->timezone(config('app.timezone'));
            $outcome = $this->processPunch($device, [
                'employee_no' => (string) $log->employee_no,
                'date' => $eventAt->toDateString(),
                'time' => $eventAt->format('H:i:s'),
                'event_at' => $eventAt,
                'serial_no' => $log->serial_no,
            ], $log->source ?: 'reprocess', $log->id);

            if ($outcome['status'] === 'imported') {
                $imported++;
            } elseif ($outcome['status'] === 'duplicate') {
                $skipped++;
            } elseif ($outcome['status'] === 'unrostered') {
                $still++;
            } else {
                $failed++;
                $message = (string) ($outcome['message'] ?? 'Could not import this punch');
                $this->keepUnrosteredAfterFailedReprocess($log, $message);
                $still++;
                $errors[] = $message;
            }
        }

        return [
            'matched' => $logs->count(),
            'imported' => $imported,
            'still_unrostered' => $still,
            'failed' => $failed,
            'skipped' => $skipped,
            'errors' => array_slice(array_values(array_unique($errors)), 0, 20),
        ];
    }

    /** A failed retry must stay on the review list. processPunch stores other failures as error. */
    private function keepUnrosteredAfterFailedReprocess(HikvisionEventLog $log, string $message): void
    {
        $log->refresh();
        if ($log->status === HikvisionEventLog::STATUS_UNROSTERED) {
            return;
        }
        $log->status = HikvisionEventLog::STATUS_UNROSTERED;
        $log->time_card_id = null;
        $log->message = $message;
        $log->save();
    }

    private function unrosteredQuery(array $filters)
    {
        $query = HikvisionEventLog::query()->where('status', HikvisionEventLog::STATUS_UNROSTERED);

        if (!empty($filters['device_id'])) {
            $query->where('device_id', (int) $filters['device_id']);
        }
        if (!empty($filters['ids']) && is_array($filters['ids'])) {
            $query->whereIn('id', array_map('intval', $filters['ids']));
        }
        if (!empty($filters['employee_no'])) {
            $this->constrainEmployeeNo($query, 'employee_no', trim((string) $filters['employee_no']));
        }
        if (!empty($filters['employee_id'])) {
            $employee = employee::find((int) $filters['employee_id']);
            if (!$employee) {
                $query->whereRaw('1 = 0');
            } else {
                $this->constrainEmployeeNo($query, 'employee_no', trim((string) $employee->attendance_employee_no));
            }
        }
        if (!empty($filters['from_date'])) {
            $query->where('event_time', '>=', Carbon::parse($filters['from_date'])->startOfDay());
        }
        if (!empty($filters['to_date'])) {
            $query->where('event_time', '<=', Carbon::parse($filters['to_date'])->endOfDay());
        }

        return $query;
    }

    /** Device IDs are often zero-padded ("0006") while HR stores "6". Only all-digit ids match. */
    private function constrainEmployeeNo($query, string $column, string $hrNo): void
    {
        $query->where(function ($inner) use ($column, $hrNo) {
            $inner->where($column, $hrNo);
            if (ctype_digit($hrNo) && ltrim($hrNo, '0') !== '' && $this->digitIdHasOneOwner((int) $hrNo)) {
                $inner->orWhere(function ($same) use ($column, $hrNo) {
                    $same->whereRaw($this->digitsOnlySql($column))
                        ->whereRaw($this->integerCast($column).' = ?', [(int) $hrNo]);
                });
            }
        });
    }

    /** @param  array<int, string>  $numbers */
    private function employeesByDeviceNumber(array $numbers)
    {
        $numbers = array_values(array_unique(array_filter(array_map(
            fn ($n) => trim((string) $n),
            $numbers
        ))));
        if ($numbers === []) {
            return ['exact' => collect(), 'bare' => collect()];
        }

        $numeric = [];
        foreach ($numbers as $number) {
            if (ctype_digit($number) && ltrim($number, '0') !== '') {
                $numeric[] = (int) $number;
            }
        }

        $employees = employee::query()->where(function ($query) use ($numbers, $numeric) {
            $query->whereIn('attendance_employee_no', $numbers);
            if ($numeric) {
                $placeholders = implode(',', array_fill(0, count($numeric), '?'));
                $query->orWhere(function ($same) use ($placeholders, $numeric) {
                    $same->whereRaw($this->digitsOnlySql('attendance_employee_no'))
                        ->whereRaw($this->integerCast('attendance_employee_no')." IN ({$placeholders})", $numeric);
                });
            }
        })->get();

        $exact = collect();
        $groups = [];
        foreach ($employees as $employee) {
            $number = trim((string) $employee->attendance_employee_no);
            $exact->put($number, $employee);
            if (ctype_digit($number) && ltrim($number, '0') !== '') {
                $groups[ltrim($number, '0')][] = $employee;
            }
        }
        $bare = collect();
        foreach ($groups as $key => $group) {
            if (count($group) === 1) {
                $bare->put((string) $key, $group[0]);
            }
        }

        return ['exact' => $exact, 'bare' => $bare];
    }

    private function employeeForDeviceNumber(array $index, string $deviceNo): ?employee
    {
        $deviceNo = trim($deviceNo);
        if ($index['exact']->has($deviceNo)) {
            return $index['exact']->get($deviceNo);
        }
        // An exact attendance number such as "6" must not also act as the padded form of "0006"
        // when another employee, such as "06", is the same integer.
        if (ctype_digit($deviceNo) && ltrim($deviceNo, '0') !== '') {
            $bare = ltrim($deviceNo, '0');
            if ($index['bare']->has($bare)) {
                return $index['bare']->get($bare);
            }
        }

        return null;
    }

    private function digitIdHasOneOwner(int $value): bool
    {
        return employee::query()
            ->whereRaw($this->digitsOnlySql('attendance_employee_no'))
            ->whereRaw($this->integerCast('attendance_employee_no').' = ?', [$value])
            ->count() === 1;
    }

    private function integerCast(string $column): string
    {
        return Schema::getConnection()->getDriverName() === 'mysql'
            ? 'CAST('.$column.' AS UNSIGNED)'
            : 'CAST('.$column.' AS INTEGER)';
    }

    /** True only when every character is a digit, so CAST cannot treat "6A" as 6. */
    private function digitsOnlySql(string $column): string
    {
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            return $column." REGEXP '^[0-9]+$'";
        }

        return $column." != '' AND ".$column." NOT GLOB '*[^0-9]*'";
    }
}
