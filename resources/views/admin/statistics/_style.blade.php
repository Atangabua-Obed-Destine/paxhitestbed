@include('admin.equipment._style')
<style>
    .eq { --st-m: #1f5fa8; --st-f: #c2622d; --st-u: #9aa5b5; }
    .eq .st-form { display: grid; gap: 12px 14px; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); align-items: end; margin-bottom: 20px; }
    .eq .st-form label { display: block; margin: 0 0 4px; font-size: 12.5px; font-weight: 600; color: var(--eq-muted); }
    .eq .st-form .eq-select { font-size: 15px; }
    .eq .st-tops { display: grid; gap: 16px; grid-template-columns: repeat(auto-fit, minmax(min(100%, 340px), 1fr)); }
    .eq .st-top h5 { margin: 0; font-size: 14px; font-weight: 600; color: var(--eq-muted); }
    .eq .st-big { display: inline-block; margin: 2px 0 10px; font-family: var(--eq-serif); font-size: 44px; line-height: 1.05; color: var(--eq-ink) !important; text-decoration: none; }
    .eq .st-bar { display: flex; gap: 2px; height: 12px; border-radius: 4px; overflow: hidden; background: var(--eq-rule); }
    .eq .st-bar i { display: block; min-width: 2px; }
    .eq .st-bar .m, .eq .st-key .m { background: var(--st-m); }
    .eq .st-bar .f, .eq .st-key .f { background: var(--st-f); }
    .eq .st-bar .u, .eq .st-key .u { background: var(--st-u); }
    .eq .st-key { display: flex; flex-wrap: wrap; gap: 4px 22px; margin: 10px 0 0; padding: 0; list-style: none; font-size: 15px; }
    .eq .st-key i { display: inline-block; width: 10px; height: 10px; border-radius: 3px; margin-right: 7px; }
    .eq .st-grid { display: grid; gap: 16px; grid-template-columns: repeat(auto-fit, minmax(min(100%, 440px), 1fr)); align-items: start; }
    .eq .st-card { padding: 0; overflow: hidden; }
    .eq .st-card h6 { margin: 0; padding: 13px 16px 11px; font-size: 15.5px; font-weight: 600; color: var(--eq-ink); }
    .eq .st-card p { margin: 0; padding: 0 16px 11px; font-size: 13px; color: var(--eq-muted); }
    .eq .st-table { width: 100%; border-collapse: collapse; font-size: 14px; }
    .eq .st-table th, .eq .st-table td { padding: 8px; border-bottom: 1px solid var(--eq-rule); text-align: right; white-space: nowrap; vertical-align: top; }
    .eq .st-table thead th { background: var(--eq-tint); color: var(--eq-muted); font-size: 12.5px; font-weight: 600; }
    .eq .st-table th:first-child { padding-left: 16px; text-align: left; white-space: normal; overflow-wrap: anywhere; font-weight: 400; color: var(--eq-ink); }
    .eq .st-table thead th:first-child { font-weight: 600; color: var(--eq-muted); }
    .eq .st-table td:last-child, .eq .st-table th:last-child { padding-right: 16px; }
    .eq .st-table tfoot th, .eq .st-table tfoot td { border-bottom: 0; font-weight: 700 !important; color: var(--eq-ink); }
    .eq .st-table .st-bar { height: 5px; margin-top: 5px; background: none; border-radius: 2px; }
    .eq .st-table a { display: inline-block; min-width: 22px; text-decoration: none; }
    .eq .st-table a:hover { text-decoration: underline; }
    .eq .st-table .z { color: #6f7d92; }
    .eq .st-checks { margin: 0; padding: 0; list-style: none; }
    .eq .st-checks li { display: flex; justify-content: space-between; gap: 16px; padding: 10px 16px; border-top: 1px solid var(--eq-rule); font-size: 14.5px; }
    .eq .st-checks b { white-space: nowrap; }
    @media (max-width: 575px) {
        .eq .st-table th, .eq .st-table td { padding-left: 5px; padding-right: 5px; }
    }
</style>
