// Geo-Lo PWA glue: registers the service worker and turns the "Download app"
// menu item into a real install action.
(function () {
    const supported = ('serviceWorker' in navigator)
        && (location.protocol === 'http:' || location.protocol === 'https:');

    function installerItems() {
        return document.querySelectorAll('[data-install-app]');
    }

    function hideInstallers() {
        installerItems().forEach(function (el) { el.style.display = 'none'; });
    }

    // No service worker (or an insecure context): nothing can be installed, so
    // don't offer the menu item.
    if (!supported) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', hideInstallers);
        } else {
            hideInstallers();
        }
        return;
    }

    // Reload once when a new service worker takes over so the page runs fresh code.
    let reloading = false;
    navigator.serviceWorker.addEventListener('controllerchange', function () {
        if (reloading) return;
        reloading = true;
        location.reload();
    });

    window.addEventListener('load', function () {
        navigator.serviceWorker.register('sw.js').catch(function () { /* offline or unsupported */ });
    });

    const isStandalone = function () {
        return (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
            || window.navigator.standalone === true;
    };

    const isIOS = function () {
        return /iphone|ipad|ipod/i.test(navigator.userAgent)
            || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    };

    // Chrome, Edge and Android remember the install prompt until we ask for it.
    let deferredPrompt = null;
    window.addEventListener('beforeinstallprompt', function (event) {
        event.preventDefault();
        deferredPrompt = event;
    });

    window.addEventListener('appinstalled', function () {
        deferredPrompt = null;
        hideInstallers();
    });

    async function onInstall(event) {
        if (event) event.preventDefault();
        if (deferredPrompt) {
            deferredPrompt.prompt();
            try { await deferredPrompt.userChoice; } catch (e) { /* dismissed */ }
            deferredPrompt = null;
            return;
        }
        // No native prompt was offered — explain the correct manual path.
        if (window.isSecureContext === false) {
            showHelp('Install needs a secure connection',
                'Browsers only install an app over https:// (or on localhost). This page is on a plain http:// address, so install is switched off.\n\nOpen the app using its https:// address and tap "Download app" again.');
            return;
        }
        if (isIOS()) {
            showHelp('Add Geo-Lo to your Home Screen',
                'iOS does not let a website install itself. In Safari:\n\n1. Tap the Share button (the square with an arrow).\n2. Choose "Add to Home Screen".');
            return;
        }
        showHelp('Install Geo-Lo',
            'Open your browser menu and choose "Install app" or "Add to Home screen".');
    }

    function showHelp(title, message) {
        if (document.getElementById('geoInstallHelp')) return;
        const overlay = document.createElement('div');
        overlay.id = 'geoInstallHelp';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.style.cssText = 'position:fixed;inset:0;z-index:10000;display:flex;align-items:center;justify-content:center;padding:20px;background:rgba(2,12,8,.6);-webkit-backdrop-filter:blur(4px);backdrop-filter:blur(4px)';
        const box = document.createElement('div');
        box.style.cssText = 'max-width:360px;width:100%;background:#0f231a;color:#e6f2ec;border:1px solid rgba(147,179,165,.25);border-radius:18px;padding:24px;font-family:Poppins,system-ui,-apple-system,sans-serif;box-shadow:0 24px 60px rgba(0,0,0,.5)';
        const heading = document.createElement('h3');
        heading.textContent = title;
        heading.style.cssText = 'margin:0 0 10px;font-size:17px';
        const body = document.createElement('p');
        body.textContent = message;
        body.style.cssText = 'margin:0 0 18px;font-size:14px;line-height:1.6;color:#93b3a5;white-space:pre-line';
        const ok = document.createElement('button');
        ok.type = 'button';
        ok.textContent = 'Got it';
        ok.style.cssText = 'width:100%;padding:12px;border:none;border-radius:12px;background:#10b981;color:#fff;font:600 15px Poppins,system-ui,-apple-system,sans-serif;cursor:pointer';
        const close = function () { overlay.remove(); };
        ok.addEventListener('click', close);
        overlay.addEventListener('click', function (e) { if (e.target === overlay) close(); });
        box.appendChild(heading);
        box.appendChild(body);
        box.appendChild(ok);
        overlay.appendChild(box);
        document.body.appendChild(overlay);
    }

    function setup() {
        installerItems().forEach(function (el) {
            el.addEventListener('click', onInstall);
            // Already running as an installed app — nothing to download.
            if (isStandalone()) el.style.display = 'none';
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', setup);
    } else {
        setup();
    }
})();
