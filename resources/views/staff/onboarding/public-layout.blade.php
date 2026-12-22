<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#10275c">
<title>@yield('title', 'Staff onboarding') | Chabrin Agencies Limited</title>
{{-- The same tab icons as the signed-in app (the CAL badge), plus the one a phone uses on its home screen --}}
<link rel="icon" type="image/x-icon" href="{{ asset('assets/images/favicon.ico') }}?v=2">
<link rel="icon" type="image/png" sizes="32x32" href="{{ asset('assets/images/favicon-32x32.png') }}?v=2">
<link rel="icon" type="image/png" sizes="16x16" href="{{ asset('assets/images/favicon-16x16.png') }}?v=2">
<link rel="apple-touch-icon" sizes="180x180" href="{{ asset('assets/images/apple-touch-icon.png') }}?v=2">
{{--
    The public pages an invited staff member sees (the form, the thank-you and the "link not available" page). They are outside the
    signed-in app, so this is a small stylesheet of its own in Chabrin's navy and cyan, and it also supplies the handful of utility
    classes the shared Add Staff partials (citizenship, disability, signature, data notice) and their scripts use, such as d-none.
--}}
<style>
:root {
    --navy: #10275c; --navy-dark: #091a40; --cyan: #0798cc; --cyan-dark: #0579aa;
    --ink: #1b2b4b; --muted: #5d6b85; --line: #dbe4f0; --soft: #f3f7fc; --page: #eef3f9;
    --danger: #c0392b; --danger-soft: #fdf0ee; --success: #1e8e5a; --success-soft: #e8f6ef;
}
* { box-sizing: border-box; }
html { scroll-behavior: smooth; scroll-padding-top: 76px; }
body { margin: 0; background: var(--page); color: var(--ink); font: 16px/1.55 'Inter', 'Segoe UI', system-ui, -apple-system, Arial, sans-serif; -webkit-font-smoothing: antialiased; }
a { color: var(--cyan-dark); }
img { max-width: 100%; }
[hidden] { display: none !important; }

/* ---- the shared utility classes the partials and scripts use ---- */
.d-none { display: none !important; }
.d-block { display: block !important; }
.d-flex { display: flex !important; }
.align-items-center { align-items: center; }
.justify-content-between { justify-content: space-between; }
.flex-shrink-0 { flex-shrink: 0; }
.gap-1 { gap: 4px; }
.text-truncate { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.text-muted { color: var(--muted); }
.text-danger { color: var(--danger); }
.text-success { color: var(--success); }
.small { font-size: .875rem; }
.fw-semibold { font-weight: 600; }
.bg-white { background: #fff; }
.border { border: 1px solid var(--line); }
.rounded { border-radius: 10px; }
.mb-2 { margin-bottom: 8px; } .mb-3 { margin-bottom: 14px; } .mt-2 { margin-top: 8px; } .mt-4 { margin-top: 24px; } .me-2 { margin-right: 8px; }
.p-2 { padding: 8px; } .p-3 { padding: 16px; } .ps-3 { padding-left: 22px; }
.material-symbols-outlined { display: none; }

.row { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 18px 16px; }
.row > .mb-3 { margin-bottom: 0; }
.col-12 { grid-column: span 12; } .col-md-3 { grid-column: span 3; } .col-md-4 { grid-column: span 4; } .col-md-6 { grid-column: span 6; } .col-md-8 { grid-column: span 8; }
@media (max-width: 760px) { .col-md-3, .col-md-4, .col-md-6, .col-md-8 { grid-column: span 12; } }

/* ---- fields ---- */
.form-label { display: block; margin: 0 0 6px; font-weight: 600; font-size: .875rem; color: var(--ink); }
.form-label:has(+ [required]):not(:has(.text-danger))::after { content: '\00a0*'; color: var(--danger); }
.form-control, .form-select { display: block; width: 100%; height: 46px; padding: 0 13px; border: 1px solid #c3d0e3; border-radius: 10px; background: #fff; color: var(--ink); font: inherit; transition: border-color .15s, box-shadow .15s, background .15s; }
.form-select { appearance: none; padding-right: 38px; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%235d6b85' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E"); background-repeat: no-repeat; background-position: right 13px center; }
input[list].form-control { background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%235d6b85' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E"); background-repeat: no-repeat; background-position: right 13px center; padding-right: 38px; }
.form-control::placeholder { color: #93a0b8; }
.form-control:hover, .form-select:hover { border-color: #9db3d1; }
.form-control:focus, .form-select:focus { outline: 0; border-color: var(--cyan); box-shadow: 0 0 0 4px rgba(7, 152, 204, .18); }
input[type=file].form-control { height: auto; padding: 8px 10px; background: var(--soft); border-style: dashed; cursor: pointer; }
input[type=file].form-control::file-selector-button { margin-right: 12px; padding: 7px 14px; border: 0; border-radius: 8px; background: var(--navy); color: #fff; font: inherit; font-size: .8125rem; font-weight: 600; cursor: pointer; }
input[type=file].form-control::file-selector-button:hover { background: var(--navy-dark); }
.form-control.is-invalid, .form-select.is-invalid, .form-control:has(+ .error), .form-select:has(+ .error) { border-color: var(--danger); background-color: var(--danger-soft); }
.form-control.is-invalid:focus, .form-select.is-invalid:focus { box-shadow: 0 0 0 4px rgba(192, 57, 43, .15); }
small { display: block; margin-top: 5px; color: var(--muted); font-size: .8125rem; }
.error, .invalid-feedback { display: block; margin-top: 5px; color: var(--danger); font-size: .8125rem; font-weight: 600; }
.invalid-feedback:not(.d-block) { display: none; }
.is-invalid ~ .invalid-feedback { display: block; }
.error::before { content: '!'; display: inline-flex; align-items: center; justify-content: center; width: 15px; height: 15px; margin-right: 6px; border-radius: 50%; background: var(--danger); color: #fff; font-size: 11px; line-height: 1; }
.form-check { display: flex; align-items: flex-start; gap: 12px; margin-top: 14px; }
.form-check-input { flex: 0 0 22px; width: 22px; height: 22px; margin: 1px 0 0; accent-color: var(--navy); cursor: pointer; }
.form-check-label { cursor: pointer; font-weight: 600; }

/* ---- buttons and notices ---- */
.btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 10px 18px; border: 1px solid transparent; border-radius: 10px; background: #fff; font: inherit; font-weight: 600; text-decoration: none; cursor: pointer; transition: transform .15s, box-shadow .15s, background .15s; }
.btn-sm { padding: 5px 11px; font-size: .8125rem; }
.btn-primary { background: linear-gradient(135deg, var(--cyan), #087fba); color: #fff; box-shadow: 0 6px 16px rgba(7, 152, 204, .28); }
.btn-primary:hover { background: linear-gradient(135deg, var(--cyan-dark), var(--navy)); transform: translateY(-1px); }
.btn-primary:disabled { opacity: .75; cursor: progress; transform: none; }
.btn-outline-primary { border-color: var(--cyan); color: var(--cyan-dark); }
.btn-outline-success { border-color: var(--success); color: var(--success); }
.alert { padding: 14px 16px; border: 1px solid transparent; border-radius: 12px; }
.alert-danger { background: var(--danger-soft); border-color: #f1c6c0; color: #8a2216; }
.alert-info { background: #e8f4fb; border-color: #c4e2f2; color: #0b4a6e; }
button:focus-visible, a:focus-visible, input:focus-visible, select:focus-visible { outline: 3px solid rgba(7, 152, 204, .45); outline-offset: 2px; }

/* ---- the page frame ---- */
.ob-top { background: #fff; border-bottom: 1px solid var(--line); position: relative; }
.ob-top::after { content: ''; position: absolute; left: 0; right: 0; bottom: -1px; height: 3px; background: linear-gradient(90deg, var(--navy), var(--cyan)); }
.ob-top-inner { max-width: 1120px; margin: 0 auto; padding: 12px 20px; display: flex; align-items: center; justify-content: space-between; gap: 16px; }
.ob-logo { display: block; height: 44px; width: auto; }
.ob-secure { display: inline-flex; align-items: center; gap: 7px; padding: 6px 13px; border-radius: 999px; background: var(--soft); border: 1px solid var(--line); color: var(--navy); font-size: .8125rem; font-weight: 600; white-space: nowrap; }
.ob-secure svg { width: 15px; height: 15px; }
.ob-hero { background: linear-gradient(135deg, var(--navy-dark), var(--navy) 55%, #0b6aa0); color: #fff; }
.ob-hero-inner { max-width: 1120px; margin: 0 auto; padding: 38px 20px 56px; display: grid; grid-template-columns: minmax(0, 1.25fr) minmax(0, 1fr); gap: 32px; align-items: center; }
.ob-eyebrow { margin: 0 0 8px; color: #7fd3f1; font-size: .8125rem; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; }
.ob-hero h1 { margin: 0 0 12px; font-size: clamp(1.7rem, 3.4vw, 2.35rem); line-height: 1.15; font-weight: 800; }
.ob-hero p { margin: 0; color: #d6e3f6; max-width: 54ch; }
.ob-for { margin-top: 18px; display: inline-flex; flex-wrap: wrap; gap: 6px 14px; padding: 9px 14px; border-radius: 10px; background: rgba(255, 255, 255, .1); font-size: .875rem; color: #fff; }
.ob-for strong { font-weight: 700; }
.ob-ready { padding: 20px 22px; border-radius: 16px; background: rgba(255, 255, 255, .1); border: 1px solid rgba(255, 255, 255, .22); backdrop-filter: blur(4px); }
.ob-ready h2 { margin: 0 0 10px; font-size: 1rem; font-weight: 700; color: #fff; }
.ob-ready ul { margin: 0; padding: 0; list-style: none; display: grid; gap: 8px; }
.ob-ready li { position: relative; padding-left: 28px; color: #e6effa; font-size: .9375rem; }
.ob-ready li::before { content: ''; position: absolute; left: 0; top: 3px; width: 18px; height: 18px; border-radius: 50%; background: var(--cyan) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='3.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M5 12.5l4.5 4.5L19 7.5'/%3E%3C/svg%3E") center / 11px no-repeat; }
.ob-main { max-width: 1120px; margin: -28px auto 0; padding: 0 20px 40px; position: relative; }
.ob-footer { max-width: 1120px; margin: 0 auto; padding: 8px 20px 36px; text-align: center; color: var(--muted); font-size: .8125rem; }
.ob-footer strong { color: var(--navy); }

.ob-layout { display: grid; grid-template-columns: 250px minmax(0, 1fr); gap: 24px; align-items: start; }
.ob-aside { position: sticky; top: 16px; }
.ob-progress { padding: 18px; border-radius: 16px; background: #fff; border: 1px solid var(--line); box-shadow: 0 10px 28px rgba(16, 39, 92, .07); }
.ob-progress-top { display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 8px; font-size: .8125rem; color: var(--muted); }
.ob-progress-top strong { color: var(--navy); font-size: 1.05rem; }
.ob-bar { height: 8px; border-radius: 999px; background: #e4ecf7; overflow: hidden; }
.ob-bar span { display: block; height: 100%; width: 0; border-radius: inherit; background: linear-gradient(90deg, var(--cyan), var(--navy)); transition: width .35s ease; }
.ob-steps { margin: 14px 0 0; padding: 0; list-style: none; display: grid; gap: 2px; }
.ob-steps a { display: flex; align-items: center; gap: 11px; padding: 9px 10px; border-radius: 10px; color: var(--ink); font-size: .9rem; font-weight: 600; text-decoration: none; }
.ob-steps a:hover { background: var(--soft); }
.ob-steps a.is-current { background: #e6f3fa; color: var(--navy); }
.ob-dot { flex: 0 0 26px; width: 26px; height: 26px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; background: #e4ecf7; color: var(--navy); font-size: .8rem; font-weight: 800; }
.ob-steps a.is-done .ob-dot { background: var(--success); color: transparent; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='3.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M5 12.5l4.5 4.5L19 7.5'/%3E%3C/svg%3E"); background-size: 14px; background-position: center; background-repeat: no-repeat; }
.ob-steps a.has-error .ob-dot { background: var(--danger); color: #fff; }
.ob-steps a.is-current .ob-dot { background: var(--cyan); color: #fff; }
.ob-steps a.is-done.is-current .ob-dot { color: transparent; background-color: var(--success); }
.ob-opt { margin-left: auto; color: var(--muted); font-size: .72rem; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; }

.ob-card { margin: 0 0 20px; padding: 26px 28px 28px; border-radius: 18px; background: #fff; border: 1px solid var(--line); box-shadow: 0 10px 28px rgba(16, 39, 92, .06); scroll-margin-top: 76px; }
.ob-card-head { display: flex; align-items: flex-start; gap: 14px; margin-bottom: 22px; padding-bottom: 18px; border-bottom: 1px solid var(--line); }
.ob-num { flex: 0 0 38px; width: 38px; height: 38px; border-radius: 12px; display: inline-flex; align-items: center; justify-content: center; background: linear-gradient(135deg, var(--navy), #0b6aa0); color: #fff; font-weight: 800; }
.ob-card-head h2 { margin: 0; font-size: 1.2rem; font-weight: 800; color: var(--navy); line-height: 1.25; }
.ob-card-head p { margin: 3px 0 0; color: var(--muted); font-size: .9rem; }
.ob-subhead { margin: 6px 0 0; padding-top: 6px; color: var(--navy); font-size: .8125rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; }
.ob-optional-tag { display: inline-block; margin-left: 8px; padding: 2px 9px; border-radius: 999px; background: var(--soft); border: 1px solid var(--line); color: var(--muted); font-size: .72rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; vertical-align: middle; }
.ob-error-summary { margin: 0 0 20px; }
.ob-submit-bar { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 14px; margin-top: 22px; }
.ob-submit { padding: 14px 28px; font-size: 1.05rem; }
.ob-spinner { display: none; width: 17px; height: 17px; border: 3px solid rgba(255, 255, 255, .45); border-top-color: #fff; border-radius: 50%; animation: ob-spin .8s linear infinite; }
form[data-submitting='1'] .ob-spinner { display: inline-block; }
.ob-submit-note { display: none; flex-basis: 100%; margin: 0; color: var(--muted); font-size: .875rem; }
form[data-submitting='1'] .ob-submit-note { display: block; }
@keyframes ob-spin { to { transform: rotate(360deg); } }

/* ---- thank-you and "link not available" ---- */
.ob-center { max-width: 640px; margin: 48px auto 0; padding: 40px 34px; border-radius: 20px; background: #fff; border: 1px solid var(--line); box-shadow: 0 18px 44px rgba(16, 39, 92, .1); text-align: center; }
.ob-badge { width: 76px; height: 76px; margin: 0 auto 18px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
.ob-badge svg { width: 38px; height: 38px; }
.ob-badge.ok { background: var(--success-soft); color: var(--success); }
.ob-badge.warn { background: #fff4e0; color: #b7791f; }
.ob-center h1 { margin: 0 0 10px; color: var(--navy); font-size: 1.7rem; font-weight: 800; }
.ob-center p { margin: 0 auto 8px; color: var(--muted); max-width: 48ch; }
.ob-next { margin: 26px 0 0; padding: 0; list-style: none; text-align: left; display: grid; gap: 12px; }
.ob-next li { display: flex; gap: 14px; align-items: flex-start; padding: 14px 16px; border-radius: 14px; background: var(--soft); border: 1px solid var(--line); }
.ob-next .ob-dot { background: var(--navy); color: #fff; }
.ob-next strong { display: block; color: var(--navy); }
.ob-next span.t { color: var(--muted); font-size: .9rem; }

@media (max-width: 1040px) {
    .ob-hero-inner { grid-template-columns: minmax(0, 1fr); padding-bottom: 50px; }
    .ob-layout { grid-template-columns: minmax(0, 1fr); gap: 0; }
    .ob-aside { position: sticky; top: 0; z-index: 30; margin: 0 -20px 16px; }
    .ob-progress { padding: 10px 14px 8px; border-radius: 0; border-left: 0; border-right: 0; box-shadow: 0 6px 16px rgba(16, 39, 92, .1); }
    .ob-steps { margin-top: 8px; display: flex; gap: 6px; overflow-x: auto; padding-bottom: 4px; scrollbar-width: none; }
    .ob-steps::-webkit-scrollbar { display: none; }
    .ob-steps a { white-space: nowrap; padding: 6px 10px; background: var(--soft); }
    .ob-opt { display: none; }
}
@media (max-width: 600px) {
    .ob-top-inner { padding: 10px 14px; }
    .ob-logo { height: 36px; }
    .ob-secure span.t { display: none; }
    .ob-main { padding: 0 12px 28px; }
    .ob-card { padding: 20px 16px 22px; border-radius: 16px; }
    .ob-aside { margin: 0 -12px 14px; }
    .ob-center { padding: 30px 20px; }
}
@media (prefers-reduced-motion: reduce) { * { animation: none !important; transition: none !important; scroll-behavior: auto !important; } }
</style>
</head>
<body>
<header class="ob-top">
    <div class="ob-top-inner">
        <img class="ob-logo" src="{{ asset('assets/images/logo/chabrin-logo-cropped.png') }}" alt="Chabrin Agencies Limited" width="313" height="118">
        <span class="ob-secure">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
            <span class="t">Private and secure link</span>
        </span>
    </div>
</header>
@yield('hero')
<main class="ob-main">
@yield('content')
</main>
<footer class="ob-footer">
    <p><strong>Chabrin Agencies Limited</strong> &middot; Human Resources</p>
    <p>This link is personal to you. Please do not share or forward it.</p>
</footer>
@yield('scripts')
</body>
</html>
