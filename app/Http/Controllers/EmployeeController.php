<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use App\Models\spouse;
use App\Models\children;
use App\Models\employee;
use App\Models\documents;
use App\Models\compensation;
use Illuminate\Http\Request;
use App\Models\contact_detail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use App\Mail\EmployeePasswordSendEmail;
use App\Models\Branch;
use App\Models\organization_assignment;
use App\Services\EmployeeReportService;
use App\Services\CompanyLocationService;
use App\Services\CompanyProcessSettings;
use Illuminate\Support\Facades\Schema;
use App\Services\EmployeeFollowingQualificationService;
use App\Services\EmployeePreviousEmploymentService;
use App\Services\EmployeeQualificationService;
use App\Services\EmployeeSchoolResultService;
use App\Services\EmployeeUserLinker;
use App\Services\FirebaseStorageService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

class EmployeeController extends Controller
{
    public function __construct(
        protected EmployeeReportService $employeeReportService,
        protected FirebaseStorageService $firebase,
    ) {
    }

    /**
     * Display a listing of the resource.
     */
    public function getByEmploymentType(string $typeName)
    {
        $employees = employee::with([
            'employmentType',
            'organizationAssignment.company',
            'organizationAssignment.department',
            'organizationAssignment.designation',
            'compensation',
        ])
            ->whereHas('employmentType', function ($q) use ($typeName) {
                $q->where('name', $typeName);
            })
            ->where('is_active', true)
            ->excludeContract()
            ->orderBy('full_name')
            ->get();

        return response()->json($employees);
    }

    public function index()
    {
        $employees = employee::with([
            'employmentType',
            'spouse',
            'children',
            'contactDetail',
            'organizationAssignment.company',
            'organizationAssignment.department',
            'organizationAssignment.subDepartment',
            'organizationAssignment.designation',
        ])
            ->where(function ($q) {
                $q->where('is_active', 1)->orWhere('is_active', true);
            })
            ->excludeContract()
            ->get();
        return response()->json($employees, 200);
    }


    /*
    public function getEmployeesForTable(Request $request)
    {
        $perPage = $request->input('per_page', 10);
        $page = $request->input('page', 1);
        $search = $request->input('search', '');

        $query = employee::with([
            'employmentType:id,name',
            'contactDetail:id,employee_id,email,mobile_line'
        ])->select([
                    'id',
                    'full_name',
                    'name_with_initials',
                    'profile_photo_path',
                    'epf',
                    'title',
                    'attendance_employee_no',
                    'is_active',
                    'employment_type_id',
                    'nic'
                ]);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('id', 'like', "%{$search}%")
                    ->orWhere('epf', 'like', "%{$search}%")
                    ->orWhere('attendance_employee_no', 'like', "%{$search}%")
                    ->orWhere('nic', 'like', "%{$search}%");
            });
        }

        return $query->paginate($perPage, ['*'], 'page', $page);
    }
        */


    public function getEmployeesForTable(Request $request)
    {
        $perPage = $request->input('per_page', 10);
        $page = $request->input('page', 1);
        $search = $request->input('search', '');
        $status = strtolower((string) $request->input('status', 'active'));

        $query = employee::with([
            'employmentType:id,name',
            'contactDetail:id,employee_id,email,mobile_line',
            'organizationAssignment.company:id,name',
            'organizationAssignment.department:id,name',
            'organizationAssignment.designation:id,name'
        ])->select([
            'id',
            'full_name',
            'name_with_initials',
            'profile_photo_path',
            'epf',
            'title',
            'attendance_employee_no',
            'is_active',
            'employment_type_id',
            'organization_assignment_id',
            'nic'
        ])->excludeContract();

        if ($status === 'inactive') {
            $query->where(function ($q) {
                $q->where('is_active', 0)->orWhere('is_active', false);
            });
        } elseif ($status !== 'all') {
            $query->where(function ($q) {
                $q->where('is_active', 1)->orWhere('is_active', true);
            });
        }

        $joinedFrom = $request->input('joined_from');
        $joinedTo = $request->input('joined_to');
        if ($joinedFrom || $joinedTo) {
            $query->whereHas('organizationAssignment', function ($q) use ($joinedFrom, $joinedTo) {
                if ($joinedFrom) {
                    $q->whereDate('date_of_joining', '>=', $joinedFrom);
                }
                if ($joinedTo) {
                    $q->whereDate('date_of_joining', '<=', $joinedTo);
                }
            });
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                // (Name, EMP No, EPF, NIC)
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('id', 'like', "%{$search}%")
                    ->orWhere('epf', 'like', "%{$search}%")
                    ->orWhere('attendance_employee_no', 'like', "%{$search}%")
                    ->orWhere('nic', 'like', "%{$search}%")

                    // (PERMANENT, Contract )
                    ->orWhereHas('employmentType', function ($typeQuery) use ($search) {
                        $typeQuery->where('name', 'like', "%{$search}%");
                    })

                    // 3. Company, Department Position (Designation)
                    ->orWhereHas('organizationAssignment', function ($orgQuery) use ($search) {
                        $orgQuery->whereHas('company', function ($companyQuery) use ($search) {
                            $companyQuery->where('name', 'like', "%{$search}%");
                        })
                            ->orWhereHas('department', function ($deptQuery) use ($search) {
                                $deptQuery->where('name', 'like', "%{$search}%");
                            })
                            ->orWhereHas('designation', function ($desigQuery) use ($search) {
                                $desigQuery->where('name', 'like', "%{$search}%");
                            });
                    });

                // 4. Status
                if (strtolower($search) === 'active') {
                    $q->orWhere('is_active', 1)->orWhere('is_active', true);
                } elseif (strtolower($search) === 'inactive') {
                    $q->orWhere('is_active', 0)->orWhere('is_active', false);
                }
            });
        }

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    public function search(Request $request)
    {
        $search = $request->input('search', '');
        $hasOrganizationFilter = $request->filled('company_id')
            || $request->filled('department_id')
            || $request->filled('sub_department_id');

        $query = employee::query()
            ->select([
                'id',
                'full_name',
                'name_with_initials',
                'profile_photo_path',
                'epf',
                'attendance_employee_no',
                'nic',
                'organization_assignment_id',
            ])
            ->where(function ($q) {
                $q->where('is_active', 1)->orWhere('is_active', true)->orWhereNull('is_active');
            });

        // Roster / org pickers need every staff under the filter (including contract).
        if (!$hasOrganizationFilter) {
            $query->excludeContract()->limit(10);
        }

        if ($hasOrganizationFilter) {
            $query
                ->whereHas('organizationAssignment', function ($assignmentQuery) use ($request) {
                    foreach (['company_id', 'department_id', 'sub_department_id'] as $filter) {
                        if ($request->filled($filter)) {
                            $assignmentQuery->where($filter, $request->input($filter));
                        }
                    }
                })
                ->with('organizationAssignment:id,company_id,department_id,sub_department_id')
                ->orderBy('full_name');
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('id', 'like', "%{$search}%")
                    ->orWhere('epf', 'like', "%{$search}%")
                    ->orWhere('attendance_employee_no', 'like', "%{$search}%")
                    ->orWhere('nic', 'like', "%{$search}%");
            });
        }

        return response()->json($query->get());
    }

    // Add this to your controller
    public function searchByAttendanceNo(Request $request)
    {
        $attendanceNo = $request->input('attendance_no');

        if (!$attendanceNo) {
            return response()->json(['error' => 'Attendance number is required'], 400);
        }

        $employee = employee::with([
            'employmentType',
            'spouse',
            'children',
            'contactDetail',
            'compensation',
            'organizationAssignment.company',
            'organizationAssignment.department',
            'organizationAssignment.subDepartment',
            'organizationAssignment.designation',
        ])
            ->excludeContract()
            ->where('attendance_employee_no', $attendanceNo)
            ->first();


        return response()->json($employee, 200);
    }

    public function downloadTemplate(\App\Services\EmployeeExcelTemplateService $template)
    {
        return $template->downloadResponse();
    }

    public function importExcel(Request $request, \App\Services\EmployeeExcelImportService $import)
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls|max:10240',
        ]);

        try {
            $summary = $import->import($request->file('file')->getRealPath(), false);
            $created = (int) ($summary['created'] ?? 0);
            $updated = (int) ($summary['updated'] ?? 0);
            $skipped = (int) ($summary['skipped'] ?? 0);
            $failed = (int) ($summary['failed'] ?? 0);
            $total = (int) ($summary['total'] ?? 0);

            $message = sprintf(
                'Created %d, updated %d, skipped %d, failed %d of %d row(s).',
                $created,
                $updated,
                $skipped,
                $failed,
                $total
            );

            if ($failed > 0) {
                $failReasons = collect($summary['details'] ?? [])
                    ->where('status', 'failed')
                    ->take(5)
                    ->map(fn ($row) => trim(($row['name'] ?? 'Row') . ': ' . ($row['reason'] ?? 'failed')))
                    ->filter()
                    ->values()
                    ->all();
                if ($failReasons !== []) {
                    $message .= ' ' . implode(' | ', $failReasons);
                }
            }

            // Always 200 when rows were processed so the UI can show per-row reasons
            // (422 made axios throw and hid the detail list).
            return response()->json([
                'message' => $message,
                'created' => $created,
                'updated' => $updated,
                'skipped' => $skipped,
                'failed' => $failed,
                'total' => $total,
                'details' => $summary['details'],
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Employee Excel import failed', ['error' => $e->getMessage()]);

            return response()->json([
                'message' => $e->getMessage() ?: 'Could not import employee Excel.',
            ], 422);
        }
    }




    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'profile_picture' => 'nullable|image|max:2048',
            'personal' => 'required|json',
            'address' => 'required|json',
            'compensation' => 'required|json',
            'organization' => 'required|json',
            'documents.*' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx|max:5120',
            'profile_picture_url' => ['nullable', 'string', 'max:2048', 'regex:/^https:\/\/\S+$/i'],
        ]);

        // Decode JSON data
        $personal = json_decode($request->input('personal'), true);
        $address = json_decode($request->input('address'), true);
        $compensation = json_decode($request->input('compensation'), true);
        $organization = json_decode($request->input('organization'), true);

        // Validate the decoded arrays
        $validator->after(function ($validator) use ($personal, $address, $compensation, $organization) {
            // Validate personal data
            $personalValidator = Validator::make($personal, [
                'title' => 'required|string|max:10',
                'attendanceEmpNo' => 'required|string|max:50|unique:employees,attendance_employee_no',
                'epfNo' => 'required|string|max:50|unique:employees,epf',
                'nicNumber' => [
                    'required',
                    'string',
                    'max:13',
                    function ($attribute, $value, $fail) {
                        $nic = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $value));
                        if (!(preg_match('/^[0-9]{9}[VX]$/', $nic) || preg_match('/^[0-9]{12}$/', $nic))) {
                            $fail('The ' . $attribute . ' is not a valid Sri Lankan NIC number.');
                        }
                        if (strlen($nic) === 12) {
                            $year = substr($nic, 0, 4);
                            if ($year < 1900 || $year > date('Y')) {
                                $fail('The ' . $attribute . ' has an invalid year.');
                            }
                        }
                    },
                ],
                'dob' => 'required|date',
                'gender' => 'required|in:Male,Female,Other',
                'religion' => 'nullable|string|max:50',
                'countryOfBirth' => 'nullable|string|max:100',
                'employmentStatus' => 'required',
                'nameWithInitial' => 'required|string|max:100',
                'fullName' => 'required|string|max:100',
                'displayName' => 'required|string|max:100',
                'maritalStatus' => 'required|in:Single,Married,Divorced,Widowed',
                'relationshipType' => 'nullable|string|max:20',
                'spouseTitle' => 'nullable|string|max:20',
                'spouseName' => 'nullable|string|max:100',
                'spouseAge' => 'nullable|numeric|min:18|max:100',
                'spouseDob' => 'nullable|date',
                'spouseNic' => [
                    'nullable',
                    'string',
                    'max:13',
                    function ($attribute, $value, $fail) {
                        if (empty($value)) return; //null type
                        $nic = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $value));
                        if (!(preg_match('/^[0-9]{9}[VX]$/', $nic) || preg_match('/^[0-9]{12}$/', $nic))) {
                            $fail('The ' . $attribute . ' is not a valid Sri Lankan NIC number.');
                        }
                        if (strlen($nic) === 12) {
                            $year = substr($nic, 0, 4);
                            if ($year < 1900 || $year > date('Y')) {
                                $fail('The ' . $attribute . ' has an invalid year.');
                            }
                        }
                    },
                ],
                'children' => 'nullable|array',
                'children.*.name' => 'nullable|string|max:100',
                'children.*.age' => 'required_if:children.*.name,!=,null|nullable|integer|min:0|max:100',
                'children.*.dob' => 'required_if:children.*.name,!=,null|nullable|date',
                'children.*.nic' => 'nullable|string|max:20',
            ]);

            // Validate address data
            $addressValidator = Validator::make($address, [
                'permanentAddress' => 'required|string|max:255',
                'temporaryAddress' => 'nullable|string|max:255',
                'email' => 'required|email',
                'landLine' => 'nullable|string|max:20',
                'mobileLine' => 'required|string|max:20',
                'gnDivision' => 'nullable|string|max:100',
                'policeStation' => 'nullable|string|max:100',
                'district' => 'required|string|max:100',
                'province' => 'required|string|max:100',
                'electoralDivision' => 'nullable|string|max:100',
                'emergencyContact.relationship' => 'required|string|max:50',
                'emergencyContact.contactName' => 'required|string|max:100',
                // 'emergencyContact.contactAddress' => 'required|string|max:255',
                'emergencyContact.contactTel' => 'required|string|max:20',
            ]);

            $compensationValidator = Validator::make($compensation, [
                'basicSalary' => 'required|numeric',
                'incrementValue' => 'nullable|numeric',
                'incrementEffectiveFrom' => 'nullable|date',
                'bankName' => 'nullable|string|max:100',
                'branchName' => 'nullable|string|max:100',
                'bankCode' => 'nullable|string|max:50',
                'branchCode' => 'nullable|string|max:50',
                'bankAccountNo' => 'nullable|string|max:50',
                'accountHolderName' => 'nullable|string|max:150',
                'comments' => 'nullable|string|max:255',
                'secondaryEmp' => 'required|boolean',
                'primaryEmploymentBasic' => 'required|boolean',
                'enableEpfEtf' => 'required|boolean',
                'otActive' => 'required|boolean',
                'earlyDeduction' => 'required|boolean',
                'incrementActive' => 'required|boolean',
                'nopayActive' => 'required|boolean',
                'morningOt' => 'required|boolean',
                'eveningOt' => 'required|boolean',
                'ot_morning_rate' => 'nullable|numeric',
                'ot_night_rate' => 'nullable|numeric',
                'budgetaryReliefAllowance2015' => 'required|boolean',
                'budgetaryReliefAllowance2016' => 'required|boolean',
                'stamp' => 'required|boolean',
            ]);

            $organizationValidator = Validator::make($organization, [
                'company' => 'required|integer|exists:companies,id',
                'department' => 'required|integer|exists:departments,id',
                'subDepartment' => 'nullable|integer|exists:sub_departments,id',
                'currentSupervisor' => 'nullable|string|max:100',
                'dateOfJoined' => 'required|date',
                'designation' => 'required|integer|exists:designations,id',
                'probationPeriod' => 'required|boolean',
                'trainingPeriod' => 'required|boolean',
                'contractPeriod' => 'required|boolean',
                'probationFrom' => 'nullable|date',
                'probationTo' => 'nullable|date',
                'trainingFrom' => 'nullable|date',
                'trainingTo' => 'nullable|date',
                'contractFrom' => 'nullable|date',
                'contractTo' => 'nullable|date|after_or_equal:contractFrom',
                'confirmationDate' => 'nullable|date',
                'resignationDate' => 'nullable|date',
                'resignationLetter' => 'nullable',
                'resignationApproved' => 'required|boolean',
                'currentStatus' => 'required|boolean',
                'dayOff' => 'nullable|string',
                'employeeCategory' => 'required|string|in:Executive,Non-Executive'
            ]);

            /*
            // Add custom validation for NIC uniqueness
            $employeeNic = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $personal['nicNumber']));
            $spouseNic = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $personal['spouseNic']));

            if ($employeeNic === $spouseNic) {
                $validator->errors()->add("personal.spouseNic", "Spouse NIC cannot be the same as employee NIC.");
            }
             */


            // Add custom validation for NIC uniqueness (SAFE)
            $employeeNic = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $personal['nicNumber'] ?? ''));

            $spouseNicRaw = $personal['spouseNic'] ?? null;
            $spouseNic = $spouseNicRaw
                ? strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $spouseNicRaw))
                : null;

            if ($spouseNic && $employeeNic === $spouseNic) {
                $validator->errors()->add("personal.spouseNic", "Spouse NIC cannot be the same as employee NIC.");
            }
            /*
            // Validate Spouse DOB vs Age
            if (isset($personal['spouseDob']) && isset($personal['spouseAge'])) {
                $spouseDob = Carbon::parse($personal['spouseDob']);
                $calculatedSpouseAge = $spouseDob->diffInYears(Carbon::now());

                $calculatedSpouseAge = (int) floor($calculatedSpouseAge);

                if ($personal['spouseAge'] != $calculatedSpouseAge) {
                    $validator->errors()->add("personal.spouseAge", "Entered Spouse Age does not match Date of Birth.");
                }
            }
                */




            // Validate Spouse DOB vs Age (හිස් නැත්නම් විතරක් චෙක් කරන්න)
            if (!empty($personal['spouseDob']) && !empty($personal['spouseAge'])) {
                try {
                    $spouseDob = Carbon::parse($personal['spouseDob']);
                    $calculatedSpouseAge = (int) floor($spouseDob->diffInYears(Carbon::now()));

                    if ((int)$personal['spouseAge'] !== $calculatedSpouseAge) {
                        $validator->errors()->add("personal.spouseAge", "Entered Spouse Age does not match Date of Birth.");
                    }
                } catch (\Exception $e) {
                    // Date format
                    $validator->errors()->add("personal.spouseDob", "Invalid Date of Birth format.");
                }
            }

            /// Validate Children DOB vs Age for each child
            if (isset($personal['children']) && is_array($personal['children'])) {
                foreach ($personal['children'] as $index => $child) {
                    if (!empty($child['name']) && isset($child['dob']) && isset($child['age'])) {
                        $childDob = Carbon::parse($child['dob']);
                        $calculatedChildAge = $childDob->diffInYears(Carbon::now());

                        // Use floor() to get the completed years
                        $calculatedChildAge = (int) floor($calculatedChildAge);

                        if ($child['age'] != $calculatedChildAge) {
                            $validator->errors()->add("personal.children.$index.age", "Entered Age for child '{$child['name']}' does not match Date of Birth.");
                        }
                    }
                }
            }

            // Add errors to main validator
            foreach ($personalValidator->errors()->toArray() as $key => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add("personal.$key", $message);
                }
            }

            foreach ($addressValidator->errors()->toArray() as $key => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add("address.$key", $message);
                }
            }

            foreach ($compensationValidator->errors()->toArray() as $key => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add("compensation.$key", $message);
                }
            }

            foreach ($organizationValidator->errors()->toArray() as $key => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add("organization.$key", $message);
                }
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $this->prepareAddonSchemas($request, $organization['company'] ?? null);
        $this->prepareLocationSchema($organization);

        DB::beginTransaction();

        $profilePicturePath = null;
        try {
            if ($request->filled('profile_picture_url')) {
                $profilePicturePath = $request->input('profile_picture_url');
                $personal['profile_picture_path'] = $profilePicturePath;
            } elseif ($request->hasFile('profile_picture')) {
                $profilePicturePath = $this->firebase->storeFile($request->file('profile_picture'), 'hr/employee/photos');
                $personal['profile_picture_path'] = $profilePicturePath;
            }

            // Create spouse record

            if ($request->has('personal.relationshipType')) {
                $spouse = spouse::create([
                    'type' => $personal['relationshipType'],
                    'title' => $personal['spouseTitle'],
                    'name' => $personal['spouseName'],
                    'nic' => $personal['spouseNic'],
                    'age' => $personal['spouseAge'],
                    'dob' => $personal['spouseDob'],
                ]);
            } else {
                $spouse = null;
            }

            // Create organization assignment
            $companyId = is_numeric($organization['company'] ?? null) ? (int) $organization['company'] : null;
            $designationId = is_numeric($organization['designation'] ?? null) ? (int) $organization['designation'] : null;
            if (!$companyId || !$designationId) {
                throw new HttpException(422, 'Company and designation must be selected from the list.');
            }
            $deptId = !empty($organization['department']) && is_numeric($organization['department'])
                ? (int) $organization['department'] : null;
            $subDeptId = !empty($organization['subDepartment']) && is_numeric($organization['subDepartment'])
                ? (int) $organization['subDepartment'] : null;

            $orgAssignment = organization_assignment::create([
                'company_id' => $companyId,
                'department_id' => $deptId,
                'sub_department_id' => $subDeptId,
                'designation_id' => $designationId,
                'current_supervisor' => $organization['currentSupervisor'] ?? null,
                'date_of_joining' => $organization['dateOfJoined'],
                'day_off' => empty($organization['dayOff'] ?? null) ? null : $organization['dayOff'],
                'confirmation_date' => empty($organization['confirmationDate']) ? null : $organization['confirmationDate'],
                'probationary_period' => (bool) ($organization['probationPeriod'] ?? false),
                'training_period' => (bool) ($organization['trainingPeriod'] ?? false),
                'contract_period' => (bool) ($organization['contractPeriod'] ?? false),
                'probationary_period_from' => empty($organization['probationFrom']) ? null : $organization['probationFrom'],
                'probationary_period_to' => empty($organization['probationTo']) ? null : $organization['probationTo'],
                'training_period_from' => empty($organization['trainingFrom']) ? null : $organization['trainingFrom'],
                'training_period_to' => empty($organization['trainingTo']) ? null : $organization['trainingTo'],
                'contract_period_from' => empty($organization['contractFrom']) ? null : $organization['contractFrom'],
                'contract_period_to' => empty($organization['contractTo']) ? null : $organization['contractTo'],
                'date_of_resigning' => empty($organization['resignationDate']) ? null : $organization['resignationDate'],
                'is_active' => $this->resolveEmployeeActiveStatus($organization['currentStatus'] ?? 1),
            ] + $this->locationAttributes($organization, $companyId)
              + $this->branchAttributes($organization, $companyId));

            $isActive = $this->resolveEmployeeActiveStatus($organization['currentStatus'] ?? 1);

            // Create employee record
            $employee = employee::create([
                'title' => $personal['title'],
                'attendance_employee_no' => $personal['attendanceEmpNo'],
                'epf' => $personal['epfNo'],
                'nic' => $personal['nicNumber'],
                'dob' => $personal['dob'],
                'gender' => strtolower($personal['gender']),
                'religion' => $personal['religion'] ?? null,
                'country_of_birth' => $personal['countryOfBirth'] ?? null,
                'name_with_initials' => $personal['nameWithInitial'],
                'full_name' => $personal['fullName'],
                'display_name' => $personal['displayName'],
                'marital_status' => strtolower($personal['maritalStatus']),
                'is_active' => $isActive,
                'employment_type_id' => $personal['employmentStatus'],
                'organization_assignment_id' => $orgAssignment->id,
                'spouse_id' => $spouse ? $spouse->id : null,
                'profile_photo_path' => $profilePicturePath,
                'email' => $address['email'],
            ]);

            $linked = app(EmployeeUserLinker::class)->ensureLogin(
                $employee,
                (string) ($address['email'] ?? ''),
                (string) ($personal['nicNumber'] ?? ''),
                (string) ($personal['fullName'] ?? ''),
            );

            // New portal-only logins use NIC as the first password.
            // Existing HR/manager accounts keep their current password.
            if (!empty($linked['created']) && !empty($address['email'])) {
                try {
                    Mail::to($address['email'])->send(new EmployeePasswordSendEmail(
                        $personal['fullName'],
                        $address['email'],
                        $personal['nicNumber']
                    ));
                } catch (\Exception $e) {
                    Log::error('Failed to send password email: ' . $e->getMessage());
                }
            }

            // Create children records if any valid children exist
            if (isset($personal['children']) && is_array($personal['children'])) {
                foreach ($personal['children'] as $child) {
                    // Skip if name is empty (invalid child)
                    if (empty($child['name'])) {
                        continue;
                    }

                    // Validate child age and dob
                    if (!isset($child['age']) || !is_numeric($child['age']) || $child['age'] < 0 || $child['age'] > 100) {
                        continue;
                    }

                    if (!isset($child['dob']) || !strtotime($child['dob'])) {
                        continue;
                    }

                    children::create([
                        'employee_id' => $employee->id,
                        'name' => $child['name'],
                        'age' => (int) $child['age'],
                        'dob' => $child['dob'],
                        'nic' => empty($child['nic'] ?? null) ? null : $child['nic'],
                    ]);
                }
            }

            // Handle document uploads if any
            if ($request->hasFile('documents')) {
                // Get the documents metadata from the request
                $documentsMeta = json_decode($request->input('documents'), true) ?? [];

                foreach ($request->file('documents') as $index => $document) {
                    $path = $this->firebase->storeFile($document, 'hr/employee/documents');

                    // Extract the document type (e.g., "nid") from the metadata
                    $documentType = $documentsMeta[$index]['type'] ?? 'unknown'; // Fallback to 'unknown' if not provided

                    documents::create([
                        'employee_id' => $employee->id,
                        'document_type' => $documentType, // Will be "nid" in your case
                        'document_path' => $path,
                        'document_name' => $document->getClientOriginalName(),
                    ]);
                }
            }

            $this->storeRemoteDocuments($employee->id, $request);

            $this->syncAddons($employee, $request, $companyId);

            // Create contact details
            $emergency = is_array($address['emergencyContact'] ?? null) ? $address['emergencyContact'] : [];
            contact_detail::create([
                'employee_id' => $employee->id,
                'permanent_address' => $address['permanentAddress'],
                'temporary_address' => $address['temporaryAddress'] ?? null,
                'email' => $address['email'],
                'land_line' => $address['landLine'] ?? null,
                'mobile_line' => $address['mobileLine'] ?? null,
                'gn_division' => $address['gnDivision'] ?? null,
                'police_station' => $address['policeStation'] ?? null,
                'district' => $address['district'],
                'province' => $address['province'],
                'electoral_division' => $address['electoralDivision'] ?? null,
                'emg_relationship' => $emergency['relationship'] ?? null,
                'emg_name' => $emergency['contactName'] ?? null,
                'emg_address' => $emergency['contactAddress'] ?? null,
                'emg_tel' => $emergency['contactTel'] ?? null,
            ]);

            // Create compensation record
            compensation::create([
                'employee_id' => $employee->id,
                'basic_salary' => $compensation['basicSalary'],
                'increment_value' => $this->numberOrNull($compensation['incrementValue'] ?? null),
                'increment_effected_date' => empty($organization['incrementEffectiveFrom']) ? null : $organization['incrementEffectiveFrom'],
                'bank_name' => $compensation['bankName'] ?? null,
                'branch_name' => $compensation['branchName'] ?? null,
                'bank_code' => $compensation['bankCode'] ?? null,
                'branch_code' => $compensation['branchCode'] ?? null,
                'bank_account_no' => $compensation['bankAccountNo'] ?? null,
                'account_holder_name' => $compensation['accountHolderName'] ?? null,
                'comments' => $compensation['comments'] ?? null,
                'secondary_emp' => (bool) ($compensation['secondaryEmp'] ?? false),
                'primary_emp_basic' => (bool) ($compensation['primaryEmploymentBasic'] ?? false),
                'enable_epf_etf' => (bool) ($compensation['enableEpfEtf'] ?? false),
                'ot_active' => (bool) ($compensation['otActive'] ?? false),
                'early_deduction' => (bool) ($compensation['earlyDeduction'] ?? false),
                'increment_active' => (bool) ($compensation['incrementActive'] ?? false),
                'active_nopay' => (bool) ($compensation['nopayActive'] ?? false),
                'ot_morning' => (bool) ($compensation['morningOt'] ?? false),
                'ot_evening' => (bool) ($compensation['eveningOt'] ?? false),
                'ot_morning_rate' => $this->numberOrZero($compensation['ot_morning_rate'] ?? null),
                'ot_night_rate' => $this->numberOrZero($compensation['ot_night_rate'] ?? null),
                'br1' => (bool) ($compensation['budgetaryReliefAllowance2015'] ?? false),
                'br2' => (bool) ($compensation['budgetaryReliefAllowance2016'] ?? false),
                'stamp' => (bool) ($compensation['stamp'] ?? false),
                'employee_category' => $organization['employeeCategory'] ?? 'Non-Executive',
                'monthly_bonus' => $this->numberOrZero($compensation['monthlyBonus'] ?? null),
                'staff_fund_amount' => $this->numberOrZero($compensation['staffFundAmount'] ?? null),
            ] + [
                'sports_fund_percentage' => CompanyProcessSettings::usesHilburnHr($companyId)
                    ? 0
                    : $this->numberOrNull($compensation['sportsFundPercentage'] ?? null),
            ]);

            // Add default roster
            // $employee->rosters()->create([
            //     'roster_id' => Carbon::now()->timestamp,
            //     'shift_code' => 1,
            //     'company_id' => $organization['company'],
            //     'employee_id' => $employee->id,
            //     'is_reccurring' => true,
            //     'reccurence_pattern' => 'annualy',
            //     'date_from' => $organization['dateOfJoined'],
            // ]);

            DB::commit();

            return response()->json([
                'message' => 'Employee created successfully',
                'employee_id' => $employee->id
            ], 201);
        } catch (HttpException $e) {
            DB::rollBack();

            if ($profilePicturePath && Storage::disk('public')->exists($profilePicturePath)) {
                Storage::disk('public')->delete($profilePicturePath);
            }

            return response()->json([
                'message' => $e->getMessage(),
                'error' => $e->getMessage(),
            ], $e->getStatusCode() ?: 422);
        } catch (\Exception $e) {
            DB::rollBack();

            if ($profilePicturePath && Storage::disk('public')->exists($profilePicturePath)) {
                Storage::disk('public')->delete($profilePicturePath);
            }

            Log::error('Employee creation error: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
                'sql' => $e->getMessage()
            ]);

            return response()->json([
                'message' => 'Employee creation failed',
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile()
            ], 500);
        }
    }

    /** Must run before DB::beginTransaction(): DDL implicitly commits in MySQL. */
    private function prepareLocationSchema($organization): void
    {
        if (is_array($organization) && !empty($organization['location'])) {
            app(CompanyLocationService::class)->ensureSchema();
        }
    }

    /**
     * Normalize Active/Inactive from employee master (1/0, true/false, "Active"/"Inactive").
     */
    private function resolveEmployeeActiveStatus($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value === 1;
        }
        $normalized = strtolower(trim((string) $value));
        if ($normalized === '' || $normalized === 'active' || $normalized === 'true' || $normalized === 'yes') {
            return true;
        }
        if (in_array($normalized, ['0', 'inactive', 'false', 'no'], true)) {
            return false;
        }

        return (bool) $value;
    }

    // Older frontends never send `location`; leave the stored location untouched for them.
    private function locationAttributes(array $organization, $companyId): array
    {
        $locations = app(CompanyLocationService::class);
        if (!array_key_exists('location', $organization)) {
            return [];
        }

        $locationId = $locations->ready()
            ? $locations->resolveForCompany($organization['location'], $companyId)
            : null;
        if ($locationId === null) {
            throw new HttpException(422, $locations->companyHasLocations($companyId)
                ? 'Location is required. Choose a location for the selected company.'
                : 'Location is required. This company has no locations yet — add one in Department Master → Locations, then choose it.');
        }

        return ['location_id' => $locationId];
    }

    /**
     * Optional organizational branch (Hilburn). Older clients omit `branch` / `branch_id`.
     */
    private function branchAttributes(array $organization, $companyId): array
    {
        if (!Schema::hasColumn('organization_assignments', 'branch_id')) {
            return [];
        }

        $branchId = $organization['branch_id'] ?? $organization['branch'] ?? null;
        if ($branchId === null || $branchId === '' || $branchId === 'all') {
            if (!array_key_exists('branch', $organization) && !array_key_exists('branch_id', $organization)) {
                return [];
            }

            return ['branch_id' => null];
        }

        $branch = Branch::query()
            ->where('company_id', $companyId)
            ->where('id', $branchId)
            ->where('is_active', true)
            ->first();

        if (!$branch) {
            throw new HttpException(422, 'Invalid branch for the selected company.');
        }

        return ['branch_id' => $branch->id];
    }

    /** Request field => [company add-on key, service with ensureSchema()/sync()]. */
    private const LIST_ADDONS = [
        'qualifications' => ['qualifications', EmployeeQualificationService::class],
        'following_qualifications' => ['following_qualifications', EmployeeFollowingQualificationService::class],
        'previous_employments' => ['previous_employment', EmployeePreviousEmploymentService::class],
    ];

    private function decodeAddonInput(Request $request, string $field): array
    {
        $raw = $request->input($field);
        $data = is_string($raw) ? json_decode($raw, true) : $raw;
        return is_array($data) ? $data : [];
    }

    private function schoolPacks(int $companyId): array
    {
        return [CompanyProcessSettings::usesOlResults($companyId), CompanyProcessSettings::usesAlResults($companyId)];
    }

    // Older frontends never send add-on fields; leave stored rows untouched for them
    // and for companies where the add-on is switched off.
    /** Must run before DB::beginTransaction(): CREATE TABLE implicitly commits in MySQL. */
    private function prepareAddonSchemas(Request $request, $companyId): void
    {
        if (!is_numeric($companyId)) {
            return;
        }
        $companyId = (int) $companyId;

        foreach (self::LIST_ADDONS as $field => [$pack, $service]) {
            if ($request->has($field) && CompanyProcessSettings::packEnabled($companyId, $pack)) {
                app($service)->ensureSchema();
            }
        }

        if ($request->has('school_results') && in_array(true, $this->schoolPacks($companyId), true)) {
            app(EmployeeSchoolResultService::class)->ensureSchema();
        }
    }

    private function syncAddons(employee $employee, Request $request, $companyId): void
    {
        if (!is_numeric($companyId)) {
            return;
        }
        $companyId = (int) $companyId;

        foreach (self::LIST_ADDONS as $field => [$pack, $service]) {
            if ($request->has($field) && CompanyProcessSettings::packEnabled($companyId, $pack)) {
                app($service)->sync($employee, $this->decodeAddonInput($request, $field));
            }
        }

        if ($request->has('school_results')) {
            [$ol, $al] = $this->schoolPacks($companyId);
            app(EmployeeSchoolResultService::class)->save(
                $employee,
                $this->decodeAddonInput($request, 'school_results'),
                $ol,
                $al
            );
        }
    }

    // Strict MySQL rejects '' for decimal columns; blank form inputs arrive as ''.
    private function numberOrNull($value)
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return is_numeric($value) ? $value : null;
    }

    private function numberOrZero($value)
    {
        return $this->numberOrNull($value) ?? 0;
    }

    private function generateStrongPassword($length = 12)
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%^&*()-_=+';
        $password = '';

        for ($i = 0; $i < $length; $i++) {
            $password .= $chars[random_int(0, strlen($chars) - 1)];
        }

        return $password;
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $relations = [
            'employmentType',
            'spouse',
            'children',
            'contactDetail',
            'compensation',
            'documents',
            'organizationAssignment.company',
            'organizationAssignment.department',
            'organizationAssignment.subDepartment',
            'organizationAssignment.designation',
            'overtimes',
        ];
        if (app(EmployeeQualificationService::class)->tableExists()) {
            $relations[] = 'qualifications';
        }
        if (app(EmployeeSchoolResultService::class)->tableExists()) {
            $relations[] = 'schoolResult';
        }
        if (app(EmployeeFollowingQualificationService::class)->tableExists()) {
            $relations[] = 'followingQualifications';
        }
        if (app(EmployeePreviousEmploymentService::class)->tableExists()) {
            $relations[] = 'previousEmployments';
        }
        if (app(CompanyLocationService::class)->ready()) {
            $relations[] = 'organizationAssignment.location';
        }
        if (Schema::hasColumn('organization_assignments', 'branch_id')) {
            $relations[] = 'organizationAssignment.branch';
        }

        $employee = employee::with($relations)->findOrFail($id);

        return response()->json([
            'message' => 'Employee details fetched successfully',
            'data' => $employee
        ], 200);
    }

    /**
     * Export employee data as structured JSON for PDF/CSV generation
     */
    public function export(Request $request)
    {
        $employeeId = $request->query('employee_id');

        $relations = [
            'employmentType',
            'spouse',
            'children',
            'contactDetail',
            'compensation',
            'documents',
            'organizationAssignment.company',
            'organizationAssignment.department',
            'organizationAssignment.subDepartment',
            'organizationAssignment.designation',
        ];

        if ($employeeId) {
            $employee = employee::with($relations)->findOrFail($employeeId);
            return response()->json(['data' => [$this->formatEmployeeExport($employee)]]);
        }

        $employees = employee::with($relations)->where('is_active', true)->excludeContract()->orderBy('full_name')->get();

        return response()->json([
            'data' => $employees->map(fn ($emp) => $this->formatEmployeeExport($emp)),
        ]);
    }

    /**
     * Comprehensive employee report (personal, org, compensation, allowances, deductions, loans, etc.)
     */
    public function report(Request $request)
    {
        $employeeId = $request->query('employee_id') ? (int) $request->query('employee_id') : null;
        $employeeNo = $request->query('employee_no');
        $companyId = $request->query('company_id') ? (int) $request->query('company_id') : null;
        $departmentId = $request->query('department_id') ? (int) $request->query('department_id') : null;
        $activeOnly = filter_var($request->query('active_only', false), FILTER_VALIDATE_BOOLEAN);

        if ($employeeNo && !$employeeId) {
            $found = employee::where('attendance_employee_no', $employeeNo)->first();
            if (!$found) {
                return response()->json(['message' => 'Employee not found'], 404);
            }
            $employeeId = $found->id;
        }

        if ($employeeId && !employee::find($employeeId)) {
            return response()->json(['message' => 'Employee not found'], 404);
        }

        $report = $this->employeeReportService->buildReport(
            $employeeId,
            $employeeNo,
            $companyId,
            $departmentId,
            $activeOnly
        );

        return response()->json($report);
    }

    /**
     * Hilburn pack exports: attendance_sheet | payroll_snapshot | full_dump
     */
    public function hilburnExport(Request $request)
    {
        $preset = (string) $request->query('preset', 'attendance_sheet');
        $companyId = $request->query('company_id') ? (int) $request->query('company_id') : null;

        if ($companyId && !CompanyProcessSettings::usesHilburnHr($companyId)) {
            return response()->json(['message' => 'Hilburn HR pack is not enabled for this company.'], 403);
        }

        try {
            $payload = $this->employeeReportService->buildHilburnExport($preset, $companyId);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($payload);
    }

    private function formatEmployeeExport(employee $employee): array
    {
        $org = $employee->organizationAssignment;
        $contact = $employee->contactDetail;
        $comp = $employee->compensation;

        return [
            'id' => $employee->id,
            'employee_no' => $employee->attendance_employee_no,
            'epf_no' => $employee->epf,
            'nic' => $employee->nic,
            'full_name' => $employee->full_name,
            'name_with_initials' => $employee->name_with_initials,
            'title' => $employee->title,
            'gender' => $employee->gender,
            'dob' => $employee->dob,
            'marital_status' => $employee->marital_status,
            'email' => $employee->email ?? $contact?->email,
            'mobile' => $contact?->mobile_line,
            'permanent_address' => $contact?->permanent_address,
            'employment_type' => $employee->employmentType?->name,
            'company' => $org?->company?->name,
            'department' => $org?->department?->name,
            'sub_department' => $org?->subDepartment?->name,
            'designation' => $org?->designation?->name,
            'date_of_joining' => $org?->date_of_joining,
            'basic_salary' => $comp?->basic_salary,
            'monthly_bonus' => $comp?->monthly_bonus,
            'sports_fund_percentage' => $comp?->sports_fund_percentage,
            'staff_fund_amount' => $comp?->staff_fund_amount,
            'bank_name' => $comp?->bank_name,
            'bank_account_no' => $comp?->bank_account_no,
            'account_holder_name' => $comp?->account_holder_name,
            'enable_epf_etf' => $comp?->enable_epf_etf,
            'spouse_name' => $employee->spouse?->name,
            'children_count' => $employee->children?->count() ?? 0,
            'emergency_contact' => $contact?->emg_name,
            'emergency_phone' => $contact?->emg_tel,
            'status' => $employee->is_active ? 'Active' : 'Inactive',
        ];
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'profile_picture' => 'nullable|image|max:2048',
            'personal' => 'required|json',
            'address' => 'required|json',
            'compensation' => 'required|json',
            'organization' => 'required|json',
            'documents.*' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx|max:5120',
            'profile_picture_url' => ['nullable', 'string', 'max:2048', 'regex:/^https:\/\/\S+$/i'],
        ]);

        // Decode JSON data
        $personal = json_decode($request->input('personal'), true);
        $address = json_decode($request->input('address'), true);
        $compensation = json_decode($request->input('compensation'), true);
        $organization = json_decode($request->input('organization'), true);

        // Find the existing employee
        $employee = employee::findOrFail($personal['id']);

        // Validate the decoded arrays
        $validator->after(function ($validator) use ($personal, $address, $compensation, $organization, $employee) {
            // Validate personal data
            $personalValidator = Validator::make($personal, [
                'title' => 'required|string|max:10',
                'attendanceEmpNo' => 'required|string|max:50|unique:employees,attendance_employee_no,' . $employee->id,
                'epfNo' => 'required|string|max:50|unique:employees,epf,' . $employee->id,
                'nicNumber' => [
                    'required',
                    'string',
                    'max:13',
                    function ($attribute, $value, $fail) {
                        $nic = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $value));
                        if (!(preg_match('/^[0-9]{9}[VX]$/', $nic) || preg_match('/^[0-9]{12}$/', $nic))) {
                            $fail('The ' . $attribute . ' is not a valid Sri Lankan NIC number.');
                        }
                        if (strlen($nic) === 12) {
                            $year = substr($nic, 0, 4);
                            if ($year < 1900 || $year > date('Y')) {
                                $fail('The ' . $attribute . ' has an invalid year.');
                            }
                        }
                    },
                ],
                'dob' => 'required|date',
                'gender' => 'required|in:Male,Female,Other',
                'religion' => 'nullable|string|max:50',
                'countryOfBirth' => 'nullable|string|max:100',
                'employmentStatus' => 'required',
                'nameWithInitial' => 'required|string|max:100',
                'fullName' => 'required|string|max:100',
                'displayName' => 'required|string|max:100',
                'maritalStatus' => 'required|in:Single,Married,Divorced,Widowed',
                'relationshipType' => 'nullable|string|max:20',
                'spouseTitle' => 'nullable|string|max:20',
                'spouseName' => 'nullable|string|max:100',
                'spouseAge' => 'nullable|numeric|min:18|max:100',
                'spouseDob' => 'nullable|date',
                'spouseNic' => [
                    'nullable',
                    'string',
                    'max:13',
                    function ($attribute, $value, $fail) {
                        if (empty($value)) return;
                        $nic = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $value));
                        if (!(preg_match('/^[0-9]{9}[VX]$/', $nic) || preg_match('/^[0-9]{12}$/', $nic))) {
                            $fail('The ' . $attribute . ' is not a valid Sri Lankan NIC number.');
                        }
                        if (strlen($nic) === 12) {
                            $year = substr($nic, 0, 4);
                            if ($year < 1900 || $year > date('Y')) {
                                $fail('The ' . $attribute . ' has an invalid year.');
                            }
                        }
                    },
                ],
                'children' => 'nullable|array',
                'children.*.name' => 'nullable|string|max:100',
                'children.*.age' => 'required_if:children.*.name,!=,null|nullable|integer|min:0|max:100',
                'children.*.dob' => 'required_if:children.*.name,!=,null|nullable|date',
                'children.*.nic' => 'nullable|string|max:20',
            ]);

            // Validate address data
            $addressValidator = Validator::make($address, [
                'permanentAddress' => 'required|string|max:255',
                'temporaryAddress' => 'nullable|string|max:255',
                'email' => 'required|email|unique:contact_details,email,' . $employee->contactDetail?->id,
                'password' => 'nullable|string|min:8',
                'landLine' => 'nullable|string|max:20',
                'mobileLine' => 'required|string|max:20|unique:contact_details,mobile_line,' . $employee->contactDetail?->id,
                'gnDivision' => 'nullable|string|max:100',
                'policeStation' => 'nullable|string|max:100',
                'district' => 'required|string|max:100',
                'province' => 'required|string|max:100',
                'electoralDivision' => 'nullable|string|max:100',
                'emergencyContact.relationship' => 'required|string|max:50',
                'emergencyContact.contactName' => 'required|string|max:100',
                'emergencyContact.contactAddress' => 'required|string|max:255',
                'emergencyContact.contactTel' => 'required|string|max:20',
            ]);

            $compensationValidator = Validator::make($compensation, [
                'basicSalary' => 'required|numeric',
                'incrementValue' => 'nullable|numeric',
                'incrementEffectiveFrom' => 'nullable|date',
                'bankName' => 'nullable|string|max:100',
                'branchName' => 'nullable|string|max:100',
                'bankCode' => 'nullable|string|max:50',
                'branchCode' => 'nullable|string|max:50',
                'bankAccountNo' => 'nullable|string|max:50',
                'accountHolderName' => 'nullable|string|max:150',
                'comments' => 'nullable|string|max:255',
                'secondaryEmp' => 'required|boolean',
                'primaryEmploymentBasic' => 'required|boolean',
                'enableEpfEtf' => 'required|boolean',
                'otActive' => 'required|boolean',
                'earlyDeduction' => 'required|boolean',
                'incrementActive' => 'required|boolean',
                'nopayActive' => 'required|boolean',
                'morningOt' => 'required|boolean',
                'eveningOt' => 'required|boolean',
                'ot_morning_rate' => 'nullable|numeric',
                'ot_night_rate' => 'nullable|numeric',
                'budgetaryReliefAllowance2015' => 'required|boolean',
                'budgetaryReliefAllowance2016' => 'required|boolean',
                'stamp' => 'required|boolean',
            ]);

            $organizationValidator = Validator::make($organization, [
                'company' => 'required|integer|exists:companies,id',
                'department' => 'required|integer|exists:departments,id',
                'subDepartment' => 'nullable|integer|exists:sub_departments,id',
                'currentSupervisor' => 'nullable|string|max:100',
                'dateOfJoined' => 'required|date',
                'designation' => 'required|integer|exists:designations,id',
                'probationPeriod' => 'required|boolean',
                'trainingPeriod' => 'required|boolean',
                'contractPeriod' => 'required|boolean',
                'probationFrom' => 'nullable|date',
                'probationTo' => 'nullable|date',
                'trainingFrom' => 'nullable|date',
                'trainingTo' => 'nullable|date',
                'contractFrom' => 'nullable|date',
                'contractTo' => 'nullable|date|after_or_equal:contractFrom',
                'confirmationDate' => 'nullable|date',
                'resignationDate' => 'nullable|date',
                'resignationLetter' => 'nullable',
                'resignationApproved' => 'required|boolean',
                'currentStatus' => 'required|boolean',
                'dayOff' => 'nullable|string',
                'employeeCategory' => 'required|string|in:Executive,Non-Executive'
            ]);

            /*
            // Add custom validation for NIC uniqueness
            $employeeNic = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $personal['nicNumber']));
            $spouseNic = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $personal['spouseNic']));

            if ($employeeNic === $spouseNic) {
                $validator->errors()->add("personal.spouseNic", "Spouse NIC cannot be the same as employee NIC.");
            }
                */

            // Add custom validation for NIC uniqueness (SAFE)
            $employeeNic = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $personal['nicNumber'] ?? ''));

            $spouseNicRaw = $personal['spouseNic'] ?? null;
            $spouseNic = $spouseNicRaw
                ? strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', $spouseNicRaw))
                : null;

            if ($spouseNic && $employeeNic === $spouseNic) {
                $validator->errors()->add("personal.spouseNic", "Spouse NIC cannot be the same as employee NIC.");
            }

            /*
            // Validate Spouse DOB vs Age
            if (isset($personal['spouseDob']) && isset($personal['spouseAge'])) {
                $spouseDob = Carbon::parse($personal['spouseDob']);
                $calculatedSpouseAge = $spouseDob->diffInYears(Carbon::now());
                $calculatedSpouseAge = (int) floor($calculatedSpouseAge);

                if ($personal['spouseAge'] != $calculatedSpouseAge) {
                    $validator->errors()->add("personal.spouseAge", "Entered Spouse Age does not match Date of Birth.");
                }
            }
       */

            // Validate Spouse DOB vs Age
            if (!empty($personal['spouseDob']) && !empty($personal['spouseAge'])) {
                try {
                    $spouseDob = Carbon::parse($personal['spouseDob']);
                    $calculatedSpouseAge = (int) floor($spouseDob->diffInYears(Carbon::now()));

                    if ((int)$personal['spouseAge'] !== $calculatedSpouseAge) {
                        $validator->errors()->add("personal.spouseAge", "Entered Spouse Age does not match Date of Birth.");
                    }
                } catch (\Exception $e) {
                    // Date  format
                    $validator->errors()->add("personal.spouseDob", "Invalid Date of Birth format.");
                }
            }



            /// Validate Children DOB vs Age for each child
            if (isset($personal['children']) && is_array($personal['children'])) {
                foreach ($personal['children'] as $index => $child) {
                    if (!empty($child['name']) && isset($child['dob']) && isset($child['age'])) {
                        $childDob = Carbon::parse($child['dob']);
                        $calculatedChildAge = $childDob->diffInYears(Carbon::now());
                        $calculatedChildAge = (int) floor($calculatedChildAge);

                        if ($child['age'] != $calculatedChildAge) {
                            $validator->errors()->add("personal.children.$index.age", "Entered Age for child '{$child['name']}' does not match Date of Birth.");
                        }
                    }
                }
            }

            // Add errors to main validator
            foreach ($personalValidator->errors()->toArray() as $key => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add("personal.$key", $message);
                }
            }

            foreach ($addressValidator->errors()->toArray() as $key => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add("address.$key", $message);
                }
            }

            foreach ($compensationValidator->errors()->toArray() as $key => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add("compensation.$key", $message);
                }
            }

            foreach ($organizationValidator->errors()->toArray() as $key => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add("organization.$key", $message);
                }
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $educationCompanyId = is_numeric($organization['company'] ?? null)
            ? (int) $organization['company']
            : $employee->organizationAssignment?->company_id;
        $this->prepareAddonSchemas($request, $educationCompanyId);
        $this->prepareLocationSchema($organization);

        DB::beginTransaction();

        try {
            $profilePicturePath = $employee->profile_photo_path;
            if ($request->filled('profile_picture_url')) {
                $profilePicturePath = $request->input('profile_picture_url');
                $personal['profile_picture_path'] = $profilePicturePath;
            } elseif ($request->hasFile('profile_picture')) {
                // Delete old profile picture if exists
                if ($profilePicturePath && $this->isLocalMediaPath($profilePicturePath) && Storage::disk('public')->exists($profilePicturePath)) {
                    Storage::disk('public')->delete($profilePicturePath);
                }

                $profilePicturePath = $this->firebase->storeFile($request->file('profile_picture'), 'hr/employee/photos');
                $personal['profile_picture_path'] = $profilePicturePath;
            }

            // Update spouse record - Safe access
            if ($employee->spouse) {
                $employee->spouse()->update([
                    'type' => $personal['relationshipType'] ?? null,
                    'title' => $personal['spouseTitle'] ?? null,
                    'name' => $personal['spouseName'] ?? null,
                    'nic' => $personal['spouseNic'] ?? null,
                    'age' => $personal['spouseAge'] ?? null,
                    'dob' => $personal['spouseDob'] ?? null,
                ]);
            }

            // Update organization assignment
            if ($employee->organizationAssignment) {
                $companyId = is_numeric($organization['company']) ? $organization['company'] : $employee->organizationAssignment->company_id;
                $designationId = is_numeric($organization['designation']) ? $organization['designation'] : $employee->organizationAssignment->designation_id;
                $deptId = !empty($organization['department']) ? (is_numeric($organization['department']) ? $organization['department'] : $employee->organizationAssignment->department_id) : null;
                $subDeptId = !empty($organization['subDepartment']) ? (is_numeric($organization['subDepartment']) ? $organization['subDepartment'] : $employee->organizationAssignment->sub_department_id) : null;

                $employee->organizationAssignment()->update([
                    'company_id' => $companyId,
                    'department_id' => $deptId,
                    'sub_department_id' => $subDeptId,
                    'designation_id' => $designationId,
                    'current_supervisor' => $organization['currentSupervisor'] ?? null,
                    'date_of_joining' => $organization['dateOfJoined'],
                    'day_off' => empty($organization['dayOff']) ? null : $organization['dayOff'],
                    'confirmation_date' => empty($organization['confirmationDate']) ? null : $organization['confirmationDate'],
                    'probationary_period' => (bool) ($organization['probationPeriod'] ?? false),
                    'training_period' => (bool) ($organization['trainingPeriod'] ?? false),
                    'contract_period' => (bool) ($organization['contractPeriod'] ?? false),
                    'probationary_period_from' => empty($organization['probationFrom']) ? null : $organization['probationFrom'],
                    'probationary_period_to' => empty($organization['probationTo']) ? null : $organization['probationTo'],
                    'training_period_from' => empty($organization['trainingFrom']) ? null : $organization['trainingFrom'],
                    'training_period_to' => empty($organization['trainingTo']) ? null : $organization['trainingTo'],
                    'contract_period_from' => empty($organization['contractFrom']) ? null : $organization['contractFrom'],
                    'contract_period_to' => empty($organization['contractTo']) ? null : $organization['contractTo'],
                    'date_of_resigning' => empty($organization['resignationDate']) ? null : $organization['resignationDate'],
                    'is_active' => $this->resolveEmployeeActiveStatus($organization['currentStatus'] ?? $employee->is_active ?? 1),
                ] + $this->locationAttributes($organization, $companyId)
                  + $this->branchAttributes($organization, $companyId));
            }

            $isActive = $this->resolveEmployeeActiveStatus(
                $organization['currentStatus'] ?? $employee->is_active ?? 1
            );

            // Update employee record
            $employee->update([
                'title' => $personal['title'],
                'attendance_employee_no' => $personal['attendanceEmpNo'],
                'epf' => $personal['epfNo'],
                'nic' => $personal['nicNumber'],
                'dob' => $personal['dob'],
                'gender' => strtolower($personal['gender']),
                'religion' => $personal['religion'] ?? null,
                'country_of_birth' => $personal['countryOfBirth'] ?? null,
                'name_with_initials' => $personal['nameWithInitial'],
                'full_name' => $personal['fullName'],
                'display_name' => $personal['displayName'],
                'marital_status' => strtolower($personal['maritalStatus']),
                'is_active' => $isActive,
                'employment_type_id' => $personal['employmentStatus'],
                'profile_photo_path' => $profilePicturePath,
            ]);

            app(EmployeeUserLinker::class)->ensureLogin(
                $employee,
                (string) ($address['email'] ?? $employee->email ?? ''),
                (string) ($personal['nicNumber'] ?? $employee->nic ?? ''),
                (string) ($personal['fullName'] ?? $employee->full_name ?? ''),
            );

            // Handle children records
            if (isset($personal['children']) && is_array($personal['children'])) {
                // First force delete existing children (hard delete to avoid unique constraint issues)
                $employee->children()->forceDelete();

                // Then create new children records
                foreach ($personal['children'] as $child) {
                    if (empty($child['name'])) {
                        continue;
                    }

                    children::create([
                        'employee_id' => $employee->id,
                        'name' => $child['name'],
                        'age' => (int) $child['age'],
                        'dob' => $child['dob'],
                        'nic' => empty($child['nic'] ?? null) ? null : $child['nic'],
                    ]);
                }
            }

            // Handle document uploads if any
            if ($request->hasFile('documents')) {
                // Get the documents metadata from the request
                $documentsMetaJson = $request->input('documents');
                $documentsMeta = is_string($documentsMetaJson) ? json_decode($documentsMetaJson, true) : $documentsMetaJson;
                $documentsMeta = $documentsMeta ?? [];

                foreach ($request->file('documents') as $index => $document) {
                    $path = $this->firebase->storeFile($document, 'hr/employee/documents');

                    // Extract the document type (e.g., "nid") from the metadata
                    $documentType = $documentsMeta[$index]['type'] ?? 'unknown';

                    documents::create([
                        'employee_id' => $employee->id,
                        'document_type' => $documentType,
                        'document_path' => $path,
                        'document_name' => $document->getClientOriginalName(),
                    ]);
                }
            }

            $this->storeRemoteDocuments($employee->id, $request);

            $this->syncAddons($employee, $request, $educationCompanyId);

            // Update contact details
            if ($employee->contactDetail) {
                $emergency = is_array($address['emergencyContact'] ?? null) ? $address['emergencyContact'] : [];
                $employee->contactDetail()->update([
                    'permanent_address' => $address['permanentAddress'],
                    'temporary_address' => $address['temporaryAddress'] ?? null,
                    'email' => $address['email'],
                    'land_line' => $address['landLine'] ?? null,
                    'mobile_line' => $address['mobileLine'] ?? null,
                    'gn_division' => $address['gnDivision'] ?? null,
                    'police_station' => $address['policeStation'] ?? null,
                    'district' => $address['district'] ?? '',
                    'province' => $address['province'] ?? '',
                    'electoral_division' => $address['electoralDivision'] ?? null,
                    'emg_relationship' => $emergency['relationship'] ?? null,
                    'emg_name' => $emergency['contactName'] ?? null,
                    'emg_address' => $emergency['contactAddress'] ?? null,
                    'emg_tel' => $emergency['contactTel'] ?? null,
                ]);
            }

            // Update compensation record
            if ($employee->compensation) {
                $employee->compensation()->update([
                    'basic_salary' => $compensation['basicSalary'],
                    'increment_value' => $this->numberOrNull($compensation['incrementValue'] ?? null),
                    'increment_effected_date' => empty($compensation['incrementEffectiveFrom']) ? null : $compensation['incrementEffectiveFrom'],
                    'bank_name' => $compensation['bankName'] ?? null,
                    'branch_name' => $compensation['branchName'] ?? null,
                    'bank_code' => $compensation['bankCode'] ?? null,
                    'branch_code' => $compensation['branchCode'] ?? null,
                    'bank_account_no' => $compensation['bankAccountNo'] ?? null,
                    'account_holder_name' => $compensation['accountHolderName'] ?? null,
                    'comments' => $compensation['comments'] ?? null,
                    'secondary_emp' => (bool) ($compensation['secondaryEmp'] ?? false),
                    'primary_emp_basic' => (bool) ($compensation['primaryEmploymentBasic'] ?? false),
                    'enable_epf_etf' => (bool) ($compensation['enableEpfEtf'] ?? false),
                    'ot_active' => (bool) ($compensation['otActive'] ?? false),
                    'early_deduction' => (bool) ($compensation['earlyDeduction'] ?? false),
                    'increment_active' => (bool) ($compensation['incrementActive'] ?? false),
                    'active_nopay' => (bool) ($compensation['nopayActive'] ?? false),
                    'ot_morning' => (bool) ($compensation['morningOt'] ?? false),
                    'ot_evening' => (bool) ($compensation['eveningOt'] ?? false),
                    'ot_morning_rate' => $this->numberOrZero($compensation['ot_morning_rate'] ?? null),
                    'ot_night_rate' => $this->numberOrZero($compensation['ot_night_rate'] ?? null),
                    'br1' => (bool) ($compensation['budgetaryReliefAllowance2015'] ?? false),
                    'br2' => (bool) ($compensation['budgetaryReliefAllowance2016'] ?? false),
                    'stamp' => (bool) ($compensation['stamp'] ?? false),
                    'employee_category' => $organization['employeeCategory'] ?? 'Non-Executive',
                    'monthly_bonus' => $this->numberOrZero($compensation['monthlyBonus'] ?? null),
                    'staff_fund_amount' => $this->numberOrZero($compensation['staffFundAmount'] ?? null),
                ] + [
                    'sports_fund_percentage' => CompanyProcessSettings::usesHilburnHr($educationCompanyId)
                        ? 0
                        : $this->numberOrNull($compensation['sportsFundPercentage'] ?? null),
                ]);
            }

            DB::commit();

            return response()->json([
                'message' => 'Employee updated successfully',
                'employee_id' => $employee->id
            ], 200);
        } catch (HttpException $e) {
            DB::rollBack();

            if ($request->hasFile('profile_picture') && $profilePicturePath && Storage::disk('public')->exists($profilePicturePath)) {
                Storage::disk('public')->delete($profilePicturePath);
            }

            return response()->json([
                'message' => $e->getMessage(),
                'error' => $e->getMessage(),
            ], $e->getStatusCode() ?: 422);
        } catch (\Exception $e) {
            DB::rollBack();

            // Delete the new profile picture if it was uploaded but update failed
            if ($request->hasFile('profile_picture') && $profilePicturePath && Storage::disk('public')->exists($profilePicturePath)) {
                Storage::disk('public')->delete($profilePicturePath);
            }

            Log::error('Employee update error: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'message' => 'Employee update failed',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        DB::beginTransaction();

        try {
            $employee = employee::findOrFail($id);

            // Delete profile picture if exists
            if ($employee->profile_photo_path && Storage::disk('public')->exists($employee->profile_photo_path)) {
                Storage::disk('public')->delete($employee->profile_photo_path);
            }

            // Delete documents if any
            // $employee->documents()->each(function ($document) {
            //     if (Storage::disk('public')->exists($document->document_path)) {
            //         Storage::disk('public')->delete($document->document_path);
            //     }
            // });

            // Delete all related records
            $employee->spouse()->delete();
            $employee->children()->delete();
            $employee->contactDetail()->delete();
            // $employee->compensation()->delete();
            $employee->organizationAssignment()->delete();
            // $employee->documents()->delete();

            // Finally delete the employee
            $employee->delete();

            DB::commit();

            return response()->json([
                'message' => 'Employee deleted successfully'
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Employee deletion failed',
                'error' => $e->getMessage(),
            ], 500);
        }
    }


    public function getByNic($identifier)
    {
        // Try matching NIC (case-insensitive) OR attendance_employee_no (exact)
        $employee = employee::with(['organizationAssignment.department'])
            ->where(function ($q) use ($identifier) {
                $q->whereRaw('LOWER(nic) = ?', [strtolower($identifier)])
                    ->orWhere('attendance_employee_no', $identifier);
            })
            ->first();

        if (!$employee) {
            return response()->json(['message' => 'Employee not found'], 404);
        }

        return response()->json([
            'id' => $employee->id,
            'attendance_employee_no' => $employee->attendance_employee_no,
            'full_name' => $employee->full_name,
            'nic' => $employee->nic,
            'department' => $employee->organizationAssignment && $employee->organizationAssignment->department
                ? $employee->organizationAssignment->department->name
                : null,
            // Add other fields as needed
        ]);
    }

    public function changePassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:8',
            'new_password_confirmation' => 'required|string|same:new_password',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $user = $request->user();

        if (!Hash::check($request->current_password, $user->password)) {
            return response()->json([
                'message' => 'Current password is incorrect'
            ], 400);
        }

        $user->password = Hash::make($request->new_password);
        $user->save();



        return response()->json([
            'message' => 'Password changed successfully'
        ], 200);
    }

    public function updateProfilePicture(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'profile_photo' => 'required|image|max:2048'
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors()], 422);
        }

        try {
            $employee = employee::findOrFail($id);
            if ($employee->profile_photo_path && $this->isLocalMediaPath($employee->profile_photo_path) && Storage::disk('public')->exists($employee->profile_photo_path)) {
                Storage::disk('public')->delete($employee->profile_photo_path);
            }
            $path = $this->firebase->storeFile($request->file('profile_photo'), 'hr/employee/photos');
            $employee->update(['profile_photo_path' => $path]);
            return response()->json(['message' => 'Profile picture updated', 'profile_photo_path' => $path], 200);
        } catch (\Exception $e) {
            Log::error('Profile picture upload error: ' . $e->getMessage());
            return response()->json(['message' => 'Upload failed', 'error' => $e->getMessage()], 500);
        }
    }

    private function storeRemoteDocuments(int $employeeId, Request $request): void
    {
        $remote = $request->input('documents_remote');
        if (is_string($remote)) {
            $remote = json_decode($remote, true);
        }
        if (!is_array($remote)) {
            return;
        }

        foreach ($remote as $row) {
            $url = trim((string) ($row['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            documents::create([
                'employee_id' => $employeeId,
                'document_type' => $row['type'] ?? 'unknown',
                'document_name' => $row['name'] ?? 'document',
                'document_path' => $url,
            ]);
        }
    }

    private function isLocalMediaPath(?string $path): bool
    {
        if (!$path) {
            return false;
        }
        return !preg_match('#^https?://#i', $path);
    }
}
