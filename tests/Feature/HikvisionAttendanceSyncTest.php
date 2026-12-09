<?php

namespace Tests\Feature;

use App\Models\employee;
use App\Models\employment_type;
use App\Models\HikvisionDevice;
use App\Models\HikvisionEventLog;
use App\Models\organization_assignment;
use App\Models\Roster;
use App\Models\shifts;
use App\Models\time_card;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HikvisionAttendanceSyncTest extends TestCase
{
    private array $deviceCalls = [];

    protected function setUp(): void
    {
        // Device passwords are encrypted. Generate a process-local key so no APP_KEY is committed.
        if (getenv('APP_KEY') === false || getenv('APP_KEY') === '') {
            $key = 'base64:'.base64_encode(random_bytes(32));
            putenv('APP_KEY='.$key);
            $_ENV['APP_KEY'] = $key;
            $_SERVER['APP_KEY'] = $key;
        }

        parent::setUp();
        config([
            'hikvision.force_lan_mode' => '1',
            'app.debug' => true,
            'app.timezone' => 'Asia/Colombo',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00', 'Asia/Colombo'));
        Schema::dropAllTables();
        $this->createSchema();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_full_month_with_zero_total_matches_and_more_imports_every_day(): void
    {
        $this->seedEmployee();
        $this->assignRoster('2026-12-01', '2026-12-30');
        $device = $this->makeDevice();
        $events = $this->monthEvents();
        $this->fakeAcs($events, 'more-zero', 75);

        $response = $this->actingAs($this->hrUser())->postJson("/api/hikvision/devices/{$device->id}/sync", [
            'from_date' => '2026-12-01',
            'to_date' => '2026-12-30',
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.ok', true);
        $response->assertJsonPath('data.incomplete', false);
        $response->assertJsonPath('data.imported', 60);
        $response->assertJsonPath('data.unrostered', 0);

        $dates = $this->cardDates();
        $this->assertCount(30, $dates, 'Every day in the range must create a time card. Got: '.implode(', ', $dates));
        $this->assertSame('2026-12-01', $dates[0]);
        $this->assertSame('2026-12-30', $dates[29]);
        $this->assertSame(60, time_card::count());

        $fingerprint = array_values(array_filter(
            $this->deviceCalls,
            fn (array $cond) => (int) ($cond['minor'] ?? -1) === 38
        ));
        $this->assertGreaterThan(1, count($fingerprint), 'A full month must be read across more than one page');
        $this->assertCount(1, array_unique(array_column($fingerprint, 'searchID')));
        $this->assertSame(0, (int) $fingerprint[0]['searchResultPosition']);
        $this->assertSame(30, (int) $fingerprint[1]['searchResultPosition']);
        $this->assertFalse($fingerprint[0]['timeReverseOrder']);
    }

    public function test_page_failure_does_not_report_a_successful_sync(): void
    {
        $this->seedEmployee();
        $this->assignRoster('2026-12-01', '2026-12-30');
        $device = $this->makeDevice();
        $this->fakeAcs($this->monthEvents(), 'fail-second-page');

        $response = $this->actingAs($this->hrUser())->postJson("/api/hikvision/devices/{$device->id}/sync", [
            'from_date' => '2026-12-01',
            'to_date' => '2026-12-30',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('data.ok', false);
        $response->assertJsonPath('data.incomplete', true);
        $this->assertNotEmpty($response->json('data.errors'));
        $this->assertLessThan(30, count($this->cardDates()));
        $this->assertNotNull($device->fresh()->last_error);
        $this->assertNull($device->fresh()->last_sync_at);
    }

    public function test_safety_ceiling_fails_instead_of_truncating_the_month(): void
    {
        config(['hikvision.acs_safety_pages' => 1]);
        $this->seedEmployee();
        $this->assignRoster('2026-12-01', '2026-12-30');
        $device = $this->makeDevice();
        $this->fakeAcs($this->monthEvents(), 'more-zero');

        $response = $this->actingAs($this->hrUser())->postJson("/api/hikvision/devices/{$device->id}/sync", [
            'from_date' => '2026-12-01',
            'to_date' => '2026-12-30',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('data.incomplete', true);
        $this->assertStringContainsString('not fully read', (string) $response->json('data.message'));
        $this->assertLessThan(30, count($this->cardDates()));
    }

    public function test_unrostered_punches_are_kept_and_rostered_days_still_create_time_cards(): void
    {
        $employee = $this->seedEmployee();
        $this->assignRoster('2026-12-01', '2026-12-01');
        $device = $this->makeDevice();
        $events = [];
        $serial = 1;
        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $date) {
            foreach (['08:00:00', '17:00:00'] as $time) {
                $events[] = $this->event($serial, $date, $time);
                $serial++;
            }
        }
        $this->fakeAcs($events, 'single-page');

        $response = $this->actingAs($this->hrUser())->postJson("/api/hikvision/devices/{$device->id}/sync", [
            'from_date' => '2026-12-01',
            'to_date' => '2026-12-03',
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.imported', 2);
        $response->assertJsonPath('data.unrostered', 4);
        $response->assertJsonPath('data.skipped', 0);
        $this->assertSame(['2026-12-01'], $this->cardDates());
        $this->assertSame(2, time_card::whereDate('date', '2026-12-01')->count());
        $this->assertSame(0, time_card::whereDate('date', '2026-12-02')->count());
        $this->assertSame(4, HikvisionEventLog::where('status', 'unrostered')->count());

        $list = $this->actingAs($this->hrUser())->getJson('/api/hikvision/unrostered?employee_no=1001&from_date=2026-12-01&to_date=2026-12-03');
        $list->assertOk();
        $list->assertJsonPath('total_punches', 4);
        $list->assertJsonPath('total_days', 2);
        $dates = array_column($list->json('data'), 'date');
        sort($dates);
        $this->assertSame(['2026-12-02', '2026-12-03'], $dates);
        $this->assertSame($employee->id, $list->json('data.0.employee_id'));
        $this->assertSame('unrostered', $list->json('data.0.punches.0.status'));

        $this->assignRoster('2026-12-02', '2026-12-02');

        $again = $this->actingAs($this->hrUser())->postJson('/api/hikvision/unrostered/reprocess', [
            'employee_no' => '1001',
        ]);
        $again->assertOk();
        $again->assertJsonPath('data.imported', 2);
        $again->assertJsonPath('data.still_unrostered', 2);

        $this->assertSame(2, time_card::whereDate('date', '2026-12-02')->count());
        $this->assertSame(0, time_card::whereDate('date', '2026-12-03')->count());
        $this->assertSame(2, time_card::whereDate('date', '2026-12-01')->count());
        $this->assertSame(0, HikvisionEventLog::where('status', 'unrostered')->whereDate('event_time', '2026-12-02')->count());
        $this->assertSame(2, HikvisionEventLog::where('status', 'imported')->whereDate('event_time', '2026-12-02')->count());
        $this->assertSame(2, HikvisionEventLog::where('status', 'unrostered')->whereDate('event_time', '2026-12-03')->count());
    }

    public function test_incomplete_replace_does_not_delete_existing_punches(): void
    {
        $employee = $this->seedEmployee();
        $this->assignRoster('2026-12-01', '2026-12-30');
        $device = $this->makeDevice();
        $card = time_card::create([
            'employee_id' => $employee->id,
            'date' => '2026-12-01',
            'time' => '08:05:00',
            'entry' => '1',
            'status' => 'IN',
            'approval_status' => 'Active',
        ]);
        HikvisionEventLog::create([
            'device_id' => $device->id,
            'serial_no' => 9001,
            'employee_no' => '1001',
            'event_time' => '2026-12-01 08:05:00',
            'source' => 'sync',
            'time_card_id' => $card->id,
            'status' => 'imported',
        ]);
        $this->fakeAcs($this->monthEvents(), 'fail-second-page');

        $response = $this->actingAs($this->hrUser())->postJson("/api/hikvision/devices/{$device->id}/sync", [
            'from_date' => '2026-12-01',
            'to_date' => '2026-12-30',
            'replace' => true,
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('data.incomplete', true);
        $response->assertJsonPath('data.replaced', 0);
        $response->assertJsonPath('data.imported', 0);
        $this->assertNull($card->fresh()->deleted_at);
        $this->assertSame(1, time_card::count());
    }

    public function test_padded_device_id_matches_the_hr_employee(): void
    {
        $employee = $this->seedEmployee();
        $employee->attendance_employee_no = '6';
        $employee->save();
        $device = $this->makeDevice();
        HikvisionEventLog::create([
            'device_id' => $device->id,
            'serial_no' => 1,
            'employee_no' => '0006',
            'event_time' => '2026-12-02 08:00:00',
            'source' => 'sync',
            'status' => 'unrostered',
            'message' => 'No roster assigned for this employee on this date',
        ]);

        $list = $this->actingAs($this->hrUser())->getJson('/api/hikvision/unrostered?employee_id='.$employee->id);
        $list->assertOk();
        $list->assertJsonPath('total_punches', 1);
        $list->assertJsonPath('data.0.employee_no', '0006');
        $list->assertJsonPath('data.0.employee_id', $employee->id);
        $list->assertJsonPath('data.0.employee_name', 'Amal Perera');

        $byNumber = $this->actingAs($this->hrUser())->getJson('/api/hikvision/unrostered?employee_no=6');
        $byNumber->assertOk();
        $byNumber->assertJsonPath('total_punches', 1);

        $this->assignRoster('2026-12-02', '2026-12-02');
        $again = $this->actingAs($this->hrUser())->postJson('/api/hikvision/unrostered/reprocess', [
            'employee_id' => $employee->id,
        ]);
        $again->assertOk();
        $again->assertJsonPath('data.matched', 1);
    }

    public function test_digit_match_does_not_include_ids_that_only_start_with_the_number(): void
    {
        $employee = $this->seedEmployee();
        $employee->attendance_employee_no = '6';
        $employee->save();
        $orgId = $employee->organization_assignment_id;
        $typeId = $employee->employment_type_id;
        $other = employee::create([
            'title' => 'Ms',
            'attendance_employee_no' => '6A',
            'epf' => 'EPF6A',
            'nic' => '600100100V',
            'dob' => '1991-01-01',
            'gender' => 'female',
            'name_with_initials' => 'B. Silva',
            'full_name' => 'Bima Silva',
            'is_active' => true,
            'employment_type_id' => $typeId,
            'organization_assignment_id' => $orgId,
        ]);
        $device = $this->makeDevice();
        foreach (['0006', '6A', '6-2'] as $index => $number) {
            HikvisionEventLog::create([
                'device_id' => $device->id,
                'serial_no' => $index + 1,
                'employee_no' => $number,
                'event_time' => '2026-12-02 08:0'.$index.':00',
                'source' => 'sync',
                'status' => 'unrostered',
                'message' => 'No roster assigned for this employee on this date',
            ]);
        }

        $list = $this->actingAs($this->hrUser())->getJson('/api/hikvision/unrostered?employee_id='.$employee->id);
        $list->assertOk();
        $list->assertJsonPath('total_punches', 1);
        $list->assertJsonPath('data.0.employee_no', '0006');
        $list->assertJsonPath('data.0.employee_name', 'Amal Perera');

        $all = $this->actingAs($this->hrUser())->getJson('/api/hikvision/unrostered');
        $all->assertOk();
        $names = [];
        foreach ($all->json('data') as $row) {
            $names[$row['employee_no']] = $row['employee_name'];
        }
        $this->assertSame('Amal Perera', $names['0006']);
        $this->assertSame('Bima Silva', $names['6A']);
        $this->assertNull($names['6-2']);
        $this->assertSame($other->id, collect($all->json('data'))->firstWhere('employee_no', '6A')['employee_id']);

        $again = $this->actingAs($this->hrUser())->postJson('/api/hikvision/unrostered/reprocess', [
            'employee_id' => $employee->id,
        ]);
        $again->assertOk();
        $again->assertJsonPath('data.matched', 1);
    }

    public function test_ambiguous_zero_padding_is_not_given_to_one_employee(): void
    {
        $six = $this->seedEmployee();
        $six->attendance_employee_no = '6';
        $six->save();
        $other = employee::create([
            'title' => 'Ms',
            'attendance_employee_no' => '06',
            'epf' => 'EPF06',
            'nic' => '600200200V',
            'dob' => '1992-02-02',
            'gender' => 'female',
            'name_with_initials' => 'C. Fernando',
            'full_name' => 'Chami Fernando',
            'is_active' => true,
            'employment_type_id' => $six->employment_type_id,
            'organization_assignment_id' => $six->organization_assignment_id,
        ]);
        $device = $this->makeDevice();
        foreach ([['0006', 1], ['6', 2], ['06', 3]] as [$number, $serial]) {
            HikvisionEventLog::create([
                'device_id' => $device->id,
                'serial_no' => $serial,
                'employee_no' => $number,
                'event_time' => '2026-12-02 09:0'.$serial.':00',
                'source' => 'sync',
                'status' => 'unrostered',
                'message' => 'No roster assigned for this employee on this date',
            ]);
        }

        $all = $this->actingAs($this->hrUser())->getJson('/api/hikvision/unrostered');
        $names = [];
        foreach ($all->json('data') as $row) {
            $names[$row['employee_no']] = $row['employee_name'];
        }
        $this->assertSame('Amal Perera', $names['6']);
        $this->assertSame('Chami Fernando', $names['06']);
        $this->assertNull($names['0006']);

        $onlySix = $this->actingAs($this->hrUser())->getJson('/api/hikvision/unrostered?employee_id='.$six->id);
        $onlySix->assertJsonPath('total_punches', 1);
        $onlySix->assertJsonPath('data.0.employee_no', '6');

        $onlyPadded = $this->actingAs($this->hrUser())->getJson('/api/hikvision/unrostered?employee_id='.$other->id);
        $onlyPadded->assertJsonPath('total_punches', 1);
        $onlyPadded->assertJsonPath('data.0.employee_no', '06');
    }

    public function test_nearby_imported_punch_clears_the_unrostered_review_row(): void
    {
        $employee = $this->seedEmployee();
        $device = $this->makeDevice();
        $card = time_card::create([
            'employee_id' => $employee->id,
            'date' => '2026-12-02',
            'time' => '08:00:00',
            'entry' => '1',
            'status' => 'IN',
            'approval_status' => 'Active',
        ]);
        HikvisionEventLog::create([
            'device_id' => $device->id,
            'serial_no' => 1,
            'employee_no' => '1001',
            'event_time' => '2026-12-02 08:00:00',
            'source' => 'sync',
            'time_card_id' => $card->id,
            'status' => 'imported',
        ]);
        $review = HikvisionEventLog::create([
            'device_id' => $device->id,
            'serial_no' => 2,
            'employee_no' => '1001',
            'event_time' => '2026-12-02 08:00:03',
            'source' => 'sync',
            'status' => 'unrostered',
            'message' => 'No roster assigned for this employee on this date',
        ]);

        $response = $this->actingAs($this->hrUser())->postJson('/api/hikvision/unrostered/reprocess', [
            'employee_no' => '1001',
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.skipped', 1);
        $response->assertJsonPath('data.still_unrostered', 0);
        $this->assertSame('skipped', $review->fresh()->status);
        $this->assertSame(0, HikvisionEventLog::where('status', 'unrostered')->count());
    }

    public function test_failed_reprocess_keeps_the_punch_on_the_review_list(): void
    {
        $device = $this->makeDevice();
        $review = HikvisionEventLog::create([
            'device_id' => $device->id,
            'serial_no' => 3,
            'employee_no' => 'NOBODY',
            'event_time' => '2026-12-04 08:00:00',
            'source' => 'sync',
            'status' => 'unrostered',
            'message' => 'No roster assigned for this employee on this date',
        ]);

        $response = $this->actingAs($this->hrUser())->postJson('/api/hikvision/unrostered/reprocess');

        $response->assertOk();
        $response->assertJsonPath('data.failed', 1);
        $response->assertJsonPath('data.still_unrostered', 1);
        $response->assertJsonPath('data.imported', 0);
        $this->assertStringContainsString('remain in the review list', (string) $response->json('message'));
        $this->assertSame('unrostered', $review->fresh()->status);
    }

    private function hrUser(): User
    {
        $user = new User();
        $user->forceFill([
            'id' => 1,
            'name' => 'HR',
            'email' => 'hr@example.com',
            'role' => 'hr',
        ]);

        return $user;
    }

    private function seedEmployee(): employee
    {
        $type = new employment_type();
        $type->name = 'Permanent';
        $type->save();
        $org = organization_assignment::create([
            'company_id' => \App\Models\company::create([
                'name' => 'Eximius',
                'company_code' => 'EXI',
            ])->id,
            'is_active' => true,
        ]);

        return employee::create([
            'title' => 'Mr',
            'attendance_employee_no' => '1001',
            'epf' => 'EPF1001',
            'nic' => '100100100V',
            'dob' => '1990-01-01',
            'gender' => 'male',
            'name_with_initials' => 'A. Perera',
            'full_name' => 'Amal Perera',
            'is_active' => true,
            'employment_type_id' => $type->id,
            'organization_assignment_id' => $org->id,
        ]);
    }

    private function assignRoster(string $from, string $to): void
    {
        $shift = shifts::query()->first() ?? shifts::create([
            'shift_code' => 'DAY',
            'shift_description' => 'Day',
            'start_time' => '08:00:00',
            'end_time' => '17:00:00',
        ]);
        $employee = employee::where('attendance_employee_no', '1001')->first()
            ?? employee::query()->firstOrFail();

        Roster::create([
            'roster_id' => 'daily',
            'shift_code' => $shift->id,
            'employee_id' => $employee->id,
            'date_from' => $from,
            'date_to' => $to,
            'status' => 'Active',
            'is_recurring' => true,
        ]);
    }

    private function makeDevice(): HikvisionDevice
    {
        $device = new HikvisionDevice([
            'name' => 'Gate',
            'ip_address' => '203.0.113.10',
            'port' => 443,
            'username' => 'admin',
            'is_active' => true,
            'polling_enabled' => true,
            'webhook_enabled' => false,
        ]);
        $device->password = 'test-password';
        $device->save();

        return $device;
    }

    /** @return array<int, array<string, mixed>> */
    private function monthEvents(): array
    {
        $events = [];
        $serial = 1;
        for ($day = 1; $day <= 30; $day++) {
            $date = sprintf('2026-12-%02d', $day);
            foreach (['08:00:00', '17:00:00'] as $time) {
                $events[] = $this->event($serial, $date, $time);
                $serial++;
            }
        }

        return $events;
    }

    private function event(int $serial, string $date, string $time, string $employeeNo = '1001'): array
    {
        return [
            'serialNo' => $serial,
            'time' => "{$date}T{$time}+05:30",
            'employeeNoString' => $employeeNo,
            'minor' => 38,
            'major' => 5,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $events
     */
    private function fakeAcs(array $events, string $mode, ?int $unsupportedMinor = null): void
    {
        $this->deviceCalls = [];
        Http::fake(function ($request) use ($events, $mode, $unsupportedMinor) {
            $body = $request->data();
            if (!is_array($body) || !isset($body['AcsEventCond'])) {
                $decoded = json_decode($request->body(), true);
                $body = is_array($decoded) ? $decoded : [];
            }
            $cond = $body['AcsEventCond'] ?? [];
            $this->deviceCalls[] = $cond;
            $minor = (int) ($cond['minor'] ?? -1);
            $position = (int) ($cond['searchResultPosition'] ?? 0);

            if ($unsupportedMinor !== null && $minor === $unsupportedMinor) {
                return Http::response(['message' => 'not supported'], 400);
            }
            if ($minor !== 38) {
                return Http::response([
                    'AcsEvent' => [
                        'responseStatusStrg' => 'NO MATCH',
                        'numOfMatches' => 0,
                        'totalMatches' => 0,
                        'InfoList' => [],
                    ],
                ], 200);
            }
            if ($mode === 'fail-second-page' && $position > 0) {
                return Http::response(['message' => 'device busy'], 500);
            }

            $page = array_slice($events, $position, 30);
            $more = ($position + count($page)) < count($events);
            $status = $mode === 'single-page' || !$more ? 'OK' : 'MORE';

            return Http::response([
                'AcsEvent' => [
                    'responseStatusStrg' => $status,
                    'numOfMatches' => count($page),
                    'totalMatches' => 0,
                    'InfoList' => $page,
                ],
            ], 200);
        });
    }

    /** @return string[] */
    private function cardDates(): array
    {
        return time_card::query()
            ->orderBy('date')
            ->pluck('date')
            ->map(fn ($date) => substr((string) $date, 0, 10))
            ->unique()
            ->values()
            ->all();
    }

    private function createSchema(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('company_code')->nullable();
            $table->string('name');
            $table->string('attendance_process')->nullable();
            $table->text('process_config')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('employment_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('organization_assignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('sub_department_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();
            $table->string('attendance_employee_no')->nullable();
            $table->string('epf')->nullable();
            $table->string('nic')->nullable();
            $table->date('dob')->nullable();
            $table->string('gender')->nullable();
            $table->string('name_with_initials')->nullable();
            $table->string('full_name')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('employment_type_id')->nullable();
            $table->unsignedBigInteger('organization_assignment_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('compensation', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->boolean('ot_active')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->string('shift_code')->nullable();
            $table->string('shift_description')->nullable();
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('rosters', function (Blueprint $table) {
            $table->id();
            $table->string('roster_id')->nullable();
            $table->unsignedBigInteger('shift_code')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('sub_department_id')->nullable();
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            $table->string('status')->nullable();
            $table->boolean('is_recurring')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('time_cards', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->dateTime('fingerprint_clock')->nullable();
            $table->time('time')->nullable();
            $table->date('date')->nullable();
            $table->string('working_hours')->nullable();
            $table->string('entry')->nullable();
            $table->string('status')->nullable();
            $table->string('approval_status')->nullable();
            $table->date('actual_date')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('hikvision_devices', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('model')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('ip_address');
            $table->unsignedSmallInteger('port')->default(80);
            $table->string('username')->default('admin');
            $table->text('password_encrypted');
            $table->unsignedBigInteger('company_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('webhook_enabled')->default(true);
            $table->boolean('polling_enabled')->default(true);
            $table->string('webhook_token', 64)->unique();
            $table->unsignedBigInteger('last_serial_no')->default(0);
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamp('last_event_at')->nullable();
            $table->timestamp('agent_last_seen_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
        Schema::create('hikvision_event_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('device_id');
            $table->unsignedBigInteger('serial_no')->nullable();
            $table->string('employee_no')->nullable();
            $table->timestamp('event_time');
            $table->string('source', 20);
            $table->unsignedBigInteger('time_card_id')->nullable();
            $table->string('status', 30)->default('processed');
            $table->text('message')->nullable();
            $table->timestamps();
            $table->unique(['device_id', 'serial_no']);
        });
    }
}
