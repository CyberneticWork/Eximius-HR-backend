<?php

namespace App\Http\Controllers;

use App\Models\absence;
use Carbon\Carbon;
use App\Models\company;
use App\Models\employee;
use App\Models\time_card;
use App\Models\departments;
use App\Models\designation;
use Illuminate\Http\Request;
use App\Models\sub_departments;
use App\Models\organization_assignment;
use App\Services\CompanyHostScope;
use App\Services\ContractEmployeeScope;
use Illuminate\Support\Facades\Schema;

class ApiDataController extends Controller
{
    public function companies(Request $request)
    {
        $query = CompanyHostScope::apply(company::query(), $request);
        $companies = $query->withCount(['employees as employees_count' => function ($q) {
            ContractEmployeeScope::exclude($q);
        }])->get()->map(function ($company) {
            $displayName = trim(($company->company_code ? $company->company_code : '') . ($company->company_code && $company->name ? ' - ' : '') . ($company->name ?: ''));

            return [
                'id' => $company->id,
                'name' => $company->name,
                'company_code' => $company->company_code,
                'company_label' => $displayName ?: $company->name,
                'display_name' => $displayName ?: $company->name,
                'location' => $company->location,
                'employees' => $company->employees_count,
                'established' => $company->established,
                'nopay_working_days' => $company->nopay_working_days,
                'slug' => $company->slug,
                'frontend_host' => $company->frontend_host,
                'org_group' => $company->org_group,
                'logo_url' => $company->logo_url,
                'theme_primary' => $company->theme_primary,
                'theme_secondary' => $company->theme_secondary,
                'theme_accent' => $company->theme_accent,
                'late_attendance_policy_enabled' => (bool) ($company->late_attendance_policy_enabled ?? false),
                'portal_active' => (bool) ($company->portal_active ?? false),
                'attendance_process' => $company->attendance_process ?? 'spm_standard',
                'process_config' => $company->process_config ?? null,
            ];
        });
        return response()->json($companies, 200);
    }

    public function departments(Request $request)
    {
        $companyIds = CompanyHostScope::apply(company::query(), $request)->pluck('id');
        $departments = departments::with('company')
            ->whereIn('company_id', $companyIds)
            ->get()
            ->map(function ($dept) {
            // Count employees for this department
            $employeeCount = organization_assignment::where('department_id', $dept->id)
                ->pluck('id')
                ->pipe(function ($assignmentIds) {
                    return employee::whereIn('organization_assignment_id', $assignmentIds)->excludeContract()->count();
                });

            return [
                'id' => $dept->id,
                'name' => $dept->name,
                // 'code' => null,
                // 'manager' => null,
                'employees' => $employeeCount,
                'company_id' => $dept->company_id,
                'company_name' => $dept->company ? $dept->company->name : null,
                'subdepartments' => [], // Will be filled in frontend
            ];
        });
        return response()->json($departments, 200);
    }

    public function subDepartments(Request $request)
    {
        $companyIds = CompanyHostScope::apply(company::query(), $request)->pluck('id');
        $subDepartments = sub_departments::with('department')
            ->whereHas('department', function ($q) use ($companyIds) {
                $q->whereIn('company_id', $companyIds);
            })
            ->get()
            ->map(function ($sub) {
            // Count employees for this sub-department
            $employeeCount = organization_assignment::where('sub_department_id', $sub->id)
                ->pluck('id')
                ->pipe(function ($assignmentIds) {
                    return employee::whereIn('organization_assignment_id', $assignmentIds)->excludeContract()->count();
                });

            return [
                'id' => $sub->id,
                'name' => $sub->name,
                // 'manager' => null,
                'employees' => $employeeCount,
                'department_id' => $sub->department_id,
                'department_name' => $sub->department ? $sub->department->name : null,
            ];
        });
        return response()->json($subDepartments, 200);
    }

    public function designations()
    {
        // Assuming you have a Designation model
        $designations = designation::all();
        return response()->json($designations, 200);
    }

    public function addNewDesignation(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255|unique:designations,name',
        ]);

        $designation = designation::create([
            'name' => $request->name,
        ]);

        return response()->json(['message' => 'Designation added successfully', 'designation' => $designation], 201);
    }

    public function companiesById($id)
    {
        $company = company::find($id);
        return response()->json($company, 200);
    }

    public function departmentsById($id)
    {
        $department = departments::where('company_id', $id)
            ->whereNull('deleted_at')
            ->get(['id', 'name', 'company_id']);
        return response()->json($department, 200);
    }

    public function subDepartmentsById($id)
    {
        $subDepartment = sub_departments::where('department_id', $id)
            ->whereNull('deleted_at')
            ->get(['id', 'name', 'department_id']);
        return response()->json($subDepartment, 200);
    }

    /**
     * Active staff for roster pickers (includes contract; hides only explicitly inactive).
     */
    private function rosterEmployeesQuery()
    {
        return employee::query()
            ->where(function ($q) {
                $q->where('is_active', 1)
                    ->orWhere('is_active', true)
                    ->orWhereNull('is_active');
            })
            ->orderBy('full_name');
    }

    private function rosterEmployeeColumns(): array
    {
        return [
            'id',
            'full_name',
            'name_with_initials',
            'attendance_employee_no',
            'epf',
            'nic',
            'organization_assignment_id',
        ];
    }

    public function employeesByDepartment(Request $request, $id)
    {
        $department = departments::find($id);
        if (!$department) {
            return response()->json(['message' => 'Department not found'], 404);
        }

        $companyId = $request->query('company_id');
        $branchId = $request->query('branch_id');

        $employees = $this->rosterEmployeesQuery()
            ->whereHas('organizationAssignment', function ($query) use ($id, $companyId, $branchId) {
                $query->where('department_id', $id);
                if ($companyId) {
                    $query->where('company_id', $companyId);
                }
                if ($branchId && Schema::hasColumn('organization_assignments', 'branch_id')) {
                    $query->where('branch_id', $branchId);
                }
            })
            ->get($this->rosterEmployeeColumns());

        return response()->json($employees, 200);
    }

    public function employeesBySubDepartment(Request $request, $id)
    {
        $subDepartment = sub_departments::find($id);
        if (!$subDepartment) {
            return response()->json(['message' => 'Sub-department not found'], 404);
        }

        $companyId = $request->query('company_id');
        $departmentId = $request->query('department_id');
        $branchId = $request->query('branch_id');

        $employees = $this->rosterEmployeesQuery()
            ->whereHas('organizationAssignment', function ($query) use ($id, $companyId, $departmentId, $branchId) {
                $query->where('sub_department_id', $id);
                if ($departmentId) {
                    $query->where('department_id', $departmentId);
                }
                if ($companyId) {
                    $query->where('company_id', $companyId);
                }
                if ($branchId && Schema::hasColumn('organization_assignments', 'branch_id')) {
                    $query->where('branch_id', $branchId);
                }
            })
            ->get($this->rosterEmployeeColumns());

        return response()->json($employees, 200);
    }

    public function employeesByCompany(Request $request, $id)
    {
        $company = company::find($id);
        if (!$company) {
            return response()->json(['message' => 'Company not found'], 404);
        }

        $branchId = $request->query('branch_id');

        // Roster company-wise needs every staff member under the company
        // (including contract / unset active flags). Soft-deleted rows stay hidden.
        $employees = $this->rosterEmployeesQuery()
            ->whereHas('organizationAssignment', function ($query) use ($id, $branchId) {
                $query->where('company_id', $id);
                if ($branchId && Schema::hasColumn('organization_assignments', 'branch_id')) {
                    $query->where('branch_id', $branchId);
                }
            })
            ->get($this->rosterEmployeeColumns());

        return response()->json($employees, 200);
    }

    public function Absentees()
    {
        $employeeIdsWithRosters = employee::whereHas('rosters')->excludeContract()->pluck('id')->toArray();
        $presentEmployees = time_card::distinct()->pluck('employee_id')->toArray();
        $absentEmployeeIds = array_diff($employeeIdsWithRosters, $presentEmployees);

        $today = Carbon::today()->toDateString();

        foreach ($absentEmployeeIds as $employeeId) {
            absence::updateOrCreate(
                [
                    'employee_id' => $employeeId,
                    'date' => $today, // Unique composite key
                ],
                [
                    'reason' => null, // Update reason if needed
                    'updated_at' => Carbon::now(),
                ]
            );
        }

        return response()->json([
            'absent_employees' => $absentEmployeeIds,
            'message' => 'Absent employees stored without duplicates!'
        ], 200);
    }
}
