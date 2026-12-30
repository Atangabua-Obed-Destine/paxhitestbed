@include('admin.equipment._style')
<style>
    .eq .wo-say { white-space: pre-line; color: var(--eq-ink-2); font-size: 14px; line-height: 1.5; }
    .eq .wo-bubble { white-space: pre-line; padding: 11px 14px; border-radius: 10px; background: #e5f6ec; color: #12331f; font-size: 14.5px; line-height: 1.5; max-width: 62ch; }
    .eq .wo-lists { display: grid; gap: 10px; }
    .eq .wo-list { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px 20px; }
    .eq .wo-list b { display: block; color: var(--eq-ink); font-size: 16px; }
    .eq .wo-list small, .eq .wo-small { color: var(--eq-muted); font-size: 13px; }
    .eq .wo-tabs { display: flex; flex-wrap: wrap; gap: 6px; }
    .eq .wo-tabs a { display: inline-flex; align-items: center; min-height: 38px; padding: 6px 14px; border: 1px solid #c7d2e1; border-radius: 8px; background: #fff; color: var(--eq-ink); font-size: 14px; text-decoration: none; }
    .eq .wo-tabs a[aria-current] { background: var(--eq-accent); border-color: var(--eq-accent); color: #fff; font-weight: 600; }
    .eq .wo-reply { padding: 14px 0; border-bottom: 1px solid var(--eq-rule); }
    .eq .wo-reply:last-child { border-bottom: 0; }
    .eq .wo-reply blockquote { margin: 6px 0 10px; padding: 9px 13px; border-radius: 10px; background: var(--eq-tint); color: var(--eq-ink); font-size: 15px; white-space: pre-line; border: 0; max-width: 62ch; }
    .eq .wo-reply form { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; margin: 0; }
    .eq .wo-reply textarea { flex: 1 1 260px; min-height: 44px; max-width: 62ch; }
    .eq .wo-kind { display: grid; gap: 4px 18px; padding: 13px 0; border-bottom: 1px solid var(--eq-rule); }
    .eq .wo-kind:last-of-type { border-bottom: 0; }
    @media (min-width: 720px) { .eq .wo-kind { grid-template-columns: minmax(0, 1fr) 230px; align-items: start; } .eq .wo-kind details { grid-column: 1 / -1; } }
    .eq .wo-kind b { color: var(--eq-ink); font-size: 15px; }
    .eq details.wo-more > summary { cursor: pointer; color: var(--eq-accent); font-size: 13.5px; font-weight: 600; padding: 4px 0; }
    .eq .wo-steps { margin: 12px 0 0; padding-left: 22px; display: grid; gap: 14px; max-width: 72ch; line-height: 1.55; }
    .eq .wo-steps > li::marker { font-weight: 700; color: var(--eq-ink); }
    .eq .wo-steps b { color: var(--eq-ink); }
    .eq .wo-copy { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-top: 6px; }
    .eq .wo-copy code { padding: 7px 10px; border-radius: 7px; background: var(--eq-tint); color: var(--eq-ink); font-size: 13px; overflow-wrap: anywhere; }
    .eq .wo-h { margin: 0 0 4px; font-family: var(--eq-serif); font-weight: 400; font-size: 20px; color: var(--eq-ink); }
    .eq .wo-state { display: grid; gap: 10px 28px; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); margin: 0; }
    .eq .wo-state dt { font-size: 12.5px; font-weight: 600; color: var(--eq-muted); }
    .eq .wo-state dd { margin: 2px 0 0; color: var(--eq-ink); font-size: 15px; }
    .eq .wo-stack > * + * { margin-top: 16px; }
    .eq .wo-send { position: sticky; bottom: 0; display: flex; flex-wrap: wrap; gap: 10px; align-items: center; padding: 12px 16px; background: #fff; border-top: 1px solid var(--eq-line); border-radius: 0 0 12px 12px; }
    .eq .wo-tick { width: 20px; height: 20px; }
    @media (max-width: 575px) {
        .eq .wo-batch thead th:nth-child(n+2) { display: none; }
        .eq .wo-batch tbody tr { display: grid; grid-template-columns: 44px minmax(0, 1fr); padding: 6px 0; border-bottom: 1px solid var(--eq-rule); }
        .eq .wo-batch.plain tbody tr { grid-template-columns: minmax(0, 1fr); }
        .eq .wo-batch tbody td { border: 0; padding: 4px 10px; min-width: 0 !important; }
        .eq .wo-batch:not(.plain) tbody td:nth-child(n+3) { grid-column: 2; }
    }
    @media (max-width: 575px) { .eq .eq-input, .eq .eq-select { max-width: 100%; } .eq .wo-send .eq-btn { flex: 1 1 100%; } }
</style>
