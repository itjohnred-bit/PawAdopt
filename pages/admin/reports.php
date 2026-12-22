<?php
require_once __DIR__ . '/../../includes/functions.php';
requireRole('ADMIN');
$pageTitle = 'Reports & Analytics';
$user = getCurrentUser();
$db   = Database::getInstance();

// Stats - every query is isolated so one missing/legacy table cannot break the page.
$stats = [
    'total_users' => 0, 'total_adopters' => 0, 'total_shelters' => 0,
    'verified_sh' => 0, 'total_pets' => 0, 'available_pets' => 0,
    'pending_pets' => 0, 'adopted_pets' => 0, 'total_apps' => 0,
    'approved_apps' => 0, 'rejected_apps' => 0, 'total_msgs' => 0,
];

$reportQueries = [
    'users' => [
        "SELECT COUNT(*) AS total_users,
                SUM(role='ADOPTER') AS total_adopters,
                SUM(role IN ('SHELTER','VETERINARY')) AS total_shelters
         FROM users",
        ['total_users', 'total_adopters', 'total_shelters'],
    ],
    'pets' => [
        "SELECT COUNT(*) AS total_pets,
                SUM(status='Available') AS available_pets,
                SUM(status='Pending') AS pending_pets,
                SUM(status='Adopted') AS adopted_pets
         FROM pets WHERE status!='Removed'",
        ['total_pets', 'available_pets', 'pending_pets', 'adopted_pets'],
    ],
    'applications' => [
        "SELECT COUNT(*) AS total_apps,
                SUM(status IN ('Validated','Approved')) AS approved_apps,
                SUM(status='Rejected') AS rejected_apps
         FROM adoption_applications",
        ['total_apps', 'approved_apps', 'rejected_apps'],
    ],
];

foreach ($reportQueries as $name => [$sql, $keys]) {
    try {
        $row = $db->fetch($sql);
        foreach ($keys as $key) {
            $stats[$key] = (int) ($row[$key] ?? 0);
        }
    } catch (Throwable $e) {
        error_log('PawAdopt reports [' . $name . ']: ' . $e->getMessage());
    }
}

foreach ([
    'verified_sh' => "SELECT COUNT(*) AS c FROM shelter_profiles WHERE is_verified=1",
    'total_msgs' => "SELECT COUNT(*) AS c FROM messages",
] as $key => $sql) {
    try {
        $stats[$key] = (int) ($db->fetch($sql)['c'] ?? 0);
    } catch (Throwable $e) {
        error_log('PawAdopt reports [' . $key . ']: ' . $e->getMessage());
    }
}

$monthlyRegs = [];
$registrationRange = (int) ($_GET['registration_range'] ?? 6);
if (!in_array($registrationRange, [6, 12, 24, 0], true)) {
    $registrationRange = 6;
}
try {
    $registrationSql = "SELECT DATE_FORMAT(created_at,'%b %Y') AS month,
                               DATE_FORMAT(created_at,'%Y-%m') AS month_key,
                               COUNT(*) AS count
                        FROM users";
    $registrationParams = [];
    if ($registrationRange > 0) {
        $start = new DateTimeImmutable('first day of this month');
        $start = $start->modify('-' . ($registrationRange - 1) . ' months');
        $registrationSql .= " WHERE created_at >= ?";
        $registrationParams[] = $start->format('Y-m-d H:i:s');
    }
    $registrationSql .= " GROUP BY month_key
                          ORDER BY month_key";
    $monthlyRegs = pa_fill_monthly_registration_chart(
        $db->fetchAll($registrationSql, $registrationParams),
        $registrationRange
    );
} catch (Throwable $e) {
    error_log('PawAdopt reports monthly registrations: ' . $e->getMessage());
}

$topSpecies = [];
try {
    $topSpecies = $db->fetchAll(
        "SELECT species, COUNT(*) AS count
         FROM pets
         WHERE status!='Removed'
         GROUP BY species
         ORDER BY count DESC"
    );
} catch (Throwable $e) {
    error_log('PawAdopt reports species: ' . $e->getMessage());
}

// Content management - missing site_content must not terminate the page.
$aboutContent = null;
$termsContent = null;
try {
    $contentRows = $db->fetchAll(
        "SELECT content_key, content_value FROM site_content
         WHERE content_key IN ('about_text','terms_text')"
    );
    foreach ($contentRows as $contentRow) {
        if ($contentRow['content_key'] === 'about_text') {
            $aboutContent = $contentRow;
        } elseif ($contentRow['content_key'] === 'terms_text') {
            $termsContent = $contentRow;
        }
    }
} catch (Throwable $e) {
    error_log('PawAdopt reports site content: ' . $e->getMessage());
}

include __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <h1 class="page-title"><span class="icon">📊</span> Reports &amp; Analytics</h1>
    <a id="reportsExportPdf" href="<?= APP_URL ?>/pages/admin/export-reports-pdf.php?registration_range=<?= $registrationRange ?>" class="btn btn-primary">
        <i class="fas fa-file-pdf"></i> Download PDF
    </a>
</div>

<!-- Overview Stats -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr))">
    <div class="stat-card"><div class="stat-icon teal"><span>👥</span></div><div><div class="stat-value"><?= $stats['total_users'] ?></div><div class="stat-label">Total Users</div></div></div>
    <div class="stat-card"><div class="stat-icon blue"><span>🐶</span></div><div><div class="stat-value"><?= $stats['total_adopters'] ?></div><div class="stat-label">Adopters</div></div></div>
    <div class="stat-card"><div class="stat-icon amber"><span>🐾</span></div><div><div class="stat-value"><?= $stats['total_pets'] ?></div><div class="stat-label">Total Pets</div></div></div>
    <div class="stat-card"><div class="stat-icon green"><span>✅</span></div><div><div class="stat-value"><?= $stats['available_pets'] ?></div><div class="stat-label">Available</div></div></div>
    <div class="stat-card"><div class="stat-icon teal"><span>🎉</span></div><div><div class="stat-value"><?= $stats['adopted_pets'] ?></div><div class="stat-label">Adopted</div></div></div>
    <div class="stat-card"><div class="stat-icon blue"><span>📋</span></div><div><div class="stat-value"><?= $stats['total_apps'] ?></div><div class="stat-label">Applications</div></div></div>
</div>

<div class="grid-2 mt-3">
    <!-- Monthly Registrations Chart -->
    <div class="card">
        <div class="card-title" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
            <span><i class="fas fa-chart-bar"></i> User Registrations</span>
            <form method="GET" style="margin:0;display:flex;align-items:center;gap:8px">
                <label for="registrationRange" class="sr-only">Registration range</label>
                <select id="registrationRange" name="registration_range" class="form-control" onchange="window.loadRegistrationChart ? window.loadRegistrationChart(this.value) : this.form.submit()" style="width:auto;min-width:150px">
                    <option value="6" <?= $registrationRange === 6 ? 'selected' : '' ?>>Last 6 months</option>
                    <option value="12" <?= $registrationRange === 12 ? 'selected' : '' ?>>Last 12 months</option>
                    <option value="24" <?= $registrationRange === 24 ? 'selected' : '' ?>>Last 24 months</option>
                    <option value="0" <?= $registrationRange === 0 ? 'selected' : '' ?>>All time</option>
                </select>
                <button type="submit" class="btn btn-secondary btn-sm">Apply</button>
            </form>
        </div>
        <canvas id="regChart" height="200" aria-label="User registrations chart"></canvas>
        <p id="regChartEmpty" style="display:none;margin:24px 0;text-align:center;color:var(--gray-mid)">No registrations found for this timeframe.</p>
    </div>
    <!-- Species Distribution -->
    <div class="card">
        <div class="card-title"><i class="fas fa-chart-pie"></i> Pets by Species</div>
        <canvas id="speciesChart" height="200" aria-label="Pets by species chart"></canvas>
        <p id="speciesChartEmpty" style="display:none;margin:24px 0;text-align:center;color:var(--gray-mid)">No pet species data available.</p>
    </div>
</div>

<!-- Top Species Table -->
<div class="card mt-3">
    <div class="card-title"><i class="fas fa-paw"></i> Pet Species Breakdown</div>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th>Species</th><th>Count</th><th>% of Total</th></tr></thead>
            <tbody>
            <?php foreach ($topSpecies as $sp): ?>
            <tr>
                <td><?= htmlspecialchars($sp['species']) ?></td>
                <td class="fw-bold"><?= $sp['count'] ?></td>
                <td>
                    <div style="display:flex;align-items:center;gap:8px">
                        <div style="flex:1;background:var(--gray-light);border-radius:99px;height:8px">
                            <div style="width:<?= $stats['total_pets'] > 0 ? round($sp['count']/$stats['total_pets']*100) : 0 ?>%;background:var(--teal);height:8px;border-radius:99px"></div>
                        </div>
                        <?= $stats['total_pets'] > 0 ? round($sp['count']/$stats['total_pets']*100) : 0 ?>%
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Content Management -->
<div class="card mt-3">
    <div class="card-title"><i class="fas fa-edit"></i> Site Content Management</div>
    <div class="grid-2" style="gap:20px">
        <div>
            <label class="form-label">About Text</label>
            <textarea id="aboutText" class="form-control" rows="5"><?= htmlspecialchars($aboutContent['content_value'] ?? '') ?></textarea>
            <button onclick="saveContent('about_text', document.getElementById('aboutText').value)" class="btn btn-primary btn-sm mt-1">Save About</button>
        </div>
        <div>
            <label class="form-label">Terms &amp; Conditions</label>
            <textarea id="termsText" class="form-control" rows="5"><?= htmlspecialchars($termsContent['content_value'] ?? '') ?></textarea>
            <button onclick="saveContent('terms_text', document.getElementById('termsText').value)" class="btn btn-primary btn-sm mt-1">Save Terms</button>
        </div>
    </div>
</div>

<script>
var API_URL = <?= json_encode(APP_URL) ?>;
// Registration Chart
let regLabels = <?= json_encode(array_column($monthlyRegs,'month')) ?>;
let regData   = <?= json_encode(array_map('intval', array_column($monthlyRegs,'count'))) ?>;

function prepareCanvas(canvas, height) {
    const width = Math.max(canvas.clientWidth, 1);
    const ratio = Math.min(window.devicePixelRatio || 1, 2);
    canvas.width = Math.round(width * ratio);
    canvas.height = Math.round(height * ratio);
    canvas.style.width = width + 'px';
    canvas.style.height = height + 'px';
    const context = canvas.getContext('2d');
    context.setTransform(ratio, 0, 0, ratio, 0, 0);
    return { context, width, height };
}

function drawRegistrationChart() {
    const canvas = document.getElementById('regChart');
    const empty = document.getElementById('regChartEmpty');
    const hasData = regData.some(value => value > 0);
    canvas.style.display = hasData ? 'block' : 'none';
    empty.style.display = hasData ? 'none' : 'block';
    if (!hasData) return;

    const { context: ctx, width, height } = prepareCanvas(canvas, 200);
    const pad = { top: 16, right: 12, bottom: 34, left: 38 };
    const plotWidth = width - pad.left - pad.right;
    const plotHeight = height - pad.top - pad.bottom;
    const maxValue = Math.max(...regData, 1);
    const tickMax = Math.max(1, Math.ceil(maxValue / 5) * 5);

    ctx.clearRect(0, 0, width, height);
    ctx.font = '12px Arial';
    ctx.textBaseline = 'middle';
    ctx.strokeStyle = '#e5e7eb';
    ctx.fillStyle = '#64748b';
    ctx.lineWidth = 1;
    for (let i = 0; i <= 5; i++) {
        const y = pad.top + plotHeight - (plotHeight * i / 5);
        ctx.beginPath();
        ctx.moveTo(pad.left, y);
        ctx.lineTo(width - pad.right, y);
        ctx.stroke();
        ctx.textAlign = 'right';
        ctx.fillText(String(Math.round(tickMax * i / 5)), pad.left - 8, y);
    }

    const slot = plotWidth / regLabels.length;
    const barWidth = Math.max(4, Math.min(36, slot * .68));
    const labelStep = Math.max(1, Math.ceil(regLabels.length / 8));
    regData.forEach((value, index) => {
        const barHeight = plotHeight * value / tickMax;
        const x = pad.left + slot * index + (slot - barWidth) / 2;
        const y = pad.top + plotHeight - barHeight;
        ctx.fillStyle = '#0d9488';
        ctx.fillRect(x, y, barWidth, barHeight);
        if (index % labelStep === 0 || index === regLabels.length - 1) {
            ctx.fillStyle = '#64748b';
            ctx.textAlign = 'center';
            ctx.fillText(regLabels[index], pad.left + slot * index + slot / 2, height - 15);
        }
    });
}

async function loadRegistrationChart(range) {
    const select = document.getElementById('registrationRange');
    document.getElementById('reportsExportPdf').href =
        API_URL + '/pages/admin/export-reports-pdf.php?registration_range=' + encodeURIComponent(range);
    select.disabled = true;
    const res = await apiRequest(API_URL + '/api/admin.php', 'POST', new URLSearchParams({
        action: 'registration_chart',
        registration_range: range
    }));
    if (res.success) {
        const rows = res.data.monthlyRegs || [];
        regLabels = rows.map(row => row.month);
        regData = rows.map(row => Number(row.count));
        drawRegistrationChart();
    } else {
        showToast(res.message || 'Unable to load registrations.', 'error');
    }
    select.disabled = false;
}
window.loadRegistrationChart = loadRegistrationChart;

// Species chart
const speciesLabels = <?= json_encode(array_column($topSpecies,'species')) ?>;
const speciesData   = <?= json_encode(array_map('intval', array_column($topSpecies,'count'))) ?>;
const colors = ['#0d9488','#0891b2','#059669','#d97706','#dc2626','#7c3aed','#be185d'];

function drawSpeciesChart() {
    const canvas = document.getElementById('speciesChart');
    const empty = document.getElementById('speciesChartEmpty');
    const total = speciesData.reduce((sum, value) => sum + value, 0);
    canvas.style.display = total > 0 ? 'block' : 'none';
    empty.style.display = total > 0 ? 'none' : 'block';
    if (!total) return;

    const { context: ctx, width, height } = prepareCanvas(canvas, 200);
    ctx.clearRect(0, 0, width, height);
    const centerX = width / 2;
    const centerY = 78;
    const radius = 58;
    let start = -Math.PI / 2;
    speciesData.forEach((value, index) => {
        const angle = value / total * Math.PI * 2;
        ctx.beginPath();
        ctx.moveTo(centerX, centerY);
        ctx.arc(centerX, centerY, radius, start, start + angle);
        ctx.closePath();
        ctx.fillStyle = colors[index % colors.length];
        ctx.fill();
        start += angle;
    });
    ctx.beginPath();
    ctx.arc(centerX, centerY, radius * .55, 0, Math.PI * 2);
    ctx.fillStyle = '#fff';
    ctx.fill();

    ctx.font = '12px Arial';
    ctx.textBaseline = 'middle';
    speciesLabels.forEach((label, index) => {
        const x = 18 + (index % 2) * (width / 2);
        const y = 150 + Math.floor(index / 2) * 18;
        ctx.fillStyle = colors[index % colors.length];
        ctx.fillRect(x, y - 5, 10, 10);
        ctx.fillStyle = '#64748b';
        ctx.textAlign = 'left';
        ctx.fillText(label + ' (' + speciesData[index] + ')', x + 15, y);
    });
}

drawRegistrationChart();
drawSpeciesChart();
let reportsResizeTimer;
window.addEventListener('resize', () => {
    clearTimeout(reportsResizeTimer);
    reportsResizeTimer = setTimeout(() => {
        drawRegistrationChart();
        drawSpeciesChart();
    }, 100);
});

async function saveContent(key, value) {
    const res = await apiRequest(API_URL + '/api/admin.php','POST',new URLSearchParams({action:'update_content',key:key,value:value}));
    showToast(res.success ? 'Content saved!' : res.message, res.success?'success':'error');
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
