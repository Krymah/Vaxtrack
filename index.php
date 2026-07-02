<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <meta name="mobile-web-app-capable" content="yes" />
  <meta name="apple-mobile-web-app-capable" content="yes" />
  <meta name="theme-color" content="#00C9A7" />
  <link rel="manifest" href="manifest.json" />
  <title>VaxTrack — Community Vaccination Monitoring</title>
  <!-- Fonts & Icons -->
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Syne:wght@700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet" />
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet" />
  <style>
    /* ── reset & vars ── */
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    :root {
      --bg:        #0F1623;
      --bg-2:      #161E2E;
      --bg-card:   rgba(255,255,255,0.04);
      --border:    rgba(255,255,255,0.08);
      --teal:      #00C9A7;
      --teal-dim:  rgba(0,201,167,0.12);
      --lavender:  #8B8FC7;
      --red:       #FF4D6D;
      --white:     #FFFFFF;
      --muted:     rgba(255,255,255,0.45);
      --text:      rgba(255,255,255,0.88);
    }
    html, body {
      height: 100%;
      background: var(--bg);
      color: var(--text);
      font-family: 'DM Sans', sans-serif;
      font-weight: 400;
      overflow-x: hidden;
    }
    /* ── layout ── */
    .page {
      min-height: 100vh;
      display: grid;
      grid-template-columns: 1fr 1fr;
    }
    /* ── left panel ── */
    .left {
      position: relative;
      display: flex;
      flex-direction: column;
      justify-content: center;
      padding: 60px 56px 60px 64px;
      background: var(--bg);
      overflow: hidden;
    }
    .left::before {
      content: '';
      position: absolute;
      inset: 0;
      background:
        radial-gradient(ellipse 60% 50% at 20% 80%, rgba(0,201,167,0.06) 0%, transparent 70%),
        radial-gradient(ellipse 50% 40% at 80% 20%, rgba(139,143,199,0.08) 0%, transparent 70%);
      pointer-events: none;
    }
    .eyebrow {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      font-size: 11px;
      font-weight: 600;
      letter-spacing: 0.15em;
      text-transform: uppercase;
      color: var(--teal);
      margin-bottom: 28px;
    }
    .eyebrow span {
      display: inline-block;
      width: 24px;
      height: 1.5px;
      background: var(--teal);
    }
    .brand {
      font-family: 'Syne', sans-serif;
      font-size: clamp(52px, 5.5vw, 76px);
      font-weight: 800;
      line-height: 1;
      letter-spacing: -0.03em;
      color: var(--white);
      margin-bottom: 8px;
    }
    .brand em {
      font-style: normal;
      color: var(--teal);
    }
    .tagline {
      font-size: 17px;
      font-weight: 300;
      color: var(--muted);
      line-height: 1.6;
      max-width: 380px;
      margin-bottom: 48px;
    }
    .ecg-wrap {
      margin-bottom: 48px;
      position: relative;
    }
    .ecg-svg {
      width: 100%;
      height: 52px;
      overflow: visible;
    }
    .ecg-line {
      fill: none;
      stroke: var(--teal);
      stroke-width: 2;
      stroke-linecap: round;
      stroke-linejoin: round;
      filter: drop-shadow(0 0 6px rgba(0,201,167,0.6));
      stroke-dasharray: 600;
      stroke-dashoffset: 600;
      animation: drawEcg 2.4s cubic-bezier(.4,0,.2,1) 0.4s forwards;
    }
    @keyframes drawEcg {
      to { stroke-dashoffset: 0; }
    }
    .stats {
      display: flex;
      gap: 32px;
    }
    .stat {
      display: flex;
      flex-direction: column;
      gap: 4px;
    }
    .stat-num {
      font-family: 'Syne', sans-serif;
      font-size: 28px;
      font-weight: 700;
      color: var(--white);
      line-height: 1;
    }
    .stat-num span {
      color: var(--teal);
    }
    .stat-label {
      font-size: 12px;
      color: var(--muted);
      font-weight: 500;
      letter-spacing: 0.04em;
    }
    .stat-divider {
      width: 1px;
      background: var(--border);
      align-self: stretch;
    }
    .badges {
      display: flex;
      flex-wrap: wrap;
      gap: 10px;
      margin-top: 44px;
    }
    .badge-pill {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 6px 14px;
      border-radius: 100px;
      border: 1px solid var(--border);
      font-size: 12px;
      font-weight: 500;
      color: var(--muted);
      background: var(--bg-card);
      backdrop-filter: blur(8px);
    }
    .badge-pill i {
      color: var(--teal);
      font-size: 11px;
    }
    .left-footer {
      position: absolute;
      bottom: 28px;
      left: 64px;
      font-size: 11.5px;
      color: rgba(255,255,255,0.2);
      display: flex;
      align-items: center;
      gap: 6px;
    }
    .left-footer i { color: var(--red); font-size: 10px; }
    /* ── right panel ── */
    .right {
      background: var(--bg-2);
      border-left: 1px solid var(--border);
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      padding: 60px 48px;
      gap: 20px;
      position: relative;
      overflow: hidden;
    }
    .right::before {
      content: '';
      position: absolute;
      top: -120px;
      right: -120px;
      width: 380px;
      height: 380px;
      border-radius: 50%;
      background: radial-gradient(circle, rgba(139,143,199,0.06) 0%, transparent 70%);
      pointer-events: none;
    }
    .right-label {
      font-size: 11px;
      font-weight: 600;
      letter-spacing: 0.14em;
      text-transform: uppercase;
      color: var(--muted);
      text-align: center;
      margin-bottom: 8px;
    }
    /* ── portal cards (selection) ── */
    .portal-grid {
      width: 100%;
      max-width: 440px;
      display: flex;
      flex-direction: column;
      gap: 20px;
      transition: all 0.2s;
    }
    .portal {
      width: 100%;
      border: 1px solid var(--border);
      border-radius: 20px;
      background: var(--bg-card);
      backdrop-filter: blur(12px);
      padding: 32px;
      transition: border-color 0.25s, background 0.25s, transform 0.25s, opacity 0.35s, max-height 0.4s, margin 0.2s, padding 0.2s;
      text-decoration: none;
      display: block;
      cursor: pointer;
      opacity: 1;
      max-height: 600px;
      overflow: hidden;
    }
    /* hidden state: fully collapsed & invisible */
    .portal.hidden {
      opacity: 0;
      max-height: 0;
      padding: 0 32px;
      margin: 0;
      border-color: transparent;
      pointer-events: none;
      transform: scale(0.96);
      transition: opacity 0.3s, max-height 0.4s, padding 0.2s, margin 0.2s, transform 0.25s;
    }
    .portal:hover {
      transform: translateY(-4px);
      background: rgba(255,255,255,0.07);
    }
    .portal.admin:hover  { border-color: rgba(139,143,199,0.5); }
    .portal.patient:hover { border-color: rgba(0,201,167,0.5); }
    .portal-head {
      display: flex;
      align-items: center;
      justify-content: space-between;
      margin-bottom: 20px;
    }
    .portal-icon-wrap {
      width: 52px;
      height: 52px;
      border-radius: 14px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 22px;
    }
    .admin .portal-icon-wrap  { background: rgba(139,143,199,0.15); color: var(--lavender); }
    .patient .portal-icon-wrap { background: var(--teal-dim); color: var(--teal); }
    .portal-arrow {
      width: 36px;
      height: 36px;
      border-radius: 50%;
      border: 1px solid var(--border);
      display: flex;
      align-items: center;
      justify-content: center;
      color: var(--muted);
      font-size: 15px;
      transition: background 0.2s, color 0.2s, border-color 0.2s;
    }
    .portal:hover .portal-arrow {
      color: var(--white);
    }
    .admin:hover  .portal-arrow { background: rgba(139,143,199,0.2); border-color: var(--lavender); }
    .patient:hover .portal-arrow { background: var(--teal-dim); border-color: var(--teal); }
    .portal-title {
      font-family: 'Syne', sans-serif;
      font-size: 20px;
      font-weight: 700;
      color: var(--white);
      margin-bottom: 6px;
    }
    .portal-desc {
      font-size: 13.5px;
      color: var(--muted);
      line-height: 1.55;
      margin-bottom: 22px;
    }
    .portal-features {
      display: flex;
      flex-direction: column;
      gap: 9px;
    }
    .feature-row {
      display: flex;
      align-items: center;
      gap: 10px;
      font-size: 13px;
      color: rgba(255,255,255,0.6);
    }
    .feature-dot {
      width: 6px;
      height: 6px;
      border-radius: 50%;
      flex-shrink: 0;
    }
    .admin  .feature-dot { background: var(--lavender); }
    .patient .feature-dot { background: var(--teal); }
    .portal-cta {
      margin-top: 24px;
      padding-top: 20px;
      border-top: 1px solid var(--border);
      display: flex;
      align-items: center;
      justify-content: space-between;
      font-size: 13px;
      font-weight: 600;
    }
    .admin  .portal-cta { color: var(--lavender); }
    .patient .portal-cta { color: var(--teal); }
    /* OR divider (vanishes with cards) */
    .or-divider {
      display: flex;
      align-items: center;
      gap: 12px;
      width: 100%;
      max-width: 400px;
      color: var(--muted);
      font-size: 11px;
      font-weight: 500;
      letter-spacing: 0.1em;
      text-transform: uppercase;
      transition: opacity 0.3s, max-height 0.4s, margin 0.2s;
      opacity: 1;
      max-height: 40px;
      margin: 4px 0;
    }
    .or-divider.hidden {
      opacity: 0;
      max-height: 0;
      margin: 0;
      pointer-events: none;
    }
    .or-divider::before,
    .or-divider::after {
      content: '';
      flex: 1;
      height: 1px;
      background: var(--border);
    }
    /* shift hint: small message while holding shift */
    .shift-hint {
      font-size: 11px;
      color: var(--muted);
      opacity: 0.5;
      letter-spacing: 0.04em;
      transition: opacity 0.2s;
      margin-top: 8px;
      text-align: center;
    }
    .shift-hint.active {
      opacity: 1;
      color: var(--lavender);
    }
    /* Location permission overlay - REQUIRED */
    .location-overlay {
      position: fixed;
      inset: 0;
      background: rgba(15,22,35,0.97);
      backdrop-filter: blur(20px);
      display: none;
      align-items: center;
      justify-content: center;
      z-index: 9999;
      padding: 24px;
    }
    .location-overlay.active {
      display: flex;
    }
    .location-box {
      max-width: 440px;
      width: 100%;
      background: var(--bg-2);
      border: 1px solid var(--border);
      border-radius: 24px;
      padding: 48px 36px 40px;
      text-align: center;
      animation: fadeUp 0.5s ease-out;
      position: relative;
      overflow: hidden;
    }
    .location-box::before {
      content: '';
      position: absolute;
      top: -50%;
      right: -50%;
      width: 100%;
      height: 100%;
      background: radial-gradient(circle, rgba(0,201,167,0.05) 0%, transparent 70%);
      pointer-events: none;
    }
    .location-box .loc-icon {
      font-size: 64px;
      color: var(--teal);
      margin-bottom: 16px;
      display: block;
      animation: pulse 2s ease-in-out infinite;
    }
    @keyframes pulse {
      0%, 100% { transform: scale(1); }
      50% { transform: scale(1.1); }
    }
    .location-box h2 {
      font-family: 'Syne', sans-serif;
      font-size: 26px;
      color: var(--white);
      margin-bottom: 10px;
    }
    .location-box p {
      color: var(--muted);
      font-size: 14px;
      line-height: 1.7;
      margin-bottom: 28px;
    }
    .location-box .btn-location {
      padding: 16px 48px;
      border: none;
      border-radius: 12px;
      background: var(--teal);
      color: var(--bg);
      font-family: 'Syne', sans-serif;
      font-weight: 700;
      font-size: 16px;
      cursor: pointer;
      transition: background 0.25s, transform 0.2s, box-shadow 0.25s;
      touch-action: manipulation;
      width: 100%;
    }
    .location-box .btn-location:hover:not(:disabled) {
      background: #00b89a;
      transform: translateY(-2px);
      box-shadow: 0 8px 32px rgba(0,201,167,0.3);
    }
    .location-box .btn-location:active:not(:disabled) {
      transform: scale(0.97);
    }
    .location-box .btn-location:disabled {
      opacity: 0.6;
      cursor: not-allowed;
    }
    .location-box .btn-location i {
      margin-right: 8px;
    }
    .location-box .status-text {
      font-size: 13px;
      margin-top: 16px;
      min-height: 24px;
      color: var(--muted);
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
    }
    .location-box .status-text.success { color: var(--teal); }
    .location-box .status-text.error { color: var(--red); }
    .location-box .status-text.loading { color: var(--lavender); }
    .location-box .btn-skip {
      display: inline-block;
      margin-top: 12px;
      color: var(--muted);
      font-size: 13px;
      background: none;
      border: none;
      cursor: pointer;
      text-decoration: underline;
      transition: color 0.2s;
      padding: 8px;
    }
    .location-box .btn-skip:hover {
      color: var(--white);
    }
    .location-box .required-badge {
      display: inline-block;
      background: rgba(255,77,109,0.12);
      color: var(--red);
      padding: 4px 16px;
      border-radius: 100px;
      font-size: 11px;
      font-weight: 600;
      letter-spacing: 0.04em;
      text-transform: uppercase;
      margin-bottom: 16px;
    }

    .fade-up {
      opacity: 0;
      transform: translateY(24px);
      animation: fadeUp 0.6s cubic-bezier(.4,0,.2,1) forwards;
    }
    .fade-up:nth-child(1) { animation-delay: 0.1s; }
    .fade-up:nth-child(2) { animation-delay: 0.2s; }
    .fade-up:nth-child(3) { animation-delay: 0.3s; }
    .fade-up:nth-child(4) { animation-delay: 0.4s; }
    .fade-up:nth-child(5) { animation-delay: 0.5s; }
    .fade-up:nth-child(6) { animation-delay: 0.6s; }
    @keyframes fadeUp {
      to { opacity: 1; transform: translateY(0); }
    }
    @media (prefers-reduced-motion: reduce) {
      .ecg-line { animation: none; stroke-dashoffset: 0; }
      .fade-up  { animation: none; opacity: 1; transform: none; }
      .portal   { transition: none; }
      .location-box .loc-icon { animation: none; }
    }
    /* ── responsive ── */
    @media (max-width: 900px) {
      .page {
        grid-template-columns: 1fr;
      }
      .left {
        padding: 48px 28px 40px;
        text-align: center;
        align-items: center;
      }
      .tagline { max-width: 100%; }
      .left-footer { left: 50%; transform: translateX(-50%); white-space: nowrap; }
      .right {
        border-left: none;
        border-top: 1px solid var(--border);
        padding: 40px 24px 60px;
      }
      .portal-grid { max-width: 100%; }
      .location-box { padding: 32px 24px; }
      .location-box .loc-icon { font-size: 48px; }
      .location-box h2 { font-size: 22px; }
    }
    @media (max-width: 480px) {
      .location-box { padding: 24px 16px; }
      .location-box .loc-icon { font-size: 40px; }
      .location-box h2 { font-size: 18px; }
      .location-box p { font-size: 13px; }
      .location-box .btn-location { padding: 14px 24px; font-size: 15px; }
    }
  </style>
</head>
<body>

<!-- Location Permission Overlay - shown only on first visit -->
<div class="location-overlay" id="locationOverlay">
  <div class="location-box">
    <span class="required-badge"><i class="bi bi-shield-lock"></i> Required</span>
    <span class="loc-icon"><i class="bi bi-geo-alt-fill"></i></span>
    <h2>Share Your Location</h2>
    <p>VaxTrack needs your location to monitor immunization coverage in your area. Tap the button below — your phone will ask to allow location for this app.</p>
    <button class="btn-location" id="shareLocationBtn">
      <i class="bi bi-check-circle"></i> Share My Location
    </button>
    <div class="status-text" id="locationStatus">
      <i class="bi bi-info-circle"></i> Tap the button — your device will ask to allow location
    </div>
    <button class="btn-skip" id="skipLocationBtn" style="display:none;">I'll share later</button>
  </div>
</div>

<div class="page">

  <!-- ── LEFT ── -->
  <div class="left">
    <div class="eyebrow fade-up"><span></span> Health Information System</div>
    <h1 class="brand fade-up">Vax<em>Track</em></h1>
    <p class="tagline fade-up">
      A unified platform for tracking community immunization — from first dose to full coverage.
    </p>
    <div class="ecg-wrap fade-up">
      <svg class="ecg-svg" viewBox="0 0 480 52" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="none">
        <path class="ecg-line" d="
          M0,26 L48,26 L60,26 L66,10 L72,42 L78,4 L84,48 L90,26
          L140,26 L152,26 L158,10 L164,42 L170,4 L176,48 L182,26
          L232,26 L244,26 L250,10 L256,42 L262,4 L268,48 L274,26
          L480,26
        "/>
      </svg>
    </div>
    <div class="stats fade-up">
      <div class="stat">
        <div class="stat-num">98<span>%</span></div>
        <div class="stat-label">Record Accuracy</div>
      </div>
      <div class="stat-divider"></div>
      <div class="stat">
        <div class="stat-num">24<span>/7</span></div>
        <div class="stat-label">System Uptime</div>
      </div>
      <div class="stat-divider"></div>
      <div class="stat">
        <div class="stat-num">12<span>+</span></div>
        <div class="stat-label">Vaccine Types</div>
      </div>
    </div>
    <div class="badges fade-up">
      <div class="badge-pill"><i class="bi bi-shield-check"></i> Secure Records</div>
      <div class="badge-pill"><i class="bi bi-bell"></i> Auto Reminders</div>
      <div class="badge-pill"><i class="bi bi-bar-chart-line"></i> Coverage Reports</div>
      <div class="badge-pill"><i class="bi bi-file-earmark-check"></i> Certificates</div>
    </div>
    <div class="left-footer">
      <i class="bi bi-heart-fill"></i> Ensuring Community Health Through Technology
    </div>
  </div>

  <!-- ── RIGHT ── -->
  <div class="right">
    <p class="right-label fade-up">Choose your portal</p>

    <!-- portal grid -->
    <div class="portal-grid fade-up" id="portalGrid">

      <!-- Admin card -->
      <a href="admin/index.php" class="portal admin" id="adminCard">
        <div class="portal-head">
          <div class="portal-icon-wrap"><i class="bi bi-shield-lock-fill"></i></div>
          <div class="portal-arrow"><i class="bi bi-arrow-right"></i></div>
        </div>
        <div class="portal-title">Admin Portal</div>
        <div class="portal-desc">Manage patients, vaccines, schedules, and generate detailed coverage reports.</div>
        <div class="portal-features">
          <div class="feature-row"><span class="feature-dot"></span> Patient Records Management</div>
          <div class="feature-row"><span class="feature-dot"></span> Vaccine Inventory Control</div>
          <div class="feature-row"><span class="feature-dot"></span> Schedule &amp; Appointment Management</div>
          <div class="feature-row"><span class="feature-dot"></span> Analytics &amp; Coverage Reports</div>
        </div>
        <div class="portal-cta">
          Access Admin Portal
          <i class="bi bi-arrow-up-right"></i>
        </div>
      </a>

      <!-- OR divider -->
      <div class="or-divider" id="orDivider">or</div>

      <!-- Patient -->
      <a href="patient/portal.php" class="portal patient" id="patientCard">
        <div class="portal-head">
          <div class="portal-icon-wrap"><i class="bi bi-person-badge-fill"></i></div>
          <div class="portal-arrow"><i class="bi bi-arrow-right"></i></div>
        </div>
        <div class="portal-title">Patient Portal</div>
        <div class="portal-desc">View your vaccination history, upcoming schedules, and download certificates.</div>
        <div class="portal-features">
          <div class="feature-row"><span class="feature-dot"></span> View Vaccination Records</div>
          <div class="feature-row"><span class="feature-dot"></span> Upcoming Schedule &amp; Status</div>
          <div class="feature-row"><span class="feature-dot"></span> Download Vaccination Certificate</div>
          <div class="feature-row"><span class="feature-dot"></span> Dose History &amp; Reminders</div>
        </div>
        <div class="portal-cta">
          Access Patient Portal
          <i class="bi bi-arrow-up-right"></i>
        </div>
      </a>
    </div>

    <div class="shift-hint" id="shiftHint"></div>
  </div>
</div>

<script>
(function() {
  'use strict';

  const adminCard = document.getElementById('adminCard');
  const patientCard = document.getElementById('patientCard');
  const orDivider = document.getElementById('orDivider');
  const shiftHint = document.getElementById('shiftHint');

  // Admin starts hidden
  adminCard.classList.add('hidden');
  orDivider.classList.add('hidden');

  let shiftTimer = null;
  let shiftHeldTime = 0;

  function revealAdmin() {
    adminCard.classList.remove('hidden');
    orDivider.classList.remove('hidden');
    shiftHint.textContent = '✓ Admin portal revealed';
    shiftHint.classList.add('active');
  }

  function clearShiftTimer() {
    if (shiftTimer) {
      clearInterval(shiftTimer);
      shiftTimer = null;
    }
    shiftHeldTime = 0;
  }

  function startShiftHold() {
    if (shiftTimer) return;
    shiftHeldTime = 0;
    shiftTimer = setInterval(() => {
      shiftHeldTime += 100;
      if (shiftHeldTime < 3000) {
        const progress = Math.floor((shiftHeldTime / 3000) * 100);
        shiftHint.textContent = `Hold ⇧ Shift ${Math.floor((3000 - shiftHeldTime)/1000)}s ... ${progress}%`;
        shiftHint.classList.add('active');
      }
      if (shiftHeldTime >= 3000) {
        revealAdmin();
        clearShiftTimer();
      }
    }, 100);
  }

  document.addEventListener('keydown', function(e) {
    if (e.key === 'Shift') {
      if (!adminCard.classList.contains('hidden')) return;
      if (!shiftTimer) {
        startShiftHold();
      }
      e.preventDefault();
    }
  });

  document.addEventListener('keyup', function(e) {
    if (e.key === 'Shift') {
      if (shiftTimer) {
        clearShiftTimer();
        if (adminCard.classList.contains('hidden')) {
          shiftHint.textContent = 'Hold ⇧ Shift 3s to reveal Admin';
          shiftHint.classList.remove('active');
        }
      }
    }
  });

  patientCard.classList.remove('hidden');

  adminCard.addEventListener('click', function(e) {
    if (adminCard.classList.contains('hidden')) {
      e.preventDefault();
    }
  });

})();
</script>

<script src="assets/js/vaxtrack-location.js"></script>
<script>
(function () {
  var stayOnHome = /[?&]stay=1(?:&|$)/.test(window.location.search);
  VaxTrackLocation.init({
    page: 'index',
    apiPath: 'save_location.php',
    overlayId: 'locationOverlay',
    shareBtnId: 'shareLocationBtn',
    skipBtnId: 'skipLocationBtn',
    statusId: 'locationStatus',
    redirectUrl: stayOnHome ? null : 'patient/portal.php'
  });
})();
</script>

</body>
</html>