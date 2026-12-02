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
        if (isIOS()) {
            alert('Install Geo-Lo\n\n1. Tap the Share button in Safari.\n2. Choose "Add to Home Screen".');
            return;
        }
        alert('Install Geo-Lo\n\nOpen your browser menu and choose "Install app" (or "Add to Home screen").');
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
