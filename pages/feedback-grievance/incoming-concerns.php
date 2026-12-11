<?php
$basePath = '../../';
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../config/database.php';

include '../../includes/header.php';
include '../../includes/sidebar.php';

// Database Connection & Live Grievance Data
$pdo = getDbConnection();

// Ensure required columns exist in citizen_concerns table (thorough auto-migration)
$requiredConcernCols = [
    'citizen_user_id' => 'INT UNSIGNED NULL',
    'citizen_name' => "VARCHAR(150) NOT NULL DEFAULT 'Anonymous Resident'",
    'citizen_phone' => 'VARCHAR(50) NULL',
    'citizen_email' => 'VARCHAR(150) NULL',
    'is_anonymous' => 'TINYINT(1) NOT NULL DEFAULT 0',
    'category' => 'VARCHAR(100) NOT NULL DEFAULT "General"',
    'sub_category' => 'VARCHAR(100) NULL',
    'location' => 'VARCHAR(255) NOT NULL DEFAULT ""',
    'barangay' => 'VARCHAR(100) NOT NULL DEFAULT ""',
    'district' => 'VARCHAR(50) NULL DEFAULT "District 1"',
    'gps_coordinates' => 'VARCHAR(100) NULL',
    'status' => "ENUM('New', 'Under Review', 'Routed', 'In Progress', 'Resolved', 'Closed') NOT NULL DEFAULT 'New'",
    'priority' => "ENUM('Urgent', 'High', 'Medium', 'Low') NOT NULL DEFAULT 'Medium'",
    'assigned_department' => 'VARCHAR(150) NULL',
    'ai_detected_category' => 'VARCHAR(100) NULL',
    'ai_confidence_score' => 'VARCHAR(100) NULL',
    'photo_evidence_url' => 'MEDIUMTEXT NULL',
    'attachments' => 'TEXT NULL',
    'resolution_notes' => 'TEXT NULL',
    'resolved_at' => 'DATETIME NULL'
];
foreach ($requiredConcernCols as $col => $def) {
    try {
        $chk = $pdo->query("SHOW COLUMNS FROM `citizen_concerns` LIKE '{$col}'")->fetch();
        if (!$chk) {
            $pdo->exec("ALTER TABLE `citizen_concerns` ADD COLUMN `{$col}` {$def}");
        }
    } catch (Throwable $e) {}
}

// Dynamic primary key detection (supports either concern_id or id)
$pkCol = 'id';
try {
    $concernCols = $pdo->query("SHOW COLUMNS FROM `citizen_concerns`")->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('concern_id', $concernCols)) {
        $pkCol = 'concern_id';
    } elseif (in_array('id', $concernCols)) {
        $pkCol = 'id';
    }
} catch (Throwable $e) {}

require_once __DIR__ . '/../../includes/concern_clustering.php';

// Fetch all concerns from MySQL

// Idempotent PST timezone alignment for early UTC records (before 08:00 AM on 2026-10-10)
try {
    $pdo->exec("UPDATE `citizen_concerns` 
                SET `created_at` = DATE_ADD(`created_at`, INTERVAL 8 HOUR), 
                    `updated_at` = DATE_ADD(`updated_at`, INTERVAL 8 HOUR) 
                WHERE `created_at` >= '2026-10-10 00:00:00' 
                  AND `created_at` < '2026-10-10 08:00:00'");
} catch (Throwable $e) {}
$stmt = $pdo->query("SELECT * FROM `citizen_concerns` ORDER BY `{$pkCol}` DESC");
$dbConcerns = $stmt->fetchAll();

// Intelligent Incident Clustering & Multi-Report Dynamic Escalation
$dbConcerns = clusterConcerns($dbConcerns, $pdo, true);

// Fetch summary metrics (reflecting escalated urgent priority)
$totalTickets = count($dbConcerns);
$newUnroutedTickets = 0;
$urgentTickets = 0;
$anonymousTickets = 0;
$multiReportHotspotsCount = 0;

foreach ($dbConcerns as $c) {
    if (in_array($c['status'] ?? 'New', ['New', 'Under Review'])) {
        $newUnroutedTickets++;
    }
    if (in_array($c['priority'] ?? 'Medium', ['Urgent', 'High'])) {
        $urgentTickets++;
    }
    if (!empty($c['is_anonymous'])) {
        $anonymousTickets++;
    }
    if (!empty($c['is_cluster'])) {
        $multiReportHotspotsCount++;
    }
}
$anonPct = $totalTickets > 0 ? round(($anonymousTickets / $totalTickets) * 100, 1) : 0;

// Available Caloocan Official Municipal Departments (Reference from Department Management)
$caloocanDepartments = [];
try {
    $deptStmt = $pdo->query("SELECT `department_name` FROM `departments` WHERE `status` = 'Active' ORDER BY `department_id` ASC");
    $caloocanDepartments = $deptStmt->fetchAll(PDO::FETCH_COLUMN);
} catch (Exception $e) {}

if (empty($caloocanDepartments)) {
    $caloocanDepartments = [
        'Public Assets & Facilities Management (PAFM)',
        'Health & Sanitation Management (HSM)',
        'Disaster Risk Reduction & Emergency Response (DRRM)',
        'Transport & Mobility Management (TMM)',
        'Citizenship Information & Engagement (CIE)',
        'Social Services Management (SSM)',
        'Permits & Licensing Management (PLM)',
        'Urban Planning Zoning & Housing (UPZH)',
        'Revenue Collection & Treasury Services (RCTS)',
        'Education & Scholarship (ESMS)',
        'Information Technology Department (IT)'
    ];
}

// Transform records for rendering
$concerns = [];
foreach ($dbConcerns as $row) {
    $cat = $row['category'];
    $catColor = 'bg-slate-100 text-slate-700 border-slate-200';
    if (stripos($cat, 'Infrastructure') !== false || stripos($cat, 'Road') !== false) {
        $catColor = 'bg-blue-50 text-[#0f53d1] border-blue-200';
    } else if (stripos($cat, 'Sanitation') !== false || stripos($cat, 'Garbage') !== false || stripos($cat, 'Waste') !== false) {
        $catColor = 'bg-emerald-50 text-emerald-600 border-emerald-200';
    } else if (stripos($cat, 'Safety') !== false || stripos($cat, 'Peace') !== false) {
        $catColor = 'bg-rose-50 text-rose-600 border-rose-200';
    } else if (stripos($cat, 'Noise') !== false) {
        $catColor = 'bg-purple-50 text-purple-600 border-purple-200';
    } else if (stripos($cat, 'Flood') !== false || stripos($cat, 'Drain') !== false) {
        $catColor = 'bg-cyan-50 text-cyan-600 border-cyan-200';
    } else if (stripos($cat, 'Light') !== false) {
        $catColor = 'bg-amber-50 text-amber-600 border-amber-200';
    } else if (stripos($cat, 'Environment') !== false) {
        $catColor = 'bg-teal-50 text-teal-600 border-teal-200';
    }

    $stat = $row['status'];
    $statusBadge = 'bg-slate-100 text-slate-700 border-slate-200';
    if ($stat === 'New') $statusBadge = 'bg-blue-50 text-[#0f53d1] border-blue-200';
    else if ($stat === 'Under Review') $statusBadge = 'bg-amber-50 text-amber-600 border-amber-200';
    else if ($stat === 'Routed') $statusBadge = 'bg-purple-50 text-purple-600 border-purple-200';
    else if ($stat === 'In Progress') $statusBadge = 'bg-indigo-50 text-indigo-600 border-indigo-200';
    else if ($stat === 'Resolved') $statusBadge = 'bg-emerald-50 text-emerald-600 border-emerald-200';
    else if ($stat === 'Closed') $statusBadge = 'bg-slate-100 text-slate-600 border-slate-200';

    $prio = $row['priority'];
    $prioBadge = 'bg-slate-100 text-slate-700 border-slate-200';
    if ($prio === 'Urgent') $prioBadge = 'bg-rose-50 text-rose-600 border-rose-200';
    else if ($prio === 'High') $prioBadge = 'bg-amber-50 text-amber-600 border-amber-200';
    else if ($prio === 'Medium') $prioBadge = 'bg-blue-50 text-[#0f53d1] border-blue-200';

    if (!function_exists('resolveEvidenceUrl')) {
        function resolveEvidenceUrl($url) {
            if (empty($url) || !is_string($url)) return '';
            $url = trim($url);
            if (strpos($url, 'data:image/') === 0) return $url;
            if (strpos($url, 'https://citizenship.civentral.tech/assets/uploads/') === 0) {
                return str_replace('https://citizenship.civentral.tech', 'https://api-citizen.civentral.tech', $url);
            }
            if (strpos($url, 'http://citizenship.civentral.tech/assets/uploads/') === 0) {
                return str_replace('http://citizenship.civentral.tech', 'https://api-citizen.civentral.tech', $url);
            }
            if (strpos($url, 'http://') === 0 || strpos($url, 'https://') === 0) return $url;
            $clean = ltrim($url, '/');
            $isLocal = (!empty($_SERVER['HTTP_HOST']) && (strpos($_SERVER['HTTP_HOST'], 'localhost') !== false || strpos($_SERVER['HTTP_HOST'], '127.0.0.1') !== false));
            if ($isLocal) {
                return (strpos($clean, 'assets/') === 0) ? '../../' + $clean : '../../assets/' + clean;
            }
            $cleanAsset = (strpos($clean, 'assets/') === 0) ? $clean : 'assets/' . $clean;
            return 'https://api-citizen.civentral.tech/' . $cleanAsset;
        }
    }

    $rawAttachments = [];
    if (!empty($row['attachments'])) {
        $dec = json_decode($row['attachments'], true);
        if (is_array($dec)) $rawAttachments = $dec;
    }
    if (empty($rawAttachments) && !empty($row['photo_evidence_url'])) {
        $rawAttachments = [$row['photo_evidence_url']];
    }
    $resolvedAttachments = [];
    foreach ($rawAttachments as $att) {
        if (!empty($att)) {
            $resolvedAttachments[] = resolveEvidenceUrl($att);
        }
    }
    $resolvedPhotoEvidence = resolveEvidenceUrl($row['photo_evidence_url']);

    $concerns[] = [
        'id' => $row['ticket_number'] ?? $row['id'] ?? 1,
        'concern_id' => $row['concern_id'] ?? $row['id'] ?? null,
        'title' => $row['title'],
        'full_text' => $row['description'],
        'category' => $row['category'],
        'sub_category' => $row['sub_category'] ?? '',
        'category_color' => $catColor,
        'submitted_by' => $row['is_anonymous'] ? 'Anonymous Resident' : $row['citizen_name'],
        'citizen_phone' => $row['is_anonymous'] ? 'Confidential / Masked' : ($row['citizen_phone'] ?: 'None'),
        'citizen_email' => $row['is_anonymous'] ? 'Confidential / Masked' : ($row['citizen_email'] ?: 'None'),
        'is_anonymous' => (bool)$row['is_anonymous'],
        'citizen_id' => $row['is_anonymous'] ? 'ANON-' . substr(md5($row['ticket_number']), 0, 4) : ($row['citizen_user_id'] ? 'CTZ-' . str_pad($row['citizen_user_id'], 4, '0', STR_PAD_LEFT) : 'CTZ-APP'),
        'date_filed' => date('M j, Y • h:i A', strtotime($row['created_at'])),
        'attachments' => $resolvedAttachments,
        'photo_evidence_url' => $resolvedPhotoEvidence,
        'location' => $row['location'] . ($row['barangay'] ? ', ' . $row['barangay'] : ''),
        'barangay' => $row['barangay'],
        'district' => $row['district'] ?? '',
        'gps_coordinates' => $row['gps_coordinates'] ?? '',
        'status' => $row['status'],
        'status_badge' => $statusBadge,
        'priority' => $row['priority'],
        'priority_badge' => $prioBadge,
        'assigned_dept' => $row['assigned_department'] ?? 'Unassigned',
        'ai_detected_category' => $row['ai_detected_category'] ?? $row['category'],
        'ai_confidence_score' => $row['ai_confidence_score'] ?? '95%',
        'resolution_notes' => $row['resolution_notes'] ?? '',
        'resolved_at' => $row['resolved_at'] ? date('M j, Y • h:i A', strtotime($row['resolved_at'])) : null,
        'updates_count' => ($row['status'] === 'Resolved' ? 4 : ($row['status'] === 'In Progress' ? 3 : ($row['status'] === 'Routed' ? 2 : 1))),
        'is_cluster' => !empty($row['is_cluster']),
        'cluster_count' => !empty($row['cluster_count']) ? (int)$row['cluster_count'] : 1,
        'cluster_id' => $row['cluster_id'] ?? null,
        'cluster_title' => $row['cluster_title'] ?? '',
        'sibling_tickets' => $row['sibling_tickets'] ?? [],
        'sibling_details' => $row['sibling_details'] ?? [],
        'is_escalated_urgent' => !empty($row['is_escalated_urgent']),
        'cluster_escalation_reason' => $row['cluster_escalation_reason'] ?? ''
    ];
}
?>

<style>
    .custom-scrollbar::-webkit-scrollbar {
        height: 6px;
        width: 6px;
    }
    .custom-scrollbar::-webkit-scrollbar-track {
        background: transparent;
    }
    .custom-scrollbar::-webkit-scrollbar-thumb {
        background-color: #cbd5e1;
        border-radius: 20px;
    }
</style>

<main class="flex-1 p-4 md:p-6 lg:p-8 w-full overflow-y-auto bg-slate-50/50 min-h-[calc(100vh-4rem)] space-y-6">

    <!-- Top Action & Title Header Bar -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 border-b border-slate-200/80 pb-5">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-blue-50 text-[#0f53d1] flex items-center justify-center text-lg border border-blue-100 shadow-xs">
                <i class="fa-solid fa-inbox"></i>
            </div>
            <div>
                <div class="flex items-center space-x-2 text-xs font-bold uppercase tracking-wider text-slate-400 mb-1">
                    <span>Feedback & Grievance</span>
                    <i class="fa-solid fa-chevron-right text-[8px] opacity-60"></i>
                    <span class="text-brand-dark">Incoming Concerns</span>
                </div>
                <h1 class="text-xl md:text-2xl font-black text-slate-900 tracking-tight">Incoming Concerns</h1>
            </div>
        </div>

        <div class="flex items-center gap-2.5 flex-wrap">
            <button onclick="exportConcernsReport()" class="px-3.5 py-2.5 bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 font-bold text-xs rounded-xl shadow-xs transition flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-download text-slate-400"></i>
                <span>Export Tickets</span>
            </button>
        </div>
    </div>

    <!-- KPI Summary Cards Row (4 Live Cards) -->
    <div id="concernsKpiSection">
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        
        <!-- Card 1: Total Concerns -->
        <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5 space-y-3">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold text-slate-400 uppercase tracking-wider">Total Filed Tickets</span>
                <div class="w-10 h-10 rounded-xl bg-blue-50 text-[#0f53d1] flex items-center justify-center text-base border border-blue-100">
                    <i class="fa-solid fa-comments"></i>
                </div>
            </div>
            <div>
                <h3 class="text-2xl font-black text-slate-900 tracking-tight"><?php echo number_format($totalTickets); ?></h3>
                <p class="text-[11px] font-semibold text-emerald-600 flex items-center gap-1 mt-1">
                    <i class="fa-solid fa-database"></i>
                    <span>Live MySQL Citizen Records</span>
                </p>
            </div>
        </div>

        <!-- Card 2: New Unrouted -->
        <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5 space-y-3">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold text-slate-400 uppercase tracking-wider">New & Unrouted</span>
                <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center text-base border border-amber-100">
                    <i class="fa-solid fa-envelope-open-text"></i>
                </div>
            </div>
            <div>
                <h3 class="text-2xl font-black text-slate-900 tracking-tight"><?php echo number_format($newUnroutedTickets); ?> Tickets</h3>
                <p class="text-[11px] font-semibold text-amber-600 flex items-center gap-1 mt-1">
                    <i class="fa-solid fa-clock"></i>
                    <span>Requires AI / Staff routing</span>
                </p>
            </div>
        </div>

        <!-- Card 3: Urgent Priority -->
        <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5 space-y-3">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold text-slate-400 uppercase tracking-wider">Urgent Safety Tickets</span>
                <div class="w-10 h-10 rounded-xl bg-rose-50 text-rose-600 flex items-center justify-center text-base border border-rose-100">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                </div>
            </div>
            <div>
                <h3 class="text-2xl font-black text-slate-900 tracking-tight"><?php echo number_format($urgentTickets); ?> Urgent / High</h3>
                <p class="text-[11px] font-semibold text-rose-600 flex items-center gap-1 mt-1">
                    <i class="fa-solid fa-bolt"></i>
                    <span><?php echo $multiReportHotspotsCount > 0 ? "{$multiReportHotspotsCount} in Multi-Report Hotspots" : 'Fast-track SLA dispatch'; ?></span>
                </p>
            </div>
        </div>

        <!-- Card 4: Anonymous Submissions -->
        <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5 space-y-3">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold text-slate-400 uppercase tracking-wider">Anonymous Submissions</span>
                <div class="w-10 h-10 rounded-xl bg-purple-50 text-purple-600 flex items-center justify-center text-base border border-purple-100">
                    <i class="fa-solid fa-user-secret"></i>
                </div>
            </div>
            <div>
                <h3 class="text-2xl font-black text-slate-900 tracking-tight"><?php echo number_format($anonymousTickets); ?> (<?php echo $anonPct; ?>%)</h3>
                <p class="text-[11px] font-semibold text-purple-600 flex items-center gap-1 mt-1">
                    <i class="fa-solid fa-shield"></i>
                    <span>Protected citizen identity</span>
                </p>
            </div>
        </div>

    </div>
    <script type="application/json" id="concernsDataJson"><?php echo json_encode(array_column($concerns, null, 'id')); ?></script>
    </div>

    <!-- Main Full-Width Table Layout -->
    <div id="concernsTableContainer" class="w-full space-y-4">

            <!-- Multi-Filter & Search Bar Card -->
            <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-4 space-y-3">
                <div class="flex flex-col md:flex-row items-stretch md:items-center justify-between gap-3">
                    
                    <!-- Search Input -->
                    <div class="relative flex-1">
                        <i class="fa-solid fa-search absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400 text-xs"></i>
                        <input type="text" id="concernSearchInput" oninput="filterConcernsTable()" placeholder="Search ticket ID, title, keywords, or location..." class="w-full pl-9 pr-3 py-2.5 bg-slate-50 border border-slate-200 text-slate-800 font-medium rounded-xl text-xs outline-none focus:ring-2 focus:ring-[#0f53d1]/40 focus:border-[#0f53d1]">
                    </div>

                    <!-- Category Filter -->
                    <select id="concernCategoryFilter" onchange="filterConcernsTable()" class="bg-slate-50 border border-slate-200 text-slate-800 font-semibold rounded-xl py-2.5 px-3 text-xs outline-none cursor-pointer">
                        <option value="">All Categories</option>
                        <option value="Infrastructure">Infrastructure</option>
                        <option value="Road">Road & Infrastructure</option>
                        <option value="Sanitation">Sanitation</option>
                        <option value="Garbage">Garbage & Waste</option>
                        <option value="Safety">Public Safety</option>
                        <option value="Noise">Noise Complaint</option>
                        <option value="Flooding">Flooding & Drainage</option>
                        <option value="Streetlights">Streetlights</option>
                        <option value="Environment">Environment</option>
                    </select>

                    <!-- Status Filter -->
                    <select id="concernStatusFilter" onchange="filterConcernsTable()" class="bg-slate-50 border border-slate-200 text-slate-800 font-semibold rounded-xl py-2.5 px-3 text-xs outline-none cursor-pointer">
                        <option value="">All Statuses</option>
                        <option value="New">New</option>
                        <option value="Under Review">Under Review</option>
                        <option value="Routed">Routed</option>
                        <option value="In Progress">In Progress</option>
                        <option value="Resolved">Resolved</option>
                        <option value="Closed">Closed</option>
                    </select>

                    <!-- Priority Filter -->
                    <select id="concernPriorityFilter" onchange="filterConcernsTable()" class="bg-slate-50 border border-slate-200 text-slate-800 font-semibold rounded-xl py-2.5 px-3 text-xs outline-none cursor-pointer">
                        <option value="">All Priorities</option>
                        <option value="Urgent">Urgent</option>
                        <option value="High">High</option>
                        <option value="Medium">Medium</option>
                        <option value="Low">Low</option>
                    </select>
                </div>
            </div>

            <!-- Table Card -->
            <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
                <div class="p-4 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
                    <div class="flex items-center gap-2">
                        <h3 class="text-xs font-black text-slate-900 uppercase tracking-wider">Incoming Grievance Tickets</h3>
                        <span id="concernsTotalBadge" class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-blue-100 text-[#0f53d1]"><?php echo count($concerns); ?> total</span>
                    </div>
                    <div class="flex items-center gap-3">
                        <span class="text-xs text-slate-400 font-medium hidden sm:inline">Click row to open details modal</span>
                        <button type="button" id="refreshQueueBtn" onclick="refreshQueue()" class="px-3 py-1.5 bg-slate-50 hover:bg-slate-100 border border-slate-200 text-slate-700 font-bold text-xs rounded-lg transition flex items-center gap-1.5 cursor-pointer" title="Refresh tickets without reloading page">
                            <i id="refreshIcon" class="fa-solid fa-arrows-rotate text-[#0f53d1] text-[11px]"></i>
                            <span>Refresh</span>
                        </button>
                    </div>
                </div>

                <div class="overflow-x-auto custom-scrollbar">
                    <table class="w-full text-left border-collapse min-w-[950px]">
                        <thead>
                            <tr class="bg-slate-50/80 border-b border-slate-200 text-[10px] font-bold text-slate-400 uppercase tracking-wider">
                                <th class="py-3.5 px-4">Ticket ID & Subject</th>
                                <th class="py-3.5 px-3">Category</th>
                                <th class="py-3.5 px-3">Submitted By</th>
                                <th class="py-3.5 px-3">Location Tag</th>
                                <th class="py-3.5 px-3">Date Filed</th>
                                <th class="py-3.5 px-3 text-center">Priority</th>
                                <th class="py-3.5 px-3 text-center">Status</th>
                                <th class="py-3.5 px-3 text-center">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="concernsTableBody" class="divide-y divide-slate-100 text-xs font-medium text-slate-700">
                            <?php if (empty($concerns)): ?>
                            <tr>
                                <td colspan="8" class="py-12 text-center text-slate-400 font-medium text-xs">
                                    <i class="fa-solid fa-folder-open text-3xl mb-2 opacity-40 block"></i>
                                    No incoming grievance tickets found in database.
                                </td>
                            </tr>
                            <?php else: ?>
                            <?php foreach ($concerns as $item): ?>
                            <tr onclick="selectConcernRow(this, '<?php echo $item['id']; ?>')" class="concern-row hover:bg-slate-50 transition cursor-pointer select-none" data-id="<?php echo $item['id']; ?>" data-cat="<?php echo htmlspecialchars($item['category']); ?>" data-status="<?php echo htmlspecialchars($item['status']); ?>" data-priority="<?php echo htmlspecialchars($item['priority']); ?>">
                                <td class="py-3.5 px-4">
                                    <div class="flex items-center gap-3">
                                        <div class="w-9 h-9 rounded-xl bg-blue-50 text-[#0f53d1] flex items-center justify-center shrink-0 font-black text-xs border border-blue-100">
                                            <i class="fa-solid fa-ticket"></i>
                                        </div>
                                        <div class="min-w-0 space-y-0.5">
                                            <div class="flex items-center gap-1.5 flex-wrap">
                                                <p class="font-bold text-slate-900 text-xs truncate max-w-xs"><?php echo htmlspecialchars($item['title']); ?></p>
                                                <?php if (!empty($item['is_cluster'])): ?>
                                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[9px] font-black bg-rose-50 text-rose-700 border border-rose-200" title="<?php echo htmlspecialchars($item['cluster_escalation_reason']); ?>">
                                                    <i class="fa-solid fa-fire text-rose-500 animate-pulse"></i>
                                                    <span><?php echo $item['cluster_count']; ?> Reports • Urgent Hotspot</span>
                                                </span>
                                                <?php endif; ?>
                                            </div>
                                            <span class="text-[10px] font-bold text-[#0f53d1]"><?php echo $item['id']; ?></span>
                                        </div>
                                    </div>
                                </td>
                                <td class="py-3.5 px-3">
                                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold border <?php echo $item['category_color']; ?>">
                                        <?php echo htmlspecialchars($item['category']); ?>
                                    </span>
                                </td>
                                <td class="py-3.5 px-3">
                                    <p class="font-bold text-slate-900 flex items-center gap-1">
                                        <?php if ($item['is_anonymous']): ?>
                                            <i class="fa-solid fa-user-secret text-purple-500 text-[10px]"></i>
                                        <?php endif; ?>
                                        <?php echo htmlspecialchars($item['submitted_by']); ?>
                                    </p>
                                    <span class="text-[10px] text-slate-400 font-semibold"><?php echo $item['citizen_id']; ?></span>
                                </td>
                                <td class="py-3.5 px-3 text-slate-600 font-medium">
                                    <span class="truncate block max-w-xs"><i class="fa-solid fa-location-dot text-rose-500 mr-1 text-[10px]"></i><?php echo htmlspecialchars($item['location']); ?></span>
                                </td>
                                <td class="py-3.5 px-3 whitespace-nowrap text-[11px] font-bold text-slate-800">
                                    <?php echo $item['date_filed']; ?>
                                </td>
                                <td class="py-3.5 px-3 text-center">
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold border <?php echo $item['priority_badge']; ?>">
                                        <?php echo $item['priority']; ?>
                                    </span>
                                    <?php if (!empty($item['is_cluster'])): ?>
                                    <span class="block text-[8px] font-extrabold text-rose-600 mt-0.5 whitespace-nowrap">
                                        <i class="fa-solid fa-bolt text-[7px]"></i> Hotspot Escalated
                                    </span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-3 text-center">
                                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold border <?php echo $item['status_badge']; ?>">
                                        <?php echo $item['status']; ?>
                                    </span>
                                    <?php if ($item['status'] === 'Routed'): ?>
                                    <span class="block text-[8px] font-extrabold text-purple-600 mt-0.5 whitespace-nowrap"><i class="fa-solid fa-bolt text-[7px]"></i> AI Auto-Routed</span>
                                    <?php elseif ($item['status'] === 'Under Review'): ?>
                                    <span class="block text-[8px] font-bold text-amber-600 mt-0.5 whitespace-nowrap"><i class="fa-solid fa-user-clock text-[7px]"></i> Triage Needed</span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3.5 px-3 text-center" onclick="event.stopPropagation();">
                                    <button onclick="selectConcernRow(this.closest('tr'), '<?php echo $item['id']; ?>')" class="w-8 h-8 rounded-xl bg-slate-100 hover:bg-[#0f53d1] hover:text-white text-slate-600 transition flex items-center justify-center cursor-pointer shadow-2xs" title="Open Concern Details Modal">
                                        <i class="fa-solid fa-expand text-xs"></i>
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

    </div>

</main>

<!-- ============================================================================== -->
<!-- CONCERN DETAILS & RESOLUTION MANAGEMENT MODAL                                  -->
<!-- ============================================================================== -->
<div id="concernDetailsModal" class="fixed inset-0 z-[9999] hidden bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white w-full max-w-2xl rounded-3xl shadow-2xl border border-slate-200/80 overflow-hidden transform transition-all my-8 animate-in fade-in zoom-in-95 duration-150">
        
        <!-- Light Header with Back/Close Button -->
        <div class="bg-white px-6 py-4.5 flex items-center justify-between border-b border-slate-100">
            <div class="flex items-center gap-3">
                <button type="button" onclick="closeConcernModal()" class="w-9 h-9 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-600 hover:text-slate-900 flex items-center justify-center transition cursor-pointer" title="Back to Concerns Queue">
                    <i class="fa-solid fa-arrow-left text-sm"></i>
                </button>
                <div class="w-10 h-10 rounded-2xl bg-blue-50 text-[#0f53d1] flex items-center justify-center text-lg border border-blue-100 shadow-xs">
                    <i class="fa-solid fa-comments"></i>
                </div>
                <div>
                    <div class="flex items-center gap-2">
                        <h3 class="font-extrabold text-base tracking-tight text-slate-900">Grievance Ticket Details</h3>
                        <span id="modalTicketId" class="text-xs font-mono font-bold text-[#0f53d1] bg-blue-50 px-2 py-0.5 rounded-lg border border-blue-100">TCK-2026-0000</span>
                    </div>
                    <p class="text-xs text-slate-400 font-medium mt-0.5">Municipal Citizen Feedback & Concern Inspector</p>
                </div>
            </div>

            <div class="flex items-center gap-2.5">
                <span id="modalStatusBadge" class="px-3 py-1 rounded-full text-[10px] font-black uppercase tracking-wider bg-blue-50 text-[#0f53d1] border border-blue-200">
                    NEW
                </span>
                <button type="button" onclick="closeConcernModal()" class="w-8 h-8 rounded-full bg-slate-100 text-slate-400 hover:text-slate-700 hover:bg-slate-200 flex items-center justify-center transition cursor-pointer text-sm" title="Close">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
        </div>

        <!-- Scrollable Modal Content -->
        <div class="p-6 space-y-5 max-h-[78vh] overflow-y-auto custom-scrollbar">

            <!-- Subject & Description Card -->
            <div class="bg-slate-50/80 rounded-2xl p-4.5 border border-slate-200/80 space-y-2.5">
                <div class="flex items-center justify-between">
                    <span class="text-[10px] font-black uppercase tracking-wider text-slate-400">Concern Title & Narrative</span>
                    <span id="modalCategoryBadge" class="px-2 py-0.5 rounded text-[10px] font-bold border bg-blue-50 text-[#0f53d1] border-blue-200">Garbage & Waste</span>
                </div>
                <h4 id="modalTitle" class="text-base font-black text-slate-900 leading-snug">Concern Subject Title</h4>
                <div class="bg-white p-3.5 rounded-xl border border-slate-200 text-xs text-slate-700 font-normal leading-relaxed">
                    <p id="modalFullText" class="whitespace-pre-line">Detailed concern description will display here...</p>
                </div>
            </div>

            <!-- Multi-Report Incident Convergence Banner -->
            <div id="modalClusterBanner" class="hidden bg-gradient-to-r from-rose-50 via-amber-50 to-rose-50 rounded-2xl p-4.5 border border-rose-200 shadow-xs space-y-3">
                <div class="flex items-center justify-between flex-wrap gap-2">
                    <div class="flex items-center gap-2.5">
                        <span class="w-8 h-8 rounded-xl bg-rose-600 text-white flex items-center justify-center text-xs shadow-xs shrink-0">
                            <i class="fa-solid fa-fire-flame-curved animate-pulse"></i>
                        </span>
                        <div>
                            <h5 id="modalClusterTitle" class="text-xs font-black text-rose-950 uppercase tracking-tight">Multiple Citizen Reports Detected (4 Reports)</h5>
                            <span class="text-[10px] text-rose-700 font-semibold">Incident Convergence Hotspot • Same Barangay & Location</span>
                        </div>
                    </div>
                    <span class="px-2.5 py-1 rounded-full text-[10px] font-black uppercase tracking-wider bg-rose-600 text-white shadow-xs flex items-center gap-1">
                        <i class="fa-solid fa-bolt"></i> Auto-Escalated to Urgent
                    </span>
                </div>
                
                <div class="bg-white/80 rounded-xl p-3 border border-rose-100 text-xs text-rose-900 leading-relaxed font-medium">
                    <p id="modalClusterReason">Multiple independent citizen reports have been filed for this identical incident. Priority automatically elevated to Urgent for emergency municipal dispatch.</p>
                </div>

                <div class="pt-1 border-t border-rose-200/60">
                    <span class="text-[10px] font-black uppercase text-slate-500 block mb-1.5 flex items-center gap-1">
                        <i class="fa-solid fa-link text-[#0f53d1]"></i> Linked Sibling Reports in this Incident Cluster:
                    </span>
                    <div id="modalSiblingTicketsContainer" class="flex flex-wrap gap-2">
                        <!-- Dynamic sibling ticket buttons injected by JS -->
                    </div>
                </div>
            </div>

            <!-- Citizen & Incident Details Card -->
            <div class="bg-white rounded-2xl border border-slate-200 p-4.5 space-y-3 shadow-xs">
                <div class="flex items-center justify-between border-b border-slate-100 pb-2.5">
                    <span class="text-xs font-black text-slate-900 uppercase tracking-wider flex items-center gap-2">
                        <i class="fa-solid fa-circle-info text-[#0f53d1]"></i>
                        <span>Incident & Citizen Profile</span>
                    </span>
                    <span id="modalAiScore" class="text-[10px] font-bold text-emerald-600 bg-emerald-50 px-2 py-0.5 rounded border border-emerald-200">98% AI Match</span>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                    <div class="p-2.5 bg-slate-50 rounded-xl border border-slate-200/60">
                        <span class="text-[10px] text-slate-400 font-bold uppercase block mb-0.5">Submitted By</span>
                        <div class="flex items-center gap-1.5 font-bold text-slate-900">
                            <i id="modalAnonIcon" class="fa-solid fa-user-secret text-purple-600 hidden text-xs"></i>
                            <span id="modalSubmittedBy">Anonymous Resident</span>
                            <span id="modalCitizenId" class="text-[10px] text-slate-400 font-normal ml-1">(CTZ-APP)</span>
                        </div>
                    </div>

                    <div class="p-2.5 bg-slate-50 rounded-xl border border-slate-200/60">
                        <span class="text-[10px] text-slate-400 font-bold uppercase block mb-0.5">Contact Number</span>
                        <span id="modalPhone" class="font-bold text-slate-800">Confidential / Masked</span>
                    </div>

                    <div class="p-2.5 bg-slate-50 rounded-xl border border-slate-200/60">
                        <span class="text-[10px] text-slate-400 font-bold uppercase block mb-0.5">Location Tag</span>
                        <span class="font-bold text-slate-800 flex items-center gap-1">
                            <i class="fa-solid fa-location-dot text-rose-500 text-xs"></i>
                            <span id="modalLocation">Camarin Road, Caloocan</span>
                        </span>
                    </div>

                    <div class="p-2.5 bg-slate-50 rounded-xl border border-slate-200/60">
                        <span class="text-[10px] text-slate-400 font-bold uppercase block mb-0.5">Date & Time Filed</span>
                        <span id="modalDateFiled" class="font-bold text-slate-800">Oct 06, 2026 • 02:40 PM</span>
                    </div>
                </div>
            </div>

            <!-- Attached Photo Evidence -->
            <div class="bg-white rounded-2xl border border-slate-200 p-4.5 space-y-2.5 shadow-xs">
                <span class="text-xs font-black text-slate-900 uppercase tracking-wider flex items-center gap-2">
                    <i class="fa-solid fa-camera text-slate-500"></i>
                    <span>Attached Photo Evidence</span>
                </span>
                <div id="modalAttachmentsContainer" class="flex items-center gap-3 flex-wrap pt-1">
                    <span class="text-xs text-slate-400 italic">No attachments</span>
                </div>
            </div>

            <!-- Municipal Routing & Priority SLA Card -->
            <div class="bg-blue-50/50 border border-blue-100 rounded-2xl p-4.5 space-y-3.5 shadow-xs">
                <span class="text-xs font-black text-slate-900 uppercase tracking-wider flex items-center gap-2">
                    <i class="fa-solid fa-sliders text-[#0f53d1]"></i>
                    <span>Department Assignment & Priority SLA</span>
                </span>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="text-[10px] font-extrabold uppercase tracking-wider text-slate-500 block mb-1">
                            <i class="fa-solid fa-building-flag text-[#0f53d1] mr-1"></i> Assigned Municipal Department
                        </label>
                        <select id="modalDeptSelect" onchange="updateTicketDepartment(this.value)" class="w-full bg-white border border-slate-200 text-slate-800 text-xs font-bold rounded-xl p-2.5 outline-none cursor-pointer focus:ring-2 focus:ring-[#0f53d1]/30">
                            <?php foreach ($caloocanDepartments as $dept): ?>
                            <option value="<?php echo htmlspecialchars($dept); ?>"><?php echo htmlspecialchars($dept); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label class="text-[10px] font-extrabold uppercase tracking-wider text-slate-500 block mb-1">
                            <i class="fa-solid fa-signal text-amber-500 mr-1"></i> Priority Level (SLA)
                        </label>
                        <select id="modalPrioritySelect" onchange="updateTicketPriority(this.value)" class="w-full bg-white border border-slate-200 text-slate-800 text-xs font-bold rounded-xl p-2.5 outline-none cursor-pointer focus:ring-2 focus:ring-[#0f53d1]/30">
                            <option value="Urgent">Urgent (4-Hour SLA Dispatch)</option>
                            <option value="High">High (24-Hour SLA Dispatch)</option>
                            <option value="Medium">Medium (48-Hour SLA Dispatch)</option>
                            <option value="Low">Low (72-Hour SLA Dispatch)</option>
                        </select>
                    </div>
                </div>
            </div>

            <!-- Resolution Notes & Staff Actions Taken -->
            <div class="bg-white rounded-2xl border border-slate-200 p-4.5 space-y-2.5 shadow-xs">
                <label class="text-xs font-black text-slate-900 uppercase tracking-wider flex items-center gap-2">
                    <i class="fa-solid fa-pen-to-square text-indigo-600"></i>
                    <span>Action Taken / Resolution Notes</span>
                </label>
                <textarea id="modalResolutionNotes" rows="3" placeholder="Record official action taken by municipal department, dispatch report, or resolution summary..." class="w-full bg-slate-50 border border-slate-200 text-slate-800 text-xs font-medium rounded-xl p-3 outline-none focus:ring-2 focus:ring-[#0f53d1]/30 focus:bg-white transition"></textarea>
                <button type="button" onclick="saveResolutionNotes()" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold text-xs rounded-xl transition flex items-center gap-1.5 cursor-pointer">
                    <i class="fa-solid fa-floppy-disk text-slate-500"></i>
                    <span>Save Staff Notes</span>
                </button>
            </div>

            <!-- Quick Status Workflow Transitions -->
            <div class="bg-slate-50/80 p-4.5 rounded-2xl border border-slate-200 space-y-2.5">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-black uppercase tracking-wider text-slate-800">Transition Status</span>
                    <span class="text-[10px] text-slate-400">Click to update ticket status in live database</span>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                    <button type="button" onclick="updateTicketStatus('Under Review')" class="py-2.5 px-2 bg-amber-50 hover:bg-amber-100 text-amber-700 font-bold text-xs rounded-xl border border-amber-200 transition text-center shadow-xs cursor-pointer flex items-center justify-center gap-1.5" title="Mark Under Review">
                        <i class="fa-solid fa-clock-rotate-left text-[11px]"></i>
                        <span>Under Review</span>
                    </button>
                    <button type="button" onclick="updateTicketStatus('In Progress')" class="py-2.5 px-2 bg-indigo-50 hover:bg-indigo-100 text-indigo-700 font-bold text-xs rounded-xl border border-indigo-200 transition text-center shadow-xs cursor-pointer flex items-center justify-center gap-1.5" title="Field Unit Dispatched">
                        <i class="fa-solid fa-person-digging text-[11px]"></i>
                        <span>In Progress</span>
                    </button>
                    <button type="button" onclick="updateTicketStatus('Resolved')" class="py-2.5 px-2 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 font-bold text-xs rounded-xl border border-emerald-200 transition text-center shadow-xs cursor-pointer flex items-center justify-center gap-1.5" title="Issue Solved">
                        <i class="fa-solid fa-circle-check text-[11px]"></i>
                        <span>Resolved</span>
                    </button>
                    <button type="button" onclick="updateTicketStatus('Closed')" class="py-2.5 px-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-xs rounded-xl border border-slate-300 transition text-center shadow-xs cursor-pointer flex items-center justify-center gap-1.5" title="Close Case">
                        <i class="fa-solid fa-lock text-[11px]"></i>
                        <span>Closed</span>
                    </button>
                </div>
            </div>

            <!-- Modal Bottom Navigation (Close Button) -->
            <div class="pt-2 border-t border-slate-100 flex items-center justify-end">
                <button type="button" onclick="closeConcernModal()" class="px-4 py-2.5 bg-slate-200 hover:bg-slate-300 text-slate-800 font-bold text-xs rounded-xl transition cursor-pointer">
                    Close
                </button>
            </div>

        </div>
    </div>
</div>

<!-- EVIDENCE PHOTO LIGHTBOX MODAL -->
<div id="evidenceLightboxModal" class="hidden fixed inset-0 z-[100] flex items-center justify-center bg-black/80 backdrop-blur-sm p-4 animate-in fade-in duration-200" onclick="if(event.target === this) closeEvidenceLightbox()">
    <div class="relative max-w-4xl max-h-[90vh] bg-slate-900 rounded-2xl overflow-hidden shadow-2xl flex flex-col border border-slate-700 w-full">
        <!-- Lightbox Header -->
        <div class="flex items-center justify-between px-4 py-3 bg-slate-800/95 border-b border-slate-700 text-white">
            <div class="flex items-center gap-2">
                <i class="fa-solid fa-camera text-blue-400"></i>
                <span id="evidenceLightboxCaption" class="text-xs sm:text-sm font-bold truncate max-w-xs sm:max-w-md">Attached Evidence</span>
            </div>
            <div class="flex items-center gap-2">
                <a id="evidenceLightboxExternalLink" href="#" target="_blank" rel="noopener noreferrer" class="px-2.5 py-1 text-xs font-semibold rounded-lg bg-slate-700 hover:bg-slate-600 text-slate-200 transition flex items-center gap-1.5" title="Open original in new tab">
                    <i class="fa-solid fa-arrow-up-right-from-square text-[11px]"></i>
                    <span class="hidden sm:inline">Open in Tab</span>
                </a>
                <a id="evidenceLightboxDownloadBtn" href="#" download class="px-2.5 py-1 text-xs font-semibold rounded-lg bg-blue-600 hover:bg-blue-500 text-white transition flex items-center gap-1.5" title="Download Image">
                    <i class="fa-solid fa-download text-[11px]"></i>
                    <span class="hidden sm:inline">Download</span>
                </a>
                <button type="button" onclick="closeEvidenceLightbox()" class="w-8 h-8 rounded-lg bg-slate-700/60 hover:bg-slate-700 text-slate-300 hover:text-white transition flex items-center justify-center ml-1 cursor-pointer">
                    <i class="fa-solid fa-xmark text-sm"></i>
                </button>
            </div>
        </div>
        <!-- Lightbox Image Viewport -->
        <div class="p-2 sm:p-4 flex items-center justify-center bg-black/70 overflow-auto max-h-[calc(90vh-60px)]">
            <img id="evidenceLightboxImage" src="" alt="Full Evidence" class="max-w-full max-h-[75vh] object-contain rounded-lg shadow-lg select-none" />
        </div>
    </div>
</div>
<script>
let concernsData = <?php echo json_encode(array_column($concerns, null, 'id')); ?>;
let activeConcernId = null;

function refreshQueue() {
    if (typeof window.softRefreshSection === 'function') {
        window.softRefreshSection({
            buttonId: 'refreshQueueBtn',
            iconId: 'refreshIcon',
            targetIds: ['concernsKpiSection', 'concernsTotalBadge', 'concernsTableBody'],
            label: 'Incoming concerns',
            onAfterSwap: function () {
                const jsonEl = document.getElementById('concernsDataJson');
                if (jsonEl) {
                    try {
                        concernsData = JSON.parse(jsonEl.textContent || '{}');
                    } catch (e) {}
                }
                if (typeof filterConcernsTable === 'function') {
                    filterConcernsTable();
                }
            }
        });
        return;
    }
    window.location.reload();
}

function selectConcernRow(rowElement, id) {
    const modal = document.getElementById('concernDetailsModal');

    activeConcernId = id;
    document.querySelectorAll('.concern-row').forEach(r => {
        r.classList.remove('bg-blue-50/40');
    });
    if (rowElement) {
        rowElement.classList.add('bg-blue-50/40');
    }

    const data = concernsData[id];
    if (!data) return;

    const ticketIdEl = document.getElementById('modalTicketId');
    if (ticketIdEl) ticketIdEl.innerText = data.id;

    const titleEl = document.getElementById('modalTitle');
    if (titleEl) titleEl.innerText = data.title;

    const fullTextEl = document.getElementById('modalFullText');
    if (fullTextEl) fullTextEl.innerText = data.full_text;

    const submittedByEl = document.getElementById('modalSubmittedBy');
    if (submittedByEl) submittedByEl.innerText = data.submitted_by;

    const citizenIdEl = document.getElementById('modalCitizenId');
    if (citizenIdEl) citizenIdEl.innerText = `(${data.citizen_id || 'CTZ-APP'})`;

    const anonIcon = document.getElementById('modalAnonIcon');
    if (anonIcon) {
        if (data.is_anonymous) anonIcon.classList.remove('hidden');
        else anonIcon.classList.add('hidden');
    }

    const phoneEl = document.getElementById('modalPhone');
    if (phoneEl) phoneEl.innerText = data.citizen_phone || 'None';

    const catBadge = document.getElementById('modalCategoryBadge');
    if (catBadge) {
        catBadge.innerText = data.category;
        catBadge.className = `px-2 py-0.5 rounded text-[10px] font-bold border ${data.category_color || 'bg-blue-50 text-[#0f53d1] border-blue-200'}`;
    }

    const locEl = document.getElementById('modalLocation');
    if (locEl) locEl.innerText = data.location || 'Caloocan City';

    const dateEl = document.getElementById('modalDateFiled');
    if (dateEl) dateEl.innerText = data.date_filed || 'Recently';

    const aiScoreEl = document.getElementById('modalAiScore');
    if (aiScoreEl) aiScoreEl.innerText = data.ai_confidence_score ? `${data.ai_confidence_score} AI Match` : '95% AI Match';

    const notesEl = document.getElementById('modalResolutionNotes');
    if (notesEl) notesEl.value = data.resolution_notes || '';

    // Set Dept Select
    const deptSelect = document.getElementById('modalDeptSelect');
    if (deptSelect && data.assigned_dept) {
        deptSelect.value = data.assigned_dept;
    }

    // Set Priority Select
    const prioSelect = document.getElementById('modalPrioritySelect');
    if (prioSelect && data.priority) {
        prioSelect.value = data.priority;
    }

    // Set Status Badge
    const statusBadge = document.getElementById('modalStatusBadge');
    if (statusBadge) {
        statusBadge.innerText = (data.status || 'NEW').toUpperCase();
        statusBadge.className = "px-3 py-1 rounded-full text-[10px] font-black uppercase tracking-wider border " + data.status_badge;
    }

    // Incident Clustering & Multi-Report Banner
    const clusterBanner = document.getElementById('modalClusterBanner');
    if (clusterBanner) {
        if (data.is_cluster && data.cluster_count >= 2) {
            clusterBanner.classList.remove('hidden');
            const cTitle = document.getElementById('modalClusterTitle');
            if (cTitle) cTitle.innerText = `Multiple Citizen Reports Detected (${data.cluster_count} Reports)`;
            const cReason = document.getElementById('modalClusterReason');
            if (cReason) cReason.innerText = data.cluster_escalation_reason || `Multiple independent citizen reports received for identical incident. Priority dynamically elevated to Urgent for fast-track municipal dispatch.`;
            
            const siblingsCont = document.getElementById('modalSiblingTicketsContainer');
            if (siblingsCont) {
                siblingsCont.innerHTML = '';
                (data.sibling_details || []).forEach(sib => {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'px-2.5 py-1 rounded-lg text-[10px] font-bold bg-white hover:bg-blue-50 text-[#0f53d1] border border-blue-200 hover:border-blue-400 transition cursor-pointer flex items-center gap-1 shadow-2xs';
                    btn.innerHTML = `<i class="fa-solid fa-ticket text-[9px]"></i><span>${sib.ticket_number}</span><span class="text-slate-400 text-[9px] font-normal">(${sib.citizen_name})</span>`;
                    btn.onclick = (e) => {
                        e.stopPropagation();
                        const targetRow = document.querySelector(`.concern-row[data-id="${sib.ticket_number}"]`);
                        selectConcernRow(targetRow, sib.ticket_number);
                    };
                    siblingsCont.appendChild(btn);
                });
            }
        } else {
            clusterBanner.classList.add('hidden');
        }
    }

    // Attachments
    const attachContainer = document.getElementById('modalAttachmentsContainer');
    if (attachContainer) {
        attachContainer.innerHTML = '';
        const allPhotos = [];

        function formatEvidenceSrc(url) {
            if (!url || typeof url !== 'string') return '';
            url = url.trim();
            if (url.startsWith('data:image/')) return url;
            if (url.startsWith('http://') || url.startsWith('https://')) {
                // If it points to citizenship.civentral.tech, route to api-citizen.civentral.tech where uploads are stored
                return url.replace('https://citizenship.civentral.tech/', 'https://api-citizen.civentral.tech/')
                          .replace('http://citizenship.civentral.tech/', 'https://api-citizen.civentral.tech/');
            }
            const clean = url.replace(/^\/+/, '');
            const isLocal = window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';
            if (isLocal) {
                return clean.startsWith('assets/') ? '../../' + clean : '../../assets/' + clean;
            }
            const cleanAsset = clean.startsWith('assets/') ? clean : 'assets/' + clean;
            return 'https://api-citizen.civentral.tech/' + cleanAsset;
        }

        if (data.photo_evidence_url) {
            allPhotos.push(data.photo_evidence_url);
        }

        if (Array.isArray(data.attachments)) {
            data.attachments.forEach(att => {
                if (typeof att === 'string' && att.trim()) {
                    const cleanAtt = att.trim();
                    if (!allPhotos.includes(cleanAtt) && !allPhotos.some(p => p.includes(cleanAtt))) {
                        const path = cleanAtt.startsWith('http') || cleanAtt.startsWith('data:') || cleanAtt.includes('/') 
                            ? cleanAtt 
                            : 'assets/uploads/concerns/' + cleanAtt;
                        allPhotos.push(path);
                    }
                }
            });
        }

        if (allPhotos.length > 0) {
            allPhotos.forEach(rawPhoto => {
                const src = formatEvidenceSrc(rawPhoto);
                const filename = rawPhoto.split('/').pop() || 'evidence.jpg';
                attachContainer.innerHTML += `
                    <div class="relative group">
                        <a href="${src}" target="_blank" rel="noopener noreferrer" onclick="openEvidenceLightbox(this, event); return false;" class="evidence-photo-link w-24 h-24 rounded-xl overflow-hidden border border-slate-200 bg-slate-100 flex items-center justify-center hover:opacity-90 transition block relative shadow-xs cursor-pointer">
                            <img src="${src}" class="w-full h-full object-cover" alt="Evidence" 
                                data-fallback-attempt="0"
                                onload="
                                    const a = this.closest('a');
                                    if (a && this.currentSrc) a.href = this.currentSrc;
                                "
                                onerror="
                                    if (!this.dataset.fallbackAttempt || this.dataset.fallbackAttempt === '0') {
                                        this.dataset.fallbackAttempt = '1';
                                        let nextSrc = '';
                                        if (this.src.includes('citizenship.civentral.tech')) {
                                            nextSrc = this.src.replace('citizenship.civentral.tech', 'api-citizen.civentral.tech');
                                        } else if (this.src.includes('api-citizen.civentral.tech')) {
                                            nextSrc = this.src.replace('api-citizen.civentral.tech', 'citizenship.civentral.tech');
                                        } else {
                                            nextSrc = 'https://api-citizen.civentral.tech/assets/uploads/concerns/${filename}';
                                        }
                                        this.src = nextSrc;
                                        const a = this.closest('a');
                                        if (a) a.href = nextSrc;
                                    } else {
                                        this.onerror = null;
                                        this.src = '../../assets/images/placeholder-image.png';
                                    }
                                ">
                            <div class="absolute inset-0 bg-black/40 opacity-0 group-hover:opacity-100 flex items-center justify-center text-white text-xs font-bold transition">
                                <i class="fa-solid fa-magnifying-glass-plus text-sm"></i>
                            </div>
                        </a>
                        <span class="block text-[9px] text-slate-400 font-semibold truncate max-w-[96px] mt-1 text-center" title="${filename}">${filename}</span>
                    </div>
                `;
            });
        } else {
            attachContainer.innerHTML = '<span class="text-xs text-slate-400 italic">No attached evidence files</span>';
        }
    }

    if (modal) {
        modal.classList.remove('hidden');
    }
}

function closeConcernModal() {
    const modal = document.getElementById('concernDetailsModal');
    if (modal) modal.classList.add('hidden');
    document.querySelectorAll('.concern-row').forEach(r => {
        r.classList.remove('bg-blue-50/40');
    });
}

function closeConcernDrawer() {
    closeConcernModal();
}

document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        closeConcernModal();
    }
});

document.addEventListener('DOMContentLoaded', () => {
    const modal = document.getElementById('concernDetailsModal');
    if (modal) {
        modal.addEventListener('click', (e) => {
            if (e.target === modal) {
                closeConcernModal();
            }
        });
    }
});

function filterConcernsTable() {
    const searchVal = (document.getElementById('concernSearchInput') ? document.getElementById('concernSearchInput').value : '').toLowerCase();
    const catVal = (document.getElementById('concernCategoryFilter') ? document.getElementById('concernCategoryFilter').value : '').toLowerCase();
    const statusVal = (document.getElementById('concernStatusFilter') ? document.getElementById('concernStatusFilter').value : '').toLowerCase();
    const priorityVal = (document.getElementById('concernPriorityFilter') ? document.getElementById('concernPriorityFilter').value : '').toLowerCase();

    const rows = document.querySelectorAll('.concern-row');

    rows.forEach(r => {
        const text = r.innerText.toLowerCase();
        const cat = (r.getAttribute('data-cat') || '').toLowerCase();
        const status = (r.getAttribute('data-status') || '').toLowerCase();
        const priority = (r.getAttribute('data-priority') || '').toLowerCase();

        const matchesSearch = !searchVal || text.includes(searchVal);
        const matchesCat = !catVal || cat.includes(catVal);
        const matchesStatus = !statusVal || status.includes(statusVal);
        const matchesPriority = !priorityVal || priority.includes(priorityVal);

        r.style.display = (matchesSearch && matchesCat && matchesStatus && matchesPriority) ? '' : 'none';
    });
}

async function updateTicketStatus(newStatus) {
    if (!activeConcernId) {
        alert('Please select a ticket first.');
        return;
    }

    if (!confirm(`Are you sure you want to change ticket ${activeConcernId} status to "${newStatus}"?`)) {
        return;
    }

    try {
        const notesEl = document.getElementById('modalResolutionNotes') || document.getElementById('drawerResolutionNotes');
        const notes = notesEl ? notesEl.value.trim() : '';

        const res = await fetch('../../api/admin/concerns.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                ticket_number: activeConcernId,
                status: newStatus,
                resolution_notes: notes
            })
        });

        const data = await res.json();
        if (data && data.status === 'success') {
            alert(`Ticket ${activeConcernId} updated to "${newStatus}" in MySQL!`);
            window.location.reload();
        } else {
            alert('Failed to update ticket: ' + (data.message || 'Unknown error'));
        }
    } catch (err) {
        console.error('Update error:', err);
        alert('Error communicating with backend database.');
    }
}

async function updateTicketDepartment(newDept) {
    if (!activeConcernId) return;

    try {
        const res = await fetch('../../api/admin/concerns.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                ticket_number: activeConcernId,
                assigned_department: newDept
            })
        });

        const data = await res.json();
        if (data && data.status === 'success') {
            alert(`Ticket ${activeConcernId} re-routed to "${newDept}"!`);
            window.location.reload();
        } else {
            alert('Failed to update department: ' + (data.message || 'Unknown error'));
        }
    } catch (err) {
        console.error('Routing update error:', err);
        alert('Error communicating with backend database.');
    }
}

async function updateTicketPriority(newPrio) {
    if (!activeConcernId) return;

    try {
        const res = await fetch('../../api/admin/concerns.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                ticket_number: activeConcernId,
                priority: newPrio
            })
        });

        const data = await res.json();
        if (data && data.status === 'success') {
            alert(`Ticket ${activeConcernId} priority updated to "${newPrio}"!`);
            window.location.reload();
        }
    } catch (err) {
        console.error('Priority update error:', err);
    }
}

async function saveResolutionNotes() {
    if (!activeConcernId) return;
    const notesEl = document.getElementById('modalResolutionNotes') || document.getElementById('drawerResolutionNotes');
    const notes = notesEl ? notesEl.value.trim() : '';

    try {
        const res = await fetch('../../api/admin/concerns.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                ticket_number: activeConcernId,
                resolution_notes: notes
            })
        });

        const data = await res.json();
        if (data && data.status === 'success') {
            alert(`Action notes saved for ticket ${activeConcernId}!`);
        }
    } catch (err) {
        console.error('Notes save error:', err);
    }
}

function exportConcernsReport() {
    if (!concernsData || Object.keys(concernsData).length === 0) {
        alert('No concerns data available to export.');
        return;
    }

    const headers = ['Ticket ID', 'Title', 'Category', 'Submitted By', 'Contact Phone', 'Location', 'Barangay', 'Date Filed', 'Priority', 'Status', 'Assigned Department', 'Resolution Notes'];
    const rows = [headers.join(',')];

    Object.values(concernsData).forEach(c => {
        const row = [
            `"${c.id}"`,
            `"${(c.title || '').replace(/"/g, '""')}"`,
            `"${(c.category || '').replace(/"/g, '""')}"`,
            `"${(c.submitted_by || '').replace(/"/g, '""')}"`,
            `"${(c.citizen_phone || '').replace(/"/g, '""')}"`,
            `"${(c.location || '').replace(/"/g, '""')}"`,
            `"${(c.barangay || '').replace(/"/g, '""')}"`,
            `"${(c.date_filed || '').replace(/"/g, '""')}"`,
            `"${(c.priority || '').replace(/"/g, '""')}"`,
            `"${(c.status || '').replace(/"/g, '""')}"`,
            `"${(c.assigned_dept || '').replace(/"/g, '""')}"`,
            `"${(c.resolution_notes || '').replace(/"/g, '""')}"`
        ];
        rows.push(row.join(','));
    });

    const csvContent = 'data:text/csv;charset=utf-8,' + encodeURIComponent(rows.join('\n'));
    const link = document.createElement('a');
    link.setAttribute('href', csvContent);
    link.setAttribute('download', `caloocan_grievance_concerns_${new Date().toISOString().slice(0, 10)}.csv`);
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

function openEvidenceLightbox(el, event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    const img = el.querySelector('img');
    const src = (img && img.currentSrc) ? img.currentSrc : (img ? img.src : el.href);
    const filename = el.parentElement ? (el.parentElement.querySelector('span')?.innerText || 'Photo Evidence') : 'Photo Evidence';

    const lightboxModal = document.getElementById('evidenceLightboxModal');
    const lightboxImg = document.getElementById('evidenceLightboxImage');
    const lightboxCaption = document.getElementById('evidenceLightboxCaption');
    const lightboxExternalLink = document.getElementById('evidenceLightboxExternalLink');
    const lightboxDownloadBtn = document.getElementById('evidenceLightboxDownloadBtn');

    if (lightboxImg) lightboxImg.src = src;
    if (lightboxCaption) lightboxCaption.innerText = filename;
    if (lightboxExternalLink) lightboxExternalLink.href = src;
    if (lightboxDownloadBtn) {
        lightboxDownloadBtn.href = src;
        lightboxDownloadBtn.setAttribute('download', filename);
    }
    if (lightboxModal) lightboxModal.classList.remove('hidden');
}

function closeEvidenceLightbox() {
    const lightboxModal = document.getElementById('evidenceLightboxModal');
    if (lightboxModal) lightboxModal.classList.add('hidden');
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeEvidenceLightbox();
    }
});
</script>

<?php include '../../includes/footer.php'; ?>
