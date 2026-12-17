@extends('admin.layouts.master')

@section('title', $title)

@push('styles')
<style>
    .kiosk-container {
        background-color: #eef1f5;
        min-height: 100vh;
        padding: 20px;
    }
    .kiosk-header {
        background: rgba(255,255,255,0.95);
        border-radius: 15px;
        padding: 20px;
        margin-bottom: 20px;
        box-shadow: 0 10px 30px rgba(0,0,0,0.1);
    }
    .session-card {
        background: white;
        border-radius: 15px;
        padding: 20px;
        margin-bottom: 15px;
        box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        transition: all 0.3s ease;
    }
    .session-card:hover {
        transform: translateY(-2px);
        box-shadow: 0 10px 25px rgba(0,0,0,0.15);
    }
    .session-card.active {
        border: 3px solid #28a745;
        background: #f6fcf8;
    }
    .session-card.pending {
        border-left: 5px solid #ffc107;
    }
    .session-card.completed {
        border-left: 5px solid #28a745;
        opacity: 0.8;
    }
    .session-card.cancelled {
        border-left: 5px solid #dc3545;
        opacity: 0.6;
    }
    /* A joint class is marked by its "Joint Class" chip; the left stripe stays the status colour. */
    .session-card.joint-class .joint-class-badge {
        border-bottom: 1px dashed #dee2e6;
        padding-bottom: 8px;
    }
    .session-card.joint-class .joint-sessions-list {
        background: #f8f9fa;
        margin: 0 -20px -20px -20px;
        padding: 10px 20px;
        border-radius: 0 0 15px 15px;
    }
    .scanner-section {
        background: white;
        border-radius: 15px;
        padding: 30px;
        box-shadow: 0 10px 30px rgba(0,0,0,0.1);
    }
    .stats-card {
        background: white;
        border-radius: 12px;
        padding: 20px;
        text-align: center;
        box-shadow: 0 5px 15px rgba(0,0,0,0.08);
    }
    .stats-card .count {
        font-size: 2.5rem;
        font-weight: bold;
        color: #333;
    }
    .stats-card.present .count { color: #28a745; }
    .stats-card.absent .count { color: #dc3545; }
    .stats-card.late .count { color: #ffc107; }
    .stats-card.total .count { color: #6c757d; }
    #reader {
        width: 100%;
        max-width: 500px;
        margin: 0 auto;
        min-height: 300px;
        background: #f8f9fa;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
    }
    #reader video {
        border-radius: 10px;
    }
    .student-list {
        max-height: 400px;
        overflow-y: auto;
    }
    .student-item {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 10px 15px;
        border-bottom: 1px solid #eee;
    }
    .student-item:last-child {
        border-bottom: none;
    }
    .student-item.clocked-in {
        background: #d4edda;
    }
    .student-item.clocked-out {
        background: #f8f9fa;
    }
    .student-item.late {
        background: #fff3cd;
    }
    .program-header {
        background: #e9ecef;
        padding: 8px 15px;
        border-left: 4px solid #17a2b8;
        font-size: 0.9rem;
    }
    .joint-badge {
        font-size: 0.7rem;
        vertical-align: middle;
    }
    .logbook-form {
        background: white;
        border-radius: 15px;
        padding: 25px;
        box-shadow: 0 10px 30px rgba(0,0,0,0.1);
    }
    .time-display {
        font-size: 1.5rem;
        font-weight: bold;
        color: #333;
    }
    .recent-scan {
        animation: highlight 2s ease-out;
    }
    @keyframes highlight {
        0% { background: #28a74533; }
        100% { background: transparent; }
    }
    .btn-start-class {
        background: #28a745;
        border: none;
        padding: 12px 30px;
        font-size: 1.1rem;
        border-radius: 8px;
    }
    .btn-end-class {
        background: #dc3545;
        border: none;
        padding: 12px 30px;
        font-size: 1.1rem;
        border-radius: 8px;
    }
    /* Student Activity Section */
    .activity-section {
        background: white;
        border-radius: 15px;
        padding: 20px;
        margin-top: 20px;
        box-shadow: 0 10px 30px rgba(0,0,0,0.1);
    }
    .activity-tabs {
        display: flex;
        border-bottom: 2px solid #eee;
        margin-bottom: 15px;
    }
    .activity-tab {
        padding: 10px 20px;
        border: none;
        background: none;
        cursor: pointer;
        font-weight: 500;
        color: #666;
        position: relative;
    }
    .activity-tab.active {
        color: #04a9f5;
    }
    .activity-tab.active::after {
        content: '';
        position: absolute;
        bottom: -2px;
        left: 0;
        right: 0;
        height: 3px;
        background: #04a9f5;
        border-radius: 2px;
    }
    .activity-tab .badge {
        margin-left: 5px;
    }
    .activity-content {
        max-height: 300px;
        overflow-y: auto;
    }
    .chat-message-lecturer {
        display: flex;
        gap: 10px;
        margin-bottom: 15px;
        padding: 10px;
        background: #f8f9fa;
        border-radius: 10px;
    }
    .chat-message-lecturer.from-lecturer {
        background: #eaf5fe;
        border-left: 3px solid #2196f3;
    }
    .chat-avatar-sm {
        width: 35px;
        height: 35px;
        border-radius: 50%;
        background: #5b6b82;
        color: white;
        display: flex;
        align-items: center;
        justify-content: center;
        font-weight: bold;
        font-size: 0.9rem;
        flex-shrink: 0;
    }
    .chat-avatar-sm.lecturer {
        background: #04a9f5;
    }
    .lecturer-chat-input {
        border-top: 1px solid #eee;
        padding-top: 15px;
    }
    .question-item {
        cursor: pointer;
        transition: all 0.2s;
    }
    .question-item:hover {
        transform: translateX(5px);
    }
    .chat-content {
        flex: 1;
    }
    .chat-sender-name {
        font-weight: 600;
        font-size: 0.85rem;
        color: #333;
    }
    .chat-text {
        font-size: 0.9rem;
        color: #555;
        margin-top: 3px;
    }
    .chat-time {
        font-size: 0.75rem;
        color: #999;
        margin-top: 3px;
    }
    .alert-item {
        display: flex;
        gap: 12px;
        padding: 12px;
        background: #fff3cd;
        border-radius: 10px;
        margin-bottom: 10px;
        border-left: 4px solid #ffc107;
    }
    .alert-item.exam { border-left-color: #dc3545; background: #f8d7da; }
    .alert-item.assignment { border-left-color: #17a2b8; background: #d1ecf1; }
    .alert-item.deadline { border-left-color: #6f42c1; background: #e2d5f1; }
    .alert-icon {
        width: 40px;
        height: 40px;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        background: white;
        color: #ffc107;
        font-size: 1.2rem;
    }
    .alert-item.exam .alert-icon { color: #dc3545; }
    .alert-item.assignment .alert-icon { color: #17a2b8; }
    .alert-item.deadline .alert-icon { color: #6f42c1; }
    .question-item {
        padding: 12px;
        background: #e3f2fd;
        border-radius: 10px;
        margin-bottom: 10px;
        border-left: 4px solid #2196f3;
    }
    .question-item.answered {
        background: #e8f5e9;
        border-left-color: #4caf50;
    }
    .question-badge {
        font-size: 0.7rem;
        padding: 3px 8px;
    }
    .no-activity {
        text-align: center;
        padding: 40px 20px;
        color: #999;
    }
    .no-activity i {
        font-size: 3rem;
        margin-bottom: 15px;
        opacity: 0.5;
    }

    /* ==================================================================
       Alignment & spacing — layout only, colours unchanged.
       Spacing scale: 4 · 8 · 12 · 16 · 24 px.
       ================================================================== */

    /* Bootstrap 4 helpers this page (and its script) still uses. The app
       runs Bootstrap 5, where they no longer exist, so icons sat glued to
       their labels and "block" buttons were only as wide as their text. */
    .kiosk-container .mr-1, .kiosk-ui .mr-1 { margin-right: 4px !important; }
    .kiosk-container .mr-2, .kiosk-ui .mr-2 { margin-right: 8px !important; }
    .kiosk-container .ml-1, .kiosk-ui .ml-1 { margin-left: 4px !important; }
    .kiosk-container .ml-2, .kiosk-ui .ml-2 { margin-left: 8px !important; }
    .kiosk-container .text-right, .kiosk-ui .text-right { text-align: right !important; }
    .kiosk-container .btn-block, .kiosk-ui .btn-block { display: block; width: 100%; }
    .kiosk-container .input-group-append { display: flex; }

    .kiosk-container { padding: 24px; }

    /* Header */
    .kiosk-header { padding: 16px 24px; margin-bottom: 24px; }
    .kiosk-header h2 {
        display: flex;
        align-items: center;
        gap: 12px;
        font-size: 24px;
        margin-bottom: 4px !important;
    }
    .kiosk-header h2 i { margin: 0 !important; }
    .kiosk-header-right {
        display: flex;
        flex-direction: column;
        align-items: flex-end;
        gap: 8px;
    }
    .kiosk-header-right .time-display { line-height: 1.2; font-variant-numeric: tabular-nums; }

    /* Column headings: the three columns start level */
    .kiosk-col-title {
        display: flex;
        align-items: center;
        gap: 8px;
        min-height: 24px;
        margin: 0 0 16px;
        color: #fff;
        font-size: 16px;
    }
    .kiosk-col-subtitle { margin-top: 24px; font-size: 14px; }

    /* Headings inside cards */
    .kiosk-card-title {
        display: flex;
        align-items: center;
        gap: 8px;
        margin: 0 0 16px;
    }

    /* Session cards */
    .session-card { padding: 16px; margin-bottom: 16px; }
    .session-card .session-main { display: flex; align-items: flex-start; gap: 16px; }
    .session-card .session-info { flex: 1 1 auto; min-width: 0; }
    .session-card .session-info h6 { line-height: 1.35; }
    .session-card .session-action { flex: none; }
    .session-card .session-action .btn { white-space: nowrap; }
    .session-card .session-meta { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 8px; }
    .session-card .joint-class-badge { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 12px !important; }
    .session-card .joint-class-badge .ml-1,
    .session-card .joint-class-badge .ml-2 { margin-left: 0 !important; }
    .session-card.joint-class .joint-sessions-list { margin: 16px -16px -16px; padding: 12px 16px 16px; border-radius: 0 0 15px 15px; }

    /* Program short codes on joint classes. These were badge-light, which
       this theme draws white on white, so the programs could not be read. */
    .program-chips { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 8px; }
    .program-chip {
        display: inline-block;
        padding: 2px 8px;
        border: 1px solid #e3e6ea;
        border-radius: 4px;
        background: #f8f9fa;
        color: #495057;
        font-size: 11px;
        line-height: 16px;
        white-space: nowrap;
    }

    /* One scan button per program, in a wrapping grid */
    .joint-scan-buttons { display: flex; flex-wrap: wrap; gap: 8px; }
    .joint-scan-buttons .btn { margin: 0; white-space: nowrap; }

    /* Middle column */
    .scanner-section { padding: 24px; }
    #activeSessionTitle { line-height: 1.35; margin-bottom: 8px; }
    #activeSessionTime .badge { margin: 0 4px 4px 0 !important; }
    #reader { margin-bottom: 16px !important; }
    #scannerControls { margin-bottom: 24px !important; }
    #scannerControls .btn { margin: 0 4px; }
    .stats-card { padding: 16px; height: 100%; }
    #endSessionBtn { display: inline-flex; align-items: center; gap: 8px; }
    #endSessionBtn i { margin: 0 !important; }

    /* Right column */
    .logbook-form { padding: 16px; }
    .logbook-form .form-group { margin-bottom: 12px; }
    .logbook-form label { margin-bottom: 4px; }
    #studentListSection { margin-bottom: 16px !important; }
    .kiosk-side-placeholder {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 12px;
        padding: 24px 16px;
        text-align: center;
        color: #6c757d;
    }
    .kiosk-side-placeholder i { font-size: 2rem; opacity: .5; }
    .student-item { gap: 12px; padding: 8px 12px; }
    .student-item > div:first-child { min-width: 0; }
    .student-item > div:last-child { flex: none; }
    .program-header { padding: 8px 12px; }

    .activity-section { padding: 16px; margin-top: 16px; }
    .activity-tabs { margin-bottom: 12px; }
    .activity-tab {
        flex: 1 1 auto;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 4px;
        min-width: 0;
        padding: 8px 2px;
        font-size: 12px;
        white-space: nowrap;
    }
    .activity-tab .badge { margin-left: 0; font-size: 10px; padding: 2px 5px; }
    .activity-tab > i { display: none; }
    .lecturer-chat-input { padding-top: 12px; }

    @media (max-width: 991.98px) {
        .kiosk-container { padding: 16px; }
        .kiosk-header-right { align-items: flex-start; margin-top: 12px; }
        .col-lg-5 .kiosk-lane,
        .col-lg-3 .kiosk-lane { margin-top: 16px; }
    }

    /* A running class on a phone: the scanner first, the list of classes after. */
    @media (max-width: 991.98px) {
        .kiosk-columns.is-live > .col-lg-5 { order: -1; }
        .kiosk-columns.is-live > .col-lg-5 .kiosk-lane { margin-top: 0; }
        .kiosk-columns.is-live > .col-lg-4 .kiosk-lane { margin-top: 16px; }
        .kiosk-columns.is-live > .col-lg-4 { order: 1; }
    }
    @media (max-width: 575.98px) {
        .kiosk-container { padding: 8px; }
        .kiosk-header { padding: 12px 16px; margin-bottom: 12px; }
        .kiosk-header h2 { font-size: 1.1rem; }
        .kiosk-header .kiosk-header-right .btn { display: none; }
        .scanner-section { padding: 16px 12px; }
    }

    .session-registered { display: block; margin-top: 6px; }
    .session-action { display: flex; flex-direction: column; align-items: stretch; }
    .session-aside { color: #64748b; font-size: 12px; text-decoration: underline; }
    .kiosk-end { display: flex; flex-direction: column; align-items: center; }
    .kiosk-typed { display: flex; gap: 8px; }
    .kiosk-typed .btn { flex: none; }
    .kiosk-unfinished {
        margin-bottom: 16px;
        padding: 12px 16px;
        background: #fff8ec;
        border: 1px solid #f3d9a8;
        border-radius: 12px;
        color: #7a4b00;
    }
    .kiosk-unfinished-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-top: 8px; }
    .kiosk-unfinished-row small { display: block; }

    /* ==================================================================
       Design — a classroom console. Same layout, same behaviour.
       A calm light surface with a faint dot grid (graph paper), a dark
       console bar, white cards with a status stripe, and a camera
       viewfinder. No gradients; colour only where it means something.
       ================================================================== */
    .kiosk-container {
        --k-ink: #1e2a3b;          /* console navy */
        --k-text: #1f2937;
        --k-muted: #64748b;
        --k-line: #e3e8ef;
        --k-blue: #04a9f5;         /* the theme's accent */
        --k-green: #22a55b;
        --k-amber: #f0ad4e;
        --k-red: #dc3545;
        --k-grey: #94a3b8;
        --k-head: #5b4bb7;         /* this screen's purple, solid */
        --k-purple: #7c5cc4;
        background: #f6f8fb;       /* plain, near-white */
        border-radius: 12px;
    }

    /* Header bar */
    .kiosk-header {
        background: var(--k-head);
        color: #fff;
        border-radius: 12px;
        box-shadow: 0 6px 18px rgba(91, 75, 183, .25);
    }
    .kiosk-header h2 { color: #fff; font-weight: 600; letter-spacing: .01em; }
    .kiosk-header h2 i {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 44px;
        height: 44px;
        border-radius: 12px;
        background: rgba(255, 255, 255, .16);
        color: #fff;
        font-size: 20px;
    }
    .kiosk-header .text-muted { color: rgba(255, 255, 255, .8) !important; }
    .kiosk-header .time-display {
        padding: 4px 14px;
        border-radius: 8px;
        background: #fff;
        color: var(--k-head);
        font-size: 1.4rem;
        letter-spacing: .04em;
    }
    .kiosk-header .btn-outline-secondary {
        border-color: rgba(255, 255, 255, .3);
        color: #fff;
        background: transparent;
    }
    .kiosk-header .btn-outline-secondary:hover { background: rgba(255, 255, 255, .1); border-color: rgba(255, 255, 255, .5); color: #fff; }

    /* Column headings: a coloured icon chip per column */
    .kiosk-col-title {
        gap: 10px;
        color: #1f2937;
        font-size: 15px;
        font-weight: 600;
    }
    .kiosk-col-title i {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 30px;
        height: 30px;
        border-radius: 8px;
        background: #fff4e0;
        color: #d98a12;
        font-size: 14px;
    }
    .lane-attendance .kiosk-col-title i { background: #e3f6ec; color: var(--k-green); }
    .lane-details .kiosk-col-title i { background: #e4f4fe; color: #0b8fd0; }
    .kiosk-col-subtitle { font-size: 14px; }
    .kiosk-col-subtitle i { background: #efe9fb !important; color: var(--k-purple) !important; }

    /* Lanes: each column is a panel that holds its heading and its cards,
       so the screen reads as three clear sections. */
    .kiosk-lane {
        height: 100%;
        padding: 0 16px 16px;
        background: #edf1f7;
        border: 1px solid #dde4ee;
        border-top: 4px solid #f0ad4e;
        border-radius: 14px;
    }
    .kiosk-lane.lane-attendance { border-top-color: var(--k-green); }
    .kiosk-lane.lane-details { border-top-color: #0b8fd0; }
    .kiosk-lane > .kiosk-col-title {
        margin: 0 -16px 16px;
        padding: 12px 16px;
        background: #fff;
        border-bottom: 1px solid #dde4ee;
        border-radius: 10px 10px 0 0;
    }
    .kiosk-lane > .kiosk-col-subtitle {
        margin: 24px 0 12px;
        padding: 0;
        background: none;
        border: 0;
    }
    .kiosk-lane-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        margin-left: auto;
        padding: 2px 10px;
        border-radius: 999px;
        background: #eef1f5;
        color: #475569;
        font-size: 12px;
        font-weight: 600;
        line-height: 20px;
    }
    .lane-classes .kiosk-lane-pill { background: #fff4e0; color: #b9700a; }
    .kiosk-lane-pill.is-live { background: #e3f6ec; color: #1b8a4b; }
    .kiosk-lane-pill.is-live::before {
        content: "";
        width: 7px;
        height: 7px;
        border-radius: 50%;
        background: var(--k-green);
        animation: kiosk-live 1.6s ease-in-out infinite;
    }
    @media (prefers-reduced-motion: reduce) { .kiosk-lane-pill.is-live::before { animation: none; } }
    .kiosk-lane .session-card:last-of-type { margin-bottom: 0; }

    /* Cards: white, fine border, quiet shadow */
    .session-card,
    .scanner-section,
    .logbook-form,
    .activity-section {
        border: 1px solid var(--k-line);
        border-radius: 12px;
        box-shadow: 0 1px 2px rgba(16, 24, 40, .05);
    }
    .session-card { transition: box-shadow .15s ease, border-color .15s ease; }
    .session-card:hover { transform: none; box-shadow: 0 4px 12px rgba(16, 24, 40, .08); }
    .session-card h6 { color: var(--k-text); font-weight: 600; }

    /* Status stripe */
    .session-card.pending { border-left: 4px solid var(--k-amber); }
    .session-card.in_progress {
        border-left: 4px solid var(--k-green);
        background: #f6fcf8;
        box-shadow: 0 0 0 1px #bfe6cc, 0 4px 12px rgba(34, 165, 91, .08);
    }
    .session-card.completed { border-left: 4px solid var(--k-grey); opacity: 1; }
    .session-card.completed h6 { color: #475569; }
    .session-card.cancelled { border-left: 4px solid var(--k-red); opacity: .7; }
    .session-card.joint-class .joint-class-badge { border-bottom-color: var(--k-line); }
    .session-card.joint-class .joint-sessions-list { background: #f8fafc; border-top: 1px solid var(--k-line); }

    /* "Live" dot on the class in progress */
    .session-card.in_progress .badge-success { display: inline-flex; align-items: center; gap: 5px; }
    .session-card.in_progress .badge-success::before {
        content: "";
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: #fff;
        animation: kiosk-live 1.6s ease-in-out infinite;
    }
    @keyframes kiosk-live { 0%, 100% { opacity: 1; } 50% { opacity: .25; } }
    @media (prefers-reduced-motion: reduce) {
        .session-card.in_progress .badge-success::before { animation: none; }
    }

    /* Add Extra Class: a dashed "add" tile in the extra-class purple */
    .kiosk-add-btn {
        padding: 12px 16px;
        border: 1px dashed #b9a6e6;
        border-radius: 12px;
        background: #f6f2fd;
        color: var(--k-purple);
        font-weight: 500;
    }
    .kiosk-add-btn:hover,
    .kiosk-add-btn:focus { border-style: solid; border-color: var(--k-purple); background: #efe9fb; color: #5e40a8; }

    /* Camera viewfinder */
    .kiosk-viewfinder {
        position: relative;
        max-width: 500px;
        margin: 0 auto 16px;
        padding: 12px;
        border-radius: 12px;
        background: var(--k-ink);
    }
    .kiosk-viewfinder #reader {
        max-width: none;
        min-height: 280px;
        margin: 0 !important;
        border-radius: 8px;
        background: #263347;
        color: #cbd5e1;
        overflow: hidden;
    }
    .kiosk-viewfinder #reader:empty::before {
        content: "Camera preview appears here";
        font-size: 13px;
        color: #94a3b8;
    }
    .vf-corner {
        position: absolute;
        z-index: 2;
        width: 24px;
        height: 24px;
        border: 3px solid var(--k-blue);
        pointer-events: none;
    }
    .vf-corner.tl { top: 6px; left: 6px; border-right: 0; border-bottom: 0; border-top-left-radius: 8px; }
    .vf-corner.tr { top: 6px; right: 6px; border-left: 0; border-bottom: 0; border-top-right-radius: 8px; }
    .vf-corner.bl { bottom: 6px; left: 6px; border-right: 0; border-top: 0; border-bottom-left-radius: 8px; }
    .vf-corner.br { bottom: 6px; right: 6px; border-left: 0; border-top: 0; border-bottom-right-radius: 8px; }

    /* Stat tiles: softly tinted, the number in its own colour */
    .stats-card {
        border: 0;
        border-radius: 10px;
        box-shadow: none;
        background: #f1f5f9;
    }
    .stats-card.present { background: #e7f6ee; }
    .stats-card.late { background: #fff4e0; }
    .stats-card.late .count { color: #d98a12; }
    .stats-card .count { font-size: 2rem; line-height: 1.2; font-variant-numeric: tabular-nums; }
    .stats-card small { color: #475569; text-transform: uppercase; letter-spacing: .06em; font-size: 11px; font-weight: 600; }

    /* The attendance panel shows it is live with a green top edge */
    #scannerSection { border-top: 4px solid var(--k-green); }

    .btn-end-class { border-radius: 10px; box-shadow: 0 2px 6px rgba(220, 53, 69, .25); }
    .btn-end-class:hover { background: #c82333; }

    /* No class running: a friendly placeholder with a tinted icon */
    #noSessionPlaceholder .fa-chalkboard {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 88px;
        height: 88px;
        border-radius: 50%;
        background: #e3f6ec;
        color: var(--k-green) !important;
        font-size: 2.2rem !important;
    }
    #noSessionPlaceholder h4 { color: #1f2937 !important; font-weight: 600; }
    .kiosk-side-placeholder i {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 56px;
        height: 56px;
        border-radius: 50%;
        background: #e4f4fe;
        color: #0b8fd0;
        font-size: 1.4rem !important;
        opacity: 1 !important;
    }

    /* Right column: each card has its own colour on the top edge and icon */
    .kiosk-card-title { color: var(--k-text); font-weight: 600; }
    .kiosk-card-title i {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 26px;
        height: 26px;
        border-radius: 7px;
        font-size: 12px;
        background: #e4f4fe;
        color: #0b8fd0;
    }
    #studentListSection { border-top: 4px solid #0b8fd0; }
    #logbookSection { border-top: 4px solid var(--k-purple); }
    #logbookSection .kiosk-card-title i { background: #efe9fb; color: var(--k-purple); }
    #activitySection { border-top: 4px solid #17a2b8; }
    #activitySection .kiosk-card-title i { background: #e0f5f8; color: #138496; }
    .scanner-section .kiosk-card-title i { background: #f1f5f9; color: #475569; }
    .activity-tabs { border-bottom-color: var(--k-line); }
    .student-item { border-bottom-color: #eef1f5; }
</style>
@endpush

@section('content')
<div class="kiosk-container">
    <!-- Header -->
    <div class="kiosk-header">
        <div class="row align-items-center">
            <div class="col-md-6">
                <h2 class="mb-1">
                    <i class="fas fa-chalkboard-teacher mr-2"></i>
                    Class Session Kiosk
                </h2>
                <p class="text-muted mb-0">
                    {{ $teacher->first_name ?? '' }} {{ $teacher->last_name ?? '' }} | 
                    {{ date('l, d F Y', strtotime($today)) }}
                </p>
            </div>
            <div class="col-md-6 kiosk-header-right">
                <div class="time-display" id="currentTime">{{ date('H:i:s') }}</div>
                <a href="{{ route('admin.dashboard.index') }}" class="btn btn-outline-secondary btn-sm">
                    <i class="fas fa-arrow-left mr-1"></i> Back to Dashboard
                </a>
            </div>
        </div>
    </div>

    <div class="row kiosk-columns {{ $active_session ? 'is-live' : '' }}">
        <!-- Left Column: Sessions List -->
        <div class="col-lg-4">
            <div class="kiosk-lane lane-classes">
            <h5 class="kiosk-col-title"><i class="fas fa-calendar-day"></i> Today's Classes <span class="kiosk-lane-pill">{{ count($joint_sessions) + count($extra_joint_sessions) }}</span></h5>

            @if($unfinished->isNotEmpty())
            <div class="kiosk-unfinished">
                <strong><i class="fas fa-exclamation-circle"></i> Not finished</strong>
                @foreach($unfinished as $old)
                <div class="kiosk-unfinished-row">
                    <div>
                        {{ $old->subject->code ?? 'Class' }}, {{ $old->date->format('D d M') }} {{ $old->scheduled_start_time->format('H:i') }}
                        <small>{{ $old->status === 'in_progress' ? 'Never ended' : 'Logbook has no topic' }}</small>
                    </div>
                    @if($old->status === 'in_progress')
                    <button type="button" class="btn btn-sm btn-danger" data-end-old="{{ $old->id }}">End it</button>
                    @else
                    <button type="button" class="btn btn-sm btn-secondary manage-completed-btn" data-id="{{ $old->id }}">Logbook</button>
                    @endif
                </div>
                @endforeach
            </div>
            @endif

            @forelse($joint_sessions as $group)
            @include('admin.class-session._class_card', ['room' => $group['sessions'], 'extra' => false])
            @empty
            <div class="session-card text-center">
                <p class="text-muted mb-0">No scheduled classes for today</p>
            </div>
            @endforelse

            @if($extra_joint_sessions)
            <h6 class="kiosk-col-title kiosk-col-subtitle"><i class="fas fa-plus-circle"></i> Extra Classes</h6>
            @foreach($extra_joint_sessions as $group)
            @include('admin.class-session._class_card', ['room' => $group['sessions'], 'extra' => true])
            @endforeach
            @endif

            <!-- Add Extra Class Button -->
            @if($allow_extra_classes)
            <button class="btn kiosk-add-btn btn-block mt-3" id="addExtraClassBtn">
                <i class="fas fa-plus mr-2"></i> Add Extra Class
            </button>
            @endif
            </div>
        </div>

        <!-- Middle Column: Scanner & Stats -->
        <div class="col-lg-5">
            <div class="kiosk-lane lane-attendance">
            <h5 class="kiosk-col-title"><i class="fas fa-qrcode"></i> Attendance
                @if($active_session)
                <span class="kiosk-lane-pill is-live">Live</span>
                @else
                <span class="kiosk-lane-pill">Idle</span>
                @endif
            </h5>
            <!-- Active Session Scanner -->
            <div class="scanner-section" id="scannerSection" style="{{ $active_session ? '' : 'display:none;' }}">
                <div class="text-center mb-3">
                    <h5 id="activeSessionTitle">
                        @if($active_session)
                        {{ $active_session->subject->code ?? '' }} - {{ $active_session->subject->title ?? 'Active Class' }}
                        @else
                        Select a Class to Start
                        @endif
                    </h5>
                    
                    @if($active_session)
                    <div id="activeSessionTime" class="mb-2">
                        <div class="d-flex justify-content-center align-items-center flex-wrap">
                            <span class="badge badge-info mr-2 mb-1"><i class="fas fa-play-circle"></i> Started {{ $active_session->actual_start_time->format('H:i') }}</span>
                            <span class="badge badge-warning mr-2 mb-1"><i class="fas fa-hourglass-end"></i> Ends {{ $active_session->scheduled_end_time->format('H:i') }}</span>
                        </div>
                        <div class="mt-2">
                            <div class="d-flex justify-content-between small mb-1">
                                <span>Running for <strong id="elapsedMinutes">{{ $active_session->elapsed_minutes }}</strong> min</span>
                                <span id="remainingTime"></span>
                            </div>
                            <div class="progress" style="height: 8px;">
                                <div class="progress-bar bg-success" role="progressbar" id="sessionProgressBar" style="width: {{ $active_session->progress_percentage }}%"></div>
                            </div>
                        </div>
                    </div>
                    @endif
                </div>

                <!-- QR Scanner -->
                <div class="kiosk-viewfinder">
                    <span class="vf-corner tl"></span><span class="vf-corner tr"></span><span class="vf-corner bl"></span><span class="vf-corner br"></span>
                    <div id="reader" class="mb-4"></div>
                </div>
                
                <!-- Scanner Controls -->
                <div class="text-center mb-3" id="scannerControls">
                    <button type="button" class="btn btn-info btn-sm" id="startScannerBtn">
                        <i class="fa fa-camera"></i> Start Scanner
                    </button>
                    <button type="button" class="btn btn-secondary btn-sm" id="stopScannerBtn" style="display: none;">
                        <i class="fa fa-stop"></i> Stop Scanner
                    </button>
                    <div id="scannerStatus" class="text-muted mt-2 small"></div>
                </div>

                <!-- Typed, or a handheld scanner on the card's barcode -->
                <form id="typedScan" class="kiosk-typed mb-4" autocomplete="off">
                    <label for="typedMatricule" class="sr-only">Matricule</label>
                    <input type="text" class="form-control" id="typedMatricule" placeholder="No card? Type the matricule" title="A handheld scanner on the barcode of the card works here too" autocapitalize="characters" spellcheck="false" maxlength="191" required>
                    <button type="submit" class="btn btn-primary">Scan in</button>
                </form>

                <!-- Stats -->
                <div class="row mb-4">
                    <div class="col-4">
                        <div class="stats-card present">
                            <div class="count" id="presentCount">0</div>
                            <small>Present</small>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="stats-card late">
                            <div class="count" id="lateCount">0</div>
                            <small>Late</small>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="stats-card total">
                            <div class="count" id="totalCount">0</div>
                            <small>Total</small>
                        </div>
                    </div>
                </div>

                <!-- End Session Button -->
                <div class="text-center kiosk-end">
                    <button class="btn btn-end-class text-white" id="endSessionBtn" style="{{ $active_session ? '' : 'display:none;' }}">
                        <i class="fas fa-stop-circle mr-2"></i> End Class Session
                    </button>
                    <button type="button" class="btn btn-link btn-sm mt-2" id="undoStartBtn" style="display: none;">Started by mistake? Undo the start</button>
                </div>

                <!-- Recent Scans -->
                <div class="mt-4">
                    <h6 class="kiosk-card-title"><i class="fas fa-history"></i> Recent Scans</h6>
                    <div id="recentScans" class="student-list" style="max-height: 200px;">
                        <!-- Populated via JS -->
                    </div>
                </div>
            </div>

            <!-- Placeholder when no session active -->
            <div class="scanner-section text-center" id="noSessionPlaceholder" style="{{ $active_session ? 'display:none;' : '' }}">
                <i class="fas fa-chalkboard fa-5x text-muted mb-4"></i>
                <h4 class="text-muted">No Active Class</h4>
                <p class="text-muted">Start a class from the left panel to begin attendance tracking</p>
            </div>
            </div>
        </div>

        <!-- Right Column: Student List & Logbook -->
        <div class="col-lg-3">
            <div class="kiosk-lane lane-details">
            <h5 class="kiosk-col-title"><i class="fas fa-clipboard-list"></i> Class Details</h5>
            @unless($active_session)
            <div class="logbook-form kiosk-side-placeholder">
                <i class="fas fa-users"></i>
                <p class="mb-0">Students, the logbook and class chat appear here once a class is running.</p>
            </div>
            @endunless
            <!-- Student List -->
            <div class="logbook-form mb-4" id="studentListSection" style="{{ $active_session ? '' : 'display:none;' }}">
                <h6 class="kiosk-card-title"><i class="fas fa-users"></i> Students</h6>
                <div class="student-list" id="studentList">
                    <!-- Populated via JS -->
                </div>
            </div>

            <!-- Logbook Form -->
            <div class="logbook-form" id="logbookSection" style="{{ $active_session ? '' : 'display:none;' }}">
                <h6 class="kiosk-card-title"><i class="fas fa-book"></i> Class Logbook</h6>
                <form id="logbookForm" autocomplete="off">
                    <div class="form-group">
                        <label>Topic Covered</label>
                        <input type="text" class="form-control" name="topic_covered" id="topicCovered" placeholder="Enter topic..." maxlength="500" value="{{ $active_session->logbook->topic_covered ?? '' }}">
                    </div>
                    <div class="form-group">
                        <label>Content Summary</label>
                        <textarea class="form-control" name="content_summary" id="contentSummary" rows="2" placeholder="Brief summary...">{{ $active_session->logbook->content_summary ?? '' }}</textarea>
                    </div>
                    <div class="form-group">
                        <label>Assignments Given</label>
                        <input type="text" class="form-control" name="assignments_given" id="assignmentsGiven" placeholder="Any assignments?" value="{{ $active_session->logbook->assignments_given ?? '' }}">
                    </div>
                    <div class="form-group">
                        <label>Remarks</label>
                        <textarea class="form-control" name="remarks" id="remarks" rows="2" placeholder="Additional remarks...">{{ $active_session->logbook->remarks ?? '' }}</textarea>
                    </div>
                    {{-- Kept on the page when the school does not use class reps, so
                         the script has one shape to deal with. --}}
                    <div class="form-group" @unless($settings['allow_class_rep_selection'] ?? true) style="display: none;" @endunless>
                        <label>Class Representative</label>
                        <select class="form-control" id="classRepSelect" data-initial-value="{{ $active_session->class_rep_enroll_id ?? '' }}">
                            <option value="">-- Select (Optional) --</option>
                            <!-- Populated via JS -->
                        </select>
                        <div id="delegateCheckboxContainer" style="{{ ($active_session && $active_session->class_rep_enroll_id) ? '' : 'display: none;' }}">
                            <div class="form-check mt-2">
                                <input class="form-check-input" type="checkbox" id="delegateLogbook" {{ ($active_session && $active_session->logbook_delegated) ? 'checked' : '' }}>
                                <label class="form-check-label" for="delegateLogbook">
                                    <i class="fas fa-book mr-1"></i> Delegate logbook filling
                                </label>
                            </div>
                            <div class="form-check mt-1">
                                <input class="form-check-input" type="checkbox" id="delegateAttendance" {{ ($active_session && $active_session->attendance_delegated) ? 'checked' : '' }}>
                                <label class="form-check-label" for="delegateAttendance">
                                    <i class="fas fa-clipboard-check mr-1"></i> Delegate attendance marking
                                </label>
                            </div>
                            <small class="form-text text-muted mt-1">The class rep can perform these tasks from their student portal</small>
                        </div>
                        <div class="alert alert-info mt-2 py-2" id="delegationStatus" style="{{ ($active_session && ($active_session->logbook_delegated || $active_session->attendance_delegated)) ? '' : 'display: none;' }}">
                            <i class="fas fa-info-circle mr-1"></i> 
                            <span id="delegationStatusText">
                                @if($active_session && $active_session->logbook_delegated && $active_session->attendance_delegated)
                                    Logbook & Attendance delegated to class rep
                                @elseif($active_session && $active_session->logbook_delegated)
                                    Logbook delegated to class rep
                                @elseif($active_session && $active_session->attendance_delegated)
                                    Attendance delegated to class rep
                                @endif
                            </span>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-block" id="saveLogbookBtn">
                        <i class="fas fa-save mr-2"></i> Save Logbook
                    </button>
                </form>
            </div>

            <!-- Student Activity Section -->
            <div class="activity-section" id="activitySection" style="{{ $active_session ? '' : 'display:none;' }}">
                <h6 class="kiosk-card-title"><i class="fas fa-comments"></i> Student Activity</h6>
                
                <div class="activity-tabs">
                    <button class="activity-tab active" data-tab="chat" onclick="switchActivityTab('chat')">
                        <i class="fas fa-comment-dots"></i> Chat
                        <span class="badge badge-primary" id="chatCount">0</span>
                    </button>
                    <button class="activity-tab" data-tab="questions" onclick="switchActivityTab('questions')">
                        <i class="fas fa-question-circle"></i> Questions
                        <span class="badge badge-info" id="questionsCount">0</span>
                    </button>
                    <button class="activity-tab" data-tab="alerts" onclick="switchActivityTab('alerts')">
                        <i class="fas fa-bell"></i> Alerts
                        <span class="badge badge-warning" id="alertsCount">0</span>
                    </button>
                </div>

                <!-- Chat Tab -->
                <div class="activity-content" id="chatTab">
                    <div id="chatMessagesList">
                        <div class="no-activity">
                            <i class="fas fa-comments"></i>
                            <p>No messages yet</p>
                        </div>
                    </div>
                    <!-- Lecturer Chat Input -->
                    <div class="lecturer-chat-input mt-3">
                        <div class="input-group">
                            <input type="text" class="form-control" id="lecturerChatInput" placeholder="Send a message to students..." maxlength="500">
                            <div class="input-group-append">
                                <button class="btn btn-primary" type="button" id="lecturerSendBtn">
                                    <i class="fas fa-paper-plane"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Questions Tab -->
                <div class="activity-content" id="questionsTab" style="display: none;">
                    <div id="questionsList">
                        <div class="no-activity">
                            <i class="fas fa-question-circle"></i>
                            <p>No questions yet</p>
                        </div>
                    </div>
                    <!-- Quick Answer Input -->
                    <div class="lecturer-answer-section mt-3" id="answerSection" style="display: none;">
                        <div class="alert alert-info mb-2" id="answeringQuestion"></div>
                        <div class="input-group">
                            <input type="text" class="form-control" id="lecturerAnswerInput" placeholder="Type your answer...">
                            <div class="input-group-append">
                                <button class="btn btn-success" type="button" id="submitAnswerBtn">
                                    <i class="fas fa-check"></i> Answer
                                </button>
                                <button class="btn btn-secondary" type="button" onclick="cancelAnswer()">
                                    <i class="fas fa-times"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Alerts Tab -->
                <div class="activity-content" id="alertsTab" style="display: none;">
                    <div id="alertsList">
                        <div class="no-activity">
                            <i class="fas fa-bell"></i>
                            <p>No alerts yet</p>
                        </div>
                    </div>
                </div>
            </div>
            </div>
        </div>
    </div>
</div>

<!-- Add Extra Class Modal -->
<div class="modal fade kiosk-ui" id="extraClassModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Add Extra Class</h5>
                <button type="button" class="btn-close" data-dismiss="modal" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="extraClassForm">
                    <div class="form-group">
                        <label>Course <span class="text-danger">*</span></label>
                        <select class="form-control" name="subject_id" id="extraSubject" required>
                            <option value="">-- Select Course --</option>
                            @foreach($subjects as $subject)
                            <option value="{{ $subject->id }}" 
                                    data-programs="{{ json_encode($subject->classes->pluck('program_id')->unique()->values()) }}"
                                    data-sessions="{{ json_encode($subject->classes->pluck('session_id')->unique()->values()) }}"
                                    data-semesters="{{ json_encode($subject->classes->pluck('semester_id')->unique()->values()) }}"
                                    data-sections="{{ json_encode($subject->classes->pluck('section_id')->unique()->values()) }}">
                                {{ $subject->code }} - {{ $subject->title }}
                            </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Program(s) <span class="text-danger">*</span></label>
                        <small class="text-muted d-block mb-2">Select multiple programs to create a joint class</small>
                        <div id="extraProgramCheckboxes" class="program-checkbox-list border rounded p-2" style="max-height: 200px; overflow-y: auto;">
                            @foreach($programs as $program)
                            <div class="custom-control custom-checkbox">
                                <input type="checkbox" class="custom-control-input extra-program-checkbox" 
                                       id="extraProgram_{{ $program->id }}" value="{{ $program->id }}">
                                <label class="custom-control-label" for="extraProgram_{{ $program->id }}">
                                    {{ $program->short_form ?? $program->title }}
                                </label>
                            </div>
                            @endforeach
                        </div>
                        <small class="text-info mt-1 d-block" id="selectedProgramCount">0 program(s) selected</small>
                    </div>
                    <div class="form-group">
                        <label>Academic Year <span class="text-danger">*</span></label>
                        <select class="form-control" name="session_id" id="extraSession" required>
                            <option value="">-- Select Academic Year --</option>
                            @foreach($academic_sessions as $academic_session)
                            <option value="{{ $academic_session->id }}">{{ $academic_session->title }}</option>
                            @endforeach
                        </select>
                    </div>
                    @include('common.inc.semester_year_field', ['year_target' => '#extraSemester'])
                    <div class="form-group">
                        <label>Semester <span class="text-danger">*</span></label>
                        <select class="form-control" name="semester_id" id="extraSemester" required>
                            <option value="">-- Select Semester --</option>
                            @foreach($semesters as $semester)
                            <option value="{{ $semester->id }}">{{ $semester->title }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Section</label>
                        <select class="form-control" name="section_id" id="extraSection">
                            <option value="">-- All Sections --</option>
                            @foreach($sections as $section)
                            <option value="{{ $section->id }}">{{ $section->title }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="row">
                        <div class="col-6">
                            <div class="form-group">
                                <label>Start Time <span class="text-danger">*</span></label>
                                <input type="time" class="form-control" name="start_time" id="extraStartTime" required>
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="form-group">
                                <label>End Time <span class="text-danger">*</span></label>
                                <input type="time" class="form-control" name="end_time" id="extraEndTime" required>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-success" id="createExtraClassBtn">Create Class</button>
            </div>
        </div>
    </div>
</div>

<!-- Manage Completed Session Modal -->
<div class="modal fade kiosk-ui" id="manageCompletedModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header bg-secondary text-white">
                <h5 class="modal-title"><i class="fas fa-edit mr-2"></i>Manage Completed Session</h5>
                <button type="button" class="btn-close btn-close-white" data-dismiss="modal" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="completedSessionInfo" class="mb-3">
                    <h6 id="completedSessionTitle">Loading...</h6>
                    <small class="text-muted" id="completedSessionTime"></small>
                </div>
                
                <!-- Students who came in and left without scanning out -->
                <div class="card mb-3" id="clockOutCard" style="display: none;">
                    <div class="card-header bg-primary text-white">
                        <h6 class="mb-0"><i class="fas fa-qrcode mr-2"></i>Student Clock Out Scanner</h6>
                    </div>
                    <div class="card-body">
                        <p class="text-muted small mb-2">These students scanned in and left without scanning out, so they count as absent. Scanning out now makes them present.</p>
                        <div id="completedSessionReader" style="width: 100%; max-width: 400px; margin: 0 auto;"></div>
                        <div class="text-center mt-2">
                            <button type="button" class="btn btn-success btn-sm" id="startClockOutScannerBtn">
                                <i class="fas fa-play mr-1"></i> Start Scanner
                            </button>
                            <button type="button" class="btn btn-danger btn-sm" id="stopClockOutScannerBtn" style="display:none;">
                                <i class="fas fa-stop mr-1"></i> Stop Scanner
                            </button>
                        </div>
                        <div id="clockOutScanResult" class="text-center mt-2"></div>
                    </div>
                </div>

                <!-- Student Attendance List -->
                <div class="card">
                    <div class="card-header">
                        <h6 class="mb-0"><i class="fas fa-users mr-2"></i>Student Attendance Status</h6>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive" style="max-height: 250px; overflow-y: auto;">
                            <table class="table table-sm table-hover mb-0">
                                <thead class="thead-light">
                                    <tr>
                                        <th>Student</th>
                                        <th>Matricule</th>
                                        <th>Clock In</th>
                                        <th>Clock Out</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody id="completedStudentList">
                                    <tr><td colspan="5" class="text-center">Loading...</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Logbook Section -->
                <div class="card mt-3">
                    <div class="card-header">
                        <h6 class="mb-0"><i class="fas fa-book mr-2"></i>Class Logbook</h6>
                    </div>
                    <div class="card-body">
                        <form id="completedLogbookForm" autocomplete="off">
                            <div class="form-group">
                                <label for="completedTopicCovered">Topic Covered</label>
                                <input type="text" class="form-control" id="completedTopicCovered" maxlength="500">
                            </div>
                            <div class="form-group">
                                <label for="completedContentSummary">Content Summary</label>
                                <textarea class="form-control" id="completedContentSummary" rows="2"></textarea>
                            </div>
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label for="completedLearningObjectives">Learning Objectives</label>
                                        <textarea class="form-control" id="completedLearningObjectives" rows="2"></textarea>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label for="completedTeachingMethods">Teaching Methods</label>
                                        <textarea class="form-control" id="completedTeachingMethods" rows="2"></textarea>
                                    </div>
                                </div>
                            </div>
                            <div class="form-group">
                                <label for="completedAssignments">Assignments Given</label>
                                <input type="text" class="form-control" id="completedAssignments">
                            </div>
                            <div class="form-group">
                                <label for="completedRemarks">Remarks</label>
                                <textarea class="form-control" id="completedRemarks" rows="2"></textarea>
                            </div>
                        </form>
                    </div>
                    <div class="card-footer">
                        <button type="submit" form="completedLogbookForm" class="btn btn-primary btn-sm" id="saveCompletedLogbookBtn">
                            <i class="fas fa-save mr-1"></i> Save Logbook
                        </button>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

@endsection

@push('scripts')
@include('admin.class-session._kiosk_script')
@endpush
