<?php
require_once __DIR__ . '/../../includes/functions.php';
requireRole('ADOPTER');
$pageTitle = 'My Applications';
$user = getCurrentUser();$db   = Database::getInstance();

$apps =$db->fetchAll(
    "SELECT aa.*, p.name as pet_name, p.species, p.breed, sp.shelter_name, sp.city as shelter_city,
     sp.phone AS vet_phone, sp.shelter_id AS vet_user_id,
     (SELECT pp.photo_url FROM pet_photos pp WHERE pp.pet_id = p.pet_id ORDER BY pp.is_primary DESC, pp.photo_id ASC LIMIT 1) as pet_photo
     FROM adoption_applications aa
     JOIN pets p ON aa.pet_id = p.pet_id
     JOIN shelter_profiles sp ON aa.shelter_id = sp.shelter_id
     WHERE aa.adopter_id = ?
     ORDER BY aa.submitted_at DESC",
    [$user['user_id']]
);

include __DIR__ . '/../../includes/header.php';
?>
<div class="pa-page pa-page-adopter-applications">


<div class="page-header">
    <h1 class="page-title"><span class="icon">📋</span> My Applications</h1>
    <a href="<?= APP_URL ?>/pages/adopter/browse.php" class="btn btn-primary">
        <i class="fas fa-search"></i> Browse More Pets
    </a>
</div>

<?php if (empty($apps)): ?>
<div class="empty-state">
    <div class="empty-icon">📋</div>
    <h3>No applications yet!</h3>
    <p>Browse our adorable pets and submit your first adoption application.</p>
    <a href="<?= APP_URL ?>/pages/adopter/browse.php" class="btn btn-primary">Find a Pet 🐾</a>
</div>
<?php else: ?>

<!-- Status filter tabs -->
<div class="tabs mb-3">
    <button class="tab-btn active" data-tab="tab-all">All (<?= count($apps) ?>)</button>
    <?php
    $statusCounts = array_count_values(array_column($apps, 'status'));
    foreach ($statusCounts as $s =>$c):
    ?>
    <button class="tab-btn" data-tab="tab-<?= strtolower(str_replace(' ','-',$s)) ?>"><?= $s ?> (<?= $c ?>)</button>
    <?php endforeach; ?>
</div>

<div class="tab-panel active" id="tab-all">
<div style="display:flex;flex-direction:column;gap:16px">
<?php foreach ($apps as $app):$photo = $app['pet_photo'] ? APP_URL.'/'.$app['pet_photo'] : APP_URL.'/assets/images/pet-placeholder.png';
?>
<div class="card" id="app-<?= $app['application_id'] ?>">
    <div style="display:flex;gap:16px;align-items:flex-start;flex-wrap:wrap">
        <img src="<?= $photo ?>" alt="<?= sanitize($app['pet_name']) ?>"
             style="width:90px;height:90px;border-radius:12px;object-fit:cover;flex-shrink:0"
             onerror="this.src='<?= APP_URL ?>/assets/images/pet-placeholder.png'">
        <div style="flex:1;min-width:200px">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:8px">
                <div>
                    <div style="font-size:1.1rem;font-weight:800"><?= sanitize($app['pet_name']) ?></div>
                    <div class="text-muted" style="font-size:.84rem"><?= sanitize($app['species']) ?><?= $app['breed'] ? ' · '.sanitize($app['breed']) : '' ?></div>
                    <div class="text-muted" style="font-size:.82rem;margin-top:2px"><i class="fas fa-building"></i> <?= sanitize($app['shelter_name']) ?><?= $app['shelter_city'] ? ', '.sanitize($app['shelter_city']) : '' ?></div>
                    <?php if (!empty($app['phone'])): ?>
                    <div class="text-muted" style="font-size:.82rem;margin-top:2px"><i class="fas fa-phone"></i> Contact Phone: <?= sanitize($app['phone']) ?></div>
                    <?php endif; ?>
                </div>
                <div style="display:flex;flex-direction:column;align-items:flex-end;gap:6px">
                    <?= statusBadge($app['status']) ?>
                    <span class="text-muted" style="font-size:.78rem">
                        Applied: <?= (date('Y', strtotime($app['submitted_at'])) > 9999) ? date('M j, Y') : date('M j, Y', strtotime($app['submitted_at'])) ?>
                    </span>
                </div>
            </div>

            <?php if ($app['message_to_shelter']): ?>
            <div style="margin-top:10px;background:var(--gray-bg);border-radius:10px;padding:10px;font-size:.85rem">
                <strong>Your message:</strong> <?= sanitize($app['message_to_shelter']) ?>
            </div>
            <?php endif; ?>

            <?php if ($app['decision_note'] && in_array($app['status'], ['Validated','Approved','Rejected'])): ?>
            <div style="margin-top:8px;background:<?= in_array($app['status'], ['Validated','Approved'], true)?'#ecfdf5':'#fef2f2' ?>;border-radius:10px;padding:10px;font-size:.85rem;color:<?= in_array($app['status'], ['Validated','Approved'], true)?'#065f46':'#991b1b' ?>">
                <strong>Shelter note:</strong> <?= sanitize($app['decision_note']) ?>
            </div>
            <?php endif; ?>

            <?php if (in_array($app['status'], ['Submitted','Under Review'])): ?>
            <div style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap">
                <a href="<?= APP_URL ?>/pages/adopter/pet-detail.php?id=<?= $app['pet_id'] ?>" class="btn btn-outline btn-sm">View Pet</a>
                <button onclick="cancelApp(<?= $app['application_id'] ?>)" class="btn btn-danger btn-sm">Cancel</button>
            </div>
            <?php else: ?>
            <div style="margin-top:10px">
                <a href="<?= APP_URL ?>/pages/adopter/pet-detail.php?id=<?= $app['pet_id'] ?>" class="btn btn-outline btn-sm">View Pet</a>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endforeach; ?>
</div>
</div>
<?php endif; ?>

<div id="appSuccess"></div>

<script>
const APP_URL = "<?= APP_URL ?>";

if (typeof window.confirmAction !== 'function') {
    window.confirmAction = function (message, onYes) {
        if (window.confirm(message)) {
            try { onYes && onYes(); } catch (e) { console.error(e); }
        }
    };
}

async function cancelApp(appId) {
    confirmAction('Are you sure you want to cancel this application?', async () => {
        try {
            const res = await apiRequest(
                APP_URL + '/api/applications.php', 'POST',
                new URLSearchParams({ action: 'cancel', application_id: appId })
            );
            if (res.success) {
                showToast('Application cancelled.');
                setTimeout(() => location.reload(), 800);
            } else {
                showToast(res.message || 'Could not cancel.', 'error');
            }
        } catch (e) {
            showToast('Network error.', 'error');
        }
    });
}

function handleApplicationSubmissionResponse(app) {
    const vetPhoneDigits = (app.vet_phone || '').replace(/[^0-9+]/g, '');
    document.getElementById('appSuccess').innerHTML = `
        <div class="vd-modal" style="position:static;padding:0;">
          <div class="vd-modal__panel" style="max-width:520px;">
            <header class="vd-modal__head">
              <h2>🎉 Application Submitted Successfully 🐾</h2>
            </header>
            <div class="vd-modal__body">
              <p style="margin:0;color:#374151;font-size:.95rem;line-height:1.5;">
                Your application has been sent to the veterinary/shelter team.
                They will contact you to confirm next steps.
              </p>
              <div class="vd-actions">
                <a class="vd-btn vd-btn--primary vd-btn--block"
                   href="${APP_URL}/pages/adopter/applications.php">
                  <span class="vd-btn__icon">📋</span> View Application
                </a>
                ${vetPhoneDigits ? `
                  <div class="vd-actions__row">
                    <a class="vd-btn vd-btn--secondary" href="tel:${vetPhoneDigits}">
                      <span class="vd-btn__icon">📞</span> Call Veterinary
                    </a>
                    <a class="vd-btn vd-btn--secondary"
                       href="${APP_URL}/pages/adopter/messages.php?to=${encodeURIComponent(app.vet_user_id || '')}">
                      <span class="vd-btn__icon">💬</span> Message Veterinary
                    </a>
                  </div>` : `
                  <p class="vd-section__p vd-section__p--muted" style="text-align:center;">
                    📞 Veterinary contact will appear here once they review your application.
                  </p>`}
              </div>
            </div>
          </div>
        </div>`;
}
</script>

</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>