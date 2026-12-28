<style>
    .pa .pa-box { background: #fff; border-radius: 8px; padding: 14px 16px; margin-bottom: 12px; box-shadow: 0 1px 3px rgba(0, 0, 0, .06); }
    .pa .pa-title { font-size: 1.02rem; font-weight: 700; margin-bottom: 8px; text-transform: none; }
    .pa .pa-tiles { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 12px; }
    .pa .pa-tile { flex: 1 1 180px; background: #fff; border-radius: 8px; padding: 12px 14px; box-shadow: 0 1px 3px rgba(0, 0, 0, .06); }
    .pa .pa-label { font-size: .78rem; color: #6c757d; }
    .pa .pa-value { font-size: 1.55rem; font-weight: 700; line-height: 1.3; }
    .pa .pa-sub { font-size: .8rem; color: #6c757d; }
    .pa .pa-part { font-size: .8rem; font-weight: 800; letter-spacing: .08em; color: #495057; margin: 16px 0 8px; }
    .pa .pa-chip { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: .8rem; font-weight: 600; white-space: nowrap; }
    .pa .pa-bar { display: inline-block; width: 130px; max-width: 100%; background: #e9ecef; border-radius: 3px; vertical-align: middle; }
    .pa .pa-bar > span { display: block; height: 9px; border-radius: 3px; }
    .pa .pa-quote { border-left: 3px solid #ced4da; padding: 2px 10px; margin: 4px 0 8px; font-size: .9rem; white-space: pre-line; }
    .pa .pa-who { display: block; font-size: .76rem; color: #6c757d; font-weight: 700; }
    .pa table td, .pa table th { vertical-align: middle; }

    /* One employee's page */
    .pa { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .pa [id] { scroll-margin-top: 70px; }
    .pa .pa-head { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 4px 12px; margin-bottom: 8px; }
    .pa .pa-head .pa-title { margin-bottom: 0; }
    .pa .pa-subtitle { font-size: .8rem; font-weight: 700; margin: 12px 0 6px; }
    .pa .pa-empty { font-size: .85rem; color: #6c757d; background: #f8fafc; border: 1px dashed #dbe2ee; border-radius: 8px; padding: 10px 12px; }

    .pa .pa-hero { display: flex; flex-wrap: wrap; align-items: center; gap: 14px; border-top: 4px solid #3b6fd4; }
    .pa .pa-avatar { width: 52px; height: 52px; border-radius: 50%; background: #0b1e32; color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 700; flex: 0 0 auto; }
    .pa .pa-hero-text { flex: 1 1 260px; min-width: 0; }
    .pa .pa-kicker { font-size: .72rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: #6c757d; }
    .pa .pa-name { font-size: 1.3rem; font-weight: 700; line-height: 1.3; }
    .pa .pa-meta { display: flex; flex-wrap: wrap; gap: 2px 16px; font-size: .84rem; color: #5b6675; }
    .pa .pa-done { color: #2e7d4f; font-weight: 700; }
    .pa .pa-actions { display: flex; gap: 8px; }

    .pa .pa-summary { display: grid; grid-template-columns: minmax(150px, .8fr) minmax(260px, 1.7fr) minmax(150px, 1fr) minmax(170px, 1fr); gap: 12px; margin-bottom: 12px; }
    .pa .pa-summary .pa-tile { min-width: 0; }
    .pa .pa-center { display: flex; flex-direction: column; align-items: center; }
    .pa .pa-muted { color: #6c757d; font-size: 1.2rem; }
    .pa .pa-ring { width: 108px; height: 108px; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin-top: 6px; }
    .pa .pa-ring > div { width: 84px; height: 84px; border-radius: 50%; background: #fff; display: flex; flex-direction: column; align-items: center; justify-content: center; line-height: 1.2; }
    .pa .pa-ring strong { font-size: 1.5rem; }
    .pa .pa-ring span { font-size: .72rem; color: #6c757d; }
    .pa .pa-level { margin: 6px 0; }
    .pa .pa-level .pa-chip { font-size: 1rem; padding: 4px 16px; }
    .pa .pa-scale { position: relative; padding-bottom: 18px; margin: 10px 0 2px; }
    .pa .pa-scale-bar { display: flex; height: 10px; border-radius: 5px; overflow: hidden; }
    .pa .pa-scale-bar > span { display: block; height: 100%; }
    .pa .pa-scale-mark { position: absolute; top: -4px; width: 4px; height: 18px; margin-left: -2px; border-radius: 2px; background: #0b1e32; box-shadow: 0 0 0 2px #fff; }
    .pa .pa-scale-tick { position: absolute; top: 13px; transform: translateX(-50%); font-size: .7rem; color: #6c757d; }

    .pa .pa-nav { display: flex; flex-wrap: wrap; gap: 8px; }
    .pa .pa-nav a { background: #fff; border: 1px solid #dbe2ee; border-radius: 999px; padding: 4px 14px; font-size: .82rem; font-weight: 600; }
    .pa .pa-nav a:hover { border-color: #3b6fd4; }

    .pa .pa-track { display: block; min-width: 0; background: #e9ecef; border-radius: 4px; overflow: hidden; }
    .pa .pa-track > span { display: block; height: 8px; }

    .pa .pa-crit { display: grid; grid-template-columns: minmax(150px, 1fr) minmax(0, 2.4fr) 100px; align-items: center; gap: 6px 18px; padding: 10px 0; border-top: 1px solid #edf0f4; }
    .pa .pa-crit-name { font-weight: 700; overflow-wrap: anywhere; }
    .pa .pa-crit-name span { display: block; font-weight: 400; font-size: .76rem; color: #6c757d; }
    .pa .pa-line { display: grid; grid-template-columns: 74px minmax(0, 1fr) 24px; align-items: center; gap: 8px; font-size: .78rem; color: #6c757d; line-height: 1.6; }
    .pa .pa-line-value { text-align: right; }
    .pa .pa-line.is-final { color: #212529; font-weight: 700; font-size: .85rem; }
    .pa .pa-line.is-final .pa-track > span { height: 12px; }
    .pa .pa-crit-gap { text-align: right; }
    .pa .pa-gap { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: .76rem; font-weight: 600; white-space: nowrap; background: #f1f3f5; color: #5b6675; }
    .pa .pa-gap.is-over { background: #fff1de; color: #9a5b00; }
    .pa .pa-gap.is-under { background: #e7eefc; color: #1e4fa3; }

    .pa .pa-records { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 8px; }
    .pa .pa-record { border: 1px solid #edf0f4; border-left: 4px solid #cbd5e1; border-radius: 8px; padding: 8px 10px; min-width: 0; }
    .pa .pa-record-value { font-size: 1.1rem; font-weight: 700; overflow-wrap: anywhere; }
    .pa .pa-record-value.is-empty { font-size: .85rem; font-weight: 400; color: #6c757d; }

    .pa .pa-trend { padding: 8px 10px; border-radius: 8px; margin-bottom: 4px; }
    .pa .pa-trend.is-current { background: #f3f6fd; }
    .pa .pa-trend-top { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 4px 10px; margin-bottom: 5px; }
    .pa .pa-trend-name { flex: 1 1 130px; min-width: 0; font-weight: 600; overflow-wrap: anywhere; }
    .pa .pa-trend-score { display: flex; align-items: center; gap: 8px; white-space: nowrap; }

    .pa .pa-duo { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 8px; }
    .pa .pa-side { border-radius: 8px; padding: 10px 12px; min-width: 0; font-size: .88rem; }
    .pa .pa-side.is-good { background: #eef8f1; }
    .pa .pa-side.is-improve { background: #fff4e8; }
    .pa .pa-side-title { font-weight: 700; margin-bottom: 4px; }
    .pa .pa-side-row { display: flex; justify-content: space-between; gap: 10px; }

    .pa .pa-say { background: #f6f8fb; border-left: 3px solid #b9c3d3; border-radius: 0 8px 8px 0; padding: 6px 12px 8px; margin-bottom: 8px; }
    .pa .pa-say.is-supervisor { border-left-color: #5c83cf; }
    .pa .pa-say.is-hr { border-left-color: #0b1e32; }
    .pa .pa-say-text { font-size: .9rem; white-space: pre-line; overflow-wrap: anywhere; }
    .pa .pa-more summary { cursor: pointer; font-size: .83rem; font-weight: 600; color: #1e4fa3; margin-top: 8px; }

    .pa .pa-pills { display: flex; flex-wrap: wrap; gap: 6px; }
    .pa .pa-pick { position: relative; }
    .pa .pa-pick input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .pa .pa-pill { display: inline-block; margin: 0; padding: 4px 12px; border: 1px solid #cbd5e1; border-radius: 999px; background: #fff; font-size: .82rem; cursor: pointer; user-select: none; }
    .pa .pa-pick input:checked + .pa-pill { background: #1e4fa3; border-color: #1e4fa3; color: #fff; }
    .pa .pa-pick input:checked + .pa-pill::before { content: "\2713\00a0"; }
    .pa .pa-pick input:focus-visible + .pa-pill { outline: 2px solid #3b6fd4; outline-offset: 2px; }
    .pa .pa-tag { display: inline-block; margin: 0 4px 4px 0; padding: 3px 10px; border-radius: 999px; background: #e7eefc; color: #1e4fa3; font-size: .8rem; font-weight: 600; }

    .pa .pa-follow { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; padding: 8px 0; border-top: 1px solid #edf0f4; }
    .pa .pa-follow-text { flex: 1 1 180px; min-width: 0; font-size: .9rem; overflow-wrap: anywhere; }
    .pa .pa-follow-status { flex: 0 0 150px; text-align: right; }
    .pa .pa-goal { display: flex; gap: 10px; padding: 6px 0; font-size: .9rem; }
    .pa .pa-goal > span { flex: 0 0 22px; height: 22px; border-radius: 50%; background: #e7eefc; color: #1e4fa3; font-size: .75rem; font-weight: 700; display: flex; align-items: center; justify-content: center; }
    .pa .pa-hr { border-top: 4px solid #0b1e32; }

    @media (max-width: 1100px) { .pa .pa-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 767px) {
        .pa .pa-crit { grid-template-columns: minmax(0, 1fr) auto; }
        .pa .pa-crit-bars { grid-column: 1 / -1; order: 3; }
    }
    @media (max-width: 520px) { .pa .pa-summary { grid-template-columns: minmax(0, 1fr); } }

    /* Settings: performance levels and skill areas */
    .pa .pa-set summary { cursor: pointer; list-style: none; display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .pa .pa-set summary::-webkit-details-marker { display: none; }
    .pa .pa-set summary::after { content: ""; margin-left: auto; width: 9px; height: 9px; border-right: 2px solid #6b7a8c; border-bottom: 2px solid #6b7a8c; transform: rotate(45deg); transition: transform .15s ease; margin-right: 4px; }
    .pa .pa-set details[open] summary::after { transform: rotate(-135deg); }
    .pa .pa-set-ico { width: 34px; height: 34px; border-radius: 9px; background: #e8f3fc; color: #3598db; display: inline-flex; align-items: center; justify-content: center; }
    .pa .pa-set-sub { font-size: .8125rem; font-weight: 400; color: #6b7a8c; }
    .pa .pa-set-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 14px; margin-top: 14px; }
    .pa .pa-set-card { border: 1px solid #e3e8ef; border-radius: 10px; padding: 14px 16px; background: #fff; }
    .pa .pa-set-card h3 { font-size: .95rem; font-weight: 700; margin: 0 0 2px; color: #1f2d3d; }
    .pa .pa-set-help { font-size: .8125rem; color: #6b7a8c; margin: 0 0 12px; }
    .pa .pa-scale { display: flex; height: 14px; border-radius: 999px; overflow: hidden; background: #eef1f5; margin-bottom: 4px; }
    .pa .pa-scale span { display: block; height: 100%; min-width: 2px; }
    .pa .pa-scale-ticks { display: flex; font-size: .7rem; color: #6b7a8c; margin-bottom: 12px; position: relative; height: 14px; }
    .pa .pa-scale-ticks span { position: absolute; transform: translateX(-50%); }
    .pa .pa-levels { list-style: none; margin: 0; padding: 0; }
    .pa .pa-levels li { display: flex; align-items: center; gap: 10px; padding: 8px 0; border-top: 1px solid #eef1f5; }
    .pa .pa-levels li:first-child { border-top: 0; }
    .pa .pa-dot { width: 12px; height: 12px; border-radius: 50%; flex: none; }
    .pa .pa-level-name { font-weight: 600; color: #1f2d3d; flex: 1 1 auto; margin: 0; }
    .pa .pa-from { font-size: .8125rem; color: #6b7a8c; }
    .pa .pa-level-input { width: 5.5rem; text-align: right; }
    .pa .pa-out { font-size: .8125rem; color: #6b7a8c; width: 2rem; }
    .pa .pa-poor-value { width: 5.5rem; text-align: right; font-weight: 600; color: #1f2d3d; padding-right: 10px; }
    .pa .pa-set-warn { margin-top: 10px; font-size: .8125rem; color: #b3261e; background: #fdecea; border-radius: 8px; padding: 8px 10px; }
    .pa .pa-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; min-height: 28px; }
    .pa .pa-chip { display: inline-flex; align-items: center; padding: 3px 11px; border: 1px solid #e3e8ef; border-radius: 999px; background: #f6f8fb; font-size: .8125rem; color: #33425a; }
    .pa .pa-chip.is-bad { border-color: #f0b4ae; background: #fdecea; color: #b3261e; }
    .pa .pa-set-count { font-size: .75rem; color: #6b7a8c; margin-top: 6px; display: flex; justify-content: space-between; gap: 8px; }
    .pa .pa-set-actions { display: flex; align-items: center; gap: 12px; margin-top: 14px; padding-top: 14px; border-top: 1px solid #eef1f5; flex-wrap: wrap; }
    @media print {
        .pa .no-print, .page-header, .sidebar-wrapper, .footer { display: none !important; }
        .pa .pa-box, .pa .pa-tile { box-shadow: none; border: 1px solid #ddd; break-inside: avoid; }
    }
</style>
