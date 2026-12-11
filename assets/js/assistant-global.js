(function () {
    'use strict';

    var root = document.getElementById('pawAssistant');
    var launcher = document.getElementById('paLauncher');
    var win = document.getElementById('paWindow');
    var msgs = document.getElementById('paMessages');
    var quick = document.getElementById('paQuick');
    var form = document.getElementById('paForm');
    var input = document.getElementById('paInput');
    var closeBtn = document.getElementById('paClose');
    var sendBtn = document.getElementById('paSendBtn');
    if (!root || !launcher || !win || !msgs || !quick || !form || !input || !closeBtn || !sendBtn) return;

    var endpoint = window.PAWBOT_ENDPOINT || (window.PAW_APP_URL ? window.PAW_APP_URL + '/api/pawbot.php' : '/api/pawbot.php');
    var greeted = false;
    var busy = false;
    var justDragged = false;

    function addMessage(text, who) {
        var div = document.createElement('div');
        div.className = 'pa-msg ' + who;
        div.textContent = text;
        msgs.appendChild(div);
        msgs.scrollTop = msgs.scrollHeight;
        return div;
    }

    function setBusy(value) {
        busy = value;
        input.disabled = value;
        sendBtn.disabled = value;
        quick.querySelectorAll('button').forEach(function (button) { button.disabled = value; });
    }

    function localAnswer(text) {
        var q = String(text || '').toLowerCase();
        if (/adopt|application/.test(q)) return 'Browse a pet, open its profile, and submit an adoption application. Track the result in My Applications.';
        if (/favorite|save|heart/.test(q)) return 'Use the heart button on a pet listing to save it. Open Favorites to review saved pets.';
        if (/message|chat|contact/.test(q)) return 'Open Messages from the sidebar to chat with the shelter or clinic.';
        if (/password|reset|forgot/.test(q)) return 'Use Forgot Password on the login page to receive a reset OTP.';
        if (/register|account|sign up/.test(q)) return 'Choose Create Account on the login page, review the privacy notice, then complete the registration form.';
        if (/admin/.test(q)) return 'Admin accounts manage users, shelters, pets, reports, and audit logs.';
        if (/shelter|veterinary|clinic/.test(q)) return 'Shelter and veterinary accounts manage listings and adoption applications.';
        if (/browse|pet|dog|cat/.test(q)) return 'Open Browse Pets to search available dogs, cats, and other pets.';
        return 'I can help with adoption, applications, favorites, messages, registration, password reset, and navigating PawAdopt.';
    }

    async function ask(message) {
        var typing = addMessage('PawBot is thinking…', 'bot typing');
        setBusy(true);
        try {
            var body = new URLSearchParams();
            body.set('action', 'pawbot_chat');
            body.set('message', message);
            var response = await fetch(endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest' },
                body: body.toString()
            });
            var data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.error || 'PawBot is unavailable.');
            typing.remove();
            addMessage(data.reply, 'bot');
        } catch (error) {
            typing.remove();
            addMessage(localAnswer(message), 'bot');
        } finally {
            setBusy(false);
            input.focus();
        }
    }

    function openBot() {
        win.classList.add('open');
        var dot = launcher.querySelector('.pa-notif-dot');
        if (dot) dot.style.display = 'none';
        if (!greeted) {
            greeted = true;
            addMessage('Hi! I’m PawBot 🐾 Ask me about adoption, applications, favorites, messages, or PawAdopt navigation.', 'bot');
        }
        syncWindow();
        input.focus();
    }

    function closeBot() {
        win.classList.remove('open');
    }

    function toggleBot(event) {
        if (event) event.preventDefault();
        if (justDragged) return;
        win.classList.contains('open') ? closeBot() : openBot();
    }

    function syncWindow() {
        if (!win.classList.contains('open')) return;
        var rect = launcher.getBoundingClientRect();
        var width = Math.min(360, window.innerWidth - 24);
        var height = Math.min(520, Math.max(320, window.innerHeight - 24));
        win.style.width = width + 'px';
        win.style.height = height + 'px';
        win.style.position = 'fixed';
        win.style.bottom = 'auto';
        win.style.top = Math.max(12, Math.min(rect.top - height - 10, window.innerHeight - height - 12)) + 'px';
        win.style.left = (rect.left + rect.width / 2 < window.innerWidth / 2
            ? Math.max(12, rect.left)
            : Math.max(12, rect.right - width)) + 'px';
        win.style.right = 'auto';
    }

    launcher.addEventListener('click', toggleBot);
    closeBtn.addEventListener('click', function (event) { event.preventDefault(); closeBot(); });
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        var text = input.value.trim();
        if (!text || busy) return;
        addMessage(text, 'user');
        input.value = '';
        ask(text);
    });

    ['How do I adopt?', 'Track application', 'Favorite a pet', 'Send a message'].forEach(function (label) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'pa-chip';
        button.textContent = label;
        button.addEventListener('click', function () {
            if (busy) return;
            addMessage(label, 'user');
            ask(label);
        });
        quick.appendChild(button);
    });

    function clampPosition(x, y) {
        var rect = launcher.getBoundingClientRect();
        var width = rect.width || 72;
        var height = rect.height || 72;
        x = Math.min(Math.max(4, x), Math.max(4, window.innerWidth - width - 4));
        y = Math.min(Math.max(4, y), Math.max(4, window.innerHeight - height - 4));
        launcher.style.position = 'fixed';
        launcher.style.left = x + 'px';
        launcher.style.top = y + 'px';
        launcher.style.right = 'auto';
        launcher.style.bottom = 'auto';
        try { localStorage.setItem('paBotX', String(x)); localStorage.setItem('paBotY', String(y)); } catch (e) {}
        if (win.classList.contains('open')) syncWindow();
    }

    function restorePosition() {
        try {
            var x = localStorage.getItem('paBotX');
            var y = localStorage.getItem('paBotY');
            if (x !== null && y !== null) clampPosition(parseFloat(x), parseFloat(y));
        } catch (e) {}
    }

    restorePosition();

    var dragging = false;
    var moved = false;
    var startX = 0;
    var startY = 0;
    var originX = 0;
    var originY = 0;

    launcher.addEventListener('pointerdown', function (event) {
        if (event.pointerType === 'mouse' && event.button !== 0) return;
        if (win.classList.contains('open')) return;
        dragging = true;
        moved = false;
        startX = event.clientX;
        startY = event.clientY;
        var rect = launcher.getBoundingClientRect();
        originX = rect.left;
        originY = rect.top;
        launcher.setPointerCapture && launcher.setPointerCapture(event.pointerId);
        launcher.style.touchAction = 'none';
        document.body.classList.add('pa-bot-dragging');
        event.preventDefault();
    });

    launcher.addEventListener('pointermove', function (event) {
        if (!dragging) return;
        var dx = event.clientX - startX;
        var dy = event.clientY - startY;
        if (Math.abs(dx) > 5 || Math.abs(dy) > 5) moved = true;
        if (moved) {
            launcher.classList.add('pa-dragging');
            clampPosition(originX + dx, originY + dy);
        }
        event.preventDefault();
    });

    launcher.addEventListener('pointerup', function (event) {
        if (!dragging) return;
        dragging = false;
        document.body.classList.remove('pa-bot-dragging');
        launcher.classList.remove('pa-dragging');
        if (moved) {
            justDragged = true;
            var rect = launcher.getBoundingClientRect();
            var snap = rect.left + rect.width / 2 < window.innerWidth / 2
                ? 4
                : window.innerWidth - rect.width - 4;
            clampPosition(snap, rect.top);
            setTimeout(function () { justDragged = false; }, 220);
        }
        event.preventDefault();
    });

    window.addEventListener('resize', function () {
        var rect = launcher.getBoundingClientRect();
        clampPosition(rect.left, rect.top);
    });
})();
