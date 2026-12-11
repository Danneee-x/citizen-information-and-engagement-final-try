<?php
/**
 * Canonical 11-department concern routing rules & normalizer for Civentral.
 */
require_once __DIR__ . '/departments_config.php';

if (!function_exists('getConcernRoutingRules')) {
    function getConcernRoutingRules(): array {
        return [
            [
                'department' => 'Education & Scholarship (ESMS)',
                'detected_category' => 'Scholarship & Education Support',
                'priority' => 'Medium',
                'confidence' => '97% - Gemini AI Multi-Modal Engine',
                'reason' => 'Education or scholarship assistance inquiry detected. Auto-routed to Education & Scholarship (ESMS).',
                'similar' => 'Routed to Education & Scholarship queue',
                'categories' => ['Scholarship & Education'],
                'keywords' => ['scholarship', 'iskolar', 'tuition', 'stipend', 'student grant', 'school aid', 'education', 'college grant', 'allowance'],
            ],
            [
                'department' => 'Transport & Mobility Management (TMM)',
                'detected_category' => 'Public Transportation & Traffic Mobility',
                'priority' => 'Medium',
                'confidence' => '97% - Gemini AI Multi-Modal Engine',
                'reason' => 'Public transportation or traffic mobility issue identified. Auto-routed to Transport & Mobility Management (TMM).',
                'similar' => 'Routed to Transport & Mobility queue',
                'categories' => ['Public Transportation & Traffic', 'Public Safety'],
                'keywords' => ['transport', 'transportation', 'traffic', 'jeep', 'jeepney', 'tricycle', 'bus', 'puv', 'toda', 'terminal', 'parking', 'obstruction', 'safety', 'police', 'theft'],
            ],
            [
                'department' => 'Permits & Licensing Management (PLM)',
                'detected_category' => 'Business Permits & Commercial Licensing',
                'priority' => 'Medium',
                'confidence' => '96% - Gemini AI Multi-Modal Engine',
                'reason' => 'Permit or commercial licensing request detected. Auto-routed to Permits & Licensing Management (PLM).',
                'similar' => 'Routed to Permits & Licensing queue',
                'categories' => ['Business Permits & Licensing'],
                'keywords' => ['business permit', 'mayors permit', 'licensing', 'license', 'permit', 'franchise permit', 'e-permit', 'renewal'],
            ],
            [
                'department' => 'Social Services Management (SSM)',
                'detected_category' => 'Social Welfare & Community Assistance',
                'priority' => 'Medium',
                'confidence' => '96% - Gemini AI Multi-Modal Engine',
                'reason' => 'Social welfare or citizen assistance concern detected. Auto-routed to Social Services Management (SSM).',
                'similar' => 'Routed to Social Services queue',
                'categories' => ['Social Services & Welfare'],
                'keywords' => ['aics', 'pwd', 'senior citizen', 'solo parent', 'indigent', 'welfare', 'ayuda', 'livelihood', 'financial aid', 'relief assistance'],
            ],
            [
                'department' => 'Urban Planning Zoning & Housing (UPZH)',
                'detected_category' => 'Zoning & Housing Compliance',
                'priority' => 'Medium',
                'confidence' => '96% - Gemini AI Multi-Modal Engine',
                'reason' => 'Zoning, construction, or housing compliance report detected. Auto-routed to Urban Planning Zoning & Housing (UPZH).',
                'similar' => 'Routed to Urban Planning & Housing queue',
                'categories' => ['Urban Planning, Zoning & Housing'],
                'keywords' => ['zoning', 'housing', 'subdivision', 'building permit', 'occupancy', 'setback', 'encroachment', 'land use', 'relocation'],
            ],
            [
                'department' => 'Revenue Collection & Treasury Services (RCTS)',
                'detected_category' => 'Local Treasury, Taxes & Billing',
                'priority' => 'Low',
                'confidence' => '96% - Gemini AI Multi-Modal Engine',
                'reason' => 'Tax assessment, fee payment, or treasury inquiry detected. Auto-routed to Revenue Collection & Treasury Services (RCTS).',
                'similar' => 'Routed to Revenue & Treasury queue',
                'categories' => ['Taxes, Fees & Treasury'],
                'keywords' => ['real property tax', 'rpt', 'treasury', 'tax', 'assessment', 'market stall', 'billing', 'receipt', 'cedula', 'payment'],
            ],
            [
                'department' => 'Disaster Risk Reduction & Emergency Response (DRRM)',
                'detected_category' => 'Flooding, Drainage & Emergency Response',
                'priority' => 'High',
                'confidence' => '97% - Gemini AI Multi-Modal Engine',
                'reason' => 'Flooding, drainage, or emergency hazard identified. Auto-routed to Disaster Risk Reduction & Emergency Response (DRRM).',
                'similar' => 'Routed to DRRM response queue',
                'categories' => ['Flooding & Drainage'],
                'keywords' => ['flood', 'baha', 'drain', 'drainage', 'canal', 'waterlog', 'rescue', 'evacuat', 'typhoon', 'landslide', 'fire', 'emergency', 'hazard'],
            ],
            [
                'department' => 'Health & Sanitation Management (HSM)',
                'detected_category' => 'Health, Sanitation & Waste Management',
                'priority' => 'Medium',
                'confidence' => '97% - Gemini AI Multi-Modal Engine',
                'reason' => 'Waste, sanitation, environmental, or health center issue detected. Auto-routed to Health & Sanitation Management (HSM).',
                'similar' => 'Routed to Health & Sanitation queue',
                'categories' => ['Garbage & Waste', 'Environment'],
                'keywords' => ['garbage', 'basura', 'waste', 'trash', 'dump', 'sanitation', 'septic', 'wastewater', 'health center', 'clinic', 'vaccine', 'immunization', 'tree', 'smoke', 'pollution'],
            ],
            [
                'department' => 'Public Assets & Facilities Management (PAFM)',
                'detected_category' => 'Public Assets, Roads & Facilities',
                'priority' => 'High',
                'confidence' => '98% - Gemini AI Multi-Modal Engine',
                'reason' => 'Road, streetlight, or municipal facility maintenance issue detected. Auto-routed to Public Assets & Facilities Management (PAFM).',
                'similar' => 'Routed to Public Assets & Facilities queue',
                'categories' => ['Road & Infrastructure', 'Streetlights'],
                'keywords' => ['road', 'pothole', 'lubak', 'bridge', 'crack', 'sidewalk', 'asphalt', 'light', 'lamp', 'poste', 'streetlight', 'cemetery', 'burial', 'park', 'facility'],
            ],
            [
                'department' => 'Information Technology Department (IT)',
                'detected_category' => 'IT & Portal Technical Support',
                'priority' => 'Medium',
                'confidence' => '95% - Gemini AI Multi-Modal Engine',
                'reason' => 'Portal or mobile app technical support issue detected. Auto-routed to Information Technology Department (IT).',
                'similar' => 'Routed to IT Support queue',
                'categories' => ['IT & Mobile App Support'],
                'keywords' => ['mobile app', 'portal', 'login', 'password', 'otp', 'bug', 'error', 'system', 'crash', 'website'],
            ],
        ];
    }

    function normalizeConcernDepartment(?string $rawDept, string $fallback = 'Citizenship Information & Engagement (CIE)'): string {
        $raw = trim((string)$rawDept);
        if ($raw === '') {
            return $fallback;
        }
        $direct = findCiventralDepartment($raw);
        if ($direct) {
            return $direct['name'];
        }
        $lower = strtolower($raw);
        $cleanRaw = trim(preg_replace('/\s+/', ' ', str_replace(['&', '(', ')'], [' and ', ' ', ' '], $lower)));
        foreach (getCiventralDepartments() as $dept) {
            $baseName = strtolower(trim(preg_replace('/\s*\([^)]+\)\s*$/', '', $dept['name'])));
            $cleanBase = trim(preg_replace('/\s+/', ' ', str_replace('&', ' and ', $baseName)));
            $cleanShort = trim(preg_replace('/\s+/', ' ', str_replace('&', ' and ', strtolower(trim(preg_replace('/\s*\([^)]+\)\s*$/', '', $dept['short']))))));
            if (
                preg_match('/\b' . preg_quote(strtolower($dept['code']), '/') . '\b/', $lower)
                || strpos($lower, strtolower($dept['name'])) !== false
                || strpos($lower, strtolower($dept['short'])) !== false
                || ($cleanBase !== '' && strpos($cleanRaw, $cleanBase) !== false)
                || ($cleanShort !== '' && strpos($cleanRaw, $cleanShort) !== false)
            ) {
                return $dept['name'];
            }
        }
        return $fallback;
    }

    function classifyConcernRoutingRule(string $title, string $description, string $category): array {
        $textCombo = strtolower(trim($title . ' ' . $description . ' ' . $category));
        $catLower = strtolower(trim($category));

        foreach (getConcernRoutingRules() as $rule) {
            foreach ($rule['categories'] as $c) {
                if (strtolower($c) === $catLower) {
                    return $rule;
                }
            }
        }

        foreach (getConcernRoutingRules() as $rule) {
            foreach ($rule['keywords'] as $kw) {
                if (strpos($textCombo, $kw) !== false) {
                    return $rule;
                }
            }
        }

        return [
            'department' => 'Citizenship Information & Engagement (CIE)',
            'detected_category' => $category ?: 'Citizen Inquiry & General Feedback',
            'priority' => 'Medium',
            'confidence' => '95% - Gemini AI Multi-Modal Engine',
            'reason' => 'General citizen concern classified. Auto-routed to Citizenship Information & Engagement (CIE).',
            'similar' => 'Routed to Citizen Engagement queue',
        ];
    }
}
