<?php
$basePath = '../../';
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../config/database.php';

$archivedCitizens = [];
$counts = [
    'total' => 0,
    'approved' => 0,
    'superseded_other' => 0,
];

function resolveCitizenAvatarUrl($u, $name) {
    if (empty($u)) {
        return 'https://ui-avatars.com/api/?name=' . urlencode($name) . '&background=64748b&color=fff';
    }
    $u = trim($u);
    if (strpos($u, 'http://') === 0 || strpos($u, 'https://') === 0) {
        if (strpos($u, 'citizenship.civentral.tech') !== false) {
            $u = str_replace('citizenship.civentral.tech', 'api-citizen.civentral.tech', $u);
        }
        return $u;
    }
    $clean = ltrim($u, '/');
    $isLocal = (PHP_OS_FAMILY === 'Windows') || (!file_exists('/.dockerenv') && empty(getenv('DOKPLOY')));
    if ($isLocal) {
        if (strpos($clean, 'assets/') === 0) return '../../' . $clean;
        if (strpos($clean, 'uploads/') === 0) return '../../assets/' . $clean;
        return '../../assets/' . $clean;
    }
    if (strpos($clean, 'uploads/') === 0) {
        $clean = 'assets/' . $clean;
    }
    return '/' . $clean;
}

function extractArchiveDetails($notes, $fallbackDate) {
    $reason = 'Archived record';
    $archivedAt = $fallbackDate ? date('M d, Y h:i A', strtotime($fallbackDate)) : 'N/A';

    if (!empty($notes)) {
        $lines = array_filter(array_map('trim', explode("\n", $notes)));
        foreach (array_reverse($lines) as $line) {
            if (preg_match('/\[([^\]]+)\]\s*Archived:\s*(.+)$/i', $line, $m)) {
                $ts = strtotime($m[1]);
                if ($ts) {
                    $archivedAt = date('M d, Y h:i A', $ts);
                }
                $reason = trim($m[2]);
                break;
            }
            if (preg_match('/\[(Superseded[^\]]+|Merged[^\]]+)\]/i', $line, $m)) {
                $reason = trim($m[1]);
                break;
            }
        }
    }

    return [$reason, $archivedAt];
}

try {
    $pdo = getDbConnection();

    // Ensure helper columns exist
    $cols = $pdo->query("SHOW COLUMNS FROM citizen_verifications")->fetchAll(PDO::FETCH_COLUMN);
    $needed = [
        'household_id' => 'VARCHAR(50) NULL',
        'citizen_status' => 'VARCHAR(50) DEFAULT "Active"',
        'is_archived' => 'TINYINT(1) DEFAULT 0',
        'admin_action_notes' => 'TEXT NULL',
    ];
    foreach ($needed as $col => $type) {
        if (!in_array($col, $cols)) {
            $pdo->exec("ALTER TABLE citizen_verifications ADD COLUMN `$col` $type");
        }
    }

    $stmt = $pdo->query("
        SELECT v.* FROM citizen_verifications v
        WHERE (COALESCE(v.is_archived, 0) = 1 OR v.citizen_status = 'Archived')
          AND v.verification_status != 'Superseded'
          AND NOT EXISTS (
              SELECT 1 FROM citizen_verifications v_act
              WHERE v_act.verification_id != v.verification_id
                AND v_act.verification_status = 'Approved'
                AND COALESCE(v_act.is_archived, 0) = 0
                AND COALESCE(v_act.citizen_status, '') != 'Archived'
                AND (
                    (v_act.citizen_user_id = v.citizen_user_id AND v.citizen_user_id > 0)
                    OR (LOWER(TRIM(CONCAT(v_act.first_name, ' ', v_act.last_name))) = LOWER(TRIM(CONCAT(v.first_name, ' ', v.last_name))) AND v_act.barangay = v.barangay)
                )
          )
        ORDER BY COALESCE(v.updated_at, v.reviewed_at, v.submitted_at) DESC
        LIMIT 250
    ");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $r) {
        $fullName = trim("{$r['last_name']}, {$r['first_name']} {$r['middle_name']} {$r['suffix']}");
        $displayApplicant = trim("{$r['first_name']} {$r['last_name']}");
        $birthDate = !empty($r['birth_date']) ? new DateTime($r['birth_date']) : null;
        $age = $birthDate ? (new DateTime())->diff($birthDate)->y : 0;

        $verStatus = $r['verification_status'] ?? 'Pending';
        $isApprovedRecord = ($verStatus === 'Approved');

        $counts['total']++;
        if ($isApprovedRecord) {
            $counts['approved']++;
        } else {
            $counts['superseded_other']++;
        }

        $citizenIdNumber = !empty($r['citizen_id_number'])
            ? $r['citizen_id_number']
            : ('CAL-2026-' . str_pad($r['verification_id'], 6, '0', STR_PAD_LEFT));

        $fallbackDate = $r['updated_at'] ?? ($r['reviewed_at'] ?? ($r['submitted_at'] ?? null));
        [$archiveReason, $archivedAtDisplay] = extractArchiveDetails($r['admin_action_notes'] ?? '', $fallbackDate);

        $photoSrc = !empty($r['photo_1x1_url']) ? $r['photo_1x1_url'] : ($r['selfie_photo_url'] ?? null);

        $archivedCitizens[] = [
            'raw_id' => (int)$r['verification_id'],
            'id' => $citizenIdNumber,
            'citizen_id_number' => $citizenIdNumber,
            'citizen_user_id' => $r['citizen_user_id'] ?? null,
            'full_name' => $fullName,
            'applicant' => $displayApplicant,
            'first_name' => $r['first_name'] ?? '',
            'last_name' => $r['last_name'] ?? '',
            'age' => $age,
            'sex' => $r['sex'] ?? 'Not Specified',
            'civil_status' => $r['civil_status'] ?? 'Single',
            'district' => $r['district'] ?? 'District 1',
            'barangay' => $r['barangay'] ?? '',
            'street_address' => $r['street_address'] ?? '',
            'household' => !empty($r['household_id']) ? $r['household_id'] : ('HH-' . str_pad($r['citizen_user_id'] ?: $r['verification_id'], 5, '0', STR_PAD_LEFT)),
            'valid_id_type' => $r['valid_id_type'] ?? '',
            'valid_id_number' => $r['valid_id_number'] ?? '',
            'verification_status' => $verStatus,
            'record_group' => $isApprovedRecord ? 'approved' : 'other',
            'restore_target' => $isApprovedRecord ? 'Registered Citizens' : 'Pending Approvals',
            'archive_reason' => $archiveReason,
            'archived_at' => $archivedAtDisplay,
            'admin_action_notes' => trim($r['admin_action_notes'] ?? ''),
            'avatar' => resolveCitizenAvatarUrl($photoSrc, $displayApplicant),
        ];
    }
} catch (Throwable $e) {
    error_log("Citizen archives error: " . $e->getMessage());
}

include '../../includes/header.php';
include '../../includes/sidebar.php';
?>

<style>
    .custom-scrollbar::-webkit-scrollbar { height: 6px; width: 6px; }
    .custom-scrollbar::-webkit-scrollbar-track { background: transparent; }
    .custom-scrollbar::-webkit-scrollbar-thumb { background-color: #cbd5e1; border-radius: 20px; }
</style>

<main class="flex-1 p-4 md:p-6 lg:p-8 w-full overflow-y-auto bg-slate-50/50 min-h-[calc(100vh-4rem)]">

    <!-- Breadcrumb & Header Controls -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-6">
        <div class="space-y-1">
            <div class="flex items-center space-x-2 text-xs font-bold uppercase tracking-wider text-slate-400">
                <a href="registered-citizens.php" class="hover:text-[#0f53d1] transition">Citizen Registry</a>
                <i class="fa-solid fa-chevron-right text-[8px] opacity-60"></i>
                <span class="text-brand-dark">Citizen Archives</span>
            </div>
            <h1 class="text-xl sm:text-2xl font-black text-slate-900 tracking-tight flex items-center gap-2.5 pt-1">
                <span class="w-9 h-9 rounded-xl bg-rose-50 border border-rose-200/80 text-rose-600 flex items-center justify-center text-base">
                    <i class="fa-solid fa-box-archive"></i>
                </span>
                <span>Archived Citizen Records</span>
            </h1>
            <p class="text-xs text-slate-500 font-medium">Review archived citizen records, restore them back to the active registry, or permanently delete them.</p>
        </div>

        <div class="flex items-center gap-2.5 flex-wrap">
            <button onclick="window.location.reload()" class="px-3.5 py-2 text-xs font-bold text-slate-600 bg-white border border-slate-200 rounded-xl hover:bg-slate-50 transition cursor-pointer flex items-center gap-2 shadow-xs">
                <i class="fa-solid fa-rotate text-[11px] text-slate-400"></i>
                <span>Refresh</span>
            </button>
            <a href="registered-citizens.php" class="px-4 py-2 text-xs font-bold text-white bg-[#0f53d1] hover:bg-[#0d46b0] rounded-xl transition cursor-pointer flex items-center gap-2 shadow-xs">
                <i class="fa-solid fa-arrow-left text-[11px]"></i>
                <span>Back to Registered Citizens</span>
            </a>
        </div>
    </div>

    <!-- KPI Cards Row -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-6">
        <div onclick="setArchiveTypeFilter('all')" data-kpi-group="all" class="archive-kpi-card bg-white rounded-2xl p-4.5 border-2 border-[#0f53d1]/40 shadow-xs flex items-center gap-3.5 hover:shadow-md transition-all cursor-pointer select-none">
            <div class="w-11 h-11 rounded-xl bg-slate-100 flex items-center justify-center shrink-0 border border-slate-200">
                <i class="fa-solid fa-box-archive text-slate-700 text-lg"></i>
            </div>
            <div class="min-w-0 flex-1">
                <p class="text-[11px] font-bold text-slate-500 uppercase tracking-wide truncate">Total Archived Records</p>
                <h3 id="kpiTotalCount" class="text-2xl font-black text-slate-800 tracking-tight mt-0.5"><?php echo number_format($counts['total']); ?></h3>
            </div>
        </div>

        <div onclick="setArchiveTypeFilter('approved')" data-kpi-group="approved" class="archive-kpi-card bg-white rounded-2xl p-4.5 border border-slate-200/80 shadow-xs flex items-center gap-3.5 hover:shadow-md hover:border-emerald-300 transition-all cursor-pointer select-none">
            <div class="w-11 h-11 rounded-xl bg-emerald-50 flex items-center justify-center shrink-0 border border-emerald-100">
                <i class="fa-solid fa-user-check text-emerald-600 text-lg"></i>
            </div>
            <div class="min-w-0 flex-1">
                <p class="text-[11px] font-bold text-slate-500 uppercase tracking-wide truncate">Archived Registered Citizens</p>
                <h3 id="kpiApprovedCount" class="text-2xl font-black text-slate-800 tracking-tight mt-0.5"><?php echo number_format($counts['approved']); ?></h3>
            </div>
        </div>

        <div onclick="setArchiveTypeFilter('other')" data-kpi-group="other" class="archive-kpi-card bg-white rounded-2xl p-4.5 border border-slate-200/80 shadow-xs flex items-center gap-3.5 hover:shadow-md hover:border-amber-300 transition-all cursor-pointer select-none">
            <div class="w-11 h-11 rounded-xl bg-amber-50 flex items-center justify-center shrink-0 border border-amber-100">
                <i class="fa-solid fa-folder-minus text-amber-600 text-lg"></i>
            </div>
            <div class="min-w-0 flex-1">
                <p class="text-[11px] font-bold text-slate-500 uppercase tracking-wide truncate">Superseded / Rejected</p>
                <h3 id="kpiOtherCount" class="text-2xl font-black text-slate-800 tracking-tight mt-0.5"><?php echo number_format($counts['superseded_other']); ?></h3>
            </div>
        </div>
    </div>

    <!-- Search & Filter Bar -->
    <div class="bg-white p-5 rounded-2xl border border-slate-200 shadow-sm mb-6">
        <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-center">
            <div class="relative md:col-span-6">
                <i class="fa-solid fa-search absolute left-4 top-1/2 -translate-y-1/2 text-slate-400"></i>
                <input type="text" id="archiveSearchInput" oninput="applyArchiveFilters()" placeholder="Search by Name, Citizen ID, Barangay, or Archive Reason..." class="w-full bg-slate-50 border border-slate-200 text-slate-700 text-xs sm:text-sm rounded-xl focus:ring-2 focus:ring-[#0f53d1]/50 focus:border-[#0f53d1] block pl-11 p-2.5 outline-none placeholder-slate-400 font-medium">
            </div>

            <div class="md:col-span-3">
                <select id="archiveGroupFilter" onchange="applyArchiveFilters()" class="w-full bg-white border border-slate-200 text-slate-700 text-xs rounded-xl focus:ring-2 focus:ring-[#0f53d1]/50 focus:border-[#0f53d1] block p-2.5 outline-none font-bold cursor-pointer">
                    <option value="all">All Archived Types</option>
                    <option value="approved">Registered Citizens (Approved)</option>
                    <option value="other">Superseded / Rejected</option>
                </select>
            </div>

            <div class="md:col-span-3 flex items-center gap-2">
                <select id="archiveDistrictFilter" onchange="applyArchiveFilters()" class="w-full bg-white border border-slate-200 text-slate-700 text-xs rounded-xl focus:ring-2 focus:ring-[#0f53d1]/50 focus:border-[#0f53d1] block p-2.5 outline-none font-bold cursor-pointer">
                    <option value="">All Districts</option>
                    <option value="District 1">District 1</option>
                    <option value="District 2">District 2</option>
                    <option value="District 3">District 3</option>
                </select>
                <button onclick="resetArchiveFilters()" class="px-3.5 py-2.5 text-xs font-bold text-slate-600 bg-slate-100 hover:bg-slate-200 rounded-xl transition cursor-pointer shrink-0" title="Clear Filters">
                    Reset
                </button>
            </div>
        </div>
    </div>

    <!-- Bulk Actions Toolbar & Table -->
    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm flex flex-col">
        <div class="flex items-center justify-between p-4 border-b border-slate-100 flex-wrap gap-3">
            <div class="flex items-center gap-3">
                <label class="flex items-center gap-2 cursor-pointer">
                    <input type="checkbox" id="archiveSelectAllCb" onchange="toggleSelectAllArchived(this)" class="w-4 h-4 text-[#0f53d1] bg-slate-100 border-slate-300 rounded focus:ring-[#0f53d1]/50 cursor-pointer">
                </label>
                <span id="archiveSelectedCountSpan" class="text-xs font-bold text-slate-800">0 selected</span>
                <button id="archiveSelectAllTextBtn" onclick="toggleSelectAllArchivedBtn()" class="text-xs font-bold text-[#0f53d1] hover:underline cursor-pointer">Select all visible</button>
            </div>

            <div class="flex items-center gap-2 flex-wrap">
                <button onclick="openUnarchiveModalForSelected()" class="px-3.5 py-2 text-[11px] font-bold text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-xl hover:bg-emerald-100 transition cursor-pointer flex items-center gap-1.5 shadow-2xs">
                    <i class="fa-solid fa-box-open"></i>
                    <span>Unarchive Selected</span>
                </button>
                <button onclick="openDeleteModalForSelected()" class="px-3.5 py-2 text-[11px] font-bold text-rose-600 bg-rose-50 border border-rose-200 rounded-xl hover:bg-rose-100 transition cursor-pointer flex items-center gap-1.5 shadow-2xs">
                    <i class="fa-solid fa-trash-can"></i>
                    <span>Permanently Delete Selected</span>
                </button>
            </div>
        </div>

        <div class="overflow-x-auto w-full custom-scrollbar">
            <table class="w-full text-left border-collapse whitespace-nowrap min-w-[1100px]">
                <thead>
                    <tr class="border-b border-slate-100 bg-slate-50/60">
                        <th class="p-4 w-12 text-center"></th>
                        <th class="p-4 text-[10px] font-bold text-slate-500 uppercase tracking-wider">Citizen ID</th>
                        <th class="p-4 text-[10px] font-bold text-slate-500 uppercase tracking-wider">Full Name</th>
                        <th class="p-4 text-[10px] font-bold text-slate-500 uppercase tracking-wider">Age / Sex</th>
                        <th class="p-4 text-[10px] font-bold text-slate-500 uppercase tracking-wider">District & Barangay</th>
                        <th class="p-4 text-[10px] font-bold text-slate-500 uppercase tracking-wider">Record Status</th>
                        <th class="p-4 text-[10px] font-bold text-slate-500 uppercase tracking-wider">Archive Reason</th>
                        <th class="p-4 text-[10px] font-bold text-slate-500 uppercase tracking-wider">Archived At</th>
                        <th class="p-4 text-[10px] font-bold text-slate-500 uppercase tracking-wider text-center">Actions</th>
                    </tr>
                </thead>
                <tbody id="archiveTableBody" class="divide-y divide-slate-100">
                    <?php if (empty($archivedCitizens)): ?>
                    <tr id="emptyArchiveDbRow">
                        <td colspan="9" class="p-12 text-center text-slate-400">
                            <div class="flex flex-col items-center justify-center gap-2">
                                <div class="w-14 h-14 rounded-2xl bg-slate-100 border border-slate-200 flex items-center justify-center text-slate-400 mb-1">
                                    <i class="fa-solid fa-box-open text-2xl"></i>
                                </div>
                                <p class="font-bold text-slate-700 text-sm">No Archived Citizen Records</p>
                                <p class="text-xs text-slate-400 max-w-md">When you archive a citizen from <a href="registered-citizens.php" class="text-[#0f53d1] font-bold hover:underline">Registered Citizens</a>, their record appears here for restoration or permanent deletion.</p>
                            </div>
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($archivedCitizens as $c):
                        $firstInitial = !empty($c['first_name']) ? strtoupper(substr($c['first_name'], 0, 1)) : '';
                        $lastInitial = !empty($c['last_name']) ? strtoupper(substr($c['last_name'], 0, 1)) : '';
                        $initials = ($firstInitial . $lastInitial) ?: 'CZ';
                        $isApproved = ($c['record_group'] === 'approved');
                    ?>
                    <tr onclick="toggleArchiveRow(event, this)"
                        class="archive-data-row hover:bg-slate-50 transition cursor-pointer select-none"
                        data-raw-id="<?php echo (int)$c['raw_id']; ?>"
                        data-citizen-id="<?php echo htmlspecialchars($c['id']); ?>"
                        data-full-name="<?php echo htmlspecialchars($c['full_name']); ?>"
                        data-group="<?php echo htmlspecialchars($c['record_group']); ?>"
                        data-district="<?php echo htmlspecialchars($c['district']); ?>"
                        data-barangay="<?php echo htmlspecialchars($c['barangay']); ?>"
                        data-reason="<?php echo htmlspecialchars($c['archive_reason']); ?>"
                        data-restore-target="<?php echo htmlspecialchars($c['restore_target']); ?>">
                        <td class="p-4 text-center">
                            <input type="checkbox" onchange="updateArchiveSelectionState()" class="archive-row-checkbox w-4 h-4 text-[#0f53d1] bg-slate-100 border-slate-300 rounded focus:ring-[#0f53d1]/50 cursor-pointer">
                        </td>
                        <td class="p-4 text-xs font-mono font-bold text-slate-700"><?php echo htmlspecialchars($c['id']); ?></td>
                        <td class="p-4">
                            <div class="flex items-center gap-3">
                                <div class="w-8 h-8 rounded-full bg-slate-600 text-white font-semibold text-xs flex items-center justify-center shrink-0">
                                    <?php echo htmlspecialchars($initials); ?>
                                </div>
                                <div>
                                    <span class="font-bold text-slate-900 text-xs block"><?php echo htmlspecialchars($c['full_name']); ?></span>
                                    <span class="text-[10px] text-slate-400 font-medium"><?php echo htmlspecialchars($c['household']); ?></span>
                                </div>
                            </div>
                        </td>
                        <td class="p-4 text-xs text-slate-600 font-medium"><?php echo (int)$c['age']; ?> • <?php echo htmlspecialchars($c['sex']); ?></td>
                        <td class="p-4">
                            <span class="text-xs font-semibold text-slate-700 block"><?php echo htmlspecialchars($c['barangay']); ?></span>
                            <span class="text-[10px] text-slate-400 font-medium"><?php echo htmlspecialchars($c['district']); ?></span>
                        </td>
                        <td class="p-4">
                            <?php if ($isApproved): ?>
                                <span class="px-2.5 py-1 text-[10px] font-bold rounded-md border bg-rose-50 text-rose-700 border-rose-200">Archived (Approved)</span>
                            <?php else: ?>
                                <span class="px-2.5 py-1 text-[10px] font-bold rounded-md border bg-amber-50 text-amber-700 border-amber-200"><?php echo htmlspecialchars($c['verification_status']); ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="p-4 text-xs text-slate-600 max-w-[240px] truncate" title="<?php echo htmlspecialchars($c['archive_reason']); ?>">
                            <?php echo htmlspecialchars($c['archive_reason']); ?>
                        </td>
                        <td class="p-4 text-[11px] text-slate-500 font-medium"><?php echo htmlspecialchars($c['archived_at']); ?></td>
                        <td class="p-4 text-center">
                            <div class="flex items-center justify-center gap-1.5">
                                <button type="button" onclick="event.stopPropagation(); openArchivedDetailModal(<?php echo htmlspecialchars(json_encode($c)); ?>)" class="px-2.5 py-1.5 text-[11px] font-bold text-slate-700 bg-slate-100 hover:bg-slate-200 border border-slate-200 rounded-lg transition cursor-pointer flex items-center gap-1" title="Inspect Archived Details">
                                    <i class="fa-regular fa-eye text-[11px] text-slate-500"></i>
                                    <span>View</span>
                                </button>
                                <button type="button" onclick="event.stopPropagation(); openUnarchiveModalForSingle(<?php echo (int)$c['raw_id']; ?>)" class="px-2.5 py-1.5 text-[11px] font-bold text-emerald-700 bg-emerald-50 hover:bg-emerald-100 border border-emerald-200 rounded-lg transition cursor-pointer flex items-center gap-1" title="Unarchive / Restore Citizen">
                                    <i class="fa-solid fa-box-open text-[11px]"></i>
                                    <span>Unarchive</span>
                                </button>
                                <button type="button" onclick="event.stopPropagation(); openDeleteModalForSingle(<?php echo (int)$c['raw_id']; ?>)" class="px-2.5 py-1.5 text-[11px] font-bold text-rose-600 bg-rose-50 hover:bg-rose-100 border border-rose-200 rounded-lg transition cursor-pointer flex items-center gap-1" title="Permanently Delete Record">
                                    <i class="fa-solid fa-trash-can text-[11px]"></i>
                                    <span>Delete</span>
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>

                    <tr id="noArchiveMatchesRow" class="hidden">
                        <td colspan="9" class="p-10 text-center text-slate-400 font-medium text-xs">
                            <i class="fa-solid fa-filter-circle-xmark text-2xl mb-2 block text-slate-300"></i>
                            No archived citizen records match your current search or filter.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Pagination Footer -->
        <div class="p-4 border-t border-slate-100 flex flex-col sm:flex-row items-center justify-between gap-4">
            <div class="flex items-center gap-3 flex-wrap">
                <span class="text-xs text-slate-500 font-medium">Rows per page</span>
                <select id="archiveRowsPerPage" onchange="onArchivePageSizeChange(this.value)" class="bg-white border border-slate-200 text-slate-700 text-xs rounded-lg py-1.5 px-2 outline-none font-medium cursor-pointer">
                    <option value="10" selected>10</option>
                    <option value="25">25</option>
                    <option value="50">50</option>
                </select>
                <span id="archiveShowingText" class="text-xs text-slate-500 font-medium">Showing 0 entries</span>
            </div>
            <div id="archivePaginationBtns" class="flex items-center gap-1 flex-wrap"></div>
        </div>
    </div>
</main>

<!-- UNARCHIVE CONFIRMATION MODAL -->
<div id="unarchiveModal" onclick="if(event.target === this) closeUnarchiveModal()" class="hidden fixed inset-0 z-[9999] bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-slate-100 space-y-5 my-auto">
        <div class="flex items-center justify-between border-b border-slate-100 pb-3">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center text-lg border border-emerald-100">
                    <i class="fa-solid fa-box-open"></i>
                </div>
                <div>
                    <h3 class="text-base font-black text-slate-900">Unarchive Citizen Record(s)</h3>
                    <p class="text-xs text-slate-500 font-medium">Restore archived records back to the active system</p>
                </div>
            </div>
            <button type="button" onclick="closeUnarchiveModal()" class="w-8 h-8 rounded-lg hover:bg-slate-100 text-slate-400 hover:text-slate-700 transition flex items-center justify-center cursor-pointer">
                <i class="fa-solid fa-xmark text-sm"></i>
            </button>
        </div>

        <div class="space-y-4 text-xs">
            <div class="p-3 bg-emerald-50 border border-emerald-200 rounded-xl flex items-start gap-2.5 text-emerald-900">
                <i class="fa-solid fa-circle-info text-emerald-600 mt-0.5 shrink-0 text-sm"></i>
                <p class="leading-relaxed font-medium">Unarchiving restores approved citizens directly to <strong>Registered Citizens</strong> with Active status. Any superseded verification records will be returned to <strong>Pending Approvals</strong> for re-evaluation.</p>
            </div>

            <div>
                <span class="font-bold text-slate-700 block mb-1.5" id="unarchiveCountText">Selected Record(s)</span>
                <div id="unarchiveNamesList" class="flex flex-wrap gap-1.5 p-3 bg-slate-50 rounded-xl border border-slate-200 max-h-36 overflow-y-auto custom-scrollbar"></div>
            </div>
        </div>

        <div class="flex items-center justify-end gap-2.5 pt-3 border-t border-slate-100">
            <button type="button" onclick="closeUnarchiveModal()" class="px-4 py-2.5 text-xs font-bold text-slate-600 bg-white border border-slate-200 rounded-xl hover:bg-slate-50 transition cursor-pointer">Cancel</button>
            <button type="button" id="confirmUnarchiveBtn" onclick="executeUnarchive()" class="px-5 py-2.5 text-xs font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-xl transition shadow-xs cursor-pointer flex items-center gap-1.5">
                <i class="fa-solid fa-box-open text-xs"></i>
                <span>Confirm Unarchive</span>
            </button>
        </div>
    </div>
</div>

<!-- PERMANENT DELETE CONFIRMATION MODAL -->
<div id="permanentDeleteModal" onclick="if(event.target === this) closeDeleteModal()" class="hidden fixed inset-0 z-[9999] bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-slate-100 space-y-5 my-auto">
        <div class="flex items-center justify-between border-b border-slate-100 pb-3">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-rose-50 text-rose-600 flex items-center justify-center text-lg border border-rose-100">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                </div>
                <div>
                    <h3 class="text-base font-black text-slate-900">Permanently Delete Record(s)</h3>
                    <p class="text-xs text-rose-600 font-bold">Irreversible database removal</p>
                </div>
            </div>
            <button type="button" onclick="closeDeleteModal()" class="w-8 h-8 rounded-lg hover:bg-slate-100 text-slate-400 hover:text-slate-700 transition flex items-center justify-center cursor-pointer">
                <i class="fa-solid fa-xmark text-sm"></i>
            </button>
        </div>

        <div class="space-y-4 text-xs">
            <div class="p-3 bg-rose-50 border border-rose-200 rounded-xl flex items-start gap-2.5 text-rose-900">
                <i class="fa-solid fa-skull-crossbones text-rose-600 mt-0.5 shrink-0 text-sm"></i>
                <p class="leading-relaxed font-medium"><strong>Warning:</strong> Permanently deleting these archived records will completely erase them from the citizen verification database and clear linked duplicate flags. This action <strong>cannot be undone</strong>.</p>
            </div>

            <div>
                <span class="font-bold text-slate-700 block mb-1.5" id="deleteCountText">Selected Record(s)</span>
                <div id="deleteNamesList" class="flex flex-wrap gap-1.5 p-3 bg-slate-50 rounded-xl border border-slate-200 max-h-36 overflow-y-auto custom-scrollbar"></div>
            </div>
        </div>

        <div class="flex items-center justify-end gap-2.5 pt-3 border-t border-slate-100">
            <button type="button" onclick="closeDeleteModal()" class="px-4 py-2.5 text-xs font-bold text-slate-600 bg-white border border-slate-200 rounded-xl hover:bg-slate-50 transition cursor-pointer">Cancel</button>
            <button type="button" id="confirmDeleteBtn" onclick="executePermanentDelete()" class="px-5 py-2.5 text-xs font-bold text-white bg-rose-600 hover:bg-rose-700 rounded-xl transition shadow-xs cursor-pointer flex items-center gap-1.5">
                <i class="fa-solid fa-trash-can text-xs"></i>
                <span>Permanently Delete</span>
            </button>
        </div>
    </div>
</div>

<!-- ARCHIVED CITIZEN DETAILS MODAL -->
<div id="archivedDetailModal" onclick="if(event.target === this) closeArchivedDetailModal()" class="hidden fixed inset-0 z-[9999] bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white w-full max-w-xl rounded-3xl shadow-2xl border border-slate-200/80 overflow-hidden my-8 flex flex-col max-h-[90vh]">
        <div class="px-6 py-4.5 border-b border-slate-100 flex items-center justify-between">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-2xl bg-slate-100 text-slate-700 flex items-center justify-center text-lg border border-slate-200">
                    <i class="fa-solid fa-box-archive"></i>
                </div>
                <div>
                    <div class="flex items-center gap-2">
                        <h3 class="font-extrabold text-base tracking-tight text-slate-900">Archived Citizen Details</h3>
                        <span id="admCitizenId" class="text-xs font-mono font-bold text-slate-700 bg-slate-100 px-2.5 py-0.5 rounded-lg border border-slate-200">CAL-0000</span>
                    </div>
                    <p class="text-xs text-slate-400 font-medium mt-0.5">Archived Registry Record • City of Caloocan</p>
                </div>
            </div>
            <button type="button" onclick="closeArchivedDetailModal()" class="w-8 h-8 rounded-full bg-slate-100 text-slate-400 hover:text-slate-700 hover:bg-slate-200 flex items-center justify-center transition cursor-pointer text-sm">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="p-6 overflow-y-auto custom-scrollbar flex-1 space-y-4">
            <div class="flex items-center gap-4 p-4 bg-slate-50/80 rounded-2xl border border-slate-100">
                <img id="admAvatar" src="" class="w-14 h-14 rounded-full border border-slate-200 shrink-0 object-cover" alt="Citizen">
                <div class="flex-1 min-w-0">
                    <h4 id="admFullName" class="text-base font-black text-slate-900 truncate">Citizen Name</h4>
                    <p id="admLocation" class="text-xs text-slate-500 font-medium">Barangay, District</p>
                    <div class="flex items-center gap-2 mt-1.5 flex-wrap">
                        <span id="admVerStatus" class="px-2 py-0.5 text-[10px] font-bold rounded-md border bg-rose-50 text-rose-700 border-rose-200">Archived</span>
                        <span id="admRestoreHint" class="px-2 py-0.5 text-[10px] font-bold rounded-md border bg-blue-50 text-blue-700 border-blue-200">Restores to Registered Citizens</span>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3 text-xs">
                <div class="p-2.5 bg-slate-50 rounded-xl border border-slate-200/60">
                    <span class="text-slate-400 block text-[10px] font-bold uppercase">Age & Sex</span>
                    <span id="admAgeSex" class="font-bold text-slate-800">—</span>
                </div>
                <div class="p-2.5 bg-slate-50 rounded-xl border border-slate-200/60">
                    <span class="text-slate-400 block text-[10px] font-bold uppercase">Civil Status</span>
                    <span id="admCivilStatus" class="font-bold text-slate-800">—</span>
                </div>
                <div class="p-2.5 bg-slate-50 rounded-xl border border-slate-200/60">
                    <span class="text-slate-400 block text-[10px] font-bold uppercase">ID Type & Number</span>
                    <span id="admIdInfo" class="font-bold text-slate-800">—</span>
                </div>
                <div class="p-2.5 bg-slate-50 rounded-xl border border-slate-200/60">
                    <span class="text-slate-400 block text-[10px] font-bold uppercase">Archived Date</span>
                    <span id="admArchivedAt" class="font-bold text-slate-800">—</span>
                </div>
            </div>

            <div class="p-3 bg-amber-50/70 rounded-xl border border-amber-200/80 text-xs">
                <span class="text-amber-800 block text-[10px] font-bold uppercase mb-1">Archive Reason</span>
                <p id="admReason" class="font-bold text-amber-950">—</p>
            </div>

            <div class="p-3 bg-slate-50 rounded-xl border border-slate-200/80 text-xs">
                <span class="text-slate-500 block text-[10px] font-bold uppercase mb-1">Admin Action Notes</span>
                <pre id="admNotes" class="font-mono text-[11px] text-slate-700 whitespace-pre-wrap leading-relaxed max-h-32 overflow-y-auto custom-scrollbar">—</pre>
            </div>
        </div>

        <div class="px-6 py-3.5 bg-slate-50 border-t border-slate-100 flex items-center justify-between gap-2 flex-wrap">
            <button type="button" onclick="closeArchivedDetailModal()" class="px-4 py-2 text-xs font-bold text-slate-600 bg-white border border-slate-200 rounded-xl hover:bg-slate-100 transition cursor-pointer">Close</button>
            <div class="flex items-center gap-2">
                <button type="button" id="admUnarchiveBtn" class="px-4 py-2 text-xs font-bold text-white bg-emerald-600 hover:bg-emerald-700 rounded-xl transition cursor-pointer flex items-center gap-1.5">
                    <i class="fa-solid fa-box-open"></i>
                    <span>Unarchive</span>
                </button>
                <button type="button" id="admDeleteBtn" class="px-4 py-2 text-xs font-bold text-white bg-rose-600 hover:bg-rose-700 rounded-xl transition cursor-pointer flex items-center gap-1.5">
                    <i class="fa-solid fa-trash-can"></i>
                    <span>Delete Permanently</span>
                </button>
            </div>
        </div>
    </div>
</div>

<script>
let archiveCurrentPage = 1;
let archivePageSize = 10;
let pendingActionTargets = [];

function escapeHtml(text) {
    if (!text) return '';
    return String(text)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function showArchiveToast(message, type = 'success') {
    let toast = document.getElementById('archiveFloatingToast');
    if (!toast) {
        toast = document.createElement('div');
        toast.id = 'archiveFloatingToast';
        document.body.appendChild(toast);
    }
    if (type === 'warning') {
        toast.className = 'fixed bottom-6 right-6 z-[99999] transition-all duration-300 flex items-center gap-2.5 px-4 py-3 rounded-2xl shadow-xl text-xs font-bold bg-amber-500 text-white';
        toast.innerHTML = `<i class="fa-solid fa-triangle-exclamation text-sm"></i> <span>${escapeHtml(message)}</span>`;
    } else if (type === 'error') {
        toast.className = 'fixed bottom-6 right-6 z-[99999] transition-all duration-300 flex items-center gap-2.5 px-4 py-3 rounded-2xl shadow-xl text-xs font-bold bg-rose-600 text-white';
        toast.innerHTML = `<i class="fa-solid fa-circle-exclamation text-sm"></i> <span>${escapeHtml(message)}</span>`;
    } else {
        toast.className = 'fixed bottom-6 right-6 z-[99999] transition-all duration-300 flex items-center gap-2.5 px-4 py-3 rounded-2xl shadow-xl text-xs font-bold bg-slate-900 text-white';
        toast.innerHTML = `<i class="fa-solid fa-circle-check text-emerald-400 text-sm"></i> <span>${escapeHtml(message)}</span>`;
    }
    clearTimeout(toast._hideTimer);
    toast._hideTimer = setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.pointerEvents = 'none';
    }, 3200);
    toast.style.opacity = '1';
    toast.style.pointerEvents = 'auto';
}

function getAllArchiveRows() {
    return Array.from(document.querySelectorAll('#archiveTableBody tr.archive-data-row'));
}

function setArchiveTypeFilter(group) {
    const sel = document.getElementById('archiveGroupFilter');
    if (sel) sel.value = group;

    document.querySelectorAll('.archive-kpi-card').forEach(card => {
        const g = card.getAttribute('data-kpi-group');
        if (g === group) {
            card.classList.add('border-2', 'border-[#0f53d1]/40');
            card.classList.remove('border', 'border-slate-200/80');
        } else {
            card.classList.remove('border-2', 'border-[#0f53d1]/40');
            card.classList.add('border', 'border-slate-200/80');
        }
    });
    archiveCurrentPage = 1;
    applyArchiveFilters();
}

function resetArchiveFilters() {
    document.getElementById('archiveSearchInput').value = '';
    document.getElementById('archiveDistrictFilter').value = '';
    setArchiveTypeFilter('all');
}

function applyArchiveFilters() {
    const query = (document.getElementById('archiveSearchInput')?.value || '').trim().toLowerCase();
    const group = document.getElementById('archiveGroupFilter')?.value || 'all';
    const district = document.getElementById('archiveDistrictFilter')?.value || '';

    const rows = getAllArchiveRows();
    const matched = [];

    rows.forEach(row => {
        const name = (row.getAttribute('data-full-name') || '').toLowerCase();
        const cid = (row.getAttribute('data-citizen-id') || '').toLowerCase();
        const brgy = (row.getAttribute('data-barangay') || '').toLowerCase();
        const reason = (row.getAttribute('data-reason') || '').toLowerCase();
        const rGroup = row.getAttribute('data-group') || 'approved';
        const rDist = row.getAttribute('data-district') || '';

        const matchSearch = !query || name.includes(query) || cid.includes(query) || brgy.includes(query) || reason.includes(query);
        const matchGroup = (group === 'all') || (rGroup === group);
        const matchDistrict = !district || (rDist === district);

        if (matchSearch && matchGroup && matchDistrict) {
            matched.push(row);
        } else {
            row.style.display = 'none';
            const cb = row.querySelector('.archive-row-checkbox');
            if (cb) cb.checked = false;
        }
    });

    const totalMatches = matched.length;
    const totalPages = Math.max(1, Math.ceil(totalMatches / archivePageSize));
    if (archiveCurrentPage > totalPages) archiveCurrentPage = totalPages;

    const startIdx = (archiveCurrentPage - 1) * archivePageSize;
    const endIdx = startIdx + archivePageSize;

    matched.forEach((row, idx) => {
        row.style.display = (idx >= startIdx && idx < endIdx) ? '' : 'none';
    });

    const noMatchesRow = document.getElementById('noArchiveMatchesRow');
    const emptyDbRow = document.getElementById('emptyArchiveDbRow');
    if (rows.length > 0 && noMatchesRow) {
        noMatchesRow.classList.toggle('hidden', totalMatches > 0);
    }
    if (emptyDbRow) {
        emptyDbRow.classList.toggle('hidden', rows.length > 0);
    }

    const showingEl = document.getElementById('archiveShowingText');
    if (showingEl) {
        if (totalMatches === 0) {
            showingEl.textContent = 'Showing 0 entries';
        } else {
            showingEl.textContent = `Showing ${startIdx + 1} to ${Math.min(endIdx, totalMatches)} of ${totalMatches} archived entries`;
        }
    }

    renderArchivePagination(totalPages);
    updateArchiveSelectionState();
}

function renderArchivePagination(totalPages) {
    const container = document.getElementById('archivePaginationBtns');
    if (!container) return;
    if (totalPages <= 1) {
        container.innerHTML = `<button class="w-8 h-8 rounded-lg flex items-center justify-center text-white bg-[#0f53d1] font-bold text-xs shadow-sm">1</button>`;
        return;
    }
    let html = '';
    const prevDisabled = archiveCurrentPage === 1 ? 'disabled opacity-40 cursor-not-allowed' : 'hover:bg-slate-100 cursor-pointer';
    html += `<button onclick="goArchivePage(${archiveCurrentPage - 1})" ${archiveCurrentPage === 1 ? 'disabled' : ''} class="w-8 h-8 rounded-lg flex items-center justify-center text-slate-600 transition ${prevDisabled}"><i class="fa-solid fa-angle-left text-[10px]"></i></button>`;
    for (let p = 1; p <= totalPages; p++) {
        if (p === archiveCurrentPage) {
            html += `<button class="w-8 h-8 rounded-lg flex items-center justify-center text-white bg-[#0f53d1] font-bold text-xs shadow-sm">${p}</button>`;
        } else {
            html += `<button onclick="goArchivePage(${p})" class="w-8 h-8 rounded-lg flex items-center justify-center text-slate-600 hover:bg-slate-100 font-bold text-xs transition cursor-pointer">${p}</button>`;
        }
    }
    const nextDisabled = archiveCurrentPage === totalPages ? 'disabled opacity-40 cursor-not-allowed' : 'hover:bg-slate-100 cursor-pointer';
    html += `<button onclick="goArchivePage(${archiveCurrentPage + 1})" ${archiveCurrentPage === totalPages ? 'disabled' : ''} class="w-8 h-8 rounded-lg flex items-center justify-center text-slate-600 transition ${nextDisabled}"><i class="fa-solid fa-angle-right text-[10px]"></i></button>`;
    container.innerHTML = html;
}

function goArchivePage(page) {
    archiveCurrentPage = Math.max(1, page);
    applyArchiveFilters();
}

function onArchivePageSizeChange(val) {
    archivePageSize = parseInt(val, 10) || 10;
    archiveCurrentPage = 1;
    applyArchiveFilters();
}

function toggleArchiveRow(event, rowEl) {
    if (event.target.closest('button') || event.target.closest('a')) return;
    const cb = rowEl.querySelector('.archive-row-checkbox');
    if (!cb) return;
    if (event.target !== cb) cb.checked = !cb.checked;
    updateArchiveSelectionState();
}

function toggleSelectAllArchived(masterCb) {
    const checked = masterCb ? masterCb.checked : false;
    document.querySelectorAll('.archive-row-checkbox').forEach(cb => {
        const row = cb.closest('tr');
        if (row && row.style.display !== 'none') {
            cb.checked = checked;
        }
    });
    updateArchiveSelectionState();
}

function toggleSelectAllArchivedBtn() {
    const visibleCbs = Array.from(document.querySelectorAll('.archive-row-checkbox')).filter(cb => {
        const row = cb.closest('tr');
        return row && row.style.display !== 'none';
    });
    const allChecked = visibleCbs.length > 0 && visibleCbs.every(cb => cb.checked);
    const master = document.getElementById('archiveSelectAllCb');
    if (master) master.checked = !allChecked;
    toggleSelectAllArchived(master || { checked: !allChecked });
}

function updateArchiveSelectionState() {
    const visibleCbs = Array.from(document.querySelectorAll('.archive-row-checkbox')).filter(cb => {
        const row = cb.closest('tr');
        return row && row.style.display !== 'none';
    });
    const checkedCbs = document.querySelectorAll('.archive-row-checkbox:checked');
    const master = document.getElementById('archiveSelectAllCb');
    const textBtn = document.getElementById('archiveSelectAllTextBtn');
    const countSpan = document.getElementById('archiveSelectedCountSpan');

    const allChecked = visibleCbs.length > 0 && visibleCbs.every(cb => cb.checked);
    const someChecked = visibleCbs.some(cb => cb.checked);
    if (master) {
        master.checked = allChecked;
        master.indeterminate = !allChecked && someChecked;
    }
    if (textBtn) textBtn.textContent = allChecked ? 'Unselect all' : 'Select all visible';
    if (countSpan) countSpan.textContent = `${checkedCbs.length} selected`;

    document.querySelectorAll('.archive-row-checkbox').forEach(cb => {
        const row = cb.closest('tr');
        if (row) row.classList.toggle('bg-blue-50/40', cb.checked);
    });
}

function getTargetDataFromRow(row) {
    return {
        raw_id: parseInt(row.getAttribute('data-raw-id'), 10),
        id: row.getAttribute('data-citizen-id'),
        name: row.getAttribute('data-full-name'),
        group: row.getAttribute('data-group'),
        restoreTarget: row.getAttribute('data-restore-target'),
        row
    };
}

function getSelectedArchivedTargets() {
    return Array.from(document.querySelectorAll('.archive-row-checkbox:checked'))
        .map(cb => cb.closest('tr'))
        .filter(Boolean)
        .map(getTargetDataFromRow);
}

function findTargetByRawId(rawId) {
    const row = document.querySelector(`#archiveTableBody tr.archive-data-row[data-raw-id="${rawId}"]`);
    return row ? [getTargetDataFromRow(row)] : [];
}

function openUnarchiveModalForSelected() {
    const targets = getSelectedArchivedTargets();
    if (targets.length === 0) {
        showArchiveToast('Please select at least one archived record to unarchive.', 'warning');
        return;
    }
    openUnarchiveModal(targets);
}

function openUnarchiveModalForSingle(rawId) {
    const targets = findTargetByRawId(rawId);
    if (targets.length > 0) openUnarchiveModal(targets);
}

function openUnarchiveModal(targets) {
    pendingActionTargets = targets;
    document.getElementById('unarchiveCountText').textContent = `You are about to unarchive ${targets.length} record(s):`;
    document.getElementById('unarchiveNamesList').innerHTML = targets.map(t => `
        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 bg-emerald-50 text-emerald-800 border border-emerald-200 rounded-lg text-xs font-bold">
            <i class="fa-solid fa-box-open text-[10px]"></i>
            ${escapeHtml(t.name)} (${escapeHtml(t.id)})
        </span>
    `).join('');
    document.getElementById('unarchiveModal').classList.remove('hidden');
}

function closeUnarchiveModal() {
    document.getElementById('unarchiveModal').classList.add('hidden');
}

function openDeleteModalForSelected() {
    const targets = getSelectedArchivedTargets();
    if (targets.length === 0) {
        showArchiveToast('Please select at least one archived record to delete.', 'warning');
        return;
    }
    openDeleteModal(targets);
}

function openDeleteModalForSingle(rawId) {
    const targets = findTargetByRawId(rawId);
    if (targets.length > 0) openDeleteModal(targets);
}

function openDeleteModal(targets) {
    pendingActionTargets = targets;
    document.getElementById('deleteCountText').textContent = `You are about to permanently delete ${targets.length} record(s):`;
    document.getElementById('deleteNamesList').innerHTML = targets.map(t => `
        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 bg-rose-50 text-rose-800 border border-rose-200 rounded-lg text-xs font-bold">
            <i class="fa-solid fa-trash-can text-[10px]"></i>
            ${escapeHtml(t.name)} (${escapeHtml(t.id)})
        </span>
    `).join('');
    document.getElementById('permanentDeleteModal').classList.remove('hidden');
}

function closeDeleteModal() {
    document.getElementById('permanentDeleteModal').classList.add('hidden');
}

function refreshArchiveCounters() {
    const rows = getAllArchiveRows();
    let approved = 0;
    let other = 0;
    rows.forEach(r => {
        if (r.getAttribute('data-group') === 'approved') approved++;
        else other++;
    });
    document.getElementById('kpiTotalCount').textContent = rows.length.toLocaleString();
    document.getElementById('kpiApprovedCount').textContent = approved.toLocaleString();
    document.getElementById('kpiOtherCount').textContent = other.toLocaleString();
}

async function performArchiveAction(actionName, btnId, closeFn) {
    if (!pendingActionTargets.length) return;
    const btn = document.getElementById(btnId);
    const origHtml = btn ? btn.innerHTML : '';
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin text-xs"></i> <span>Processing...</span>';
    }

    try {
        const res = await fetch('../../api/admin/bulk-citizens.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: actionName,
                citizen_ids: pendingActionTargets.map(t => t.raw_id)
            })
        });
        const data = await res.json();
        if (!res.ok || data.status !== 'success') {
            throw new Error(data.message || 'Operation failed.');
        }

        pendingActionTargets.forEach(t => {
            if (t.row && t.row.parentNode) {
                t.row.remove();
            }
        });
        closeFn();
        refreshArchiveCounters();
        applyArchiveFilters();
        showArchiveToast(data.message || 'Action completed successfully.', 'success');
    } catch (err) {
        console.error(actionName + ' error:', err);
        showArchiveToast(err.message || 'Failed to communicate with server.', 'error');
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = origHtml;
        }
    }
}

function executeUnarchive() {
    performArchiveAction('unarchive', 'confirmUnarchiveBtn', closeUnarchiveModal);
}

function executePermanentDelete() {
    performArchiveAction('permanent_delete', 'confirmDeleteBtn', closeDeleteModal);
}

function openArchivedDetailModal(citizen) {
    if (!citizen) return;
    document.getElementById('admCitizenId').textContent = citizen.id || 'N/A';
    document.getElementById('admAvatar').src = citizen.avatar || '';
    document.getElementById('admFullName').textContent = citizen.full_name || citizen.applicant || 'Citizen';
    document.getElementById('admLocation').textContent = `${citizen.barangay || ''}, ${citizen.district || ''}`;
    document.getElementById('admVerStatus').textContent = `Archived (${citizen.verification_status || 'Pending'})`;
    document.getElementById('admRestoreHint').textContent = `Restores to ${citizen.restore_target || 'Registered Citizens'}`;
    document.getElementById('admAgeSex').textContent = `${citizen.age || 0} yrs • ${citizen.sex || 'N/A'}`;
    document.getElementById('admCivilStatus').textContent = citizen.civil_status || 'N/A';
    document.getElementById('admIdInfo').textContent = `${citizen.valid_id_type || 'ID'} (${citizen.valid_id_number || 'N/A'})`;
    document.getElementById('admArchivedAt').textContent = citizen.archived_at || 'N/A';
    document.getElementById('admReason').textContent = citizen.archive_reason || 'Archived by administrator';
    document.getElementById('admNotes').textContent = citizen.admin_action_notes || 'No action notes logged.';

    document.getElementById('admUnarchiveBtn').onclick = function () {
        closeArchivedDetailModal();
        openUnarchiveModalForSingle(citizen.raw_id);
    };
    document.getElementById('admDeleteBtn').onclick = function () {
        closeArchivedDetailModal();
        openDeleteModalForSingle(citizen.raw_id);
    };

    document.getElementById('archivedDetailModal').classList.remove('hidden');
}

function closeArchivedDetailModal() {
    document.getElementById('archivedDetailModal').classList.add('hidden');
}

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
        closeUnarchiveModal();
        closeDeleteModal();
        closeArchivedDetailModal();
    }
});

document.addEventListener('DOMContentLoaded', function () {
    applyArchiveFilters();
});
</script>

<?php include '../../includes/footer.php'; ?>
