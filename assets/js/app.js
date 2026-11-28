(function() {
    'use strict';

    window.togglePasswordVisibility = function(inputId, iconId) {
        const input = document.getElementById(inputId);
        const icon = document.getElementById(iconId);
        if (input.type === 'password') {
            input.type = 'text';
            icon.classList.remove('fa-eye');
            icon.classList.add('fa-eye-slash');
        } else {
            input.type = 'password';
            icon.classList.remove('fa-eye-slash');
            icon.classList.add('fa-eye');
        }
    };

    const menuToggle = document.getElementById('menuToggle');
    const sideMenu = document.getElementById('sideMenu');
    const menuOverlay = document.getElementById('menuOverlay');
    const menuItems = document.querySelectorAll('.menu-item');
    const pages = document.querySelectorAll('.page');

    function toggleMenu() {
        if(!sideMenu) return;
        sideMenu.classList.toggle('open');
        menuOverlay.classList.toggle('active');
    }

    if (menuToggle) menuToggle.addEventListener('click', toggleMenu);
    if (menuOverlay) menuOverlay.addEventListener('click', toggleMenu);

    menuItems.forEach(btn => {
        btn.addEventListener('click', () => {
            pages.forEach(p => p.classList.remove('active'));
            const targetId = btn.dataset.target;
            const targetPage = document.getElementById(targetId);
            if (targetPage) targetPage.classList.add('active');

            menuItems.forEach(b => b.classList.remove('active'));
            btn.classList.add('active');

            toggleMenu();

            if (targetId === 'mapPage' && typeof window.initMapOnDemand === 'function') {
                setTimeout(window.initMapOnDemand, 300);
            }
        });
    });

    const loginPage = document.getElementById('loginPage');
    const registerPage = document.getElementById('registerPage');
    const mainApp = document.getElementById('mainApp');
    const loginForm = document.getElementById('loginForm');
    const loginError = document.getElementById('loginError');
    const registerError = document.getElementById('registerError');

    if (document.getElementById('gotoRegister')) {
        document.getElementById('gotoRegister').addEventListener('click', () => {
            loginPage.classList.remove('active');
            registerPage.classList.add('active');
        });
    }
    if (document.getElementById('gotoLogin')) {
        document.getElementById('gotoLogin').addEventListener('click', () => {
            registerPage.classList.remove('active');
            loginPage.classList.add('active');
        });
    }

    function showMainApp() {
        loginPage.classList.remove('active');
        registerPage.classList.remove('active');
        mainApp.classList.add('active');
    }

    if (loginForm) {
        loginForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            loginError.style.display = 'none';
            const fd = new FormData();
            fd.append('action', 'login');
            fd.append('email', document.getElementById('loginEmail').value.trim());
            fd.append('password', document.getElementById('loginPassword').value.trim());
            
            try {
                const res = await fetch('index.php', { method: 'POST', body: fd });
                const data = await res.json();
                
                if (data.success) {
                    if (data.is_admin) {
                        window.location.href = 'admin.php';
                    } else {
                        showMainApp();
                        setTimeout(() => location.reload(), 300); 
                    }
                } else {
                    loginError.textContent = data.message || 'Login failed';
                    loginError.style.display = 'block';
                }
            } catch {
                loginError.textContent = 'Connection error';
                loginError.style.display = 'block';
            }
        });
    }

    const pairForm = document.getElementById('pairDeviceForm');
    if (pairForm) {
        pairForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const btn = pairForm.querySelector('button');
            const msg = document.getElementById('pairMsg');
            
            const deviceId = document.getElementById('deviceIdInput').value.trim().toLowerCase();
            const pairingCode = document.getElementById('pairingCodeInput').value.trim();

            if (deviceId === '' || pairingCode === '') {
                msg.style.color = '#ef4444';
                msg.textContent = 'Please fill in both fields.';
                return;
            }

            const originalBtnText = btn.textContent;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Connecting to ESP32...';
            msg.style.color = '#fff';
            msg.textContent = 'Pinging device, please wait...';

            try {
                const res = await fetch('api/device/pair.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ deviceID: deviceId, pairingCode: pairingCode })
                });
                const data = await res.json();

                if (data.success) {
                    msg.style.color = '#22c55e';
                    msg.textContent = 'Device successfully connected!';
                    setTimeout(() => location.reload(), 1000);
                } else {
                    msg.style.color = '#ef4444';
                    msg.innerHTML = `<i class="fas fa-exclamation-triangle"></i> ${data.message}`;
                    btn.disabled = false;
                    btn.textContent = originalBtnText;
                }
            } catch (err) {
                msg.style.color = '#ef4444';
                msg.textContent = 'Network error. Please try again.';
                btn.disabled = false;
                btn.textContent = originalBtnText;
            }
        });
    }
})();