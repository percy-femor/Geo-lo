// Geo-Lo PWA glue: registers the service worker and, where the browser allows
// it, surfaces a small "Install app" button so the console can be added to the
// home screen / desktop.
(function () {
    if (!('serviceWorker' in navigator)) return;
    if (location.protocol !== 'http:' && location.protocol !== 'https:') return;

    // Reload once when a new service worker takes over, so the page runs the
    // fresh code without the user having to hard-refresh.
    let reloading = false;
    navigator.serviceWorker.addEventListener('controllerchange', function () {
        if (reloading) return;
        reloading = true;
        location.reload();
    });

    window.addEventListener('load', function () {
        navigator.serviceWorker.register('sw.js').catch(function () { /* offline or unsupported */ });
    });

    let deferredPrompt = null;

    window.addEventListener('beforeinstallprompt', function (event) {
        event.preventDefault();
        deferredPrompt = event;
        showInstallButton();
    });

    window.addEventListener('appinstalled', function () {
        deferredPrompt = null;
        const button = document.getElementById('geoInstallBtn');
        if (button) button.remove();
    });

    function showInstallButton() {
        if (document.getElementById('geoInstallBtn')) return;
        const button = document.createElement('button');
        button.id = 'geoInstallBtn';
        button.type = 'button';
        button.textContent = 'Install app';
        button.className = 'geo-install-btn';
        button.addEventListener('click', async function () {
            if (!deferredPrompt) return;
            deferredPrompt.prompt();
            try { await deferredPrompt.userChoice; } catch (e) { /* ignored */ }
            deferredPrompt = null;
            button.remove();
        });
        injectStyle();
        document.body.appendChild(button);
    }

    function injectStyle() {
        if (document.getElementById('geo-install-style')) return;
        const style = document.createElement('style');
        style.id = 'geo-install-style';
        style.textContent = '.geo-install-btn{position:fixed;right:16px;bottom:16px;z-index:9999;padding:12px 18px;border:none;border-radius:999px;background:linear-gradient(135deg,#10b981,#059669);color:#fff;font:600 14px Poppins,system-ui,-apple-system,sans-serif;box-shadow:0 12px 30px rgba(5,150,105,.45);cursor:pointer}.geo-install-btn:active{transform:scale(.97)}';
        document.head.appendChild(style);
    }
})();
