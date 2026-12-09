<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BranchController extends Controller
{
    public function index(Request $request)
    {
        if (!Schema::hasTable('branches')) {
            return response()->json([]);
        }

        $query = Branch::query()
            ->leftJoin('companies as c', 'c.id', '=', 'branches.company_id')
            ->select('branches.*', 'c.name as company_name')
            ->orderBy('c.name')
            ->orderBy('branches.name');

        if (Schema::hasTable('organization_assignments') && Schema::hasColumn('organization_assignments', 'branch_id')) {
            $query->selectSub(
                DB::table('organization_assignments as oa')
                    ->join('employees as e', 'e.organization_assignment_id', '=', 'oa.id')
                    ->whereColumn('oa.branch_id', 'branches.id')
                    ->where(function ($q) {
                        $q->whereNull('e.is_active')->orWhere('e.is_active', 1);
                    })
                    ->selectRaw('COUNT(*)'),
                'employee_count'
            );
        }

        if ($request->filled('company_id')) {
            $query->where('branches.company_id', (int) $request->query('company_id'));
        }

        if ($request->boolean('active_only')) {
            $query->where('branches.is_active', true);
        }

        return response()->json($query->get());
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'company_id' => 'required|exists:companies,id',
            'name' => 'required|string|max:191',
            'code' => 'nullable|string|max:50',
            'is_active' => 'nullable|boolean',
        ]);

        $name = trim($validated['name']);
        if ($this->nameTaken((int) $validated['company_id'], $name)) {
            return response()->json(['message' => 'Branch already exists for this company.'], 409);
        }

        $branch = Branch::create([
            'company_id' => (int) $validated['company_id'],
            'name' => $name,
            'code' => isset($validated['code']) ? strtoupper(trim((string) $validated['code'])) ?: null : null,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
        ]);

        return response()->json($branch, 201);
    }

    public function update(Request $request, int $id)
    {
        $branch = Branch::findOrFail($id);
        $validated = $request->validate([
            'name' => 'required|string|max:191',
            'code' => 'nullable|string|max:50',
            'is_active' => 'nullable|boolean',
        ]);

        $name = trim($validated['name']);
        if ($this->nameTaken((int) $branch->company_id, $name, $branch->id)) {
            return response()->json(['message' => 'Branch already exists for this company.'], 409);
        }

        $branch->update([
            'name' => $name,
            'code' => array_key_exists('code', $validated)
                ? (strtoupper(trim((string) ($validated['code'] ?? ''))) ?: null)
                : $branch->code,
            'is_active' => array_key_exists('is_active', $validated)
                ? (bool) $validated['is_active']
                : $branch->is_active,
        ]);

        return response()->json($branch->fresh());
    }

    public function destroy(int $id)
    {
        $branch = Branch::findOrFail($id);

        $activeEmployees = 0;
        if (Schema::hasColumn('organization_assignments', 'branch_id')) {
            $activeEmployees = DB::table('organization_assignments as oa')
                ->join('employees as e', 'e.organization_assignment_id', '=', 'oa.id')
                ->where('oa.branch_id', $branch->id)
                ->where(function ($q) {
                    $q->whereNull('e.is_active')->orWhere('e.is_active', 1);
                })
                ->count();
        }

        if ($activeEmployees > 0) {
            return response()->json([
                'message' => "{$activeEmployees} active employee(s) are assigned to this branch. Move them first.",
            ], 409);
        }

        if (Schema::hasColumn('organization_assignments', 'branch_id')) {
            DB::table('organization_assignments')->where('branch_id', $branch->id)->update(['branch_id' => null]);
        }
        if (Schema::hasColumn('rosters', 'branch_id')) {
            DB::table('rosters')->where('branch_id', $branch->id)->update(['branch_id' => null]);
        }

        $branch->delete();

        return response()->json(['message' => 'Deleted successfully.']);
    }

    private function nameTaken(int $companyId, string $name, ?int $exceptId = null): bool
    {
        return Branch::where('company_id', $companyId)
            ->where('name', $name)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
    }
}
