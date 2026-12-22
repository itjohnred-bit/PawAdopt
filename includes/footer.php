</main><footer class="app-footer">
    <div class="footer-inner">
        <div class="footer-brand">
            <span class="brand-icon">🐾</span>
            <strong>PawAdopt</strong>
        </div>
        <p class="footer-tagline">Finding forever homes, one paw at a time. 🐶🐱🐰</p>
        <div class="footer-links">
            <a href="<?= APP_URL ?>/index.php?page=about">About</a>
            <a href="<?= APP_URL ?>/index.php?page=terms">Terms &amp; Conditions</a>
        </div>
        <p class="footer-copy">&copy; <?= date('Y') ?> PawAdopt. All rights reserved.</p>
    </div>
    <div class="footer-decor">
        <div class="pixel-bone-footer">🦴</div>
        <div class="pixel-fish-footer">🐟</div>
    </div>
</footer>

<div class="modal fade" id="applicationDetailModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-md">
        <div class="modal-content" style="border-radius: 15px; border: none; overflow: hidden; box-shadow: 0 10px 30px rgba(0,0,0,0.1);">
            <div class="modal-header" style="background-color: #f8fbf9;">
                <h5 class="modal-title" style="color: #2d5a4c; font-weight: 600;">Application Summary</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3">
                    <div class="col-6">
                        <label class="text-muted small fw-bold">ADOPTER</label>
                        <p id="modal_adopter_name" class="fw-bold mb-0">-</p>
                    </div>
                    <div class="col-6">
                        <label class="text-muted small fw-bold">PET</label>
                        <p id="modal_pet_name" class="fw-bold text-primary mb-0">-</p>
                    </div>
                    <hr class="my-2 opacity-25">
                    <div class="col-12">
                        <label class="text-muted small fw-bold mb-2">MESSAGE</label>
                        <div id="modal_message" class="p-3 bg-light rounded" style="min-height: 80px; white-space: pre-wrap; font-style: italic;">-</div>
                    </div>
                    <div class="col-12">
                        <label class="text-muted small fw-bold">STATUS</label><br>
                        <span id="modal_status" class="badge bg-info text-dark">PENDING</span>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script>window.PAW_APP_URL = <?= json_encode(APP_URL) ?>;</script>

<style>
#pawAssistant{position:fixed!important;right:24px;bottom:24px;z-index:20000!important;font-family:'Nunito',sans-serif;isolation:isolate}
#pawAssistant *{box-sizing:border-box}
#paLauncher{width:72px;height:72px;border-radius:22px;border:4px solid #0f766e;background:#fff;cursor:pointer;padding:6px;position:fixed;right:24px;bottom:24px;box-shadow:0 12px 28px rgba(13,148,136,.35);touch-action:none}
#paLauncher img{width:100%!important;height:100%!important;object-fit:contain}
#paLauncher.pa-dragging{cursor:grabbing;transform:scale(1.04)}
.pa-notif-dot{position:absolute;top:-4px;right:-4px;width:16px;height:16px;background:#e11d48;border-radius:50%;border:2px solid #fff}
#paWindow{display:none;flex-direction:column;position:fixed;width:360px;height:520px;max-width:calc(100vw - 24px);background:#fff;border-radius:20px;overflow:hidden;box-shadow:0 16px 48px rgba(0,0,0,.24);border:2px solid #99f6e4}
#paWindow.open{display:flex}
.pa-header{display:flex;align-items:center;gap:10px;min-height:68px;padding:12px 14px;background:linear-gradient(135deg,#0d9488,#0f766e);color:#fff}
.pa-header img{width:42px;height:42px;border-radius:12px;background:#fff;padding:4px}
.pa-header-text{flex:1;display:flex;flex-direction:column;line-height:1.25}.pa-status{font-size:.72rem}.pa-badge{font-size:.66rem;font-weight:800;text-transform:uppercase;color:#ccfbf1}
#paClose{width:32px;height:32px;border:none;border-radius:50%;background:rgba(255,255,255,.15);color:#fff;cursor:pointer}
.pa-messages{flex:1;overflow-y:auto;overscroll-behavior:contain;padding:14px;display:flex;flex-direction:column;gap:10px;background:#f0fdfa}
.pa-msg{max-width:84%;padding:10px 14px;border-radius:16px;font-size:.87rem;line-height:1.5;white-space:pre-line}.pa-msg.bot{background:#fff;color:#1f2937;border:1px solid #ccfbf1;border-bottom-left-radius:4px;align-self:flex-start}.pa-msg.user{background:#0d9488;color:#fff;border-bottom-right-radius:4px;align-self:flex-end}.pa-msg.typing{font-style:italic;color:#0f766e}
.pa-quick{display:flex;flex-wrap:wrap;gap:6px;padding:8px 12px;background:#f0fdfa;border-top:1px solid #ccfbf1}.pa-chip{font-size:.72rem;font-weight:800;color:#0f766e;background:#fff;border:1.5px solid #5eead4;border-radius:99px;padding:6px 10px;cursor:pointer}.pa-chip:disabled{opacity:.55}
.pa-input-row{display:flex;gap:8px;padding:10px 12px;border-top:1px solid #e5e7eb;background:#fff}.pa-input-row input{flex:1;min-width:0;border:2px solid #ccfbf1;border-radius:99px;padding:9px 14px;font-size:.88rem;outline:none}.pa-input-row button{width:42px;height:42px;border:none;border-radius:50%;background:#0d9488;color:#fff;cursor:pointer}.pa-input-row button:disabled{opacity:.55}
@media (max-width:480px){#pawAssistant{right:12px;bottom:12px}#paLauncher{width:62px;height:62px;right:12px;bottom:12px;border-radius:18px}.pa-quick{max-height:78px;overflow-y:auto}}
body.pa-restyle{
    height:auto!important;min-height:100vh;overflow-x:hidden!important;overflow-y:auto!important;
}
body.pa-restyle .main-content,
body.pa-restyle.sidebar-closed .main-content,
body.pa-restyle .page-wrap,
body.pa-restyle .content-area{
    height:auto!important;max-height:none!important;overflow-x:hidden!important;overflow-y:visible!important;
}
body.pa-restyle .admin-wrapper{min-height:calc(100vh - 70px);}
body.pa-restyle .sidebar{height:100dvh!important;overflow-y:auto!important;overscroll-behavior:contain;}
body.pa-restyle .sidebar-nav{min-height:0;overflow-y:auto;}
body.pa-restyle .top-header,body.pa-restyle .app-footer{
    width:100%!important;left:0!important;right:0!important;
}
body.pa-restyle .app-footer{position:relative;margin:0!important;clear:both;box-sizing:border-box;}
body.pa-restyle .tabs{width:100%;overflow-x:auto;flex-wrap:nowrap;-webkit-overflow-scrolling:touch;}
body.pa-restyle .tab-btn{flex:0 0 auto;}
body.pa-restyle .modal,body.pa-restyle .dash-modal,body.pa-restyle .resolve-modal,body.pa-restyle .vd-modal{
    max-height:100dvh;overflow:hidden;
}
body.pa-restyle .modal-dialog,body.pa-restyle .dash-modal-card,body.pa-restyle .resolve-card,body.pa-restyle .vd-modal__panel{
    margin:12px auto!important;
}
body.pa-restyle .modal-content{max-height:calc(100dvh - 24px);overflow:hidden;}
body.pa-restyle .modal-body{overflow-y:auto;overscroll-behavior:contain;}
@media(max-width:640px){
    body.pa-restyle .modal-dialog,body.pa-restyle .dash-modal-card,body.pa-restyle .resolve-card,body.pa-restyle .vd-modal__panel{
        width:calc(100% - 24px)!important;max-width:calc(100% - 24px)!important;margin:12px auto!important;
    }
}
</style>

<div id="pawAssistant" role="complementary" aria-label="PawBot assistant">
    <button id="paLauncher" type="button" aria-label="Open Paw-Adopt Assistant">
        <img src="<?= APP_URL ?>/assets/images/assistant.webp" alt="PawBot">
        <span class="pa-notif-dot"></span>
    </button>
    <div id="paWindow" aria-live="polite">
        <div class="pa-header">
            <img src="<?= APP_URL ?>/assets/images/assistant.webp" alt="PawBot">
            <div class="pa-header-text"><strong>PawBot</strong><span class="pa-status">🟢 Online</span><span class="pa-badge">PawAdopt assistant</span></div>
            <button id="paClose" type="button" aria-label="Close PawBot">✕</button>
        </div>
        <div class="pa-messages" id="paMessages"></div>
        <div class="pa-quick" id="paQuick"></div>
        <form class="pa-input-row" id="paForm" autocomplete="off">
            <input type="text" id="paInput" maxlength="240" placeholder="Ask PawBot..." aria-label="Message PawBot">
            <button type="submit" id="paSendBtn" aria-label="Send"><i class="fas fa-paper-plane"></i></button>
        </form>
    </div>
</div>
<script src="<?= APP_URL ?>/assets/js/assistant-global.js?v=2"></script>

<script src="<?= APP_URL ?>/assets/js/app.js?v=<?= time() ?>"></script>
<script src="<?= APP_URL ?>/assets/js/dark-mode.js"></script>
<style>
.sidebar,
.side-nav,
aside.sidebar {
    position: relative;
    transition: transform .28s ease, opacity .28s ease;
}
.sidebar.collapsed,
.side-nav.collapsed,
aside.sidebar.collapsed {
    transform: translateX(-100%);
    opacity: 0;
    pointer-events: none;
}

#sbCloseBtn {
    position: absolute;
    top: 12px;
    right: 12px;
    width: 32px;
    height: 32px;
    border-radius: 50%;
    border: none;
    background: rgba(13, 148, 136, .12);
    color: #0f766e;
    cursor: pointer;
    font-size: 14px;
    font-weight: 800;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: all .2s ease;
    z-index: 5;
}
#sbCloseBtn:hover {
    background: #e11d48;
    color: #fff;
    transform: rotate(90deg);
}

#sbOpenBtn {
    position: fixed;
    top: 50%;
    left: 0;
    transform: translateY(-50%);
    width: 36px;
    height: 72px;
    border: none;
    border-radius: 0 14px 14px 0;
    background: linear-gradient(135deg, #0d9488, #0f766e);
    color: #fff;
    cursor: pointer;
    font-size: 18px;
    font-weight: 900;
    box-shadow: 4px 4px 14px rgba(13, 148, 136, .35);
    z-index: 9998;
    display: none;
    align-items: center;
    justify-content: center;
    transition: width .15s ease;
}
#sbOpenBtn:hover { width: 44px; }
#sbOpenBtn.show { display: flex; }

.main-content,
.page-wrap,
main,
.content-area {
    transition: margin-left .28s ease;
}
body.sidebar-closed .main-content,
body.sidebar-closed .page-wrap,
body.sidebar-closed main,
body.sidebar-closed .content-area {
    margin-left: 0 !important;
}

.sidebar::before,
.side-nav::before,
aside.sidebar::before {
    content: "";
    display: none;
}
</style>

<button id="sbOpenBtn" type="button" aria-label="Open menu" title="Open menu"><i class="fas fa-bars"></i></button>

<script>
(function () {
    'use strict';

    var sidebar =
        document.querySelector('.sidebar') ||
        document.querySelector('.side-nav') ||
        document.querySelector('aside.sidebar');
    if (!sidebar) { return; }
    if (document.getElementById('sbCloseBtn')) { return; }

    var closeBtn = document.createElement('button');
    closeBtn.id = 'sbCloseBtn';
    closeBtn.type = 'button';
    closeBtn.setAttribute('aria-label', 'Close menu');
    closeBtn.setAttribute('title', 'Close menu (Esc)');
    closeBtn.innerHTML = '\u2715';
    sidebar.appendChild(closeBtn);

    var openBtn = document.getElementById('sbOpenBtn');
    var KEY = 'pawadopt_sidebar_closed_<?= (int) ($currentUser['user_id'] ?? 0) ?>';
    var drawerQuery = window.matchMedia('(max-width: 1024px)');
    var isDrawer = document.body.classList.contains('pa-restyle') ||
                   drawerQuery.matches;


    function applyState(closed) {
        sidebar.classList.toggle('collapsed', closed);
        document.body.classList.toggle('sidebar-closed', closed);
        /* Styled dashboards use drawer state at every screen size. */
        sidebar.classList.toggle('pa-drawer-open', !closed && isDrawer);
        document.body.classList.toggle('pa-drawer-open', !closed && isDrawer);
        if (openBtn) { openBtn.classList.toggle('show', closed); }
    }

    var stored = null;
    try { stored = localStorage.getItem(KEY); } catch (e) {}
    applyState(stored === null ? isDrawer : stored === '1');

    var onDrawerBreakpointChange = function () {
        isDrawer = document.body.classList.contains('pa-restyle') || drawerQuery.matches;
        applyState(sidebar.classList.contains('collapsed'));
    };
    if (drawerQuery.addEventListener) {
        drawerQuery.addEventListener('change', onDrawerBreakpointChange);
    } else if (drawerQuery.addListener) {
        drawerQuery.addListener(onDrawerBreakpointChange);
    }

    function setClosed(closed) {
        applyState(closed);
        try { localStorage.setItem(KEY, closed ? '1' : '0'); } catch (e) {}
    }

    closeBtn.addEventListener('click', function (e) { e.preventDefault(); setClosed(true); });
    if (openBtn) { openBtn.addEventListener('click', function (e) { e.preventDefault(); setClosed(false); }); }

    document.addEventListener('click', function (e) {
        if (!sidebar.classList.contains('pa-drawer-open')) { return; }
        if (sidebar.contains(e.target) || (openBtn && openBtn.contains(e.target))) { return; }
        setClosed(true);
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && sidebar.classList.contains('pa-drawer-open')) { setClosed(true); }
    });
})();
</script>
</body>
</html>
