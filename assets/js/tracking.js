// ============================================================
// File: assets/js/tracking.js — V4
// Reads device_data.php (top-level path, tank from settings)
// ============================================================
(function () {
    'use strict';

    const MIN_DISTANCE_M   = 50;
    const MIN_INTERVAL_MS  = 30000;

    let lastSent        = null;
    let lastFuelPct     = null;
    let deviceDbId      = null;
    let deviceLoaded    = false;
    let watchId         = null;

    function distanceM(lat1, lng1, lat2, lng2) {
        const R = 6371000;
        const toRad = d => d * Math.PI / 180;
        const dLat = toRad(lat2 - lat1);
        const dLng = toRad(lng2 - lng1);
        const a = Math.sin(dLat/2)**2
                + Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * Math.sin(dLng/2)**2;
        return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1-a));
    }

    async function refreshDeviceAndFuel() {
        try {
            const res = await fetch('device_data.php', { cache: 'no-store' });
            const data = await res.json();
            if (!res.ok || !data._device) return false;
            deviceDbId = data._device.id;
            deviceLoaded = true;
            const pct = parseFloat(data.field1);
            if (Number.isFinite(pct)) lastFuelPct = pct;
            return true;
        } catch (e) {
            console.warn('tracking.js: device_data fetch failed', e);
            return false;
        }
    }

    async function sendSegment(lat, lng) {
        if (!deviceLoaded) {
            const ok = await refreshDeviceAndFuel();
            if (!ok) return;
        }
        if (lastFuelPct === null) {
            const ok = await refreshDeviceAndFuel();
            if (!ok || lastFuelPct === null) return;
        }
        const body = new URLSearchParams({
            device_id:       String(deviceDbId),
            fuel_percentage: String(lastFuelPct),
            gps_lat:         String(lat),
            gps_lng:         String(lng),
        });
        try {
            const res = await fetch('track.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString(),
            });
            const data = await res.json();
            if (!res.ok) console.warn('tracking.js: rejected', data);
        } catch (e) {
            console.warn('tracking.js: POST failed', e);
        }
    }

    function shouldSend(lat, lng) {
        const now = Date.now();
        if (!lastSent) return true;
        const moved   = distanceM(lastSent.lat, lastSent.lng, lat, lng);
        const elapsed = now - lastSent.ts;
        return moved >= MIN_DISTANCE_M || elapsed >= MIN_INTERVAL_MS;
    }

    function onPosition(pos) {
        const lat = pos.coords.latitude, lng = pos.coords.longitude;
        if (!shouldSend(lat, lng)) return;
        lastSent = { lat, lng, ts: Date.now() };
        sendSegment(lat, lng);
    }

    function startTracking() {
        if (watchId !== null) return;
        if (!navigator.geolocation) return;
        refreshDeviceAndFuel();
        setInterval(refreshDeviceAndFuel, 60000);
        watchId = navigator.geolocation.watchPosition(
            onPosition,
            (err) => console.warn('tracking.js: geo error', err),
            { enableHighAccuracy: true, maximumAge: 5000, timeout: 15000 }
        );
    }
    function stopTracking() {
        if (watchId !== null) { navigator.geolocation.clearWatch(watchId); watchId = null; }
    }

    function observeMapPage() {
        const mapPage = document.getElementById('mapPage');
        if (!mapPage) return;
        const update = () => mapPage.classList.contains('active') ? startTracking() : stopTracking();
        const mo = new MutationObserver(update);
        mo.observe(mapPage, { attributes: true, attributeFilter: ['class'] });
        update();
    }

    document.addEventListener('DOMContentLoaded', observeMapPage);
})();