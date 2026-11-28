// ============================================================
// File: assets/js/admin.js — V4
// Changes vs V3:
//   • openStationModal uses ?id= single-station fetch (returns .station)
//   • device edit/unpair/delete now work (backend POST handler restored)
// ============================================================
const Admin = (function () {
    'use strict';

    const CSRF     = (window.ADMIN_CSRF || document.getElementById('csrfToken')?.value) || '';
    const CURRENCY = document.getElementById('currencySymbol')?.value || '₱';

    let adminMap = null;
    let adminMarker = null;
    let adminStationsLayer = null;
    let adminScannedLayer = null;
    let adminStationsCache = [];
    let priceFuelTypes = [];

    let currentRequestTab = 'pending';
    let currentRequestPage = 1;
    let currentStationPage = 1;
    let devicePage = 1;
    let deviceStationsCache = [];
    let activityChart = null;

    function toast(msg, type) {
        const el = document.getElementById('toast');
        if (!el) return;
        el.textContent = msg;
        el.className = 'toast show ' + (type || '');
        clearTimeout(el._t);
        
        // Keep it on screen for 5 seconds if it's an error/warning, otherwise 3 seconds
        const duration = type === 'error' ? 5000 : 3000; 
        
        el._t = setTimeout(() => { el.className = 'toast ' + (type || ''); }, duration);
    }
    function escapeHtml(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])); }
    function fmtPrice(p) { return p == null || p === '' ? '—' : CURRENCY + Number(p).toFixed(2); }
    function fmtDateTime(s) { if (!s) return '—'; try { const d = new Date(String(s).replace(' ', 'T')); return d.toLocaleString(undefined, { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }); } catch (e) { return s; } }
    function fmtDateShort(s) { if (!s) return '—'; try { return new Date(String(s).replace(' ', 'T')).toLocaleDateString(); } catch (e) { return s; } }

    async function api(url, options = {}) {
        // This line is critical: It attaches the CSRF token to every request
        options.headers = Object.assign({ 
            'X-CSRF-Token': CSRF, 
            'Content-Type': 'application/json' 
        }, options.headers || {});
        
        if (options.body && typeof options.body !== 'string') {
            options.body = JSON.stringify(options.body);
        }

        const res = await fetch(url, options);
        let data = {};
        try { data = await res.json(); } catch (e) {}
        
        if (!res.ok || data.success === false) {
            throw new Error(data.message || ('HTTP ' + res.status));
        }
        return data;
    }

    function renderPager(id, current, total, fnName) {
        const el = document.getElementById(id); if (!el) return;
        if (total <= 1) { el.innerHTML = ''; return; }
        let html = '';
        if (current > 1) html += `<button onclick="${fnName}(1)">«</button>`;
        for (let i = Math.max(1, current - 2); i <= Math.min(total, current + 2); i++) html += `<button class="${i === current ? 'active' : ''}" onclick="${fnName}(${i})">${i}</button>`;
        if (current < total) html += `<button onclick="${fnName}(${total})">»</button>`;
        el.innerHTML = html;
    }
    function debounce(fn, ms) { let t; return (...args) => { clearTimeout(t); t = setTimeout(() => fn(...args), ms); }; }

    // ===== DASHBOARD =====
    function setText(id, v) { const el = document.getElementById(id); if (el) el.textContent = v; }
    async function loadDashboard() {
        try {
            const res = await api('api/admin/dashboard_stats.php');
            const s = res.stats;
            setText('kpiUsers', s.total_users); setText('kpiStations', s.total_stations); setText('kpiDevices', s.total_devices);
            setText('kpiPending', s.pending_requests); setText('kpiApproved', s.approved_requests); setText('kpiDeclined', s.declined_requests);
            const badge = document.getElementById('pendingBadge');
            if (badge) { badge.textContent = s.pending_requests; badge.style.display = s.pending_requests > 0 ? 'inline-block' : 'none'; }
            renderActivityChart(s.chart || []); renderRecentActivity(s.recent_activity || []);
        } catch (e) { console.error(e); }
    }
    function renderActivityChart(series) {
        const ctx = document.getElementById('activityChart'); if (!ctx || !window.Chart) return;
        const labels = series.map(d => new Date(d.date).toLocaleDateString(undefined, { month: 'short', day: 'numeric' }));
        if (activityChart) activityChart.destroy();
        activityChart = new Chart(ctx, {
            type: 'bar', data: { labels, datasets: [
                { label: 'Users', data: series.map(d => d.users || 0), backgroundColor: '#22c55e', borderRadius: 6 },
                { label: 'Stations', data: series.map(d => d.stations || 0), backgroundColor: '#3b82f6', borderRadius: 6 },
                { label: 'Requests', data: series.map(d => d.requests || 0), backgroundColor: '#eab308', borderRadius: 6 }
            ]}, options: { responsive: true, plugins: { legend: { labels: { color: '#8b92a5' } } }, scales: { x: { ticks: { color: '#8b92a5' }, grid: { display: false } }, y: { beginAtZero: true, ticks: { color: '#8b92a5' }, grid: { color: 'rgba(255,255,255,0.05)' } } } }
        });
    }
    function renderRecentActivity(entries) {
        const el = document.getElementById('recentActivity');
        if (!entries.length) { el.innerHTML = '<p class="empty-state" style="padding:20px; text-align:center; color:var(--text-muted);">No activity yet.</p>'; return; }
        el.innerHTML = entries.map(e => `<div class="activity-item"><div class="activity-icon"><i class="fa-solid fa-bolt"></i></div><div class="activity-body"><strong>${escapeHtml(e.admin_name)} — ${escapeHtml(e.action)}</strong><span>${fmtDateTime(e.created_at)}</span></div></div>`).join('');
    }

    // ===== STATIONS =====
    function initMap() {
        if (adminMap) { setTimeout(() => { try { adminMap.invalidateSize(); } catch (e) {} }, 200); return; }
        const el = document.getElementById('adminStationMap'); if (!el || !window.L) return;

        adminMap = L.map('adminStationMap', { center: [10.3023, 123.9555], zoom: 13 });
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(adminMap);

        adminStationsLayer = L.layerGroup().addTo(adminMap);
        adminScannedLayer  = L.layerGroup().addTo(adminMap);

        adminMap.on('click', (e) => {
            const modal = document.getElementById('stationModal');
            if (modal && modal.classList.contains('hidden')) {
                openStationModal({ lat: e.latlng.lat, lng: e.latlng.lng });
            }
        });

        setTimeout(() => { try { adminMap.invalidateSize(); } catch (e) {} }, 250);
    }

    async function locateMe() {
        if (!adminMap) return;
        const btn = document.getElementById('locateMeBtn');
        const originalHtml = btn.innerHTML;
        if (!navigator.geolocation) {
            toast('Geolocation is not supported by your browser.', 'error');
            return;
        }
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Locating...';
        btn.disabled = true;
        navigator.geolocation.getCurrentPosition(
            (pos) => {
                const lat = pos.coords.latitude;
                const lng = pos.coords.longitude;
                adminMap.setView([lat, lng], 15);
                const userIcon = L.divIcon({
                    html: `<div style="background:#3b82f6;width:24px;height:24px;border-radius:50%;border:3px solid #fff;box-shadow:0 0 10px rgba(59,130,246,0.8);display:flex;align-items:center;justify-content:center;"><i class="fas fa-street-view" style="font-size:12px;color:#fff;"></i></div>`,
                    className: 'user-location-marker', iconSize: [24, 24], iconAnchor: [12, 12]
                });
                if (window._userLocationMarker) adminMap.removeLayer(window._userLocationMarker);
                window._userLocationMarker = L.marker([lat, lng], { icon: userIcon, zIndexOffset: 1000 })
                    .addTo(adminMap)
                    .bindPopup("<b>Your Location</b><br>You can click 'Scan Map Area' now.")
                    .openPopup();
                toast('Location found!', 'success');
                btn.innerHTML = originalHtml;
                btn.disabled = false;
            },
            () => {
                toast('Location permission denied or unavailable.', 'error');
                btn.innerHTML = originalHtml;
                btn.disabled = false;
            },
            { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
        );
    }

    async function scanMapCenter() {
        if (!adminMap) return;
        const center = adminMap.getCenter();
        const radius = document.getElementById('scanRadiusSelect')?.value || 5000;
        const loader = document.getElementById('scanLoading');
        loader.classList.remove('hidden');
        adminScannedLayer.clearLayers();
        try {
            const res = await fetch(`api/admin/scan_stations.php?lat=${center.lat}&lng=${center.lng}&radius=${radius}`);
            const data = await res.json();
            if (!data.success) throw new Error(data.message);
            if (data.stations.length === 0) {
                toast('No gas stations found in this area. Try increasing the range.', 'error');
                return;
            }
            let alreadySavedCount = 0;
            data.stations.forEach(s => {
                const existing = adminStationsCache.find(saved =>
                    saved.name.toLowerCase().trim() === s.name.toLowerCase().trim() &&
                    Math.abs(parseFloat(saved.lat) - parseFloat(s.lat)) < 0.0001 &&
                    Math.abs(parseFloat(saved.lng) - parseFloat(s.lng)) < 0.0001
                );
                let markerColor = '#3b82f6'; let markerIcon = 'fa-search'; let tooltipText = `Found: ${s.name}`;
                if (existing) { markerColor = '#22c55e'; markerIcon = 'fa-check'; tooltipText = `Saved: ${s.name}`; alreadySavedCount++; }
                const icon = L.divIcon({
                    html: `<div style="background:${markerColor};width:20px;height:20px;border-radius:50%;border:2px solid #fff;display:flex;align-items:center;justify-content:center;box-shadow:0 2px 6px rgba(0,0,0,0.4);"><i class="fas ${markerIcon}" style="font-size:10px;color:#fff;"></i></div>`,
                    className: 'scanned-marker', iconSize: [20, 20], iconAnchor: [10, 10]
                });
                const marker = L.marker([s.lat, s.lng], { icon }).addTo(adminScannedLayer).bindTooltip(tooltipText);
                marker.on('click', () => {
                    marker.setIcon(L.divIcon({
                        html: `<div style="background:#22c55e;width:20px;height:20px;border-radius:50%;border:2px solid #fff;display:flex;align-items:center;justify-content:center;"><i class="fas fa-check" style="font-size:10px;color:#fff;"></i></div>`,
                        className: 'saved-marker', iconSize: [20, 20], iconAnchor: [10, 10]
                    }));
                    if (existing) openStationModal(existing);
                    else openStationModal(s);
                });
            });
            if (alreadySavedCount > 0) toast(`Found ${data.stations.length} stations. ${alreadySavedCount} are already saved.`, 'success');
            else toast(`Found ${data.stations.length} new stations!`, 'success');
            if (radius >= 10000) adminMap.setZoom(11);
        } catch (e) {
            toast(e.message, 'error');
        } finally {
            loader.classList.add('hidden');
        }
    }

    async function loadStations(page) {
        currentStationPage = page || 1;
        const tbody = document.getElementById('stationsTable');
        if (tbody) tbody.innerHTML = '<tr><td colspan="6" class="empty-state">Loading…</td></tr>';
        try {
            const qs = new URLSearchParams({ q: document.getElementById('stationSearchAdmin')?.value || '', status: document.getElementById('stationStatusFilter')?.value || 'all', page: currentStationPage, limit: 20 });
            const data = await api('api/admin/stations.php?' + qs.toString());
            adminStationsCache = data.rows || [];
            renderStationsTable(adminStationsCache);
            renderPager('stationsPager', data.page || 1, data.pages || 1, 'Admin.loadStations');
            if (adminStationsLayer) {
                adminStationsLayer.clearLayers();
                adminStationsCache.forEach(s => {
                    const icon = L.divIcon({
                        html: `<div style="background:#22c55e;width:20px;height:20px;border-radius:50%;border:2px solid #fff;display:flex;align-items:center;justify-content:center;"><i class="fas fa-gas-pump" style="font-size:10px;color:#fff;"></i></div>`,
                        className: 'admin-station-marker', iconSize: [20, 20], iconAnchor: [10, 10]
                    });
                    L.marker([s.lat, s.lng], { icon }).addTo(adminStationsLayer).on('click', () => openStationModal(s));
                });
            }
        } catch (e) {
            if (tbody) tbody.innerHTML = `<tr><td colspan="6" class="empty-state" style="color:#ef4444;">${escapeHtml(e.message)}</td></tr>`;
        }
    }

    function renderStationsTable(rows) {
        const tbody = document.getElementById('stationsTable'); if (!tbody) return;
        if (!rows.length) { tbody.innerHTML = '<tr><td colspan="6" class="empty-state">No stations saved.</td></tr>'; return; }
        tbody.innerHTML = rows.map(s => {
            const prices = (s.prices || []).map(p => `<span class="badge" style="background:rgba(59,130,246,0.15); color:#3b82f6; margin:2px 4px 2px 0;">${escapeHtml(p.display_name)}: ${fmtPrice(p.price)}</span>`).join('') || '<span style="color:var(--text-muted);font-size:12px;">No prices</span>';
            const safeJson = JSON.stringify({ id: s.id, name: s.name, brand: s.brand, address: s.address, lat: s.lat, lng: s.lng, status: s.status, prices: s.prices }).replace(/'/g, "&#39;");
            return `
            <tr>
                <td><strong>${escapeHtml(s.name)}</strong></td>
                <td>${escapeHtml(s.brand || '—')}</td>
                <td>${escapeHtml(s.address)}</td>
                <td>${prices}</td>
                <td><span class="badge badge-${s.status}">${s.status}</span></td>
                <td>
                    <div class="actions-cell">
                        <button class="btn-icon price" onclick="Admin.jumpToPrices(${s.id})"><i class="fa-solid fa-tags"></i></button>
                        <button class="btn-icon edit" onclick='Admin.openStationModal(${safeJson})'><i class="fa-solid fa-pen"></i></button>
                        <button class="btn-icon delete" onclick="Admin.deleteStation(${s.id}, '${escapeHtml(s.name).replace(/'/g, "\\'")}')"><i class="fa-solid fa-trash"></i></button>
                    </div>
                </td>
            </tr>`;
        }).join('');
    }

    async function openStationModal(data) {
        initMap();
        const modal = document.getElementById('stationModal');
        if (!modal) return;

        let stationData = data;
        if (data && data.id) {
            try {
                const res = await fetch(`api/admin/stations.php?id=${data.id}`);
                const dbData = await res.json();
                if (dbData.success && dbData.station) {
                    stationData = dbData.station;
                }
            } catch (e) {
                console.error('Failed to fetch exact station data:', e);
            }
        }

        const isEdit = stationData && stationData.id;

        document.getElementById('stationModalTitle').textContent = isEdit ? 'Edit Station & Prices' : 'Save Scanned Station';
        document.getElementById('stationId').value = isEdit ? stationData.id : '';
        document.getElementById('stationName').value = stationData?.name || '';
        document.getElementById('stationBrand').value = stationData?.brand || '';
        document.getElementById('stationAddress').value = stationData?.address || '';
        document.getElementById('stationStatus').value = stationData?.status || 'active';

        const lat = stationData?.lat || (adminMap ? adminMap.getCenter().lat : 0);
        const lng = stationData?.lng || (adminMap ? adminMap.getCenter().lng : 0);
        document.getElementById('stationLat').value = Number(lat).toFixed(7);
        document.getElementById('stationLng').value = Number(lng).toFixed(7);

        ['regular', 'premium', 'diesel', 'kerosene'].forEach(f => { const el = document.getElementById('price_' + f); if (el) el.value = ''; });
        if (isEdit && stationData.prices) stationData.prices.forEach(p => { const el = document.getElementById('price_' + p.fuel); if (el) el.value = Number(p.price).toFixed(2); });

        if (adminMap) adminMap.setView([lat, lng], 16);
        modal.classList.remove('hidden');
    }

    function closeStationModal() { document.getElementById('stationModal')?.classList.add('hidden'); }

    async function submitStationForm(e) {
        e.preventDefault();
        const id = document.getElementById('stationId').value;
        const prices = {};
        const mapping = { 1: 'price_regular', 2: 'price_premium', 3: 'price_diesel', 4: 'price_kerosene' };
        for (const [fuelId, inputId] of Object.entries(mapping)) {
            const val = parseFloat(document.getElementById(inputId).value);
            if (!isNaN(val) && val > 0) prices[fuelId] = val;
        }
        const payload = {
            name: document.getElementById('stationName').value.trim(),
            brand: document.getElementById('stationBrand').value.trim(),
            address: document.getElementById('stationAddress').value.trim(),
            lat: parseFloat(document.getElementById('stationLat').value),
            lng: parseFloat(document.getElementById('stationLng').value),
            status: document.getElementById('stationStatus').value,
            prices: prices
        };
        try {
            if (id) {
                payload.id = parseInt(id, 10);
                await api('api/admin/stations.php', { method: 'PUT', body: payload });
                toast('Station updated', 'success');
            } else {
                await api('api/admin/save_scanned_station.php', { method: 'POST', body: payload });
                toast('New station saved!', 'success');
                adminScannedLayer.clearLayers();
            }
            closeStationModal();
            loadStations(currentStationPage);
        } catch (err) { toast(err.message, 'error'); }
    }

    async function deleteStation(id, name) {
        if (!confirm(`Archive station "${name}"?`)) return;
        try { await api('api/admin/stations.php?id=' + id, { method: 'DELETE' }); toast('Station archived', 'success'); loadStations(currentStationPage); } catch (err) { toast(err.message, 'error'); }
    }

    // ===== PRICES & REQUESTS =====
    async function loadPriceDropdown() {
        const sel = document.getElementById('priceStationSelect');
        if (!sel) return;
        sel.innerHTML = '<option value="">Loading stations...</option>';
        try {
            const res = await fetch('api/admin/stations.php?status=active&limit=500');
            if (!res.ok) throw new Error("HTTP Error " + res.status);
            const data = await res.json();
            if (!data.success) throw new Error(data.message || "API Error");
            let html = '<option value="">— Choose a station —</option>';
            (data.rows || []).forEach(s => {
                let shortAddress = s.address ? s.address.split(',')[0] : 'No Address';
                let brandText = s.brand ? ` (${s.brand})` : '';
                html += `<option value="${s.id}">${escapeHtml(s.name)}${escapeHtml(brandText)} — ${escapeHtml(shortAddress)}</option>`;
            });
            sel.innerHTML = html;
        } catch (e) {
            console.error(e);
            sel.innerHTML = `<option value="">Error: ${escapeHtml(e.message)}</option>`;
        }
    }

    async function loadPriceEditor(stationId) {
        const container = document.getElementById('priceEditor'); if (!container) return;
        if (!stationId) { container.innerHTML = '<p class="empty-state">Choose a station above.</p>'; return; }
        container.innerHTML = '<p class="empty-state">Loading…</p>';
        try {
            const data = await api('api/admin/prices.php?station_id=' + stationId);
            container.innerHTML = (data.prices || []).map(p => `<div class="price-row" data-fuel="${p.fuel_type_id}"><div><label>${escapeHtml(p.display_name)}</label><div class="price-current">Current: <strong>${fmtPrice(p.price)}</strong></div></div><input type="number" step="0.01" class="input-inline price-input" data-fuel="${p.fuel_type_id}" value="${p.price != null ? Number(p.price).toFixed(2) : ''}"><button class="btn-icon edit" onclick="Admin.savePrice(${stationId}, ${p.fuel_type_id})"><i class="fa-solid fa-check"></i></button></div>`).join('');
        } catch (e) { container.innerHTML = `<p class="empty-state" style="color:#ef4444;">${escapeHtml(e.message)}</p>`; }
    }

    async function savePrice(stationId, fuelTypeId) {
        const input = document.querySelector(`.price-input[data-fuel="${fuelTypeId}"]`); if (!input) return;
        const val = parseFloat(input.value); if (!isFinite(val) || val <= 0) { toast('Enter valid price', 'error'); return; }
        try { await api('api/admin/prices.php', { method: 'POST', body: { station_id: stationId, fuel_type_id: fuelTypeId, price: val } }); toast('Price updated', 'success'); loadPriceEditor(stationId); } catch (e) { toast(e.message, 'error'); }
    }

    function jumpToPrices(stationId) {
        document.querySelector('.menu-item[data-target="pagePrices"]')?.click();
        setTimeout(() => {
            const sel = document.getElementById('priceStationSelect');
            if (sel) { sel.value = stationId; loadPriceEditor(stationId); }
        }, 250);
    }

    async function loadRequests(page) {
        currentRequestPage = page || 1;
        const list = document.getElementById('requestsList');
        if (!list) return;
        list.innerHTML = '<p class="empty-state">Loading…</p>';
        try {
            if (!currentRequestTab) currentRequestTab = 'pending';
            const qs = new URLSearchParams({ status: currentRequestTab, page: currentRequestPage, limit: 20 });
            const res = await fetch('api/admin/price_requests.php?' + qs.toString());
            if (!res.ok) throw new Error(`API Error ${res.status}`);
            const data = await res.json();
            if (data.success === false) throw new Error(data.message);
            const rows = data.rows || [];
            if (!rows.length) {
                list.innerHTML = `<p class="empty-state" style="padding:30px; text-align:center; color:var(--text-muted);">No ${currentRequestTab} requests found.</p>`;
                renderPager('requestsPager', 0, 0, 'Admin.loadRequests');
                return;
            }
            list.innerHTML = rows.map(r => {
                const diff = Number(r.suggested_price) - Number(r.current_price_at_submit);
                const evidenceHtml = r.evidence_path ? `<div style="margin-top:8px;"><a href="${r.evidence_path}" target="_blank" style="color:#3b82f6;font-size:12px;text-decoration:none;"><i class="fa-solid fa-image"></i> View Evidence</a></div>` : '';
                return `
                <div class="request-card">
                    <div class="req-head">
                        <div>
                            <strong>${escapeHtml(r.station_name)} · ${escapeHtml(r.fuel_name)}</strong>
                            <div class="req-meta">By ${escapeHtml(r.user_name)} (${escapeHtml(r.user_email)})</div>
                        </div>
                        <span class="badge badge-${r.status}">${r.status}</span>
                    </div>
                    <div class="req-body">
                        <div>Current: <span class="req-price">${fmtPrice(r.current_price_at_submit)}</span></div>
                        <div>Suggested: <span class="req-price suggested">${fmtPrice(r.suggested_price)}</span></div>
                        <div>Diff: <strong style="color:${diff > 0 ? '#22c55e' : diff < 0 ? '#ef4444' : '#fff'}">${diff > 0 ? '+'+fmtPrice(diff) : diff < 0 ? '-'+fmtPrice(Math.abs(diff)) : '0'}</strong></div>
                    </div>
                    ${r.comment ? `<div style="font-size:12px; color:var(--text-muted); font-style:italic;">"${escapeHtml(r.comment)}"</div>` : ''}
                    ${evidenceHtml}
                    ${r.status === 'pending' ? `<div class="req-actions" style="margin-top:10px; display:flex; gap:10px;"><button class="btn-primary-green btn-sm" onclick="Admin.approveRequest(${r.id})"><i class="fa-solid fa-check"></i> Approve</button><button class="btn-danger btn-sm" onclick="Admin.openDecline(${r.id})"><i class="fa-solid fa-xmark"></i> Decline</button></div>` : ''}
                    ${r.status === 'declined' && r.decline_reason ? `<div class="req-comment" style="color:#ef4444; margin-top:8px;">Reason: ${escapeHtml(r.decline_reason)}</div>` : ''}
                </div>`;
            }).join('');
            renderPager('requestsPager', data.page || 1, data.pages || 1, 'Admin.loadRequests');
        } catch (e) {
            list.innerHTML = `<p class="empty-state" style="color:#ef4444; padding:20px;">Error: ${escapeHtml(e.message)}</p>`;
        }
    }

    async function approveRequest(id) {
        if (!confirm('Approve?')) return;
        try { await api('api/admin/price_requests.php?action=approve', { method: 'POST', body: { id } }); toast('Approved', 'success'); loadRequests(currentRequestPage); loadDashboard(); } catch (e) { toast(e.message, 'error'); }
    }
    function openDecline(id) { document.getElementById('declineId').value = id; document.getElementById('declineModal')?.classList.remove('hidden'); }
    function closeDecline() { document.getElementById('declineModal')?.classList.add('hidden'); }
    async function submitDecline(e) {
        e.preventDefault(); const id = parseInt(document.getElementById('declineId').value, 10); const reason = document.getElementById('declineReason').value.trim();
        if (!reason) return;
        try { await api('api/admin/price_requests.php?action=decline', { method: 'POST', body: { id, reason } }); toast('Declined', 'success'); closeDecline(); loadRequests(currentRequestPage); loadDashboard(); } catch (err) { toast(err.message, 'error'); }
    }

    // ===== DEVICES =====
    function closeModal(id) { document.getElementById(id)?.classList.add('hidden'); }

    async function loadDevices(page) {
        devicePage = page || 1; const tbody = document.getElementById('devicesTableBody'); if (!tbody) return;
        tbody.innerHTML = '<tr><td colspan="6" class="empty-state">Loading…</td></tr>';
        try {
            const qs = new URLSearchParams({ q: document.getElementById('deviceSearchInput')?.value || '', status: document.getElementById('deviceStatusFilter')?.value || 'all', page: devicePage, limit: 20 });
            const res = await fetch('api/admin/devices.php?' + qs.toString());
            if (!res.ok) throw new Error("API Error");
            const data = await res.json(); if (!data.success) throw new Error(data.message);
            deviceStationsCache = data.stations || [];
            const options = '<option value="">— None —</option>' + deviceStationsCache.map(s => `<option value="${s.id}">${escapeHtml(s.name)}</option>`).join('');
            ['provStationId', 'editStationId'].forEach(id => { const el = document.getElementById(id); if (el) el.innerHTML = options; });
            const rows = data.rows || [];
            if (!rows.length) { tbody.innerHTML = '<tr><td colspan="6" class="empty-state">No devices found.</td></tr>'; return; }
            tbody.innerHTML = rows.map(d => `<tr><td><strong>${escapeHtml(d.device_id)}</strong></td><td><span class="badge badge-${d.status === 'registered' ? 'active' : 'pending'}">${d.status}</span></td><td>${d.owner_name ? escapeHtml(d.owner_name) : '—'}</td><td>${d.station_name ? escapeHtml(d.station_name) : '—'}</td><td>${fmtDateShort(d.last_seen_at)}</td><td><div class="actions-cell"><button class="btn-icon" onclick="Admin.showTelemetry(${d.id})"><i class="fa-solid fa-chart-line"></i></button><button class="btn-icon edit" onclick="Admin.openDeviceEdit(${d.id})"><i class="fa-solid fa-pen"></i></button>${d.owner_id ? `<button class="btn-icon delete" onclick="Admin.forceUnpair(${d.id})"><i class="fa-solid fa-link-slash"></i></button>` : ''}<button class="btn-icon delete" onclick="Admin.deleteDevice(${d.id})"><i class="fa-solid fa-trash"></i></button></div></td></tr>`).join('');
            renderPager('devicesPager', data.page || 1, data.pages || 1, 'Admin.loadDevices');
        } catch (e) {
            tbody.innerHTML = `<tr><td colspan="6" class="empty-state" style="color:#ef4444;">Error: ${escapeHtml(e.message)}</td></tr>`;
        }
    }

    function openDeviceProvision() { document.getElementById('deviceProvisionForm')?.reset(); document.getElementById('deviceProvisionModal')?.classList.remove('hidden'); }

    async function submitDeviceProvision(e) {
        e.preventDefault();
        try {
            await api('api/admin/devices_provision.php', {
                method: 'POST',
                body: {
                    device_id:          document.getElementById('provDeviceId').value.trim(),
                    pairing_code:       document.getElementById('provPairingCode').value.trim(),
                    station_id:         document.getElementById('provStationId').value || null,
                    data_channel_id:    document.getElementById('provDataChannel').value.trim(),
                    data_read_key:      document.getElementById('provDataRead').value.trim(),
                    data_write_key:     document.getElementById('provDataWrite').value.trim(),
                    command_channel_id: document.getElementById('provCmdChannel').value.trim(),
                    command_read_key:   document.getElementById('provCmdRead').value.trim(),
                    command_write_key:  document.getElementById('provCmdWrite').value.trim(),
                }
            });
            toast('Device provisioned', 'success');
            closeModal('deviceProvisionModal');
            loadDevices(devicePage);
        } catch (err) { toast(err.message, 'error'); }
    }

    async function openDeviceEdit(id) {
        try {
            const data = await api('api/admin/devices.php?action=telemetry&id=' + id);
            const d = data.device;
            document.getElementById('editDeviceId').value   = d.id;
            document.getElementById('editDeviceName').value = d.device_id;
            document.getElementById('editStationId').value  = d.station_id || '';
            document.getElementById('editNotes').value      = d.notes || '';
            document.getElementById('editDataChannel').value = d.data_channel_id || '';
            document.getElementById('editDataRead').value    = d.data_read_key || '';
            document.getElementById('editDataWrite').value   = d.data_write_key || '';
            document.getElementById('editCmdChannel').value  = d.command_channel_id || '';
            document.getElementById('editCmdRead').value     = d.command_read_key || '';
            document.getElementById('editCmdWrite').value    = d.command_write_key || '';
            document.getElementById('deviceEditModal').classList.remove('hidden');
        } catch (e) { toast(e.message, 'error'); }
    }

    async function submitDeviceEdit(e) {
        e.preventDefault();
        const id = parseInt(document.getElementById('editDeviceId').value, 10);
        try {
            await api('api/admin/devices.php', {
                method: 'POST',
                body: {
                    action:             'update',
                    id,
                    station_id:         document.getElementById('editStationId').value || null,
                    notes:              document.getElementById('editNotes').value,
                    data_channel_id:    document.getElementById('editDataChannel').value,
                    data_read_key:      document.getElementById('editDataRead').value,
                    data_write_key:     document.getElementById('editDataWrite').value,
                    command_channel_id: document.getElementById('editCmdChannel').value,
                    command_read_key:   document.getElementById('editCmdRead').value,
                    command_write_key:  document.getElementById('editCmdWrite').value,
                }
            });
            toast('Device updated', 'success');
            closeModal('deviceEditModal');
            loadDevices(devicePage);
        } catch (err) { toast(err.message, 'error'); }
    }

    async function showTelemetry(id) {
        const modal = document.getElementById('telemetryModal');
        const body  = document.getElementById('telemetryBody');
        body.innerHTML = 'Loading…';
        modal.classList.remove('hidden');
        try {
            const data = await api('api/admin/devices.php?action=telemetry&id=' + id);
            const d = data.device;
            const live = data.live;
            const readings = data.readings || [];
            body.innerHTML = `
                <div style="margin-bottom:16px;">
                    <strong>${escapeHtml(d.device_id)}</strong>
                    <p style="font-size:12px; color:var(--text-muted);">Owner: ${escapeHtml(d.owner_name || '—')} · Status: ${escapeHtml(d.status)}</p>
                </div>
                ${live && live.field1 != null
                    ? `<div class="stat-card" style="margin-bottom:12px;"><div class="stat-icon green"><i class="fa-solid fa-gas-pump"></i></div><div><strong>${Number(live.field1).toFixed(2)}%</strong><span>Live fuel level</span></div></div>`
                    : '<p style="font-size:12px; margin-bottom:12px;">No live reading.</p>'}
                <h4 style="margin:12px 0 8px; font-size:13px; color:var(--text-muted);">Recent Readings</h4>
                ${readings.length
                    ? `<div style="max-height:300px; overflow-y:auto;"><table class="admin-table" style="font-size:11px;"><thead><tr><th>Time</th><th>%</th><th>Liters</th></tr></thead><tbody>${readings.map(r => `<tr><td>${fmtDateTime(r.recorded_at)}</td><td>${r.fuel_percentage != null ? Number(r.fuel_percentage).toFixed(1) : '—'}</td><td>${r.fuel_liters != null ? Number(r.fuel_liters).toFixed(2) : '—'}</td></tr>`).join('')}</tbody></table></div>`
                    : '<p style="font-size:12px;">No readings.</p>'}`;
        } catch (e) {
            body.innerHTML = `<p style="color:#ef4444;">${escapeHtml(e.message)}</p>`;
        }
    }

    async function forceUnpair(id) {
        if (!confirm('Force-unpair?')) return;
        try { await api('api/admin/devices.php', { method: 'POST', body: { action: 'force_unpair', id } }); toast('Unpaired', 'success'); loadDevices(devicePage); } catch (e) { toast(e.message, 'error'); }
    }

    async function deleteDevice(id) {
        if (!confirm('Delete permanently?')) return;
        try { await api('api/admin/devices.php', { method: 'POST', body: { action: 'delete', id } }); toast('Deleted', 'success'); loadDevices(devicePage); } catch (e) { toast(e.message, 'error'); }
    }

    // ===== REPORTS & SETTINGS =====
    function downloadReport(type) {
        const start = document.getElementById('reportStartDate')?.value || '';
        const end   = document.getElementById('reportEndDate')?.value || '';
        let url = `api/admin/reports.php?type=${type}`;
        if (start && end) url += `&start=${start}&end=${end}`;
        const a = document.createElement('a');
        a.href = url;
        a.download = '';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        toast('Downloading report...', 'success');
    }

    async function loadSettings() {
        try {
            const data = await api('api/admin/settings.php');
            if (!data.success) throw new Error(data.message);
            
            // Populate form fields
            document.getElementById('setCurrency').value = data.settings.currency_symbol || '₱';
            document.getElementById('setTankCap').value  = data.settings.default_tank_liters || '4.2';
            
            // Temporarily remove listener to prevent triggering while setting value
            const maintChk = document.getElementById('setMaintenance');
            maintChk.removeEventListener('change', toggleMaintenanceMode);
            maintChk.checked = data.settings.maintenance_mode === '1';
            maintChk.addEventListener('change', toggleMaintenanceMode);
            
            // --- NEW: Helper function to format JSON details ---
            const formatDetails = (jsonStr) => {
                if (!jsonStr) return '—';
                try {
                    const obj = JSON.parse(jsonStr);
                    let parts = [];
                    
                    if (obj.name) parts.push(`Station: ${obj.name}`);
                    if (obj.device_id) parts.push(`Device: ${obj.device_id}`);
                    if (obj.currency_symbol) parts.push(`Currency: ${obj.currency_symbol}`);
                    if (obj.default_tank_liters) parts.push(`Tank: ${obj.default_tank_liters} L`);
                    if (obj.maintenance_mode !== undefined) {
                        parts.push(`Maintenance: ${obj.maintenance_mode === '1' ? 'ON' : 'OFF'}`);
                    }
                    
                    return parts.length > 0 ? parts.join(' · ') : jsonStr;
                } catch (e) {
                    return jsonStr;
                }
            };

            // Populate Audit Log
            const tbody = document.getElementById('auditLogBody');
            if (!data.audit || !data.audit.length) {
                tbody.innerHTML = '<tr><td colspan="4" class="empty-state">No activity logged yet.</td></tr>';
            } else {
                tbody.innerHTML = data.audit.map(log => `
                    <tr>
                        <td style="font-size:11px;">${fmtDateTime(log.created_at)}</td>
                        <td><strong>${escapeHtml(log.admin_name || 'System')}</strong></td>
                        <td><span class="badge" style="background:rgba(59,130,246,0.15); color:#3b82f6;">${escapeHtml(log.action)}</span></td>
                        <td style="font-size:12px; color:var(--text-muted);">${formatDetails(log.details_json)}</td>
                    </tr>`).join('');
            }
        } catch (e) {
            toast('Failed to load settings: ' + e.message, 'error');
        }
    }

    // --- NEW: Auto-save function for the toggle ---
    async function toggleMaintenanceMode() {
        const isMaintenance = document.getElementById('setMaintenance').checked;
        const payload = {
            currency: document.getElementById('setCurrency').value.trim(),
            tank_cap: document.getElementById('setTankCap').value.trim(),
            maintenance_mode: isMaintenance ? 1 : 0
        };

        try {
            await api('api/admin/settings.php', { method: 'POST', body: payload });
            
            if (isMaintenance) {
                toast('⚠️ System is now UNDER MAINTENANCE.', 'error');
            } else {
                toast('✅ System is LIVE. Regular users can log in.', 'success');
            }
            loadSettings(); // Refresh audit log
        } catch (err) {
            toast(err.message, 'error');
            // Revert the toggle if the save failed
            document.getElementById('setMaintenance').checked = !isMaintenance;
        }
    }

    // --- Keep this for the Currency and Tank Cap form ---
    async function submitSettingsForm(e) {
        e.preventDefault();
        const isMaintenance = document.getElementById('setMaintenance').checked;

        try {
            const payload = {
                currency: document.getElementById('setCurrency').value.trim(),
                tank_cap: document.getElementById('setTankCap').value.trim(),
                maintenance_mode: isMaintenance ? 1 : 0
            };
            
            await api('api/admin/settings.php', { method: 'POST', body: payload });
            toast('Settings saved successfully.', 'success');
            loadSettings(); 
        } catch (err) {
            toast(err.message, 'error');
        }
    }

    // ===== INIT =====
    function init() {
        
                // Add listener for the toggle switch
        const maintChk = document.getElementById('setMaintenance');
        if (maintChk) {
            maintChk.addEventListener('change', toggleMaintenanceMode);
        }
        
        document.getElementById('stationForm')?.addEventListener('submit', submitStationForm);
        document.getElementById('declineForm')?.addEventListener('submit', submitDecline);
        document.getElementById('settingsForm')?.addEventListener('submit', submitSettingsForm);

        document.getElementById('stationSearchAdmin')?.addEventListener('input', debounce(() => loadStations(1), 300));
        document.getElementById('stationStatusFilter')?.addEventListener('change', () => loadStations(1));
        document.getElementById('priceStationSelect')?.addEventListener('change', function () { loadPriceEditor(this.value); });
        document.querySelectorAll('.tab[data-status]').forEach(tab => {
            tab.addEventListener('click', () => {
                document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
                tab.classList.add('active');
                currentRequestTab = tab.dataset.status;
                loadRequests(1);
            });
        });

        document.getElementById('deviceProvisionForm')?.addEventListener('submit', submitDeviceProvision);
        document.getElementById('deviceEditForm')?.addEventListener('submit', submitDeviceEdit);
        document.getElementById('deviceSearchInput')?.addEventListener('input', debounce(() => loadDevices(1), 300));
        document.getElementById('deviceStatusFilter')?.addEventListener('change', () => loadDevices(1));

        document.querySelectorAll('.menu-item[data-target="pageDevices"]').forEach(btn => btn.addEventListener('click', () => loadDevices(1)));
        document.querySelectorAll('.menu-item[data-target="pageStations"]').forEach(btn => btn.addEventListener('click', () => setTimeout(() => { if (adminMap) adminMap.invalidateSize(); }, 300)));
        document.querySelectorAll('.modal-overlay').forEach(m => m.addEventListener('click', (e) => { if (e.target === m && m.id !== 'stationModal') m.classList.add('hidden'); }));

        loadDashboard();
        loadPriceDropdown();
    }
    document.addEventListener('DOMContentLoaded', init);

    return {
        loadDashboard, initMap, loadStations, openStationModal, closeStationModal, deleteStation, jumpToPrices,
        scanMapCenter, locateMe,
        loadPriceDropdown, loadPriceEditor, savePrice, loadRequests, approveRequest, openDecline, closeDecline,
        loadDevices, openProvision: openDeviceProvision, openDeviceEdit, showTelemetry, forceUnpair, deleteDevice,
        downloadReport, loadSettings,
        close: closeModal, toast
    };
})();