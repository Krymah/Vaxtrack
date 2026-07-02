<?php
/**
 * Mobile-friendly location permission overlay for patient panel / PWA pages.
 *
 * Before including, set:
 *   $locationPage        — e.g. 'patient/dashboard.php'
 *   $locationApiPath     — e.g. '../save_location.php'
 *   $locationAssetsPath  — e.g. '../assets/js/vaxtrack-location.js'
 *   $locationPatientId   — optional logged-in patient id
 *   $locationEmail       — optional email for tracking
 */
$locationPage = $locationPage ?? 'patient/portal.php';
$locationApiPath = $locationApiPath ?? '../save_location.php';
$locationAssetsPath = $locationAssetsPath ?? '../assets/js/vaxtrack-location.js';
$locationPatientId = isset($locationPatientId) ? (int) $locationPatientId : null;
$locationEmail = $locationEmail ?? null;
?>
<style>
.vt-location-overlay {
    position: fixed;
    inset: 0;
    background: rgba(15,22,35,0.97);
    backdrop-filter: blur(20px);
    -webkit-backdrop-filter: blur(20px);
    display: none;
    align-items: center;
    justify-content: center;
    z-index: 9999;
    padding: max(16px, env(safe-area-inset-top)) 16px max(16px, env(safe-area-inset-bottom));
}
.vt-location-overlay.active { display: flex; }
.vt-location-box {
    max-width: 440px;
    width: 100%;
    background: #161E2E;
    border: 1px solid rgba(255,255,255,0.08);
    border-radius: 24px;
    padding: 40px 28px 32px;
    text-align: center;
    animation: vtLocFadeUp 0.35s ease-out;
}
@keyframes vtLocFadeUp {
    from { opacity: 0; transform: translateY(12px); }
    to { opacity: 1; transform: translateY(0); }
}
.vt-location-box .vt-loc-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: rgba(255,77,109,0.12);
    color: #FF4D6D;
    padding: 4px 16px;
    border-radius: 100px;
    font-size: 11px;
    font-weight: 600;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    margin-bottom: 16px;
}
.vt-location-box .vt-loc-icon {
    font-size: clamp(40px, 12vw, 64px);
    color: #00C9A7;
    margin-bottom: 12px;
    display: block;
    animation: vtLocPulse 2s ease-in-out infinite;
}
@keyframes vtLocPulse {
    0%, 100% { transform: scale(1); }
    50% { transform: scale(1.08); }
}
.vt-location-box h2 {
    font-family: 'Syne', 'Inter', sans-serif;
    font-size: clamp(18px, 5vw, 26px);
    color: #fff;
    margin-bottom: 10px;
}
.vt-location-box p {
    color: rgba(255,255,255,0.45);
    font-size: clamp(13px, 3.5vw, 14px);
    line-height: 1.7;
    margin-bottom: 24px;
}
.vt-location-box .vt-btn-location {
    width: 100%;
    padding: 16px 24px;
    border: none;
    border-radius: 12px;
    background: #00C9A7;
    color: #0F1623;
    font-family: 'Syne', 'Inter', sans-serif;
    font-weight: 700;
    font-size: 16px;
    cursor: pointer;
    touch-action: manipulation;
    min-height: 52px;
}
.vt-location-box .vt-btn-location:disabled { opacity: 0.6; cursor: not-allowed; }
.vt-location-box .vt-status-text {
    font-size: 13px;
    margin-top: 14px;
    min-height: 24px;
    color: rgba(255,255,255,0.45);
}
.vt-location-box .vt-status-text.success { color: #00C9A7; }
.vt-location-box .vt-status-text.error { color: #FF4D6D; }
.vt-location-box .vt-status-text.loading { color: #8B8FC7; }
.vt-location-box .vt-btn-skip {
    display: inline-block;
    margin-top: 12px;
    color: rgba(255,255,255,0.45);
    font-size: 13px;
    background: none;
    border: none;
    cursor: pointer;
    text-decoration: underline;
    padding: 8px;
    touch-action: manipulation;
}
@media (prefers-reduced-motion: reduce) {
    .vt-location-box .vt-loc-icon { animation: none; }
    .vt-location-box { animation: none; }
}
</style>

<div class="vt-location-overlay" id="vtLocationOverlay">
    <div class="vt-location-box">
        <span class="vt-loc-badge"><i class="bi bi-shield-lock"></i> Required</span>
        <span class="vt-loc-icon"><i class="bi bi-geo-alt-fill"></i></span>
        <h2>Share Your Location</h2>
        <p>VaxTrack needs your location to monitor immunization coverage in your area. Tap the button below — your phone will ask to allow location for this app.</p>
        <button type="button" class="vt-btn-location" id="vtShareLocationBtn">
            <i class="bi bi-check-circle"></i> Share My Location
        </button>
        <div class="vt-status-text" id="vtLocationStatus">
            <i class="bi bi-info-circle"></i> Tap the button — your device will ask to allow location
        </div>
        <button type="button" class="vt-btn-skip" id="vtSkipLocationBtn" style="display:none;">I'll share later</button>
    </div>
</div>

<script src="<?= htmlspecialchars($locationAssetsPath) ?>"></script>
<script>
VaxTrackLocation.init({
    page: <?= json_encode($locationPage) ?>,
    apiPath: <?= json_encode($locationApiPath) ?>,
    patientId: <?= json_encode($locationPatientId) ?>,
    email: <?= json_encode($locationEmail) ?>,
    overlayId: 'vtLocationOverlay',
    shareBtnId: 'vtShareLocationBtn',
    skipBtnId: 'vtSkipLocationBtn',
    statusId: 'vtLocationStatus'
});
</script>
