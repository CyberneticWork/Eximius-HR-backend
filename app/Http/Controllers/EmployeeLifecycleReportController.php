<?php

namespace App\Http\Controllers;

use App\Models\employee;
use App\Models\Resignation;
use App\Services\CompanyProcessSettings;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Hilburn HR lifecycle reports: recruitment, resignation, birthday.
 */
class EmployeeLifecycleReportController extends Controller
{
    public function recruitment(Request $request)
    {
        if ($denied = $this->denyWithoutPack($request)) {
            return $denied;
        }

        $from = $request->query('from') ?: $request->query('date_from');
        $to = $request->query('to') ?: $request->query('date_to');
        $companyId = $request->query('company_id');

        $query = $this->baseQuery()->orderBy('full_name');

        $query->whereHas('organizationAssignment', function ($q) use ($from, $to, $companyId) {
            if ($companyId) {
                $q->where('company_id', $companyId);
            }
            $q->whereNotNull('date_of_joining');
            if ($from) {
                $q->whereDate('date_of_joining', '>=', $from);
            }
            if ($to) {
                $q->whereDate('date_of_joining', '<=', $to);
            }
        });

        $rows = $query->get()
            ->map(fn ($emp) => $this->mapEmployee($emp, 'recruitment'))
            ->sortBy('date_of_joining')
            ->values();

        return response()->json([
            'data' => $rows,
            'filter' => ['from' => $from, 'to' => $to, 'company_id' => $companyId],
            'total' => $rows->count(),
        ]);
    }

    /**
     * Resignations: approved resignation requests and/or organization_assignments.date_of_resigning
     * falling inside the requested range.
     */
    public function resignation(Request $request)
    {
        if ($denied = $this->denyWithoutPack($request)) {
            return $denied;
        }

        $from = $request->query('from') ?: $request->query('date_from');
        $to = $request->query('to') ?: $request->query('date_to');
        $companyId = $request->query('company_id');

        $resignationQuery = Resignation::query()->where('status', 'approved');
        $dateExpr = 'COALESCE(last_working_day, resigning_date)';
        if ($from) {
            $resignationQuery->whereRaw("$dateExpr >= ?", [$from]);
        }
        if ($to) {
            $resignationQuery->whereRaw("$dateExpr <= ?", [$to]);
        }
        $approvedInRange = $resignationQuery
            ->orderByDesc('id')
            ->get(['id', 'employee_id', 'resigning_date', 'last_working_day', 'resignation_reason', 'status', 'processed_at'])
            ->groupBy('employee_id')
            ->map->first();

        $query = $this->baseQuery()->orderBy('full_name');
        $query->where(function ($outer) use ($from, $to, $companyId, $approvedInRange) {
            $outer->whereHas('organizationAssignment', function ($q) use ($from, $to) {
                $q->whereNotNull('date_of_resigning');
                if ($from) {
                    $q->whereDate('date_of_resigning', '>=', $from);
                }
                if ($to) {
                    $q->whereDate('date_of_resigning', '<=', $to);
                }
            });
            if ($approvedInRange->isNotEmpty()) {
                $outer->orWhereIn('id', $approvedInRange->keys()->all());
            }
        });

        if ($companyId) {
            $query->whereHas('organizationAssignment', fn ($q) => $q->where('company_id', $companyId));
        }

        $employees = $query->get();

        // Approved request (any date) for employees matched only by the org date.
        $missing = $employees->pluck('id')->diff($approvedInRange->keys());
        $approvedOther = $missing->isEmpty()
            ? collect()
            : Resignation::query()
                ->where('status', 'approved')
                ->whereIn('employee_id', $missing->all())
                ->orderByDesc('id')
                ->get(['id', 'employee_id', 'resigning_date', 'last_working_day', 'resignation_reason', 'status', 'processed_at'])
                ->groupBy('employee_id')
                ->map->first();

        $rows = $employees->map(function ($emp) use ($approvedInRange, $approvedOther) {
            $row = $this->mapEmployee($emp, 'resignation');
            $req = $approvedInRange->get($emp->id) ?? $approvedOther->get($emp->id);
            $row['resignation_request_date'] = $req?->resigning_date?->toDateString();
            $row['last_working_day'] = $req?->last_working_day?->toDateString();
            $row['resignation_status'] = $req ? 'Approved' : 'Recorded';
            $row['resigned_reason'] = $row['resigned_reason'] ?: $req?->resignation_reason;
            $row['date_of_resigning'] = $row['date_of_resigning']
                ?: ($req?->last_working_day ?? $req?->resigning_date)?->toDateString();

            return $row;
        })->sortBy('date_of_resigning')->values();

        return response()->json([
            'data' => $rows,
            'filter' => ['from' => $from, 'to' => $to, 'company_id' => $companyId],
            'total' => $rows->count(),
        ]);
    }

    public function birthday(Request $request)
    {
        if ($denied = $this->denyWithoutPack($request)) {
            return $denied;
        }

        $month = (int) ($request->query('month') ?: Carbon::now()->month);
        if ($month < 1 || $month > 12) {
            return response()->json(['message' => 'month must be between 1 and 12.'], 422);
        }
        $dayFrom = $request->query('day_from');
        $dayTo = $request->query('day_to');
        $companyId = $request->query('company_id');
        $activeOnly = filter_var($request->query('active_only', true), FILTER_VALIDATE_BOOLEAN);

        $query = $this->baseQuery()
            ->whereNotNull('dob')
            ->whereMonth('dob', $month)
            ->orderByRaw('DAY(dob)')
            ->orderBy('full_name');

        if ($activeOnly) {
            $query->where(function ($q) {
                $q->where('is_active', 1)->orWhere('is_active', true);
            });
        }
        if ($dayFrom) {
            $query->whereDay('dob', '>=', (int) $dayFrom);
        }
        if ($dayTo) {
            $query->whereDay('dob', '<=', (int) $dayTo);
        }
        if ($companyId) {
            $query->whereHas('organizationAssignment', fn ($q) => $q->where('company_id', $companyId));
        }

        $rows = $query->get()->map(fn ($emp) => $this->mapEmployee($emp, 'birthday'))->values();

        return response()->json([
            'data' => $rows,
            'filter' => [
                'month' => $month,
                'day_from' => $dayFrom,
                'day_to' => $dayTo,
                'company_id' => $companyId,
                'active_only' => $activeOnly,
            ],
            'total' => $rows->count(),
        ]);
    }

    private function baseQuery()
    {
        $relations = [
            'organizationAssignment.company:id,name,company_code',
            'organizationAssignment.department:id,name',
            'organizationAssignment.designation:id,name',
        ];
        if ($this->hasBranches()) {
            $relations[] = 'organizationAssignment.branch:id,name,code';
        }

        return employee::with($relations)->excludeContract();
    }

    private function hasBranches(): bool
    {
        return Schema::hasTable('branches') && Schema::hasColumn('organization_assignments', 'branch_id');
    }

    private function denyWithoutPack(Request $request)
    {
        $companyId = $request->query('company_id');
        if ($companyId && !CompanyProcessSettings::usesHilburnHr((int) $companyId)) {
            return response()->json(['message' => 'Hilburn HR pack is not enabled for this company.'], 403);
        }

        return null;
    }

    private function mapEmployee(employee $emp, string $mode): array
    {
        $org = $emp->organizationAssignment;

        $row = [
            'id' => $emp->id,
            'epf' => $emp->epf,
            'emp_no' => $emp->attendance_employee_no,
            'name' => $emp->full_name ?: $emp->name_with_initials,
            'company' => $org?->company?->name,
            'company_code' => $org?->company?->company_code,
            'branch' => $this->hasBranches() ? $org?->branch?->name : null,
            'department' => $org?->department?->name,
            'designation' => $org?->designation?->name,
            'date_of_joining' => $this->fmtDate($org?->date_of_joining),
            'is_active' => (bool) $emp->is_active,
        ];

        if ($mode === 'resignation') {
            $row['date_of_resigning'] = $this->fmtDate($org?->date_of_resigning);
            $row['resigned_reason'] = $org?->resigned_reason;
        }

        if ($mode === 'birthday') {
            $row['dob'] = $this->fmtDate($emp->dob);
            $row['birthday_day'] = $emp->dob ? Carbon::parse($emp->dob)->day : null;
        }

        return $row;
    }

    private function fmtDate(mixed $date): ?string
    {
        if (!$date) {
            return null;
        }
        try {
            return Carbon::parse($date)->toDateString();
        } catch (\Throwable) {
            return (string) $date;
        }
    }
}
