<?php
/**
 * Shared municipal department registry for Department Routing views & API filtering.
 */
if (!function_exists('getCiventralDepartments')) {
    function getCiventralDepartments(): array {
        return [
            'cie' => [
                'key' => 'cie',
                'code' => 'CIE',
                'name' => 'Citizenship Information & Engagement (CIE)',
                'short' => 'Citizen Engagement (CIE)',
                'icon' => 'fa-solid fa-comments',
                'badge' => 'bg-indigo-50 text-indigo-700 border-indigo-200',
                'description' => 'Citizen registry inquiries, civic feedback, and general community concerns.',
            ],
            'plm' => [
                'key' => 'plm',
                'code' => 'PLM',
                'name' => 'Permits & Licensing Management (PLM)',
                'short' => 'Permits & Licensing (PLM)',
                'icon' => 'fa-solid fa-file-contract',
                'badge' => 'bg-teal-50 text-teal-700 border-teal-200',
                'description' => 'Business permits, commercial licensing, and compliance inspections.',
            ],
            'ssm' => [
                'key' => 'ssm',
                'code' => 'SSM',
                'name' => 'Social Services Management (SSM)',
                'short' => 'Social Services (SSM)',
                'icon' => 'fa-solid fa-hands-holding-child',
                'badge' => 'bg-purple-50 text-purple-700 border-purple-200',
                'description' => 'Senior citizens, PWD support, solo parents, and welfare assistance.',
            ],
            'hsm' => [
                'key' => 'hsm',
                'code' => 'HSM',
                'name' => 'Health & Sanitation Management (HSM)',
                'short' => 'Health & Sanitation (HSM)',
                'icon' => 'fa-solid fa-recycle',
                'badge' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                'description' => 'Garbage collection, solid waste management, sanitation, and barangay health clinics.',
            ],
            'esms' => [
                'key' => 'esms',
                'code' => 'ESMS',
                'name' => 'Education & Scholarship (ESMS)',
                'short' => 'Education & Scholarship (ESMS)',
                'icon' => 'fa-solid fa-graduation-cap',
                'badge' => 'bg-sky-50 text-sky-700 border-sky-200',
                'description' => 'Municipal scholarships, student grants, and educational assistance.',
            ],
            'drrm' => [
                'key' => 'drrm',
                'code' => 'DRRM',
                'name' => 'Disaster Risk Reduction & Emergency Response (DRRM)',
                'short' => 'Disaster & Emergency (DRRM)',
                'icon' => 'fa-solid fa-water',
                'badge' => 'bg-cyan-50 text-cyan-700 border-cyan-200',
                'description' => 'Flooding alerts, rescue dispatch, emergency hazards, and disaster response.',
            ],
            'upzh' => [
                'key' => 'upzh',
                'code' => 'UPZH',
                'name' => 'Urban Planning Zoning & Housing (UPZH)',
                'short' => 'Urban Planning & Housing (UPZH)',
                'icon' => 'fa-solid fa-city',
                'badge' => 'bg-orange-50 text-orange-700 border-orange-200',
                'description' => 'Zoning compliance, building permits, encroachments, and housing concerns.',
            ],
            'rcts' => [
                'key' => 'rcts',
                'code' => 'RCTS',
                'name' => 'Revenue Collection & Treasury Services (RCTS)',
                'short' => 'Revenue & Treasury (RCTS)',
                'icon' => 'fa-solid fa-coins',
                'badge' => 'bg-yellow-50 text-yellow-700 border-yellow-200',
                'description' => 'Real property taxes, local treasury payments, assessments, and official receipts.',
            ],
            'tmm' => [
                'key' => 'tmm',
                'code' => 'TMM',
                'name' => 'Transport & Mobility Management (TMM)',
                'short' => 'Transport & Mobility (TMM)',
                'icon' => 'fa-solid fa-traffic-light',
                'badge' => 'bg-amber-50 text-amber-700 border-amber-200',
                'description' => 'Traffic flow, road obstructions, illegal parking, and terminal management.',
            ],
            'pafm' => [
                'key' => 'pafm',
                'code' => 'PAFM',
                'name' => 'Public Assets & Facilities Management (PAFM)',
                'short' => 'Public Assets & Facilities (PAFM)',
                'icon' => 'fa-solid fa-road',
                'badge' => 'bg-blue-50 text-blue-700 border-blue-200',
                'description' => 'Roads, streetlights, drainage maintenance, public markets, and city facilities.',
            ],
            'it' => [
                'key' => 'it',
                'code' => 'IT',
                'name' => 'Information Technology Department (IT)',
                'short' => 'Information Technology (IT)',
                'icon' => 'fa-solid fa-laptop-code',
                'badge' => 'bg-slate-100 text-slate-700 border-slate-200',
                'description' => 'Portal outages, mobile app bug reports, and citizen account technical support.',
            ],
        ];
    }

    function findCiventralDepartment(string $deptKeyOrCode): ?array {
        $depts = getCiventralDepartments();
        $needle = strtolower(trim($deptKeyOrCode));
        if ($needle === '') {
            return null;
        }
        if (isset($depts[$needle])) {
            return $depts[$needle];
        }
        foreach ($depts as $dept) {
            if (
                strtolower($dept['code']) === $needle
                || strtolower($dept['name']) === $needle
                || strtolower($dept['short']) === $needle
            ) {
                return $dept;
            }
        }
        return null;
    }

    function buildDepartmentWhereClause(array $dept, array &$params): string {
        $params[':dept_name'] = $dept['name'];
        $params[':dept_short'] = $dept['short'];
        $params[':dept_code_eq'] = $dept['code'];
        $params[':dept_code_paren'] = '%(' . $dept['code'] . ')%';
        return "(`assigned_department` = :dept_name OR `assigned_department` = :dept_short OR UPPER(TRIM(`assigned_department`)) = UPPER(:dept_code_eq) OR `assigned_department` LIKE :dept_code_paren)";
    }
}
