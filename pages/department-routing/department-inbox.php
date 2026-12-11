<?php
$basePath = '../../';
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/departments_config.php';
require_once __DIR__ . '/../../includes/concern_clustering.php';

$allDepartments = getCiventralDepartments();
$deptParam = trim($_GET['dept'] ?? 'pafm');
$activeDept = findCiventralDepartment($deptParam) ?: reset($allDepartments);
$activeDeptKey = $activeDept['key'];

$deptConcerns = [];
$totalAssigned = 0;
$activeOpenCount = 0;
$urgentCount = 0;
$resolvedCount = 0;

if (!function_exists('resolveDeptEvidenceUrl')) {
    function resolveDeptEvidenceUrl($url) {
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
            return (strpos($clean, 'assets/') === 0) ? '../../' . $clean : '../../assets/' . $clean;
        }
        $cleanAsset = (strpos($clean, 'assets/') === 0) ? $clean : 'assets/' . $clean;
        return 'https://api-citizen.civentral.tech/' . $cleanAsset;
    }
}

try {
    $pdo = getDbConnection();
    $params = [];
    $deptWhere = buildDepartmentWhereClause($activeDept, $params);
    $stmt = $pdo->prepare("SELECT * FROM `citizen_concerns` WHERE {$deptWhere} ORDER BY `concern_id` DESC");
    $stmt->execute($params);
    $dbRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($dbRows)) {
        $dbRows = clusterConcerns($dbRows, $pdo, true);
    }

    foreach ($dbRows as $row) {
        $stat = $row['status'] ?? 'New';
        $prio = $row['priority'] ?? 'Medium';

        $totalAssigned++;
        if (in_array($stat, ['Resolved', 'Closed'], true)) {
            $resolvedCount++;
        } else {
            $activeOpenCount++;
        }
        if (in_array($prio, ['Urgent', 'High'], true) && !in_array($stat, ['Resolved', 'Closed'], true)) {
            $urgentCount++;
        }

        $statusBadge = 'bg-slate-100 text-slate-700 border-slate-200';
        if ($stat === 'New') $statusBadge = 'bg-blue-50 text-[#0f53d1] border-blue-200';
        elseif ($stat === 'Under Review') $statusBadge = 'bg-amber-50 text-amber-600 border-amber-200';
        elseif ($stat === 'Routed') $statusBadge = 'bg-purple-50 text-purple-600 border-purple-200';
        elseif ($stat === 'In Progress') $statusBadge = 'bg-indigo-50 text-indigo-600 border-indigo-200';
        elseif ($stat === 'Resolved') $statusBadge = 'bg-emerald-50 text-emerald-600 border-emerald-200';
        elseif ($stat === 'Closed') $statusBadge = 'bg-slate-100 text-slate-600 border-slate-200';

        $prioBadge = 'bg-slate-100 text-slate-700 border-slate-200';
        if ($prio === 'Urgent') $prioBadge = 'bg-rose-50 text-rose-600 border-rose-200';
        elseif ($prio === 'High') $prioBadge = 'bg-amber-50 text-amber-600 border-amber-200';
        elseif ($prio === 'Medium') $prioBadge = 'bg-blue-50 text-[#0f53d1] border-blue-200';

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
                $resolvedAttachments[] = resolveDeptEvidenceUrl($att);
            }
        }

        $ticketId = $row['ticket_number'] ?? ('CON-' . $row['concern_id']);
        $isAnon = !empty($row['is_anonymous']);

        $deptConcerns[] = [
            'id' => $ticketId,
            'concern_id' => $row['concern_id'] ?? null,
            'title' => $row['title'] ?? 'Citizen Report',
            'full_text' => $row['description'] ?? '',
            'category' => $row['category'] ?? 'General',
            'submitted_by' => $isAnon ? 'Anonymous Resident' : ($row['citizen_name'] ?? 'Citizen'),
            'citizen_phone' => $isAnon ? 'Confidential / Masked' : ($row['citizen_phone'] ?: 'None'),
            'citizen_email' => $isAnon ? 'Confidential / Masked' : ($row['citizen_email'] ?: 'None'),
            'is_anonymous' => $isAnon,
            'citizen_id' => $isAnon ? 'ANON-' . substr(md5($ticketId), 0, 4) : (!empty($row['citizen_user_id']) ? 'CTZ-' . str_pad($row['citizen_user_id'], 4, '0', STR_PAD_LEFT) : 'CTZ-APP'),
            'date_filed' => !empty($row['created_at']) ? date('M j, Y • h:i A', strtotime($row['created_at'])) : 'N/A',
            'attachments' => $resolvedAttachments,
            'location' => trim(($row['location'] ?? '') . (!empty($row['barangay']) ? ', ' . $row['barangay'] : ''), ', '),
            'barangay' => $row['barangay'] ?? '',
            'district' => $row['district'] ?? '',
            'status' => $stat,
            'status_badge' => $statusBadge,
            'priority' => $prio,
            'priority_badge' => $prioBadge,
            'assigned_dept' => $row['assigned_department'] ?? $activeDept['name'],
            'resolution_notes' => $row['resolution_notes'] ?? '',
            'resolved_at' => !empty($row['resolved_at']) ? date('M j, Y • h:i A', strtotime($row['resolved_at'])) : null,
            'is_cluster' => !empty($row['is_cluster']),
            'cluster_count' => !empty($row['cluster_count']) ? (int)$row['cluster_count'] : 1,
        ];
    }
} catch (Exception $e) {
    error_log('Department inbox fetch error: ' . $e->getMessage());
}

include '../../includes/header.php';
include '../../includes/sidebar.php';
?>

<main class="flex-1 p-4 md:p-6 lg:p-8 w-full overflow-y-auto bg-slate-50/50 min-h-[calc(100vh-4rem)] space-y-6">

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 border-b border-slate-200/80 pb-5">
        <div class="flex items-center gap-3">
            <div class="w-11 h-11 rounded-xl border flex items-center justify-center text-lg shadow-xs <?php echo $activeDept['badge']; ?>">
                <i class="<?php echo $activeDept['icon']; ?>"></i>
            </div>
            <div>
                <div class="flex items-center space-x-2 text-xs font-bold uppercase tracking-wider text-slate-400 mb-1">
                    <span>Main Controls</span>
                    <i class="fa-solid fa-chevron-right text-[8px] opacity-60"></i>
                    <span>Department Routing</span>
                    <i class="fa-solid fa-chevron-right text-[8px] opacity-60"></i>
                    <span class="text-brand-dark"><?php echo htmlspecialchars($activeDept['code']); ?></span>
                </div>
                <h1 class="text-xl md:text-2xl font-black text-slate-900 tracking-tight"><?php echo htmlspecialchars($activeDept['name']); ?></h1>
                <p class="text-xs text-slate-500 font-medium mt-0.5"><?php echo htmlspecialchars($activeDept['description']); ?></p>
            </div>
        </div>

        <div class="flex items-center gap-2.5 flex-wrap">
            <span class="px-3 py-1.5 rounded-xl text-[11px] font-bold border <?php echo $activeDept['badge']; ?> flex items-center gap-1.5">
                <i class="fa-solid fa-filter text-[10px]"></i>
                <span><?php echo htmlspecialchars($activeDept['code']); ?> Reports Only</span>
            </span>
        </div>
    </div>

    <!-- KPI Summary Row -->
    <div id="deptInboxKpiSection">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5 space-y-2.5">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-bold text-slate-400 uppercase tracking-wider">Assigned Reports</span>
                    <div class="w-9 h-9 rounded-xl bg-blue-50 text-[#0f53d1] flex items-center justify-center border border-blue-100">
                        <i class="fa-solid fa-inbox text-sm"></i>
                    </div>
                </div>
                <h3 class="text-2xl font-black text-slate-900"><?php echo number_format($totalAssigned); ?></h3>
                <p class="text-[11px] font-semibold text-slate-500">Routed specifically to <?php echo htmlspecialchars($activeDept['code']); ?></p>
            </div>

            <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5 space-y-2.5">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-bold text-slate-400 uppercase tracking-wider">Open / Active</span>
                    <div class="w-9 h-9 rounded-xl bg-purple-50 text-purple-600 flex items-center justify-center border border-purple-100">
                        <i class="fa-solid fa-hourglass-half text-sm"></i>
                    </div>
                </div>
                <h3 class="text-2xl font-black text-slate-900"><?php echo number_format($activeOpenCount); ?></h3>
                <p class="text-[11px] font-semibold text-purple-600">Awaiting department action</p>
            </div>

            <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5 space-y-2.5">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-bold text-slate-400 uppercase tracking-wider">Urgent / High Priority</span>
                    <div class="w-9 h-9 rounded-xl bg-rose-50 text-rose-600 flex items-center justify-center border border-rose-100">
                        <i class="fa-solid fa-fire text-sm"></i>
                    </div>
                </div>
                <h3 class="text-2xl font-black text-rose-600"><?php echo number_format($urgentCount); ?></h3>
                <p class="text-[11px] font-semibold text-rose-600">Immediate field escalation</p>
            </div>

            <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5 space-y-2.5">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-bold text-slate-400 uppercase tracking-wider">Resolved / Closed</span>
                    <div class="w-9 h-9 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center border border-emerald-100">
                        <i class="fa-solid fa-circle-check text-sm"></i>
                    </div>
                </div>
                <h3 class="text-2xl font-black text-emerald-600"><?php echo number_format($resolvedCount); ?></h3>
                <p class="text-[11px] font-semibold text-emerald-600">Completed by <?php echo htmlspecialchars($activeDept['code']); ?></p>
            </div>
        </div>
        <script type="application/json" id="deptConcernsJson"><?php echo json_encode(array_column($deptConcerns, null, 'id')); ?></script>
    </div>

    <!-- Filter Bar -->
    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-4">
        <div class="flex flex-col md:flex-row items-stretch md:items-center justify-between gap-3">
            <div class="relative flex-1">
                <i class="fa-solid fa-search absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400 text-xs"></i>
                <input type="text" id="deptSearchInput" oninput="filterDeptTable()" placeholder="Search ticket ID, title, citizen, or barangay..." class="w-full pl-9 pr-3 py-2.5 bg-slate-50 border border-slate-200 text-slate-800 font-medium rounded-xl text-xs outline-none focus:ring-2 focus:ring-[#0f53d1]/40 focus:border-[#0f53d1]">
            </div>

            <select id="deptStatusFilter" onchange="filterDeptTable()" class="bg-slate-50 border border-slate-200 text-slate-800 font-semibold rounded-xl py-2.5 px-3 text-xs outline-none cursor-pointer">
                <option value="">All Statuses</option>
                <option value="Routed">Routed</option>
                <option value="In Progress">In Progress</option>
                <option value="Under Review">Under Review</option>
                <option value="Resolved">Resolved</option>
                <option value="Closed">Closed</option>
            </select>

            <select id="deptPriorityFilter" onchange="filterDeptTable()" class="bg-slate-50 border border-slate-200 text-slate-800 font-semibold rounded-xl py-2.5 px-3 text-xs outline-none cursor-pointer">
                <option value="">All Priorities</option>
                <option value="Urgent">Urgent</option>
                <option value="High">High</option>
                <option value="Medium">Medium</option>
                <option value="Low">Low</option>
            </select>
        </div>
    </div>

    <!-- Routed Reports Table -->
    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
        <div class="p-4 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
            <div class="flex items-center gap-2">
                <h3 class="text-xs font-black text-slate-900 uppercase tracking-wider"><?php echo htmlspecialchars($activeDept['code']); ?> Routed Reports</h3>
                <span id="deptTotalBadge" class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-blue-100 text-[#0f53d1]"><?php echo count($deptConcerns); ?> tickets</span>
            </div>
            <div class="flex items-center gap-3">
                <span class="text-xs text-slate-400 font-medium hidden sm:inline">Click any ticket to inspect &amp; update status</span>
                <button type="button" id="refreshDeptBtn" onclick="refreshDeptInbox()" class="px-3 py-1.5 bg-slate-50 hover:bg-slate-100 border border-slate-200 text-slate-700 font-bold text-xs rounded-lg transition flex items-center gap-1.5 cursor-pointer" title="Refresh <?php echo htmlspecialchars($activeDept['code']); ?> reports without reloading page">
                    <i id="refreshDeptIcon" class="fa-solid fa-rotate text-[#0f53d1] text-[11px]"></i>
                    <span>Refresh</span>
                </button>
            </div>
        </div>

        <div class="overflow-x-auto custom-scrollbar">
            <table class="w-full text-left border-collapse min-w-[900px]">
                <thead>
                    <tr class="bg-slate-50/80 border-b border-slate-200 text-[10px] font-bold text-slate-400 uppercase tracking-wider">
                        <th class="py-3.5 px-4">Ticket ID &amp; Subject</th>
                        <th class="py-3.5 px-3">Category</th>
                        <th class="py-3.5 px-3">Submitted By</th>
                        <th class="py-3.5 px-3">Location</th>
                        <th class="py-3.5 px-3">Date Filed</th>
                        <th class="py-3.5 px-3 text-center">Priority</th>
                        <th class="py-3.5 px-3 text-center">Status</th>
                        <th class="py-3.5 px-3 text-center">Action</th>
                    </tr>
                </thead>
                <tbody id="deptTableBody" class="divide-y divide-slate-100 text-xs font-medium text-slate-700">
                    <?php if (empty($deptConcerns)): ?>
                    <tr>
                        <td colspan="8" class="py-12 text-center text-slate-400">
                            <i class="fa-regular fa-folder-open text-3xl text-slate-300 mb-2 block"></i>
                            <p class="font-bold text-slate-700 text-sm">No reports routed to <?php echo htmlspecialchars($activeDept['code']); ?> yet</p>
                            <p class="text-xs text-slate-400 mt-1">Concerns routed to <?php echo htmlspecialchars($activeDept['name']); ?> from Feedback &amp; Grievance will appear here automatically.</p>
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($deptConcerns as $c): ?>
                    <tr class="dept-concern-row hover:bg-blue-50/40 transition cursor-pointer"
                        data-status="<?php echo htmlspecialchars($c['status']); ?>"
                        data-priority="<?php echo htmlspecialchars($c['priority']); ?>"
                        onclick="openDeptConcernModal('<?php echo htmlspecialchars($c['id'], ENT_QUOTES); ?>')">
                        <td class="py-3.5 px-4">
                            <div class="flex items-center gap-2">
                                <span class="font-bold text-[#0f53d1]"><?php echo htmlspecialchars($c['id']); ?></span>
                                <?php if (!empty($c['is_cluster']) && $c['cluster_count'] > 1): ?>
                                <span class="px-1.5 py-0.5 text-[9px] font-black rounded bg-rose-50 text-rose-600 border border-rose-200"><?php echo $c['cluster_count']; ?>x Hotspot</span>
                                <?php endif; ?>
                            </div>
                            <p class="font-bold text-slate-900 mt-0.5 line-clamp-1"><?php echo htmlspecialchars($c['title']); ?></p>
                        </td>
                        <td class="py-3.5 px-3 text-slate-600 font-semibold"><?php echo htmlspecialchars($c['category']); ?></td>
                        <td class="py-3.5 px-3">
                            <p class="font-bold text-slate-800"><?php echo htmlspecialchars($c['submitted_by']); ?></p>
                            <span class="text-[10px] text-slate-400 font-mono"><?php echo htmlspecialchars($c['citizen_id']); ?></span>
                        </td>
                        <td class="py-3.5 px-3 text-slate-600"><?php echo htmlspecialchars($c['location'] ?: 'Caloocan City'); ?></td>
                        <td class="py-3.5 px-3 text-slate-500 text-[11px] whitespace-nowrap"><?php echo htmlspecialchars($c['date_filed']); ?></td>
                        <td class="py-3.5 px-3 text-center">
                            <span class="px-2 py-0.5 text-[10px] font-bold rounded-md border <?php echo $c['priority_badge']; ?>"><?php echo htmlspecialchars($c['priority']); ?></span>
                        </td>
                        <td class="py-3.5 px-3 text-center">
                            <span class="px-2 py-0.5 text-[10px] font-bold rounded-md border <?php echo $c['status_badge']; ?>"><?php echo htmlspecialchars($c['status']); ?></span>
                        </td>
                        <td class="py-3.5 px-3 text-center">
                            <button type="button" onclick="event.stopPropagation(); openDeptConcernModal('<?php echo htmlspecialchars($c['id'], ENT_QUOTES); ?>')" class="px-3 py-1.5 text-xs font-bold text-white bg-[#0f53d1] hover:bg-blue-700 rounded-lg transition cursor-pointer inline-flex items-center gap-1.5 shadow-xs">
                                <i class="fa-regular fa-eye text-[11px]"></i>
                                <span>Inspect</span>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</main>

<!-- Department Ticket Inspector Modal -->
<div id="deptTicketModal" class="hidden fixed inset-0 z-[9999] bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white w-full max-w-2xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden my-8 flex flex-col max-h-[90vh]">
        <div class="px-6 py-4 border-b border-slate-100 flex items-center justify-between shrink-0">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-2xl border flex items-center justify-center <?php echo $activeDept['badge']; ?>">
                    <i class="<?php echo $activeDept['icon']; ?>"></i>
                </div>
                <div>
                    <div class="flex items-center gap-2">
                        <span id="deptModalTicketId" class="text-xs font-mono font-bold text-[#0f53d1] bg-blue-50 px-2.5 py-0.5 rounded-lg border border-blue-100">CON-0000</span>
                        <span id="deptModalStatusBadge" class="px-2 py-0.5 text-[10px] font-bold rounded-md border">Routed</span>
                    </div>
                    <h3 id="deptModalTitle" class="text-sm font-black text-slate-900 mt-1">Ticket Details</h3>
                </div>
            </div>
            <button type="button" onclick="closeDeptConcernModal()" class="w-8 h-8 rounded-full bg-slate-100 text-slate-400 hover:text-slate-700 hover:bg-slate-200 flex items-center justify-center transition cursor-pointer">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="p-6 overflow-y-auto custom-scrollbar space-y-4 text-xs">
            <div class="grid grid-cols-2 gap-3">
                <div class="p-3 bg-slate-50 rounded-xl border border-slate-200/70">
                    <span class="text-[10px] font-bold text-slate-400 uppercase block">Submitted By</span>
                    <span id="deptModalCitizen" class="font-bold text-slate-800">Citizen</span>
                </div>
                <div class="p-3 bg-slate-50 rounded-xl border border-slate-200/70">
                    <span class="text-[10px] font-bold text-slate-400 uppercase block">Contact</span>
                    <span id="deptModalPhone" class="font-bold text-slate-800">None</span>
                </div>
                <div class="p-3 bg-slate-50 rounded-xl border border-slate-200/70">
                    <span class="text-[10px] font-bold text-slate-400 uppercase block">Location</span>
                    <span id="deptModalLocation" class="font-bold text-slate-800">Caloocan City</span>
                </div>
                <div class="p-3 bg-slate-50 rounded-xl border border-slate-200/70">
                    <span class="text-[10px] font-bold text-slate-400 uppercase block">Date Filed</span>
                    <span id="deptModalDate" class="font-bold text-slate-800">N/A</span>
                </div>
            </div>

            <div class="p-4 bg-slate-50 rounded-2xl border border-slate-200/70 space-y-1.5">
                <span class="text-[10px] font-bold text-slate-400 uppercase block">Report Description</span>
                <p id="deptModalDesc" class="text-slate-700 leading-relaxed whitespace-pre-wrap"></p>
            </div>

            <div id="deptModalEvidenceBox" class="hidden space-y-2">
                <span class="text-[10px] font-bold text-slate-400 uppercase block">Submitted Photo Evidence</span>
                <div id="deptModalEvidenceGrid" class="grid grid-cols-2 gap-2.5"></div>
            </div>

            <div class="space-y-1.5">
                <label for="deptResolutionNotes" class="text-[10px] font-bold text-slate-500 uppercase block">Department Action / Resolution Notes</label>
                <textarea id="deptResolutionNotes" rows="3" placeholder="Enter inspection findings, field team action, or resolution details..." class="w-full bg-slate-50 border border-slate-200 rounded-xl p-3 text-xs text-slate-800 outline-none focus:ring-2 focus:ring-[#0f53d1]/40 focus:border-[#0f53d1] resize-none"></textarea>
            </div>

            <div class="bg-slate-50 p-4 rounded-2xl border border-slate-200 space-y-2.5">
                <span class="text-[10px] font-black uppercase tracking-wider text-slate-400 block">Department Actions</span>
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                    <button type="button" onclick="updateDeptTicketStatus('In Progress')" class="py-2 px-2.5 bg-indigo-600 hover:bg-indigo-700 text-white font-bold rounded-xl transition cursor-pointer">In Progress</button>
                    <button type="button" onclick="updateDeptTicketStatus('Resolved')" class="py-2 px-2.5 bg-emerald-600 hover:bg-emerald-700 text-white font-bold rounded-xl transition cursor-pointer">Mark Resolved</button>
                    <button type="button" onclick="updateDeptTicketStatus('Closed')" class="py-2 px-2.5 bg-slate-700 hover:bg-slate-800 text-white font-bold rounded-xl transition cursor-pointer">Close Ticket</button>
                    <button type="button" onclick="saveDeptNotesOnly()" class="py-2 px-2.5 bg-white hover:bg-slate-100 text-slate-700 border border-slate-300 font-bold rounded-xl transition cursor-pointer">Save Notes</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
let deptConcernsMap = <?php echo json_encode(array_column($deptConcerns, null, 'id')); ?>;
let activeDeptTicketId = null;

function refreshDeptInbox() {
    if (typeof window.softRefreshSection === 'function') {
        window.softRefreshSection({
            buttonId: 'refreshDeptBtn',
            iconId: 'refreshDeptIcon',
            targetIds: ['deptInboxKpiSection', 'deptTotalBadge', 'deptTableBody'],
            label: '<?php echo htmlspecialchars($activeDept['code'], ENT_QUOTES); ?> routed reports',
            onAfterSwap: function () {
                const jsonEl = document.getElementById('deptConcernsJson');
                if (jsonEl) {
                    try {
                        deptConcernsMap = JSON.parse(jsonEl.textContent || '{}');
                    } catch (e) {}
                }
                filterDeptTable();
            }
        });
        return;
    }
    window.location.reload();
}

function filterDeptTable() {
    const q = (document.getElementById('deptSearchInput')?.value || '').toLowerCase();
    const status = (document.getElementById('deptStatusFilter')?.value || '').toLowerCase();
    const prio = (document.getElementById('deptPriorityFilter')?.value || '').toLowerCase();

    document.querySelectorAll('.dept-concern-row').forEach(function (row) {
        const text = row.innerText.toLowerCase();
        const rStatus = (row.getAttribute('data-status') || '').toLowerCase();
        const rPrio = (row.getAttribute('data-priority') || '').toLowerCase();
        const match = (!q || text.includes(q)) && (!status || rStatus === status) && (!prio || rPrio === prio);
        row.style.display = match ? '' : 'none';
    });
}

function openDeptConcernModal(ticketId) {
    const item = deptConcernsMap[ticketId];
    if (!item) return;
    activeDeptTicketId = ticketId;

    document.getElementById('deptModalTicketId').textContent = item.id;
    document.getElementById('deptModalTitle').textContent = item.title;
    document.getElementById('deptModalCitizen').textContent = item.submitted_by + ' (' + item.citizen_id + ')';
    document.getElementById('deptModalPhone').textContent = item.citizen_phone || 'None';
    document.getElementById('deptModalLocation').textContent = item.location || 'Caloocan City';
    document.getElementById('deptModalDate').textContent = item.date_filed || 'N/A';
    document.getElementById('deptModalDesc').textContent = item.full_text || 'No detailed description.';
    document.getElementById('deptResolutionNotes').value = item.resolution_notes || '';

    const statusBadge = document.getElementById('deptModalStatusBadge');
    statusBadge.textContent = item.status;
    statusBadge.className = 'px-2 py-0.5 text-[10px] font-bold rounded-md border ' + (item.status_badge || '');

    const evBox = document.getElementById('deptModalEvidenceBox');
    const evGrid = document.getElementById('deptModalEvidenceGrid');
    if (Array.isArray(item.attachments) && item.attachments.length > 0) {
        evGrid.innerHTML = '';
        item.attachments.forEach(function (src) {
            const link = document.createElement('a');
            link.href = src;
            link.target = '_blank';
            link.className = 'block rounded-xl overflow-hidden border border-slate-200 bg-slate-100 h-32';
            const img = document.createElement('img');
            img.src = src;
            img.className = 'w-full h-full object-cover';
            img.alt = 'Evidence';
            link.appendChild(img);
            evGrid.appendChild(link);
        });
        evBox.classList.remove('hidden');
    } else {
        evGrid.innerHTML = '';
        evBox.classList.add('hidden');
    }

    document.getElementById('deptTicketModal').classList.remove('hidden');
}

function closeDeptConcernModal() {
    document.getElementById('deptTicketModal').classList.add('hidden');
    activeDeptTicketId = null;
}

async function sendDeptTicketUpdate(payload) {
    const res = await fetch('../../api/admin/concerns.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify(payload)
    });
    const text = await res.text();
    let data = null;
    try { data = text ? JSON.parse(text) : null; } catch (e) {}
    if (!res.ok || !data || data.status !== 'success') {
        throw new Error((data && data.message) || 'Failed to update ticket.');
    }
    return data;
}

async function updateDeptTicketStatus(newStatus) {
    if (!activeDeptTicketId) return;
    if (!confirm(`Update ticket ${activeDeptTicketId} status to "${newStatus}"?`)) return;
    try {
        const notes = document.getElementById('deptResolutionNotes').value.trim();
        await sendDeptTicketUpdate({
            ticket_number: activeDeptTicketId,
            status: newStatus,
            resolution_notes: notes
        });
        closeDeptConcernModal();
        refreshDeptInbox();
    } catch (err) {
        alert(err.message || 'Error updating ticket.');
    }
}

async function saveDeptNotesOnly() {
    if (!activeDeptTicketId) return;
    try {
        const notes = document.getElementById('deptResolutionNotes').value.trim();
        await sendDeptTicketUpdate({
            ticket_number: activeDeptTicketId,
            resolution_notes: notes
        });
        closeDeptConcernModal();
        refreshDeptInbox();
    } catch (err) {
        alert(err.message || 'Error saving notes.');
    }
}

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeDeptConcernModal();
});
document.addEventListener('DOMContentLoaded', function () {
    const modal = document.getElementById('deptTicketModal');
    if (modal) {
        modal.addEventListener('click', function (e) {
            if (e.target === modal) closeDeptConcernModal();
        });
    }
});
</script>

<?php include '../../includes/footer.php'; ?>
