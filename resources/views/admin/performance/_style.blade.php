@include('admin.statistics._style')
<style>
    .eq .pf-stages { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 14px; }
    .eq .pf-stages a, .eq .pf-chips a { padding: 8px 14px; border: 1px solid #c7d2e1; border-radius: 8px; background: #fff; color: var(--eq-ink); font-size: 14.5px; text-decoration: none; }
    .eq .pf-stages a[aria-current], .eq .pf-chips a[aria-current] { background: var(--eq-accent); border-color: var(--eq-accent); color: #fff; font-weight: 600; }
    .eq .pf-tabs { display: flex; gap: 22px; margin: 0 0 18px; border-bottom: 1px solid var(--eq-line); overflow-x: auto; }
    .eq .pf-tabs a { padding: 9px 1px; border-bottom: 3px solid transparent; color: var(--eq-muted); font-size: 15px; font-weight: 600; white-space: nowrap; text-decoration: none; }
    .eq .pf-tabs a[aria-current] { border-color: var(--eq-accent); color: var(--eq-ink); }
    .eq .pf-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; }
    .eq .pf-chips a { padding: 6px 12px; border-radius: 999px; font-size: 14px; }
    .eq .pf-chips button { padding: 6px 12px; border: 1px solid #c7d2e1; border-radius: 999px; background: #fff; color: var(--eq-ink); font-size: 14px; }
    .eq .pf-chips button[aria-pressed=true] { background: var(--eq-accent); border-color: var(--eq-accent); color: #fff; font-weight: 600; }
    .eq .pf-places { display: flex; flex-wrap: wrap; gap: 4px 18px; margin: -4px 0 14px; font-size: 14.5px; }
    .eq .pf-try { margin-bottom: 2px; }
    .eq .pf-try span { display: inline-block; min-width: 38px; font-weight: 600; }
    .eq .pf-chips b { font-weight: 700; margin-left: 4px; }
    .eq .pf-figs { display: grid; gap: 14px; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); margin-bottom: 18px; }
    .eq .pf-fig h5 { margin: 0; font-size: 14px; font-weight: 600; color: var(--eq-muted); }
    .eq .pf-fig .n { display: block; margin: 2px 0 4px; font-family: var(--eq-serif); font-size: 38px; line-height: 1.1; color: var(--eq-ink); }
    .eq .pf-fig p { margin: 0; font-size: 14px; }
    .eq .pf-fig .up, .eq .pf-up { color: var(--eq-good); font-weight: 600; }
    .eq .pf-fig .down, .eq .pf-down { color: var(--eq-bad); font-weight: 600; }
    .eq .pf-steps { display: grid; gap: 1px; grid-template-columns: repeat(auto-fit, minmax(118px, 1fr)); margin: 0 0 18px; padding: 0; border: 1px solid var(--eq-line); border-radius: 12px; background: var(--eq-line); overflow: hidden; list-style: none; }
    .eq .pf-steps li { padding: 10px 12px; background: #fff; font-size: 13px; color: var(--eq-muted); }
    .eq .pf-steps b { display: block; font-size: 20px; color: var(--eq-ink); }
    .eq .pf-steps .zero b { color: #a5b0c0; }
    .eq .pf-cols { display: grid; gap: 16px; grid-template-columns: minmax(0, 1fr); align-items: start; }
    @media (min-width: 1100px) { .eq .pf-cols { grid-template-columns: minmax(0, 1.45fr) minmax(0, 1fr); } }
    .eq .pf-stack { display: grid; gap: 16px; }
    .eq .pf-find { padding: 0; overflow: hidden; }
    .eq .pf-find header { padding: 13px 16px 10px; }
    .eq .pf-find h6 { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0; font-size: 15.5px; font-weight: 600; color: var(--eq-ink); }
    .eq .pf-find header p { margin: 4px 0 0; font-size: 13.5px; color: var(--eq-muted); }
    .eq .pf-find ul { margin: 0; padding: 0; list-style: none; }
    .eq .pf-find li { padding: 8px 16px; border-top: 1px solid var(--eq-rule); font-size: 14.5px; overflow-wrap: anywhere; }
    .eq .pf-find li small { display: block; color: var(--eq-muted); font-size: 13px; }
    .eq .pf-find details summary { padding: 9px 16px; border-top: 1px solid var(--eq-rule); cursor: pointer; color: var(--eq-accent); font-size: 14px; font-weight: 600; }
    .eq .pf-find footer { padding: 9px 16px; border-top: 1px solid var(--eq-rule); font-size: 14px; font-weight: 600; }
    .eq .pf-table { width: 100%; border-collapse: collapse; background: #fff; font-size: 14px; }
    .eq .pf-table th, .eq .pf-table td { padding: 9px 10px; border-bottom: 1px solid var(--eq-rule); text-align: left; vertical-align: top; }
    .eq .pf-table thead th { background: var(--eq-tint); color: var(--eq-muted); font-size: 12.5px; font-weight: 600; white-space: nowrap; }
    .eq .pf-table .r { text-align: right; white-space: nowrap; }
    .eq .pf-table tbody th { font-weight: 600; color: var(--eq-ink); }
    .eq .pf-table small { display: block; font-weight: 400; color: var(--eq-muted); font-size: 12.5px; }
    .eq .pf-table input[type=checkbox] { width: 18px; height: 18px; }
    .eq .pf-table button.sort { padding: 0; border: 0; background: none; color: inherit; font: inherit; cursor: pointer; }
    .eq .pf-table button.sort::after { content: " ↕"; opacity: .45; }
    .eq .pf-table [aria-sort=ascending] button.sort::after { content: " ↑"; opacity: 1; }
    .eq .pf-table [aria-sort=descending] button.sort::after { content: " ↓"; opacity: 1; }
    .eq .st-table thead tr + tr th:first-child { padding-left: 8px; text-align: right; white-space: nowrap; }
    .eq .pf-wrap { overflow-x: auto; }
    .eq .pf-wrap.eq-card { padding: 0; }
    .eq .pf-bar { position: sticky; bottom: 10px; z-index: 5; display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-top: 12px; padding: 10px 14px; border: 1px solid var(--eq-line); border-radius: 12px; background: #fff; box-shadow: 0 6px 24px rgba(24, 43, 73, .16); }
    .eq .pf-spread { display: grid; gap: 7px; padding: 0 16px 14px; }
    .eq .pf-spread div { display: grid; grid-template-columns: 92px minmax(0, 1fr) 34px; gap: 10px; align-items: center; font-size: 14px; }
    .eq .pf-spread .st-bar { height: 14px; background: none; }
    .eq .pf-spread .c { text-align: right; }
    .eq dialog.pf-dialog { width: min(620px, calc(100vw - 24px)); max-height: calc(100vh - 40px); padding: 20px; border: 1px solid var(--eq-line); border-radius: 14px; overflow-y: auto; color: var(--eq-ink-2); }
    .eq dialog.pf-dialog::backdrop { background: rgba(20, 32, 54, .45); }
    .eq .pf-dialog .eq-form, .eq .pf-dialog .pf-say { grid-template-columns: minmax(0, 1fr); }
    .eq .pf-dialog h5 { margin: 0 0 4px; font-family: var(--eq-serif); font-weight: 400; font-size: 22px; color: var(--eq-ink); }
    .eq .pf-say { display: grid; gap: 10px; padding: 12px; border-radius: 10px; background: var(--eq-tint); }
    .eq .pf-wrap .st-table th:first-child { min-width: 118px; }
    .eq .pf-wrap .st-table thead tr + tr th:first-child { min-width: 0; }
    .eq .eq-warn { padding: 9px 11px; border-radius: 8px; background: var(--eq-bad-tint); color: #7d1a14; font-size: 13.5px; }
    .eq .pf-table details summary { color: var(--eq-accent); font-size: 12.5px; cursor: pointer; }
    .eq .pf-phone { display: none; }
    @media (max-width: 575px) { .eq .pf-phone { display: block; margin-top: 4px; } .eq .pf-wide { display: none; } }
    @media (max-width: 575px) { .eq .pf-table th, .eq .pf-table td { padding-left: 7px; padding-right: 7px; } .eq .pf-tabs { gap: 16px; } }
</style>
