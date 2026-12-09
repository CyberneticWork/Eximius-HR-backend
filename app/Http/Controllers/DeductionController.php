<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\deduction; // Assuming you have a Deduction model
use App\Services\SalaryAdvanceService;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\DeductionTemplateExport;
use App\Imports\DeductionImport;
use Throwable;

class DeductionController extends Controller
{
    private function hasDeductFromColumn(): bool
    {
        return Schema::hasColumn('deductions', 'deduct_from');
    }

    /** Strip / set deduct_from only when the live DB has that column (pre-migrate safe). */
    private function applyDeductFrom(array $data, ?string $codeFallback = null): array
    {
        if (!$this->hasDeductFromColumn()) {
            unset($data['deduct_from']);

            return $data;
        }

        $isAdvance = SalaryAdvanceService::isNamedAdvanceDeduction($data['deduction_name'] ?? '')
            || SalaryAdvanceService::isNamedAdvanceDeduction($data['deduction_code'] ?? $codeFallback);

        $data['deduct_from'] = $isAdvance
            ? SalaryAdvanceService::normalizeDeductFrom($data['deduct_from'] ?? null)
            : null;

        return $data;
    }

    public function index()
    {
        $deductions = deduction::with('department', 'company')->get();
        return response()->json($deductions);
    }

    public function store(Request $request)
    {
        $rules = [
            'department_id' => 'nullable|exists:departments,id',
            'company_id' => 'required|exists:companies,id',
            'deduction_code' => [
                'required',
                'string',
                'max:255',
                Rule::unique('deductions', 'deduction_code')->whereNull('deleted_at'),
            ],
            'deduction_name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'amount' => 'required|numeric|min:0',
            'status' => 'required|in:active,inactive',
            'category' => 'nullable|string|max:255',
        ];
        if ($this->hasDeductFromColumn()) {
            $rules['deduct_from'] = 'nullable|in:basic,bonus';
        }

        $data = $request->validate($rules);

        // Fixed/variable is chosen at assignment time — clear legacy master date fields
        $data['startDate'] = null;
        $data['endDate'] = null;
        $data = $this->applyDeductFrom($data);

        try {
            $deduction = deduction::create($data);
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (stripos($msg, 'deduct_from') !== false) {
                unset($data['deduct_from']);
                $deduction = deduction::create($data);
            } else {
                return response()->json([
                    'message' => 'Could not save deduction. ' . (stripos($msg, 'Duplicate') !== false
                        ? 'This deduction code already exists (including deleted records).'
                        : 'Please try again or contact support.'),
                    'error' => config('app.debug') ? $msg : null,
                ], 422);
            }
        }

        return response()->json($deduction, 201);
    }

    public function show($id)
    {
        $deduction = deduction::find($id);
        if (!$deduction) {
            return response()->json(['message' => 'Deduction not found'], 404);
        }
        return response()->json($deduction);
    }

    public function update(Request $request, $id)
    {
        $deduction = deduction::find($id);
        if (!$deduction) {
            return response()->json(['message' => 'Deduction not found'], 404);
        }

        $rules = [
            'department_id' => 'nullable|exists:departments,id',
            'company_id' => 'required|exists:companies,id',
            'deduction_name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'amount' => 'required|numeric|min:0',
            'status' => 'required|in:active,inactive',
            'category' => 'nullable|string|max:255',
        ];
        if ($this->hasDeductFromColumn()) {
            $rules['deduct_from'] = 'nullable|in:basic,bonus';
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $data['startDate'] = null;
        $data['endDate'] = null;
        $data = $this->applyDeductFrom($data, $deduction->deduction_code ?? null);

        try {
            $deduction->update($data);
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (stripos($msg, 'deduct_from') !== false) {
                unset($data['deduct_from']);
                $deduction->update($data);
            } else {
                return response()->json([
                    'message' => 'Could not update deduction.',
                    'error' => config('app.debug') ? $msg : null,
                ], 422);
            }
        }

        return response()->json($deduction->fresh(['department', 'company']));
    }

    public function destroy($id)
    {
        $deduction = deduction::find($id);
        if (!$deduction) {
            return response()->json(['message' => 'Deduction not found'], 404);
        }
        $deduction->delete();
        return response()->json(['message' => 'Deduction deleted successfully']);
    }
    
    public function downloadTemplate()
    {
        return Excel::download(new DeductionTemplateExport(), 'deductions_template.xlsx');
    }

    public function import(Request $request)
    {
        $request->validate([
            'file' => 'required|mimes:xlsx,xls'
        ]);

        try {
            Excel::import(new DeductionImport(), $request->file('file'));
            return response()->json(['message' => 'Deductions imported successfully'], 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error importing file',
                'error' => $e->getMessage()
            ], 422);
        }
    }

    public function getDeductionsByCompanyOrDepartment(Request $request)
    {
        $query = deduction::where('status', 'active');
        $allowances = $query->get();

        if ($allowances->isEmpty()) {
            return response()->json(['message' => 'No allowances found.'], 404);
        }

        return response()->json(['data' => $allowances], 200);
    }
}





/*
namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\deduction; // Assuming you have a Deduction model
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\DeductionTemplateExport;
use App\Imports\DeductionImport;

class DeductionController extends Controller
{

    // Add your methods for handling deductions here
    // For example, you might have methods for creating, updating, deleting, and listing deductions

    public function index()
    {
        $deductions = deduction::with('department', 'company')->get();


        return response()->json($deductions);
    }

    public function store(Request $request)
    {
        //validate the request data
        $request->validate([
            'department_id' => 'nullable|exists:departments,id',
            'company_id' => 'required|exists:companies,id',  // Add this line
            'deduction_code' => 'required|string|max:255|unique:deductions,deduction_code',
            'deduction_name' => 'required|string|max:255',
            'description' => 'nullable|string',
            // 'amount' => 'required|numeric|min:0',
            'status' => 'required|in:active,inactive',
            // 'category' => 'required|in:EPF,ETF,other',
            'deduction_type' => 'required|in:fixed,variable',
            'startDate' => 'nullable|string|max:255',
            'endDate' => 'nullable|string|max:255',
        ]);
        // Logic to create a new deduction
        $deduction = deduction::create($request->all());
        return response()->json($deduction, 201);
    }
    public function show($id)
    {
        // Logic to show a specific deduction
        $deduction = deduction::find($id);
        if (!$deduction) {
            return response()->json(['message' => 'Deduction not found'], 404);
        }
        return response()->json($deduction);
    }

    public function update(Request $request, $id)
    {
        // Logic to update a specific deduction
        $validator = Validator::make($request->all(), [
            'department_id' => 'nullable|exists:departments,id',
            'company_id' => 'required|exists:companies,id',  // Add this line
            'deduction_name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'amount' => 'required|numeric|min:0',
            'status' => 'required|in:active,inactive',
            // 'category' => 'required|in:EPF,ETF,other',
            'deduction_type' => 'required|in:fixed,variable',
            'startDate' => 'nullable|string|max:255',
            'endDate' => 'nullable|string|max:255',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $deduction = deduction::find($id);
        if (!$deduction) {
            return response()->json(['message' => 'Deduction not found'], 404);
        }
        $deduction->update($validator->validated());
        return response()->json($deduction);
    }

    public function destroy($id)
    {
        // Logic to soft delete a specific deduction
        $deduction = deduction::find($id);
        if (!$deduction) {
            return response()->json(['message' => 'Deduction not found'], 404);
        }
        $deduction->delete();
        return response()->json(['message' => 'Deduction deleted successfully']);
    }
    
    public function downloadTemplate()
    {
        return Excel::download(new DeductionTemplateExport(), 'deductions_template.xlsx');
    }

   
    public function import(Request $request)
    {
        $request->validate([
            'file' => 'required|mimes:xlsx,xls'
        ]);

        try {
            Excel::import(new DeductionImport(), $request->file('file'));
            return response()->json(['message' => 'Deductions imported successfully'], 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error importing file',
                'error' => $e->getMessage()
            ], 422);
        }
    }

    public function getDeductionsByCompanyOrDepartment(Request $request)
    {
        $query = deduction::where('status', 'active');



        $allowances = $query->get();

        if ($allowances->isEmpty()) {
            return response()->json(['message' => 'No allowances found.'], 404);
        }

        return response()->json(['data' => $allowances], 200);
    }
}

*/