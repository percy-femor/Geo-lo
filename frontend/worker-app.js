class WorkerApp {
    constructor() {
        this.baseUrl = GeoSession.apiRoot();
        this.currentLocation = null;
        this.workplaceLocations = [];
        this.isWithinGeofence = false;
        this.currentWorker = GeoSession.getUser() || null;
        this.hasActiveCheckIn = false;
        this.currentAccuracy = null;
        this.locationInitTimeout = null;
        this.watchId = null;
        // Debounce/hysteresis: a noisy fix should not flip the verdict every second.
        // We only trust "inside" after it holds for a moment, and only drop to "outside"
        // after it has stayed outside for longer, so iOS/Android stop flickering.
        this.geofenceCommitted = false;
        this.insideSince = null;
        this.outsideSince = null;
        this.lastGeofenceLabel = null;
        this.lastGeofenceDistance = null;
        this.faceStream = null;
        this.faceBusy = false;
        this.faceCheckToken = 0;
        this.pendingAction = null;
        this.summaryChart = null;
        this.idleTimer = null;
        this.lastActivity = Date.now();
        this.hiddenSince = null;
        this.init();
    }

    headers(json = true) {
        const h = GeoSession.headers();
        if (json) h['Content-Type'] = 'application/json';
        return h;
    }

    async init() {
        // A phone left unattended past the idle window must sign in again, even if its
        // stored token is still valid server-side.
        if (this.idleExpired()) { this.logout(); return; }
        const allowed = await GeoSession.assertWorker();
        if (!allowed) {
            window.location.replace('login.html');
            return;
        }
        this.currentWorker = GeoSession.getUser();
        document.body.classList.add('worker-ok');
        const nameEl = document.getElementById('workerNameLabel');
        if (nameEl && this.currentWorker) nameEl.textContent = this.currentWorker.name || this.currentWorker.email || '';
        document.getElementById('logoutBtn')?.addEventListener('click', () => this.logout());
        document.getElementById('refreshLocationBtn')?.addEventListener('click', () => this.refreshLocation());
        document.getElementById('captureFaceBtn')?.addEventListener('click', () => this.startFaceCheck());
        document.getElementById('cancelFaceBtn')?.addEventListener('click', () => this.closeFaceModal(true));
        this.startIdleTimer();
        // A phone put down for a while comes back with the camera paused and the face
        // engine's GPU context dropped. On return, resume the camera if the face modal is
        // open and re-warm the engine, so the next check-in is not the one that pays for
        // the recovery. Short app switches are ignored to avoid needless work.
        document.addEventListener('visibilitychange', () => {
            if (document.hidden) { this.hiddenSince = Date.now(); return; }
            const away = this.hiddenSince ? Date.now() - this.hiddenSince : 0;
            this.hiddenSince = null;
            if (away < 60000) return;
            const video = document.getElementById('faceVideo');
            if (video && video.srcObject) { try { video.play(); } catch (e) {} }
            if (window.GeoFace) (GeoFace.warmup ? GeoFace.warmup() : GeoFace.ready()).catch(() => {});
        });
        // The worker is now signed in, so ask for the camera straight away rather than
        // leaving it until the first Check In/Out. The permission prompt appears up front
        // and the stream is released in the same breath, so a punch later opens the camera
        // at once instead of stalling on a prompt.
        this.warmUpCamera();
        await this.loadLocations();
        this.startLocationTracking();
        this.loadTodayAttendance();
        setInterval(() => this.loadTodayAttendance(), 30000);
        const monthInput = document.getElementById('summaryMonth');
        if (monthInput) {
            monthInput.value = this.currentMonth();
            monthInput.max = this.currentMonth();
            monthInput.addEventListener('change', () => this.loadMonthSummary());
        }
        await this.loadMonthSummary();
    }

    currentMonth() {
        const now = new Date();
        return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
    }

    // The worker's month at a glance: fetch the day outcomes, then draw the doughnut,
    // its legend and the headline numbers. Any failure degrades to a short message
    // rather than breaking the check-in/out card above.
    async loadMonthSummary() {
        const input = document.getElementById('summaryMonth');
        const month = (input && input.value) || this.currentMonth();
        const legend = document.getElementById('summaryLegend');
        if (legend) legend.innerHTML = '<div class="legend-empty">Loading your month…</div>';
        try {
            const response = await fetch(`${this.baseUrl}/reports.php?type=summary&month=${encodeURIComponent(month)}`, { headers: this.headers(false), credentials: 'include' });
            if (response.status === 401) { GeoSession.clear(); window.location.href = 'login.html'; return; }
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || 'Could not load your month');
            this.renderMonthSummary(data);
        } catch (error) {
            if (legend) legend.innerHTML = '<div class="legend-empty">Could not load this month.</div>';
            const stats = document.getElementById('summaryStats');
            if (stats) stats.innerHTML = '';
        }
    }

    renderMonthSummary(data) {
        const segments = [
            { name: 'On time', value: Number(data.on_time) || 0, color: '#10b981' },
            { name: 'Late', value: Number(data.late) || 0, color: '#f59e0b' },
            { name: 'Absent', value: Number(data.absent) || 0, color: '#ef4444' }
        ];
        const total = segments.reduce((sum, s) => sum + s.value, 0);

        const canvas = document.getElementById('summaryChart');
        if (canvas && typeof Chart !== 'undefined') {
            // Chart.js keeps its own instance; destroy the previous one so switching
            // months replaces the chart instead of layering a new one on top.
            if (this.summaryChart) this.summaryChart.destroy();
            this.summaryChart = new Chart(canvas.getContext('2d'), {
                type: 'doughnut',
                data: {
                    labels: segments.map((s) => s.name),
                    datasets: [{
                        data: segments.map((s) => s.value),
                        backgroundColor: segments.map((s) => s.color),
                        borderWidth: 0,
                        hoverOffset: 4
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '62%',
                    plugins: {
                        legend: { display: false },
                        tooltip: { callbacks: { label: (ctx) => ` ${ctx.label}: ${ctx.parsed}` } }
                    }
                }
            });
        }

        const legend = document.getElementById('summaryLegend');
        if (legend) {
            if (!total) {
                legend.innerHTML = '<div class="legend-empty">No scheduled days or records yet this month.</div>';
            } else {
                legend.innerHTML = segments.map((s) => {
                    const pct = Math.round((s.value / total) * 100);
                    return `<div class="legend-row"><span class="legend-dot" style="background:${s.color}"></span><span class="legend-name">${s.name}</span><span class="legend-value">${s.value} · ${pct}%</span></div>`;
                }).join('');
            }
        }

        const statsEl = document.getElementById('summaryStats');
        if (statsEl) {
            const hours = ((Number(data.worked_minutes) || 0) / 60).toFixed(1);
            const items = [
                { label: 'Scheduled', value: Number(data.scheduled_days) || 0 },
                { label: 'Worked', value: Number(data.worked_days) || 0 },
                { label: 'Hours', value: hours },
                { label: 'Overtime', value: `${Math.round(Number(data.overtime_minutes) || 0)}m` },
                { label: 'Missed out', value: Number(data.missed_checkouts) || 0 }
            ];
            statsEl.innerHTML = items.map((item) => `<div class="stat"><span class="stat-value">${item.value}</span><span class="stat-label">${item.label}</span></div>`).join('');
        }
    }

    // ---- Idle auto-logout -------------------------------------------------
    // The worker app signs out after 30 minutes with no activity so a phone that is put
    // down can no longer check in or out. The timestamp is also kept in localStorage so a
    // tab reopened after the window has passed is signed out as soon as it loads.
    idleExpired() {
        try {
            const last = Number(localStorage.getItem('geo_worker_last_active') || 0);
            return last > 0 && (Date.now() - last) >= 30 * 60 * 1000;
        } catch (e) {
            return false;
        }
    }

    startIdleTimer() {
        const touch = () => {
            this.lastActivity = Date.now();
            try { localStorage.setItem('geo_worker_last_active', String(this.lastActivity)); } catch (e) {}
        };
        touch();
        ['mousemove', 'mousedown', 'keydown', 'touchstart', 'scroll', 'click'].forEach((evt) => {
            window.addEventListener(evt, touch, { passive: true });
        });
        const checkIdle = () => {
            if (Date.now() - this.lastActivity >= 30 * 60 * 1000) this.logout();
        };
        document.addEventListener('visibilitychange', () => { if (!document.hidden) checkIdle(); });
        this.idleTimer = setInterval(checkIdle, 30000);
    }

    logout() {
        if (this.idleTimer) { clearInterval(this.idleTimer); this.idleTimer = null; }
        // Clear local state and leave immediately; the server session is revoked in the background.
        const options = {
            method: 'POST',
            headers: this.headers(),
            credentials: 'include',
            keepalive: true,
            body: JSON.stringify({ action: 'logout' })
        };
        try { fetch(`${this.baseUrl}/auth.php`, options).catch(() => {}); } catch (e) {}
        GeoSession.clear();
        window.location.replace('login.html');
    }

    async loadLocations() {
        try {
            const response = await fetch(`${this.baseUrl}/locations.php`, { headers: this.headers(false), credentials: 'include' });
            if (response.status === 401) { GeoSession.clear(); window.location.href = 'login.html'; return; }
            const all = await response.json();
            this.workplaceLocations = (all || []).filter((l) => Number(l.is_active) === 1 || l.is_active === true);
            if (this.workplaceLocations.length === 0) {
                this.updateLocationStatus(false, 'No active work locations configured');
            }
        } catch (error) {
            this.showMessage('Could not load work locations', 'error');
        }
    }

    startLocationTracking() {
        if (!navigator.geolocation) {
            this.showMessage('Geolocation is not supported by your browser', 'error');
            return;
        }
        const options = { enableHighAccuracy: true, timeout: 25000, maximumAge: 0 };
        if (this.watchId !== null) {
            navigator.geolocation.clearWatch(this.watchId);
            this.watchId = null;
        }
        if (this.locationInitTimeout) clearTimeout(this.locationInitTimeout);
        this.locationInitTimeout = setTimeout(() => {
            if (!this.currentLocation) {
                this.updateLocationStatus(false, 'GPS signal is weak or coarse. Make sure Precise Location is on, or tap Refresh.');
            }
            document.getElementById('refreshLocationBtn')?.classList.remove('spinning');
        }, 10000);

        const onOk = (position) => {
            const accuracy = position.coords.accuracy || null;
            const lat = position.coords.latitude;
            const lng = position.coords.longitude;
            this.currentLocation = { latitude: lat, longitude: lng };
            this.currentAccuracy = accuracy;
            this.lastLocationAt = Date.now();

            document.getElementById('refreshLocationBtn')?.classList.remove('spinning');
            this.updateLocationMeta();

            // Accuracy is the reliable signal for whether this is a real GPS fix (a few metres)
            // or a coarse Wi-Fi/approximate one (tens of metres). Indoors the accuracy is naturally
            // poor, so we no longer reject at 50m — we only wait when the fix is genuinely unusable.
            // The 100m limit matches the server (gpsSanityCheck in work_rules.php) so the app never
            // enables the button for a position the server will then reject.
            if (accuracy !== null && accuracy > 100) {
                this.isWithinGeofence = false;
                this.resetGeofenceDebounce();
                this.updateLocationStatus(false, `Waiting for a better GPS signal… (currently ±${Math.round(accuracy)}m)`);
                this.updateButtonStates();
                return;
            }
            if (this.locationInitTimeout) { clearTimeout(this.locationInitTimeout); this.locationInitTimeout = null; }
            this.checkGeofence();
            this.updateButtonStates();
        };
        const onErr = (error) => {
            const code = error && error.code;
            const ios = /iP(hone|ad|od)/.test(navigator.userAgent)
                || (navigator.platform === 'MacIntel' && (navigator.maxTouchPoints || 0) > 1);
            let message;
            if (!window.isSecureContext) {
                message = 'Location needs an https:// connection. Open the site securely, then allow location.';
            } else if (code === 1) {
                message = ios
                    ? 'Location is blocked for this site. Tap the “aA” button next to the address bar → Website Settings → Location → Allow, then Reload. (Or iPhone Settings → Safari → Location → Ask/Allow.)'
                    : 'Location is blocked for this site. Tap the padlock / tune icon in the address bar → Permissions → Location → Allow, then reload.';
            } else if (code === 2) {
                message = 'Location unavailable. Turn on GPS / Location services and move near a window, then reload.';
            } else if (code === 3) {
                message = 'Location timed out. Move where the GPS signal is clearer and reload.';
            } else {
                message = 'Unknown location error.';
            }
            this.updateLocationStatus(false, message);
            document.getElementById('refreshLocationBtn')?.classList.remove('spinning');
        };
        this.watchId = navigator.geolocation.watchPosition(onOk, onErr, options);
    }

    refreshLocation() {
        const btn = document.getElementById('refreshLocationBtn');
        if (btn) btn.classList.add('spinning');
        this.updateLocationMeta('Refreshing location…');
        this.startLocationTracking();
        setTimeout(() => btn?.classList.remove('spinning'), 6000);
    }

    updateLocationMeta(note) {
        const meta = document.getElementById('locationMeta');
        if (!meta) return;
        if (note) { meta.textContent = note; return; }
        if (!this.currentLocation) { meta.textContent = ''; return; }
        const acc = this.currentAccuracy ? `±${Math.round(this.currentAccuracy)}m` : 'accuracy unknown';
        const when = this.lastLocationAt ? new Date(this.lastLocationAt).toLocaleTimeString() : '';
        meta.textContent = `GPS signal ${acc}${when ? ` · updated ${when}` : ''}`;
    }

    resetGeofenceDebounce() {
        this.geofenceCommitted = false;
        this.insideSince = null;
        this.outsideSince = null;
    }

    // Hysteresis: a point must stay inside for a short while before we trust it, and stay
    // outside for longer before we drop the check-in window. This stops a single noisy fix
    // (common indoors) from flickering the button on and off.
    applyGeofenceHysteresis(rawInside) {
        const now = Date.now();
        const insideHold = 5000;
        const outsideHold = 12000;
        if (rawInside) {
            this.outsideSince = null;
            if (this.insideSince === null) this.insideSince = now;
            if (this.geofenceCommitted || (now - this.insideSince) >= insideHold) {
                this.geofenceCommitted = true;
            }
        } else {
            this.insideSince = null;
            if (this.outsideSince === null) this.outsideSince = now;
            if (!this.geofenceCommitted || (now - this.outsideSince) >= outsideHold) {
                this.geofenceCommitted = false;
            }
        }
        this.isWithinGeofence = this.geofenceCommitted;
        return this.isWithinGeofence;
    }

    checkGeofence() {
        if (!this.currentLocation || this.workplaceLocations.length === 0) {
            this.isWithinGeofence = false;
            this.resetGeofenceDebounce();
            this.updateLocationStatus(false, 'Waiting for location or no active workplaces');
            return;
        }
        // Accuracy-aware tolerance: a fix is only as trustworthy as its reported accuracy.
        // Outdoors that is a few metres; indoors (Wi-Fi/cell triangulation) it can be tens of
        // metres, so the effective boundary is expanded by the reported accuracy rather than a
        // flat small value. Keep this in step with the server (attendance.php) so the button is
        // never enabled for a position the server will then reject.
        const reported = this.currentAccuracy !== null && Number.isFinite(Number(this.currentAccuracy))
            ? Number(this.currentAccuracy)
            : null;
        const grace = reported !== null ? Math.min(reported, 35) : 20;
        let rawInside = false;
        let matchedName = null;
        let matchedDistance = null;
        let nearest = { distance: Infinity, location: null };
        let misconfigured = false;
        for (const location of this.workplaceLocations) {
            const isActiveVal = String(location.is_active).toLowerCase();
            const isActive = isActiveVal === '1' || isActiveVal === 'true' || location.is_active === 1 || location.is_active === true;
            if (!isActive) continue;

            const polygon = this.normalizePolygon(location.polygon);
            if (polygon) {
                // Ignore degenerate polygons (points overlapping / no real area).
                if (this.polygonAreaSquareMeters(polygon) < 1) { misconfigured = true; continue; }
                const inside = this.pointInPolygon(this.currentLocation.latitude, this.currentLocation.longitude, polygon);
                const edge = this.distanceToPolygon(this.currentLocation.latitude, this.currentLocation.longitude, polygon);
                if (edge !== null && edge < nearest.distance) nearest = { distance: edge, location };
                if (inside || (edge !== null && edge <= grace)) {
                    rawInside = true;
                    matchedName = location.name;
                    matchedDistance = inside ? 0 : edge;
                    break;
                }
                continue;
            }

            const distance = this.calculateDistance(
                this.currentLocation.latitude,
                this.currentLocation.longitude,
                parseFloat(location.latitude),
                parseFloat(location.longitude)
            );
            if (distance < nearest.distance) nearest = { distance, location };
            const effectiveRadius = Number(location.radius_meters || 100) + grace;
            if (distance <= effectiveRadius) {
                rawInside = true;
                matchedName = location.name;
                matchedDistance = distance;
                break;
            }
        }

        const effectiveInside = this.applyGeofenceHysteresis(rawInside);

        if (effectiveInside) {
            if (rawInside) {
                this.lastGeofenceLabel = matchedName;
                this.lastGeofenceDistance = matchedDistance;
                this.updateLocationStatus(true, `At ${matchedName}`, matchedDistance);
            } else {
                // Inside the debounce window: keep the verdict stable instead of flickering out.
                const label = this.lastGeofenceLabel || 'work area';
                this.updateLocationStatus(true, `Holding check-in — briefly outside ${label}…`, this.lastGeofenceDistance);
            }
            return;
        }
        if (rawInside) {
            this.updateLocationStatus(false, 'Almost there — hold still for a moment…');
            return;
        }
        if (misconfigured && !nearest.location) {
            this.updateLocationStatus(false, 'A work area geofence is not set up correctly. Please contact your admin.');
            return;
        }
        const accTxt = this.currentAccuracy ? ` | accuracy ±${Math.round(this.currentAccuracy)}m` : '';
        const msg = nearest.location
            ? `Outside work area. Nearest: ${nearest.location.name} (${Math.round(nearest.distance)}m away${accTxt})`
            : `Outside work area${accTxt}.`;
        this.updateLocationStatus(false, msg);
    }

    polygonAreaSquareMeters(points) {
        if (!Array.isArray(points) || points.length < 3) return 0;
        const rad = Math.PI / 180;
        const earth = 6371000;
        let latSum = 0;
        points.forEach((p) => { latSum += p.lat; });
        const cos = Math.cos((latSum / points.length) * rad);
        const xy = points.map((p) => ({ x: p.lng * rad * cos * earth, y: p.lat * rad * earth }));
        let area = 0;
        for (let i = 0, j = xy.length - 1; i < xy.length; j = i++) {
            area += (xy[j].x * xy[i].y) - (xy[i].x * xy[j].y);
        }
        return Math.abs(area) / 2;
    }

    normalizePolygon(value) {
        if (!Array.isArray(value)) return null;
        const points = value
            .filter((p) => p && p.lat !== undefined && p.lng !== undefined && !Number.isNaN(Number(p.lat)) && !Number.isNaN(Number(p.lng)))
            .map((p) => ({ lat: Number(p.lat), lng: Number(p.lng) }));
        return points.length >= 3 ? points : null;
    }

    pointInPolygon(lat, lng, polygon) {
        let inside = false;
        for (let i = 0, j = polygon.length - 1; i < polygon.length; j = i++) {
            const yi = polygon[i].lat;
            const xi = polygon[i].lng;
            const yj = polygon[j].lat;
            const xj = polygon[j].lng;
            const intersect = ((yi > lat) !== (yj > lat)) &&
                (lng < (xj - xi) * (lat - yi) / ((yj - yi) || 1e-12) + xi);
            if (intersect) inside = !inside;
        }
        return inside;
    }

    distanceToPolygon(lat, lng, polygon) {
        let min = Infinity;
        for (let i = 0, j = polygon.length - 1; i < polygon.length; j = i++) {
            const d = this.distanceToSegment(lat, lng, polygon[j].lat, polygon[j].lng, polygon[i].lat, polygon[i].lng);
            if (d < min) min = d;
        }
        return Number.isFinite(min) ? min : null;
    }

    distanceToSegment(plat, plng, alat, alng, blat, blng) {
        const rad = Math.PI / 180;
        const earth = 6371000;
        const cos = Math.cos(plat * rad);
        const px = plng * rad * cos * earth;
        const py = plat * rad * earth;
        const ax = alng * rad * cos * earth;
        const ay = alat * rad * earth;
        const bx = blng * rad * cos * earth;
        const by = blat * rad * earth;
        const dx = bx - ax;
        const dy = by - ay;
        const len2 = dx * dx + dy * dy;
        if (len2 <= 0) return this.calculateDistance(plat, plng, alat, alng);
        let t = ((px - ax) * dx + (py - ay) * dy) / len2;
        t = Math.max(0, Math.min(1, t));
        const cx = ax + t * dx;
        const cy = ay + t * dy;
        return Math.sqrt((px - cx) ** 2 + (py - cy) ** 2);
    }

    calculateDistance(lat1, lon1, lat2, lon2) {
        const R = 6371000;
        const dLat = (lat2 - lat1) * Math.PI / 180;
        const dLon = (lon2 - lon1) * Math.PI / 180;
        const a = Math.sin(dLat / 2) ** 2 +
            Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) *
            Math.sin(dLon / 2) ** 2;
        return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
    }

    updateLocationStatus(isWithin, message, distance = null) {
        const statusElement = document.getElementById('locationStatus');
        const distanceElement = document.getElementById('distanceInfo');
        const statusDot = document.getElementById('statusDot');
        if (statusElement) statusElement.textContent = message;
        if (!statusDot || !distanceElement) return;
        if (isWithin) {
            statusDot.className = 'status-dot status-ok';
            const acc = this.currentAccuracy ? ` (±${Math.round(this.currentAccuracy)}m)` : '';
            distanceElement.textContent = distance !== null && Number.isFinite(distance)
                ? `Inside the work area · ${Math.round(distance)}m to the boundary${acc}`
                : `Inside the work area${acc}`;
            distanceElement.style.color = '#28a745';
        } else {
            statusDot.className = 'status-dot status-error';
            distanceElement.textContent = message;
            distanceElement.style.color = '#dc3545';
        }
    }

    // Minutes since midnight for a "HH:MM" (or "HH:MM:SS") value, or null when absent.
    timeToMinutes(value) {
        const parts = String(value || '').split(':');
        if (parts.length < 2) return null;
        const h = parseInt(parts[0], 10);
        const m = parseInt(parts[1], 10);
        return Number.isFinite(h) && Number.isFinite(m) ? h * 60 + m : null;
    }

    // True once the worker's scheduled period for today is over. The server refuses
    // the punch at that point (shiftPeriodEnd in work_rules.php), so the button is
    // disabled and explained up front instead of failing after the face capture.
    workPeriodEnded() {
        const worker = this.currentWorker || {};
        const start = this.timeToMinutes(worker.start_time);
        const end = this.timeToMinutes(worker.end_time);
        if (start === null || end === null) return false;
        const now = new Date();
        const nowMinutes = now.getHours() * 60 + now.getMinutes();
        if (end <= start) {
            // Overnight shift (e.g. 22:00-06:00): today's period only ends after its own
            // start time, and an early-morning punch belongs to the night before.
            return nowMinutes >= start ? false : nowMinutes > end;
        }
        return nowMinutes > end;
    }

    updateButtonStates() {
        const workerVerified = !!this.currentWorker && !!GeoSession.getToken();
        const canCheckIn = workerVerified && this.isWithinGeofence && !this.hasActiveCheckIn && !this.workPeriodEnded();
        const canCheckOut = workerVerified && this.hasActiveCheckIn && this.isWithinGeofence;
        const checkinBtn = document.getElementById('checkinBtn');
        const checkoutBtn = document.getElementById('checkoutBtn');
        if (checkinBtn) checkinBtn.disabled = !canCheckIn;
        if (checkoutBtn) checkoutBtn.disabled = !canCheckOut;
    }

    async recordAttendance(action) {
        if (!this.currentWorker) {
            this.showMessage('Login required', 'error');
            return;
        }
        if (!this.currentLocation) {
            this.showMessage('Unable to get your location', 'error');
            return;
        }
        if (action === 'checkin' && this.workPeriodEnded()) {
            this.showMessage('Your working period for today has ended. Check-in is closed.', 'error');
            return;
        }
        if (action === 'checkin' && !this.isWithinGeofence) {
            this.showMessage('You must be within a work area to check in', 'error');
            return;
        }
        if (action === 'checkout' && !this.isWithinGeofence) {
            this.showMessage('You must be within a work area to check out', 'error');
            return;
        }
        if (action === 'checkin' && this.hasActiveCheckIn) {
            this.showMessage('You already have an open check-in. Check out first.', 'error');
            return;
        }
        // The face is captured on both check-in and check-out. Now that it is the only
        // place a worker's face is confirmed, the punch carries the descriptor for the
        // server to enrol (first time a face is seen) or match against the one on file.
        this.pendingAction = action;
        const opened = await this.openFaceModal();
        if (!opened) this.submitPunch(action, null);
    }

    // Requests the camera the moment the worker is signed in, then releases the stream
    // straight away. Nothing is captured here — this only surfaces the browser's
    // permission prompt now and starts loading the face engine, so the real face check at
    // punch time begins instantly. Permission is remembered per origin, so later punches
    // do not prompt again; a refusal simply means the prompt appears at capture time.
    async warmUpCamera() {
        if (!navigator.mediaDevices?.getUserMedia) return;
        try {
            const stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 640 } }, audio: false });
            stream.getTracks().forEach((t) => t.stop());
        } catch (e) {
            // Denied or no camera: leave it to the face modal, which explains the problem.
        }
        // Load the models AND run one throwaway inference in the background, so the first
        // real check-in after a long idle never pays the engine's cold-start cost on the
        // critical path.
        if (window.GeoFace) (GeoFace.warmup ? GeoFace.warmup() : GeoFace.ready()).catch(() => {});
    }

    // Faces are biometric data, so the worker is told plainly what is stored at the
    // moment of capture — and told explicitly when this capture is the one that
    // registers their reference template rather than matching one already on file.
    renderFaceBiometricNotice() {
        const el = document.getElementById('faceBiometricNotice');
        if (!el) return;
        const raw = this.currentWorker ? this.currentWorker.has_face : false;
        const hasFace = raw === true || raw === 1 || raw === '1';
        el.textContent = hasFace
            ? 'Your face is matched against the biometric template already registered to your Geo-Lo account. Only the template is stored — never a photo — and your admin can remove it at any time.'
            : 'Setting up face check-in: this registers a face biometric template to your Geo-Lo account. Only the template is stored — never a photo — and it is used to confirm your identity at check-in and check-out. Ask your admin to remove it at any time.';
    }

    async openFaceModal() {
        const modal = document.getElementById('faceModal');
        const video = document.getElementById('faceVideo');
        if (!modal || !video || !navigator.mediaDevices?.getUserMedia) return false;
        try {
            // Keep the stream light (640): a higher-resolution stream makes every detection
            // frame heavier on a weak phone and slows the liveness loop down.
            this.faceStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 640 } }, audio: false });
            video.srcObject = this.faceStream;
            this.resetFaceStage();
            this.renderFaceBiometricNotice();
            modal.classList.add('show');
            // A phone left idle can return with the <video> element paused — autoplay alone
            // is not enough after a long background, and a paused element feeds the detector
            // stale/blank frames. Ask it to play again; the check waits for real dimensions
            // before it runs, so a rejection here is harmless.
            try { await video.play(); } catch (e) {}
            // Warm up the face engine and models in the background so the liveness check
            // below does not have to wait for them.
            if (window.GeoFace) (GeoFace.warmup ? GeoFace.warmup() : GeoFace.ready()).catch(() => {});
            return true;
        } catch (e) {
            this.showMessage('Camera unavailable. Checking in without a new face capture.', 'error');
            return false;
        }
    }

    closeFaceModal(cancel) {
        const modal = document.getElementById('faceModal');
        const video = document.getElementById('faceVideo');
        modal?.classList.remove('show');
        if (this.faceStream) {
            this.faceStream.getTracks().forEach((t) => t.stop());
            this.faceStream = null;
        }
        if (video) video.srcObject = null;
        if (cancel) {
            this.pendingAction = null;
            // Invalidate any liveness run still in flight and release the button lock, so
            // the next "Start face check" is not silently ignored for the rest of the run.
            this.faceCheckToken++;
            this.faceBusy = false;
            GeoSession.setButtonLoading(document.getElementById('captureFaceBtn'), false);
        }
        this.resetFaceStage();
    }

    faceEls() {
        return {
            video: document.getElementById('faceVideo'),
            shot: document.getElementById('faceShot'),
            prompt: document.getElementById('facePrompt'),
            promptText: document.getElementById('facePromptText'),
            progress: document.getElementById('faceProgressBar'),
            overlay: document.getElementById('faceOverlay'),
            canvas: document.getElementById('faceCanvas')
        };
    }

    // Back to a plain live camera view with every overlay hidden.
    resetFaceStage() {
        const e = this.faceEls();
        if (e.video) e.video.classList.add('show');
        if (e.shot) { e.shot.classList.remove('show'); e.shot.removeAttribute('src'); }
        if (e.prompt) e.prompt.classList.remove('show');
        if (e.overlay) e.overlay.classList.remove('show');
        if (e.progress) e.progress.style.width = '0%';
    }

    showFacePrompt(on, text, progress) {
        const e = this.faceEls();
        if (!e.prompt) return;
        e.prompt.classList.toggle('show', !!on);
        if (text !== undefined && e.promptText) e.promptText.textContent = text || '';
        if (typeof progress === 'number' && e.progress) e.progress.style.width = Math.round(progress * 100) + '%';
    }

    showFaceOverlay(on, text) {
        const e = this.faceEls();
        if (!e.overlay) return;
        e.overlay.classList.toggle('show', !!on);
        const label = document.getElementById('faceOverlayText');
        if (text && label) label.textContent = text;
    }

    // Confirms a live person first, then freezes the frame, shows it and verifies it.
    // Only the face embedding is sent; the photo itself never leaves the browser.
    async startFaceCheck() {
        const e = this.faceEls();
        const video = e.video;
        if (!video || !e.canvas || this.faceBusy) return;
        if (!video.videoWidth || !video.videoHeight) {
            this.showMessage('Camera is still starting. Wait a moment, then try again.', 'error');
            return;
        }
        const action = this.pendingAction || 'checkin';
        // Each run carries its own token. Cancelling the modal bumps the token, which both
        // stops the liveness loop (via shouldStop) and makes the tail of this run a no-op,
        // so a cancelled check can never capture a face or submit a punch.
        const token = ++this.faceCheckToken;
        this.faceBusy = true;
        const btn = document.getElementById('captureFaceBtn');
        GeoSession.setButtonLoading(btn, true);
        this.resetFaceStage();
        this.showFacePrompt(true, 'Keep your face in the frame — we will ask you to turn your head.', 0);
        this.showMessage('Checking that you are a live person — follow the prompt.', 'success');

        const live = await GeoFace.verifyLiveness(video, {
            onProgress: (p) => {
                if (this.faceCheckToken !== token) return;
                this.showFacePrompt(true, p.hint, typeof p.progress === 'number' ? p.progress : 0);
            },
            shouldStop: () => this.faceCheckToken !== token
        });
        if (this.faceCheckToken !== token) return; // cancelled — a newer run owns the UI
        if (!live.ok) {
            this.showFacePrompt(false);
            this.faceBusy = false;
            GeoSession.setButtonLoading(btn, false);
            this.showMessage(GeoFace.failureMessage(live.reason), 'error');
            return;
        }

        // Liveness passed: capture the frame and show exactly what was taken.
        e.canvas.width = video.videoWidth;
        e.canvas.height = video.videoHeight;
        e.canvas.getContext('2d').drawImage(video, 0, 0, e.canvas.width, e.canvas.height);
        if (e.video) e.video.classList.remove('show');
        if (e.shot) { e.shot.src = e.canvas.toDataURL('image/jpeg', 0.82); e.shot.classList.add('show'); }
        this.showFacePrompt(false);
        this.showFaceOverlay(true, 'Verifying your identity…');
        this.showMessage('Liveness confirmed. Verifying your identity…', 'success');

        // Reuse the face liveness already found instead of detecting it all over again.
        let read = { ok: false };
        if (live.detection && typeof GeoFace.describeDetection === 'function') {
            read = await GeoFace.describeDetection(e.canvas, live.detection);
        }
        if (this.faceCheckToken !== token) return; // cancelled mid-capture
        if (!read.ok) {
            read = await GeoFace.describe(e.canvas);
        }
        if (this.faceCheckToken !== token) return;
        if (!read.ok) {
            this.showFaceOverlay(false);
            this.resetFaceStage();
            this.faceBusy = false;
            GeoSession.setButtonLoading(btn, false);
            this.showMessage(GeoFace.failureMessage(read.reason), 'error');
            return;
        }
        this.faceBusy = false;
        GeoSession.setButtonLoading(btn, false);
        this.closeFaceModal(false);
        this.showMessage('Sending check-in…', 'success');
        this.submitPunch(action, read.descriptor);
    }

    async submitPunch(action, descriptor) {
        const btn = document.getElementById(action === 'checkout' ? 'checkoutBtn' : 'checkinBtn');
        GeoSession.setButtonLoading(btn, true);
        try {
            const fingerprint = await GeoSession.fingerprint();
            const body = {
                action,
                latitude: this.currentLocation.latitude,
                longitude: this.currentLocation.longitude,
                accuracy: this.currentAccuracy,
                device_fingerprint: fingerprint
            };
            if (descriptor) body.descriptor = descriptor;
            const response = await fetch(`${this.baseUrl}/attendance.php`, {
                method: 'POST',
                headers: this.headers(),
                credentials: 'include',
                body: JSON.stringify(body)
            });
            const raw = await response.text();
            let result = {};
            try { result = raw ? JSON.parse(raw) : {}; } catch (e) {
                this.showMessage('The server could not process the face data. Try again.', 'error');
                this.pendingAction = action;
                await this.openFaceModal();
                return;
            }
            if (response.status === 401 && !(result.error && /face|photo/i.test(String(result.error)))) {
                GeoSession.clear();
                window.location.href = 'login.html';
                return;
            }
            if (result.success) {
                this.showMessage(result.message, 'success');
                await this.loadTodayAttendance();
            } else {
                const msg = result.error || result.message || 'Request failed';
                this.showMessage(msg, 'error');
                if (/face|photo|camera|light|clear/i.test(msg)) {
                    this.pendingAction = action;
                    await this.openFaceModal();
                }
            }
        } catch (error) {
            this.showMessage('Check-in did not complete. Stay on this page and try again.', 'error');
        } finally {
            GeoSession.setButtonLoading(btn, false);
            this.updateButtonStates();
        }
    }

    showMessage(message, type) {
        const messageElement = document.getElementById('message');
        if (!messageElement) return;
        messageElement.textContent = message;
        messageElement.className = `message ${type}`;
        messageElement.style.display = 'block';
        setTimeout(() => { messageElement.style.display = 'none'; }, 5000);
    }

    async loadTodayAttendance() {
        try {
            const response = await fetch(`${this.baseUrl}/reports.php?type=daily`, { headers: this.headers(false), credentials: 'include' });
            if (response.status === 401) { GeoSession.clear(); window.location.href = 'login.html'; return; }
            const records = await response.json();
            const list = Array.isArray(records) ? records : [];
            this.hasActiveCheckIn = list.some((r) => !r.check_out);
            this.displayTodayAttendance(list);
            this.updateButtonStates();
        } catch (error) {
            console.error('Error loading attendance:', error);
        }
    }

    displayTodayAttendance(records) {
        const container = document.getElementById('todayRecord');
        if (!container) return;
        if (!records.length) {
            container.innerHTML = '<div class="record-item"><span>No records for today</span></div>';
            return;
        }
        container.innerHTML = records.map((record) => {
            const checkInTime = new Date(record.check_in).toLocaleTimeString();
            const checkOutTime = record.check_out ? new Date(record.check_out).toLocaleTimeString() : 'Not checked out';
            const extra = record.status === 'late' ? ' · Late' : (record.overtime_minutes > 0 ? ` · OT ${record.overtime_minutes}m` : '');
            return `<div class="record-item"><span>In: ${checkInTime}${extra}</span><span>Out: ${checkOutTime}</span></div>`;
        }).join('');
    }
}

const app = new WorkerApp();
function recordAttendance(action) { app.recordAttendance(action); }
