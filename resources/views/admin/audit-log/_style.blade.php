@include('admin.equipment._style')
<style>
    .eq .au-form { display: grid; gap: 12px 14px; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); align-items: end; }
    .eq .au-form label.t { display: block; margin: 0 0 4px; font-size: 12.5px; font-weight: 600; color: var(--eq-muted); }
    .eq .au-form .eq-input, .eq .au-form .eq-select { min-height: 42px; font-size: 15px; }
    .eq .au-form .select2-container { width: 100% !important; }
    .eq .au-fold { display: none; }
    .eq .au-two { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
    .eq .au-foot { display: flex; flex-wrap: wrap; gap: 10px 22px; align-items: center; grid-column: 1 / -1; }
    .eq .au-foot .eq-check { margin: 0; cursor: pointer; }
    .eq .au-foot .push { margin-left: auto; display: flex; flex-wrap: wrap; gap: 8px; }

    .eq .au-look { margin: 18px 0; }
    .eq .au-look h5 { margin: 0 0 8px; font-size: 14px; font-weight: 600; color: var(--eq-ink); }
    .eq .au-chips { display: flex; flex-wrap: wrap; gap: 7px; }
    .eq .au-chips a { display: inline-flex; align-items: center; gap: 7px; min-height: 36px; padding: 5px 13px; border: 1px solid #e3cfa3; border-radius: 999px; background: #fffaf0; color: #6b4300; font-size: 13.5px; text-decoration: none; }
    .eq .au-chips a b { font-size: 14.5px; }
    .eq .au-chips a[aria-current] { background: var(--eq-warn); border-color: var(--eq-warn); color: #fff; }
    .eq .au-chips a.plain { border-color: #c7d2e1; background: #fff; color: var(--eq-ink); }

    .eq .au-about { display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: center; margin: 16px 0 0; padding: 12px 16px; border-radius: 10px; background: var(--eq-accent-tint); color: #233a63; font-size: 15px; }
    .eq .au-about b { color: var(--eq-ink); }
    .eq .au-choose { display: grid; gap: 6px; margin: 8px 0 0; padding: 0; list-style: none; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); }
    .eq .au-choose a { display: block; padding: 8px 12px; border-radius: 8px; background: #fff; border: 1px solid #c7d2e1; text-decoration: none; color: var(--eq-ink); }
    .eq .au-choose small { color: var(--eq-muted); }

    .eq .au-day { margin: 22px 0 8px; font-family: var(--eq-serif); font-weight: 400; font-size: 19px; color: var(--eq-ink); }
    .eq .au-list { margin: 0; padding: 0; list-style: none; background: #fff; border: 1px solid var(--eq-line); border-radius: 12px; overflow: hidden; }
    .eq .au-item { position: relative; display: grid; grid-template-columns: 52px minmax(0, 190px) minmax(0, 1fr) auto; gap: 2px 18px; padding: 13px 16px; border-bottom: 1px solid var(--eq-rule); }
    .eq .au-item:last-child { border-bottom: 0; }
    .eq .au-item:hover { background: #fafbfd; }
    .eq .au-item:target { background: #fffaf0; }
    .eq .au-time { font-size: 14px; color: var(--eq-muted); padding-top: 1px; }
    .eq .au-who { font-size: 14px; color: var(--eq-ink); overflow-wrap: anywhere; line-height: 1.35; }
    .eq .au-who small, .eq .au-what small { display: block; color: var(--eq-muted); font-size: 12.5px; }
    .eq .au-what { min-width: 0; overflow-wrap: anywhere; line-height: 1.45; font-size: 14px; }
    .eq .au-what > a { color: var(--eq-ink); font-weight: 600; font-size: 15px; text-decoration: none; }
    .eq .au-what > a::after { content: ''; position: absolute; inset: 0; }
    .eq .au-item:hover .au-what > a { color: var(--eq-accent); text-decoration: underline; }
    .eq .au-subj { display: block; color: var(--eq-ink-2); }
    .eq .au-brief { display: block; color: var(--eq-ink-2); margin-top: 1px; }
    .eq .au-side { display: flex; flex-direction: column; gap: 4px; align-items: flex-end; max-width: 230px; }
    .eq .au-side .eq-pill { white-space: normal; text-align: right; line-height: 1.35; font-weight: 600; }

    .eq .au-facts { display: grid; gap: 12px 28px; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); margin: 0; }
    .eq .au-facts dt { font-size: 12.5px; font-weight: 600; color: var(--eq-muted); }
    .eq .au-facts dd { margin: 2px 0 0; color: var(--eq-ink); font-size: 15px; overflow-wrap: anywhere; }
    .eq .au-facts dd small { display: block; color: var(--eq-muted); font-size: 13px; }
    .eq .au-change { margin-top: 14px; padding: 0; overflow: hidden; scroll-margin-top: 90px; }
    .eq .au-change:target { box-shadow: 0 0 0 2px var(--eq-margin); }
    .eq .au-change > header { display: flex; flex-wrap: wrap; gap: 4px 16px; align-items: baseline; justify-content: space-between; padding: 12px 16px; }
    .eq .au-change h6 { margin: 0; font-size: 15px; font-weight: 600; color: var(--eq-ink); overflow-wrap: anywhere; }
    .eq .au-change header p { margin: 2px 0 0; font-size: 13.5px; color: var(--eq-muted); }
    .eq .au-links { display: flex; flex-wrap: wrap; gap: 4px 16px; font-size: 13.5px; }
    .eq .au-table { width: 100%; border-collapse: collapse; font-size: 14px; border-top: 1px solid var(--eq-rule); }
    .eq .au-table th, .eq .au-table td { padding: 8px 16px; text-align: left; vertical-align: top; border-bottom: 1px solid var(--eq-rule); overflow-wrap: anywhere; }
    .eq .au-table thead th { background: var(--eq-tint); color: var(--eq-muted); font-size: 12.5px; font-weight: 600; }
    .eq .au-table tbody th { width: 26%; font-weight: 600; color: var(--eq-ink); }
    .eq .au-table tr:last-child th, .eq .au-table tr:last-child td { border-bottom: 0; }
    .eq .au-table td { white-space: pre-line; }
    .eq .au-table .was { color: var(--eq-muted); }
    .eq .au-table .now { color: var(--eq-ink); font-weight: 600; }
    .eq .au-none { color: var(--eq-muted); font-weight: 400; }
    .eq .au-change details { border-top: 1px solid var(--eq-rule); }
    .eq .au-change summary, .eq .au-tech summary { cursor: pointer; padding: 9px 16px; color: var(--eq-accent); font-size: 13.5px; font-weight: 600; }

    @media (max-width: 767px) {
        .eq .au-fold { display: flex; width: 100%; justify-content: center; margin-bottom: 12px; }
        .eq .au-form:not(.open) { display: none; }
        .eq .au-item { grid-template-columns: 46px minmax(0, 1fr); padding: 12px; gap: 2px 10px; }
        .eq .au-what { grid-column: 2; }
        .eq .au-side { grid-column: 2; flex-direction: row; flex-wrap: wrap; align-items: flex-start; max-width: none; }
        .eq .au-side .eq-pill { text-align: left; }
        .eq .au-who small { display: inline; margin-left: 4px; }
        .eq .au-foot .push { margin-left: 0; width: 100%; }
        .eq .au-foot .push .eq-btn { flex: 1 1 auto; }
        .eq .au-table thead { display: none; }
        .eq .au-table tr { display: block; padding: 8px 14px; border-bottom: 1px solid var(--eq-rule); }
        .eq .au-table th, .eq .au-table td { display: block; border: 0; padding: 1px 0; width: auto !important; }
        .eq .au-table td[data-l]::before { content: attr(data-l) ': '; color: var(--eq-muted); font-weight: 400; }
    }
</style>
