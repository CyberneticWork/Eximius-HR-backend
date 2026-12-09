<?php

/**
 * Sensitive API routes checked against the HR ACL catalog.
 * First matching rule wins. Self-service /api/me/* is not listed.
 * "hr_staff" means an Admin or HR role (including custom roles based on them).
 */
$crud = static function (array $patterns, string $module, ?array $writes = null): array {
    $writes ??= $patterns;

    return [
        ['methods' => ['GET', 'HEAD'], 'patterns' => $patterns, 'module' => $module, 'action' => 'view'],
        ['methods' => ['POST'], 'patterns' => $writes, 'module' => $module, 'action' => 'add'],
        ['methods' => ['PUT', 'PATCH'], 'patterns' => $writes, 'module' => $module, 'action' => 'edit'],
        ['methods' => ['DELETE'], 'patterns' => $writes, 'module' => $module, 'action' => 'delete'],
    ];
};

return [
    'rules' => array_merge(
        [
            // User management. Creating or deleting accounts, including admins.
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/users', 'api/users/*'], 'module' => 'userManagement', 'action' => 'view'],
            ['methods' => ['POST'], 'patterns' => ['api/users', 'api/users/*'], 'module' => 'userManagement', 'action' => 'add'],
            ['methods' => ['PUT', 'PATCH'], 'patterns' => ['api/users', 'api/users/*'], 'module' => 'userManagement', 'action' => 'edit'],
            ['methods' => ['DELETE'], 'patterns' => ['api/users', 'api/users/*'], 'module' => 'userManagement', 'action' => 'delete'],

            // ACL allocation is admin-only (accessControl is stripped from other roles).
            ['methods' => ['POST'], 'patterns' => ['api/acl/roles', 'api/acl/assign-role'], 'module' => 'accessControl', 'action' => 'edit'],
            ['methods' => ['DELETE'], 'patterns' => ['api/acl/roles', 'api/acl/roles/*'], 'module' => 'accessControl', 'action' => 'edit'],
            ['methods' => ['PUT', 'PATCH', 'POST'], 'patterns' => ['api/acl/users', 'api/acl/users/*'], 'module' => 'accessControl', 'action' => 'edit'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/acl/catalog', 'api/acl/users', 'api/acl/users/*'], 'module' => 'accessControl', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/acl/roles'], 'module' => 'userManagement', 'action' => 'view'],

            // Payroll reads vs payroll processing.
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/salary/update/status'], 'module' => 'SalaryProcessPage', 'action' => 'edit'],
            ['methods' => ['POST'], 'patterns' => [
                'api/salary', 'api/salary/*',
                'api/salary-process', 'api/salary-process/*',
                'api/salaryCal', 'api/salaryCal/*',
                'api/reports/save-coinage',
            ], 'module' => 'SalaryProcessPage', 'action' => 'add'],
            ['methods' => ['PUT', 'PATCH', 'DELETE'], 'patterns' => [
                'api/salary', 'api/salary/*',
                'api/salary-process', 'api/salary-process/*',
                'api/salaryCal', 'api/salaryCal/*',
            ], 'module' => 'SalaryProcessPage', 'action' => 'edit'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => [
                'api/salary-process', 'api/salary-process/*',
                'api/salaryCal', 'api/salaryCal/*',
                'api/salary/process', 'api/salary/process/*',
                'api/salary/processed',
            ], 'module' => 'SalaryProcessPage', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => [
                'api/salary', 'api/salary/*',
                'api/reports/bank-transfer',
                'api/reports/epf-etf',
                'api/reports/monthly-data',
                'api/reports/schedule-data',
            ], 'module' => 'SalaryPage', 'action' => 'view'],
        ],
        $crud([
            'api/allowances', 'api/allowances/*',
            'api/allowance', 'api/allowance/*',
            'api/employee-wise-allowance', 'api/employee-wise-allowance/*',
            'api/assign/allowances', 'api/assign/allowances/*',
        ], 'createNewAllowance'),
        $crud([
            'api/deductions', 'api/deductions/*',
            'api/deduction', 'api/deduction/*',
            'api/employee-wise-deduction', 'api/employee-wise-deduction/*',
            'api/assign/deductions', 'api/assign/deductions/*',
        ], 'createNewDeduction'),
        $crud([
            'api/bonuses', 'api/bonuses/*',
            'api/employee-bonuses', 'api/employee-bonuses/*',
            'api/employee-wise-bonus', 'api/employee-wise-bonus/*',
        ], 'createNewBonus'),
        [
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/dinner-allowance', 'api/dinner-allowance/*'], 'module' => 'dinnerAllowance', 'action' => 'view'],
            ['methods' => ['POST', 'PUT', 'PATCH'], 'patterns' => ['api/dinner-allowance', 'api/dinner-allowance/*'], 'module' => 'dinnerAllowance', 'action' => 'approve'],

            ['methods' => ['POST'], 'patterns' => ['api/loans/*/skip-decide', 'api/hr/loans/*/review', 'api/loans/*/review'], 'module' => 'loanApprovals', 'action' => 'approve'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/hr/loans', 'api/hr/loans/*'], 'module' => 'loanApprovals', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/loans', 'api/loans/*'], 'module' => 'viewLoans', 'action' => 'view'],
            ['methods' => ['POST'], 'patterns' => ['api/loans', 'api/loans/*', 'api/hr/loans', 'api/hr/loans/*'], 'module' => 'employeeLoan', 'action' => 'add'],
            ['methods' => ['PUT', 'PATCH'], 'patterns' => ['api/loans', 'api/loans/*'], 'module' => 'employeeLoan', 'action' => 'edit'],
            ['methods' => ['DELETE'], 'patterns' => ['api/loans', 'api/loans/*'], 'module' => 'employeeLoan', 'action' => 'delete'],

            // Employee master and exports. Portal self-service stays on /api/me.
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/reports/lifecycle/recruitment'], 'module' => 'newRecruitmentReport', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/reports/lifecycle/resignation'], 'module' => 'resignationListReport', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/reports/lifecycle/birthday'], 'module' => 'birthdayListReport', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/employees/report/hilburn'], 'module' => 'hilburnEmployeeExports', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => [
                'api/employees', 'api/employees/*',
                'api/emp', 'api/emp/*',
                'api/apiData/companies/*/employees',
                'api/apiData/departments/*/employees',
                'api/apiData/subDepartments/*/employees',
            ], 'module' => 'employeeMaster', 'action' => 'view'],
            ['methods' => ['POST'], 'patterns' => ['api/employees/change-password'], 'module' => 'changePassword', 'action' => 'view'],
            ['methods' => ['POST'], 'patterns' => ['api/employes/post/update'], 'module' => 'employeeMaster', 'action' => 'edit'],
            ['methods' => ['POST'], 'patterns' => [
                'api/employees', 'api/employees/*',
            ], 'module' => 'employeeMaster', 'action' => 'add'],
            ['methods' => ['PUT', 'PATCH'], 'patterns' => ['api/employees', 'api/employees/*', 'api/employes/post/update'], 'module' => 'employeeMaster', 'action' => 'edit'],
            ['methods' => ['DELETE'], 'patterns' => ['api/employees', 'api/employees/*'], 'module' => 'employeeMaster', 'action' => 'delete'],

            ['methods' => ['POST'], 'patterns' => ['api/apiData/addNewDesignation'], 'module' => 'departmentMaster', 'action' => 'add'],
        ],
        $crud(['api/departments', 'api/departments/*', 'api/subdepartments', 'api/subdepartments/*'], 'departmentMaster'),
        $crud(['api/branches', 'api/branches/*'], 'branchMaster'),
        $crud(['api/shifts', 'api/shifts/*', 'api/shift-overtime-rates', 'api/shift-overtime-rates/*'], 'shiftTime'),
        $crud(['api/rosters', 'api/rosters/*', 'api/roster', 'api/roster/*'], 'grouproster'),
        $crud(['api/resignations', 'api/resignations/*'], 'resignation'),
        [
            ['methods' => ['PUT', 'PATCH'], 'patterns' => ['api/leave-masters/*/status', 'api/Leave-Master/status', 'api/Leave-Master/status/*'], 'module' => 'leaveApproval', 'action' => 'approve'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => [
                'api/leave-master/pending',
                'api/leave-master/supervisor-leaves',
                'api/Leave-Master/status',
                'api/Leave-Master/status/*',
            ], 'module' => 'leaveApproval', 'action' => 'view'],
        ],
        $crud([
            'api/leave-masters', 'api/leave-masters/*',
            'api/leave-types', 'api/leave-types/*',
            'api/leave-eligibility',
            'api/Leave-Master', 'api/Leave-Master/*',
        ], 'leaveMaster'),
        $crud(['api/leave-settings', 'api/leave-settings/*'], 'leaveSettings'),
        $crud(['api/employee-leave-balances', 'api/employee-leave-balances/*'], 'employeeLeaveBalance'),
        $crud(['api/leave-calendars', 'api/leave-calendars/*'], 'leavecalendar'),
        $crud(['api/no-pay-records', 'api/no-pay-records/*'], 'noPayManagement'),
        [
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/monthly-late-deductions', 'api/monthly-late-deductions/*', 'api/excess-late-reviews', 'api/excess-late-reviews/*'], 'module' => 'monthlyLateDeduction', 'action' => 'view'],
            ['methods' => ['POST', 'PUT', 'PATCH'], 'patterns' => ['api/monthly-late-deductions', 'api/monthly-late-deductions/*'], 'module' => 'monthlyLateDeduction', 'action' => 'edit'],
            ['methods' => ['POST', 'PUT', 'PATCH'], 'patterns' => ['api/excess-late-reviews', 'api/excess-late-reviews/*'], 'module' => 'excessLateReview', 'action' => 'edit'],

            ['methods' => ['PUT', 'PATCH'], 'patterns' => ['api/time-cards/*/approval'], 'module' => 'timeCardApproval', 'action' => 'approve'],
            ['methods' => ['POST'], 'patterns' => ['api/time-cards/bulk-approval'], 'module' => 'timeCardApproval', 'action' => 'approve'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/time-cards/pending-approvals'], 'module' => 'timeCardApproval', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/attendance/exceptions', 'api/attendance/exceptions/*'], 'module' => 'lateEarlyApproval', 'action' => 'view'],
            ['methods' => ['PUT', 'PATCH', 'POST'], 'patterns' => ['api/attendance/exceptions', 'api/attendance/exceptions/*'], 'module' => 'lateEarlyApproval', 'action' => 'approve'],
            ['methods' => ['POST'], 'patterns' => ['api/overtime/approve', 'api/overtime/approve/*'], 'module' => 'Overtime', 'action' => 'edit'],
        ],
        $crud(['api/overtime', 'api/overtime/*'], 'Overtime'),
        [
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/reports/time-cards/absent'], 'module' => 'absentReport', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/reports/time-cards/single-entry'], 'module' => 'singleEntryReport', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/reports/time-cards/audit'], 'module' => 'timeCardAuditReport', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/reports/time-cards/deleted'], 'module' => 'deletedTimeCardReport', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/reports/time-cards/attendance', 'api/reports/time-cards/attendance/*'], 'module' => 'attendanceReport', 'action' => 'view'],
            ['methods' => ['PUT', 'PATCH'], 'patterns' => ['api/reports/time-cards/attendance/*'], 'module' => 'attendanceReport', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/reports/shift-hours'], 'module' => 'shiftHoursReport', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/reports/monthly-hours'], 'module' => 'monthlyWorkingHoursReport', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/reports/contract-attendance'], 'module' => 'contractAttendanceReport', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/reports/daily-ot-hours'], 'module' => 'dailyOtHoursReport', 'action' => 'view'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/absentees', 'api/attendance/absentees'], 'module' => 'attendanceReport', 'action' => 'view'],
        ],
        $crud(['api/time-cards', 'api/time-cards/*', 'api/attendance', 'api/attendance/*'], 'TimeCard'),
        [
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/hikvision/devices', 'api/hikvision/devices/*', 'api/hikvision/setup-guide'], 'module' => 'TimeCard', 'action' => 'view'],
            ['methods' => ['POST', 'PUT', 'PATCH', 'DELETE'], 'patterns' => ['api/hikvision/devices', 'api/hikvision/devices/*', 'api/attendance/import-hikvision-excel'], 'module' => 'TimeCard', 'action' => 'edit'],

            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/hr/advance-requests', 'api/hr/advance-requests/*'], 'module' => 'advanceApprovals', 'action' => 'view'],
            ['methods' => ['POST', 'PUT', 'PATCH'], 'patterns' => ['api/hr/advance-requests', 'api/hr/advance-requests/*'], 'module' => 'advanceApprovals', 'action' => 'approve'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/hr/weekly-offs', 'api/hr/weekly-offs/*'], 'module' => 'weeklyOffManagement', 'action' => 'view'],
            ['methods' => ['POST', 'PUT', 'PATCH'], 'patterns' => ['api/hr/weekly-offs', 'api/hr/weekly-offs/*'], 'module' => 'weeklyOffManagement', 'action' => 'approve'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/hr/medical-claims', 'api/hr/medical-claims/*', 'api/hr/medical-quotas'], 'module' => 'medicalClaims', 'action' => 'view'],
            ['methods' => ['POST', 'PUT', 'PATCH'], 'patterns' => ['api/hr/medical-claims', 'api/hr/medical-claims/*', 'api/hr/medical-quotas'], 'module' => 'medicalClaims', 'action' => 'approve'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/hr/notices', 'api/hr/notices/*'], 'module' => 'companyNotices', 'action' => 'view'],
            ['methods' => ['POST'], 'patterns' => ['api/hr/notices', 'api/hr/notices/*'], 'module' => 'companyNotices', 'action' => 'add'],
            ['methods' => ['DELETE'], 'patterns' => ['api/hr/notices', 'api/hr/notices/*'], 'module' => 'companyNotices', 'action' => 'delete'],
            ['methods' => ['GET', 'HEAD'], 'patterns' => ['api/hr/pending-payments', 'api/hr/pending-payments/*'], 'module' => 'pendingPayments', 'action' => 'view'],
            ['methods' => ['POST', 'PUT', 'PATCH'], 'patterns' => ['api/hr/pending-payments', 'api/hr/pending-payments/*'], 'module' => 'pendingPayments', 'action' => 'edit'],

            // Accounting and customer records have no ACL module. HR and Admin only.
            ['methods' => ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'], 'patterns' => [
                'api/accounts', 'api/accounts/*',
                'api/journal-entries', 'api/journal-entries/*',
                'api/journal-entries-next-number',
                'api/suppliers', 'api/suppliers/*',
                'api/customers', 'api/customers/*',
                'api/customer', 'api/customer/*',
                'api/customer-categories', 'api/customer-categories/*',
                'api/customer-types', 'api/customer-types/*',
                'api/products', 'api/products/*',
                'api/product-types', 'api/product-types/*',
                'api/centers', 'api/centers/*',
                'api/discount-levels', 'api/discount-levels/*',
                'api/admin/lms', 'api/admin/lms/*',
            ], 'module' => 'hr_staff', 'action' => 'view'],
        ],
    ),
];
