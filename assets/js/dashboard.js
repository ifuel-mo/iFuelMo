(function () {
    'use strict';

    const badge = document.getElementById('dashLiveBadge');
    const badgeText = document.getElementById('dashLiveText');
    const gaugeFill = document.getElementById('gaugeFill');
    const percentBig = document.getElementById('fuelPercentBig');
    const litersBig = document.getElementById('fuelLitersBig');
    const rangeEl = document.getElementById('dashRange');
    const tankCapEl = document.getElementById('dashTankCapacity');
    const lastSyncEl = document.getElementById('dashLastSync');
    const lowFuelBanner = document.getElementById('lowFuelBanner');

    const offlineModal = document.getElementById('offlineModal');
    const closeModalBtn = document.getElementById('closeModalBtn');
    const onlineModal = document.getElementById('onlineModal');
    const closeOnlineModalBtn = document.getElementById('closeOnlineModalBtn');

    const DEFAULT_KM_PER_L = 12.8;
    const MAX_ARC_LENGTH = 125;
    const POLL_RATE_MS = 15000;         // poll live data every 15s
    const OFFLINE_THRESHOLD_MS = 25000; // older than 25s → offline

    let isPaired = false;
    let wasOffline = false;
    let forceOfflineMode = false;
    let isFetching = false;
    let mlRate = null;
    let alertThreshold = 25;
    let activeTankLiters = window.IFUELMO_TANK_LITERS || 4.2; 
    let lastValidData = { percent: 0, liters: 0, capacity: activeTankLiters };

    if (closeModalBtn) closeModalBtn.addEventListener('click', () => { offlineModal.classList.add('hidden'); forceOfflineMode = true; });
    if (closeOnlineModalBtn) closeOnlineModalBtn.addEventListener('click', () => { onlineModal.classList.add('hidden'); });

    function showOfflineModal() { if (!wasOffline && offlineModal) { wasOffline = true; offlineModal.classList.remove('hidden'); } }
    function showOnlineModal() { if (onlineModal) { onlineModal.classList.remove('hidden'); setTimeout(() => onlineModal.classList.add('hidden'), 4000); } }
    function hideOfflineModal() { if (offlineModal) offlineModal.classList.add('hidden'); forceOfflineMode = false; }

    function updateUI(percent, liters, tankCapacity, isOnline) {
        if (badge) badge.className = 'live-badge ' + (isOnline ? 'online' : 'offline');
        if (badgeText) badgeText.textContent = isOnline ? 'Live' : 'Offline';

        const displayLiters  = (liters != null) ? Number(liters).toFixed(1) : '0.0';
        const displayPercent = (percent != null) ? Math.round(percent) : 0;

        if (percentBig) percentBig.innerHTML = displayPercent + '<span>%</span>';
        if (litersBig) litersBig.textContent = displayLiters;
        if (tankCapEl && tankCapacity) { tankCapEl.textContent = Number(tankCapacity).toFixed(1); activeTankLiters = Number(tankCapacity); }

        if (gaugeFill) {
            const offset = MAX_ARC_LENGTH - ((displayPercent / 100) * MAX_ARC_LENGTH);
            gaugeFill.style.strokeDashoffset = offset;
            if (displayPercent < alertThreshold) gaugeFill.style.stroke = '#ef4444';
            else if (displayPercent < alertThreshold + 25) gaugeFill.style.stroke = '#eab308';
            else gaugeFill.style.stroke = '#22c55e';
        }

        // --- SMART LOW FUEL MODAL LOGIC ---
        const lowFuelModal = document.getElementById('lowFuelModal');
        
        if (displayPercent > 0 && displayPercent < alertThreshold && isOnline) {
            // Check if we are currently in a Snooze period
            const snoozeUntil = localStorage.getItem('lowFuelSnoozeUntil');
            const now = Date.now();
            
            if (snoozeUntil && now < parseInt(snoozeUntil)) {
                // We are in snooze mode, do not show popup
            } else {
                // Clear the snooze if the time is up
                localStorage.removeItem('lowFuelSnoozeUntil');
                localStorage.removeItem('lastLowFuelAlert');

                // Check if 5 seconds have passed since the last popup (Spam logic)
                const lastAlert = localStorage.getItem('lastLowFuelAlert');
                if (!lastAlert || (now - parseInt(lastAlert)) > 5000) {
                    
                    // Update modal text
                    document.getElementById('alertThresholdText').textContent = alertThreshold;
                    document.getElementById('currentFuelText').textContent = displayPercent;
                    
                    // Show the modal
                    if (lowFuelModal && lowFuelModal.classList.contains('hidden')) {
                        lowFuelModal.classList.remove('hidden');
                        // Record the time we showed it
                        localStorage.setItem('lastLowFuelAlert', now.toString());
                    }
                }
            }
        } else {
            // Fuel is safe (above threshold or 0%)
            if (lowFuelModal) lowFuelModal.classList.add('hidden');
            // Clear all alarms if fuel is back up
            if (displayPercent >= alertThreshold) {
                localStorage.removeItem('lowFuelSnoozeUntil');
                localStorage.removeItem('lastLowFuelAlert');
            }
        }
    }

    // --- SNOOZE FUNCTION ---
    window.snoozeLowFuel = function() {
        const snoozeMs = 5 * 60 * 1000; // 5 minutes in milliseconds
        const snoozeUntil = Date.now() + snoozeMs;
        
        localStorage.setItem('lowFuelSnoozeUntil', snoozeUntil.toString());
        document.getElementById('lowFuelModal').classList.add('hidden');
        
        // Show a toast
        if (window.showCustomToast) {
            window.showCustomToast('⚠️ Low fuel alert snoozed for 5 minutes.', 'error');
        }
    };

    // --- STATION FINDER FUNCTIONS ---
    window.findNearestStation = async function() {
        document.getElementById('lowFuelModal').classList.add('hidden');
        sessionStorage.setItem('lowFuelDismissed', 'true');
        
        // Switch to Map tab
        document.querySelector('.menu-item[data-target="mapPage"]').click();
        
        // Trigger the map's locate and scan logic
        setTimeout(() => {
            document.getElementById('scanNearestBtn').click();
            // Ensure it sorts by nearest
            document.getElementById('userSortOrder').value = 'nearest';
            document.getElementById('userSortOrder').dispatchEvent(new Event('change'));
        }, 500);
    };

    window.findCheapestStation = async function() {
        document.getElementById('lowFuelModal').classList.add('hidden');
        sessionStorage.setItem('lowFuelDismissed', 'true');
        
        // Switch to Map tab
        document.querySelector('.menu-item[data-target="mapPage"]').click();
        
        // Trigger the map's locate and scan logic
        setTimeout(() => {
            document.getElementById('scanNearestBtn').click();
            // Ensure it sorts by cheapest price
            document.getElementById('userSortOrder').value = 'price';
            document.getElementById('userSortOrder').dispatchEvent(new Event('change'));
        }, 500);
    };

    async function refreshMLRate() {
        if (document.hidden) return;
        try {
            const res = await fetch('ml_latest.php', { cache: 'no-store' });
            if (!res.ok) return;
            const data = await res.json();
            if (data && data.available !== false && Number(data.predicted_consumption_rate) > 0) {
                mlRate = Number(data.predicted_consumption_rate);
                if (lastValidData.liters) updateUI(lastValidData.percent, lastValidData.liters, lastValidData.capacity, badge ? badge.classList.contains('online') : true);
            }
        } catch (e) { /* silent */ }
    }

    async function fetchLiveData() {
        if (document.hidden || isFetching) return;
        isFetching = true;
        try {
            const res = await fetch('api/device/latest.php', { cache: 'no-store' });
            const data = await res.json();

            if (data.success && data.paired) {
                isPaired = true;
                if (data.device?.alertThresholdPct != null) alertThreshold = Number(data.device.alertThresholdPct);
                
                if (data.reading && data.reading.created_at) {
                    const tsTime = new Date(data.reading.created_at).getTime();
                    const now = new Date().getTime();
                    const diffSeconds = (now - tsTime) / 1000;
                    
                    // OUT OF RANGE SENSOR CHECK
                    let rawPct = Number(data.reading.fuelPercent);
                    if (rawPct < 0 || rawPct > 100) {
                        console.warn("Sensor out of range:", rawPct);
                        // Retain last valid data, don't update UI
                        if (lastSyncEl) lastSyncEl.textContent = 'Sensor Error';
                        throw new Error('Stale or Invalid');
                    }

                    if (diffSeconds > (OFFLINE_THRESHOLD_MS / 1000)) {
                        // Data is old but valid. Update UI with warning.
                        lastValidData = { percent: rawPct, liters: data.reading.fuelLiters, capacity: data.device.tankLiters };
                        updateUI(lastValidData.percent, lastValidData.liters, lastValidData.capacity, false);
                        if (lastSyncEl) {
                            lastSyncEl.textContent = 'Data may be outdated';
                            lastSyncEl.style.color = '#ef4444';
                        }
                        throw new Error('Stale');
                    }

                    // FRESH DATA
                    lastValidData = { percent: rawPct, liters: data.reading.fuelLiters, capacity: data.device.tankLiters };
                    
                    if (wasOffline) { wasOffline = false; hideOfflineModal(); showOnlineModal(); }
                    if (!forceOfflineMode) updateUI(lastValidData.percent, lastValidData.liters, lastValidData.capacity, true);
                    
                    // SYNC TIME LOGIC
                    if (lastSyncEl) {
                        lastSyncEl.style.color = '#8b92a5'; // Reset color
                        const mins = Math.floor(diffSeconds / 60);
                        if (mins < 1) lastSyncEl.textContent = 'Just now';
                        else if (mins === 1) lastSyncEl.textContent = '1 minute ago';
                        else if (mins < 60) lastSyncEl.textContent = `${mins} minutes ago`;
                        else {
                            const hrs = Math.floor(mins / 60);
                            lastSyncEl.textContent = `${hrs} hours ago`;
                            if (hrs >= 24) {
                                lastSyncEl.textContent = 'Over 24 hours ago';
                                lastSyncEl.style.color = '#ef4444'; // Warning color
                            }
                        }
                    }
                } else {
                    throw new Error('No reading');
                }
            } else {
                isPaired = false;
                throw new Error('Not paired');
            }
        } catch (e) {
            if (isPaired && !forceOfflineMode && e.message !== 'Stale or Invalid') {
                if (badge) badge.className = 'live-badge offline';
                if (badgeText) badgeText.textContent = 'Offline';
                // Don't update the UI values, keep last valid
                if (lastSyncEl && e.message !== 'Stale') {
                    lastSyncEl.textContent = 'Connection Lost';
                    lastSyncEl.style.color = '#ef4444';
                }
                showOfflineModal();
            }
        }
        isFetching = false;
    }

    refreshMLRate();
    fetchLiveData();
    setInterval(fetchLiveData, POLL_RATE_MS);
    setInterval(refreshMLRate, 60000);
})();