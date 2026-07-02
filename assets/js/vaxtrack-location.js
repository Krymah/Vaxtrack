/**
 * VaxTrack location — native mobile app / PWA / WebView.
 * Persists permission in localStorage; silent auto-fetch on return visits.
 */
(function (global) {
    'use strict';

    var STORAGE_KEY = 'vaxtrack_location_granted';
    var LEGACY_SESSION_KEY = 'locationShared';

    function VaxTrackLocation() {}

    function isIOS() {
        return /iPad|iPhone|iPod/.test(navigator.userAgent)
            || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    }

    function isAndroid() {
        return /Android/i.test(navigator.userAgent);
    }

    function isMobileApp() {
        try {
            if (window.matchMedia('(display-mode: standalone)').matches) return true;
            if (window.navigator.standalone === true) return true;
            if (window.Capacitor || window.cordova) return true;
            var ua = navigator.userAgent || '';
            if (/wv\)|WebView/i.test(ua)) return true;
            if (/VaxTrack/i.test(ua)) return true;
            if (isAndroid() && /; wv/.test(ua)) return true;
        } catch (e) { /* ignore */ }
        return isIOS() || isAndroid();
    }

    function isSecureContext() {
        return typeof window.isSecureContext === 'boolean' ? window.isSecureContext : location.protocol === 'https:';
    }

    function settingsHint() {
        if (isIOS()) {
            return 'Open Settings → VaxTrack → Location → choose "While Using the App", then reopen VaxTrack.';
        }
        if (isAndroid()) {
            return 'Open Settings → Apps → VaxTrack → Permissions → Location → Allow, then reopen VaxTrack.';
        }
        if (isMobileApp()) {
            return 'Open your device Settings, allow Location for VaxTrack, then reopen the app.';
        }
        return 'Allow location access in your device settings, then reopen the app.';
    }

    function errorMessage(error) {
        var code = error && (error.code !== undefined ? error.code : error.PERMISSION_DENIED);
        if (code === 1 || code === error.PERMISSION_DENIED) {
            return 'Location access is blocked. ' + settingsHint();
        }
        if (code === 2 || code === error.POSITION_UNAVAILABLE) {
            return 'GPS signal not found. Turn on Location Services on your device and try again.';
        }
        if (code === 3 || code === error.TIMEOUT) {
            return 'Location timed out. Make sure GPS/Location is on and try again.';
        }
        if (!isSecureContext()) {
            return 'Location requires a secure connection (HTTPS). Please use the official VaxTrack app link.';
        }
        return (error && error.message) ? error.message : 'Could not get your location. Please try again.';
    }

    function setStatusClass(el, state) {
        if (!el) return;
        el.className = el.className.replace(/\s*(loading|success|error)\s*/g, ' ').trim() + (state ? ' ' + state : '');
    }

    VaxTrackLocation.prototype.init = function (options) {
        options = options || {};

        var overlay = document.getElementById(options.overlayId || 'vtLocationOverlay');
        var shareBtn = document.getElementById(options.shareBtnId || 'vtShareLocationBtn');
        var skipBtn = document.getElementById(options.skipBtnId || 'vtSkipLocationBtn');
        var statusText = document.getElementById(options.statusId || 'vtLocationStatus');

        if (!overlay || !shareBtn) return;

        var config = {
            page: options.page || 'index',
            apiPath: options.apiPath || 'save_location.php',
            patientId: options.patientId || null,
            email: options.email || null,
            beforeSend: typeof options.beforeSend === 'function' ? options.beforeSend : null,
            redirectUrl: options.redirectUrl || null
        };

        var processing = false;
        var mobileApp = isMobileApp();

        function hideOverlay() { overlay.classList.remove('active'); }
        function showOverlay() { overlay.classList.add('active'); }

        function isGrantedStored() {
            try {
                if (localStorage.getItem(STORAGE_KEY) === 'true') return true;
                if (sessionStorage.getItem(LEGACY_SESSION_KEY) === 'true') {
                    localStorage.setItem(STORAGE_KEY, 'true');
                    return true;
                }
            } catch (e) { /* private mode */ }
            return false;
        }

        function markGranted() {
            try {
                localStorage.setItem(STORAGE_KEY, 'true');
                localStorage.setItem(STORAGE_KEY + '_at', String(Date.now()));
                sessionStorage.setItem(LEGACY_SESSION_KEY, 'true');
            } catch (e) { /* ignore */ }
        }

        function buildPayload(lat, lng, accuracy) {
            var payload = {
                latitude: lat,
                longitude: lng,
                accuracy: accuracy,
                page: config.page,
                silent: true,
                is_app: mobileApp
            };
            if (config.patientId) payload.patient_id = config.patientId;
            if (config.email) payload.email = config.email;

            var emailField = document.getElementById('email') || document.getElementById('fpEmail');
            if (emailField && emailField.value) payload.email = emailField.value.trim();
            if (config.beforeSend) payload = config.beforeSend(payload) || payload;
            return payload;
        }

        function sendLocation(lat, lng, accuracy) {
            return fetch(config.apiPath, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(buildPayload(lat, lng, accuracy))
            }).then(function (r) { return r.json(); }).then(function (data) {
                if (!data.success) throw new Error(data.message || 'Failed to save location');
                return true;
            });
        }

        /** Capacitor native geolocation when available */
        function getCapacitorPosition() {
            if (!window.Capacitor || !window.Capacitor.Plugins || !window.Capacitor.Plugins.Geolocation) {
                return Promise.reject({ code: 0 });
            }
            return window.Capacitor.Plugins.Geolocation.getCurrentPosition({
                enableHighAccuracy: true,
                timeout: 30000
            }).then(function (pos) {
                return {
                    coords: {
                        latitude: pos.coords.latitude,
                        longitude: pos.coords.longitude,
                        accuracy: pos.coords.accuracy
                    }
                };
            });
        }

        /** Progressive fallback for WebView / mobile app GPS */
        function getWebPosition(silent) {
            return new Promise(function (resolve, reject) {
                if (!navigator.geolocation) {
                    reject({ code: 0, message: 'Geolocation is not supported on this device.' });
                    return;
                }

                var strategies = silent
                    ? [
                        { enableHighAccuracy: false, timeout: 20000, maximumAge: 300000 },
                        { enableHighAccuracy: true, timeout: 25000, maximumAge: 60000 }
                    ]
                    : [
                        { enableHighAccuracy: false, timeout: 30000, maximumAge: 60000 },
                        { enableHighAccuracy: true, timeout: 35000, maximumAge: 0 }
                    ];

                function attempt(index) {
                    if (index >= strategies.length) {
                        watchOnce().then(resolve).catch(reject);
                        return;
                    }
                    navigator.geolocation.getCurrentPosition(
                        resolve,
                        function (err) {
                            if (err.code === 1) {
                                reject(err);
                                return;
                            }
                            attempt(index + 1);
                        },
                        strategies[index]
                    );
                }

                function watchOnce() {
                    return new Promise(function (res, rej) {
                        var wid = null;
                        var timer = setTimeout(function () {
                            if (wid !== null) navigator.geolocation.clearWatch(wid);
                            rej({ code: 3 });
                        }, mobileApp ? 25000 : 15000);

                        wid = navigator.geolocation.watchPosition(
                            function (position) {
                                clearTimeout(timer);
                                navigator.geolocation.clearWatch(wid);
                                res(position);
                            },
                            function (err) {
                                clearTimeout(timer);
                                if (wid !== null) navigator.geolocation.clearWatch(wid);
                                rej(err);
                            },
                            { enableHighAccuracy: false, maximumAge: 120000, timeout: 25000 }
                        );
                    });
                }

                attempt(0);
            });
        }

        function getPosition(silent) {
            if (!isSecureContext()) {
                return Promise.reject({ code: 0, message: 'Location requires HTTPS.' });
            }
            return getCapacitorPosition().catch(function () {
                return getWebPosition(silent);
            });
        }

        function handlePosition(position, silent, onSuccess, onError) {
            var lat = position.coords.latitude;
            var lng = position.coords.longitude;
            var accuracy = position.coords.accuracy;

            sendLocation(lat, lng, accuracy)
                .then(function () {
                    markGranted();
                    if (onSuccess) onSuccess(lat, lng);
                })
                .catch(function (err) {
                    if (onError) onError(err);
                });
        }

        function fetchLocation(silent, onSuccess, onError) {
            getPosition(silent)
                .then(function (position) {
                    handlePosition(position, silent, onSuccess, onError);
                })
                .catch(function (error) {
                    if (silent && (error.code === 1 || error.code === error.PERMISSION_DENIED)) {
                        try { localStorage.removeItem(STORAGE_KEY); } catch (e) { /* ignore */ }
                        showOverlay();
                    }
                    if (onError) onError(error);
                });
        }

        function silentAutoFetch() {
            hideOverlay();
            fetchLocation(true, null, function () { /* silent fail */ });
        }

        function redirectIfReturning() {
            if (!config.redirectUrl) return false;
            silentAutoFetch();
            window.location.replace(config.redirectUrl);
            return true;
        }

        function shareLocationInteractive() {
            if (processing) return;
            processing = true;

            if (!isSecureContext()) {
                if (statusText) {
                    statusText.innerHTML = '<i class="bi bi-exclamation-triangle-fill"></i> Location requires a secure connection. Please open VaxTrack from the official app.';
                    setStatusClass(statusText, 'error');
                }
                processing = false;
                return;
            }

            if (statusText) {
                statusText.innerHTML = '<i class="bi bi-hourglass-split"></i> Getting your location...';
                setStatusClass(statusText, 'loading');
            }
            shareBtn.disabled = true;

            fetchLocation(false, function () {
                if (statusText) {
                    statusText.innerHTML = '<i class="bi bi-check-circle-fill"></i> Location shared successfully!';
                    setStatusClass(statusText, 'success');
                }
                setTimeout(hideOverlay, 500);
                processing = false;
                shareBtn.disabled = false;
            }, function (error) {
                if (statusText) {
                    statusText.innerHTML = '<i class="bi bi-exclamation-triangle-fill"></i> ' + errorMessage(error);
                    setStatusClass(statusText, 'error');
                }
                shareBtn.disabled = false;
                processing = false;
            });
        }

        function queryPermission() {
            if (!navigator.permissions || !navigator.permissions.query) {
                return Promise.resolve('prompt');
            }
            return navigator.permissions.query({ name: 'geolocation' })
                .then(function (result) {
                    result.onchange = function () {
                        if (result.state === 'granted') {
                            markGranted();
                            hideOverlay();
                            silentAutoFetch();
                        } else if (result.state === 'denied') {
                            try { localStorage.removeItem(STORAGE_KEY); } catch (e) { /* ignore */ }
                            showOverlay();
                        }
                    };
                    return result.state;
                })
                .catch(function () { return 'prompt'; });
        }

        function bootstrap() {
            hideOverlay();

            if (isGrantedStored()) {
                if (redirectIfReturning()) return;
                silentAutoFetch();
                return;
            }

            queryPermission().then(function (state) {
                if (state === 'granted') {
                    markGranted();
                    if (redirectIfReturning()) return;
                    silentAutoFetch();
                    return;
                }
                if (state === 'denied') {
                    showOverlay();
                    if (statusText) {
                        statusText.innerHTML = '<i class="bi bi-exclamation-triangle-fill"></i> ' + errorMessage({ code: 1 });
                        setStatusClass(statusText, 'error');
                    }
                    return;
                }
                showOverlay();
            });
        }

        shareBtn.addEventListener('click', shareLocationInteractive);

        if (skipBtn) {
            skipBtn.addEventListener('click', function () {
                if (statusText) {
                    statusText.innerHTML = '<i class="bi bi-exclamation-circle-fill"></i> Location is required to use VaxTrack. Tap "Share My Location" above.';
                    setStatusClass(statusText, 'error');
                }
            });
        }

        bootstrap();
    };

    global.VaxTrackLocation = new VaxTrackLocation();
}(window));
