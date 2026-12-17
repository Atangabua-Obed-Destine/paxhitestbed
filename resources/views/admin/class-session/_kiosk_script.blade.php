<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="{{ asset('dashboard/js/html5-qrcode.min.js') }}"></script>
<script>
(function () {
    'use strict';

    const activeId = {{ $active_session ? $active_session->id : 'null' }};
    const COOLDOWN = {{ (int) ($settings['scan_cooldown_seconds'] ?? 60) }} * 1000;
    const REFRESH = {{ max(10, (int) ($settings['kiosk_auto_refresh_seconds'] ?? 30)) }} * 1000;
    const UNDO_MINUTES = {{ \App\Http\Controllers\Admin\ClassSessionController::UNDO_MINUTES }};
    const NEEDS_TOPIC = @json((bool) ($settings['require_logbook_completion'] ?? true));
    const BASE = @json(url('admin/class-session'));
    const CSRF = @json(csrf_token());
    // The school's clock, not the phone's: a phone set wrong showed a class
    // that had run for "-1 minutes".
    const SKEW = {{ now()->getTimestampMs() }} - Date.now();
    const ZONE = @json(config('app.timezone'));
    const now = () => new Date(Date.now() + SKEW);

    const $id = id => document.getElementById(id);
    const on = (id, event, fn) => $id(id)?.addEventListener(event, fn);

    // Anything typed by a student, or coming from a record, goes through here
    // before it reaches innerHTML. The XSS middleware lets <img> through, so
    // nothing below may be trusted as markup.
    const esc = value => String(value ?? '').replace(/[&<>"']/g, c => '&#' + c.charCodeAt(0) + ';');

    // ---------------------------------------------------------------- server

    /** Always resolves to {status, message, ...}: what to show is never a guess. */
    async function call(path, body) {
        let response;
        try {
            response = await fetch(BASE + '/' + path, {
                method: body ? 'POST' : 'GET',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF },
                body: body ? JSON.stringify(body) : undefined,
            });
        } catch (e) {
            return { status: 'error', offline: true, message: 'No connection. Check the internet and try again.' };
        }
        const data = await response.json().catch(() => null);

        if (response.status === 401 || response.status === 419) {
            return { status: 'error', message: 'You have been signed out. Reload the page and sign in again.' };
        }
        if (data?.errors) {
            return { status: 'error', message: Object.values(data.errors).flat().join(' ') };
        }
        if (!response.ok || !data) {
            return { status: 'error', message: data?.message || 'The server could not do this. Try again.' };
        }
        return data;
    }

    const problem = message => Swal.fire({ icon: 'error', title: 'Not done', text: message });

    // While the lecturer is being asked something, no card is taken: the notice
    // of a scan would close the question, and the topic typed in it.
    let asking = 0;
    async function dialog(options) {
        asking++;
        try { return await Swal.fire(options); } finally { asking--; }
    }
    const toast = (title, icon = 'success') => Swal.fire({ toast: true, position: 'top-end', icon, title, showConfirmButton: false, timer: 3000 });
    const reload = () => window.location.assign(@json(route('admin.class-session.kiosk')));

    function beep(good) {
        try {
            const audio = new (window.AudioContext || window.webkitAudioContext)();
            const tone = audio.createOscillator();
            const gain = audio.createGain();
            tone.connect(gain);
            gain.connect(audio.destination);
            tone.frequency.value = good ? 800 : 300;
            gain.gain.value = 0.3;
            tone.start();
            setTimeout(() => { tone.stop(); audio.close(); }, good ? 150 : 350);
        } catch (e) { /* no sound here */ }
    }

    // ----------------------------------------------------------------- clock

    const startedAt = @json($active_session ? $active_session->actual_start_time->toIso8601String() : null);
    const endsAt = @json($active_session ? $active_session->scheduled_end_time->toIso8601String() : null);

    function tick() {
        $id('currentTime').textContent = now().toLocaleTimeString('en-GB', { timeZone: ZONE });
        if (!startedAt) return;

        const ran = Math.max(0, Math.floor((now() - new Date(startedAt)) / 60000));
        const left = Math.ceil((new Date(endsAt) - now()) / 60000);
        const over = left < 0;
        $id('elapsedMinutes').textContent = ran;
        $id('remainingTime').innerHTML = over
            ? `<span class="text-danger"><i class="fas fa-exclamation-triangle"></i> ${-left} min past the end</span>`
            : `<span class="text-success"><i class="fas fa-hourglass-half"></i> ${left} min left</span>`;
        const bar = $id('sessionProgressBar');
        bar.style.width = (over ? 100 : Math.min(100, ran / Math.max(1, ran + left) * 100)) + '%';
        bar.className = 'progress-bar ' + (over ? 'bg-danger' : 'bg-success');
    }
    setInterval(tick, 1000);
    tick();

    // ------------------------------------------------- start, undo, not held

    document.addEventListener('click', async event => {
        const button = event.target.closest('[data-start],[data-not-held],[data-reopen],[data-go-scanner],[data-end-old],.manage-completed-btn,[data-question-id]');
        if (!button) return;
        const d = button.dataset;

        if ('goScanner' in d) {
            $id('scannerSection').scrollIntoView({ behavior: 'smooth' });
        } else if (d.start) {
            start(d.start.split(','));
        } else if (d.notHeld) {
            const ask = await dialog({
                title: 'This class is not being held?', input: 'text', inputPlaceholder: 'Reason (optional)', inputAttributes: { maxlength: 500 },
                text: 'Nobody is marked absent. You can reopen it today.', showCancelButton: true, confirmButtonText: 'Not held',
            });
            if (ask.isConfirmed) after(await call('cancel', { session_id: d.notHeld, action: 'not_held', reason: ask.value }));
        } else if (d.reopen) {
            after(await call('cancel', { session_id: d.reopen, action: 'reopen' }));
        } else if (d.endOld) {
            const ask = await dialog({
                title: 'End this class?', input: 'text', inputPlaceholder: 'Topic covered', inputAttributes: { maxlength: 500 },
                text: 'It closes at its timetabled end. Students who scanned in stay present.', showCancelButton: true, confirmButtonText: 'End it',
            });
            if (ask.isConfirmed) finish(await call('end', { session_id: d.endOld, topic_covered: ask.value }));
        } else if (button.classList.contains('manage-completed-btn')) {
            openManage(d.id);
        } else if (d.questionId) {
            chooseQuestion(d.questionId, button.querySelector('p')?.textContent || '');
        }
    });

    function after(data) {
        if (data.status !== 'success') return problem(data.message);
        reload();
    }

    async function start(ids) {
        const ask = await dialog({
            title: ids.length > 1 ? 'Start the joint class?' : 'Start the class?',
            text: ids.length > 1 ? `Attendance opens for ${ids.length} programs at once.` : 'Attendance opens for this class.',
            icon: 'question', showCancelButton: true, confirmButtonText: 'Yes, start',
        });
        if (!ask.isConfirmed) return;

        Swal.fire({ title: 'Starting...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
        const refused = [];
        for (const id of ids) {
            const data = await call('start', { session_id: id });
            if (data.status !== 'success') refused.push(data.message);
        }
        if (refused.length) {
            await dialog({
                icon: 'error',
                title: refused.length === ids.length ? 'Not started' : `${ids.length - refused.length} of ${ids.length} started`,
                text: [...new Set(refused)].join(' '),
            });
            if (refused.length === ids.length) return;
        }
        reload();
    }

    // ------------------------------------------------------------------- end

    const count = id => parseInt($id(id).textContent, 10) || 0;

    on('endSessionBtn', 'click', async () => {
        await readLogbook();
        if (count('presentCount') === 0 && count('totalCount') > 0) {
            const ask = await dialog({
                title: 'Nobody has been scanned', icon: 'warning',
                text: `Ending the class now marks all ${count('totalCount')} students absent.`,
                showCancelButton: true, showDenyButton: true,
                confirmButtonText: 'Started by mistake: undo', denyButtonText: 'End, all absent', cancelButtonText: 'Go back',
            });
            if (ask.isConfirmed) return undo();
            if (!ask.isDenied) return;
        }

        const ask = await dialog({
            title: 'End the class?', icon: 'question',
            text: `${count('presentCount')} of ${count('totalCount')} scanned in; the others are marked absent. The class has run for ${$id('elapsedMinutes').textContent} of ${Math.round((new Date(endsAt) - new Date(startedAt)) / 60000)} minutes.`,
            input: 'text', inputLabel: NEEDS_TOPIC ? 'Topic covered (your hour is recorded once this is filled)' : 'Topic covered',
            inputValue: $id('topicCovered').value, inputAttributes: { maxlength: 500 },
            showCancelButton: true, confirmButtonText: 'End the class',
        });
        if (!ask.isConfirmed) return;

        // What was typed in the logbook and not saved is not lost.
        $id('topicCovered').value = ask.value;
        const saved = await saveLogbook();
        if (saved.status !== 'success') return problem(saved.message);
        finish(await call('end', { session_id: activeId }));
    });

    async function finish(data) {
        if (data.status !== 'success') return problem(data.message);
        const s = data.session;
        await dialog({
            icon: 'success', title: data.message,
            html: `${s.present_count} of ${s.total_count} present, ${s.duration_minutes} minutes.<br>${esc(s.hour_note)}`,
            confirmButtonText: 'OK',
        });
        reload();
    }

    // Once somebody is in, a start can be undone for the first minutes only.
    function undoable() {
        const young = now() - new Date(startedAt) < UNDO_MINUTES * 60000;
        $id('undoStartBtn').style.display = young || !count('presentCount') ? '' : 'none';
    }

    async function undo() {
        after(await call('cancel', { session_id: activeId, action: 'undo' }));
    }

    on('undoStartBtn', 'click', async () => {
        const ask = await dialog({
            title: 'Undo the start?',
            text: 'The class goes back to not started and nothing is recorded.'
                + (count('presentCount') ? ` The ${count('presentCount')} already scanned in are taken off this class.` : ''),
            icon: 'question', showCancelButton: true, confirmButtonText: 'Undo the start',
        });
        if (ask.isConfirmed) undo();
    });

    // ------------------------------------------------------------ the camera

    /** One camera scanner: start and stop buttons, a status line, a callback. */
    function camera(reader, startBtn, stopBtn, size, onCode) {
        let scanner = null;
        const show = running => {
            $id(startBtn).style.display = running ? 'none' : 'inline-block';
            $id(stopBtn).style.display = running ? 'inline-block' : 'none';
        };
        const say = text => { if (reader === 'reader') $id('scannerStatus').textContent = text; };
        const api = {
            async start() {
                if (scanner) return;
                if (typeof Html5Qrcode === 'undefined') return say('The scanner did not load. Reload the page, or type the matricule.');
                say('Starting the camera...');
                scanner = new Html5Qrcode(reader);
                try {
                    await scanner.start({ facingMode: 'environment' },
                        { fps: 10, qrbox: { width: size, height: size }, aspectRatio: 1.0 }, onCode, () => {});
                    show(true);
                    say('Hold the QR code of the ID card in front of the camera');
                } catch (e) {
                    scanner = null;
                    show(false);
                    say('No camera: allow it in the browser and press Start Scanner, or type the matricule below.');
                }
            },
            async stop() {
                if (!scanner) return;
                const s = scanner;
                scanner = null;
                show(false);
                say('Scanner stopped');
                try { await s.stop(); s.clear(); } catch (e) { /* already stopped */ }
            },
        };
        on(startBtn, 'click', api.start);
        on(stopBtn, 'click', api.stop);
        return api;
    }

    // A card held in front of the camera is read ten times a second. It counts
    // again only after it has been taken away and the waiting time has passed.
    const cards = new Map();
    function fresh(code) {
        const t = Date.now();
        const card = cards.get(code) || { seen: 0, taken: 0 };
        const held = t - card.seen < 3000;
        card.seen = t;
        cards.set(code, card);
        if (held || t - card.taken < COOLDOWN) return false;
        card.taken = t;
        return true;
    }

    // Not on a phone, where it would open the keyboard over the camera.
    function readyToType() {
        if (matchMedia('(pointer: fine)').matches) $id('typedMatricule').focus({ preventScroll: true });
    }

    let busy = false;
    async function scan(code, how) {
        // A handheld scanner can be quicker than the network: what is typed
        // waits its turn, it is never dropped.
        while (busy || asking) await new Promise(done => setTimeout(done, 100));
        busy = true;
        const data = await call('scan', { session_id: activeId, student_id: code, how });
        busy = false;

        beep(data.status === 'success');
        if (asking) { // a question was opened while this card was on its way
            if (data.status !== 'success') return cards.delete(code);
            recent(data);
            if (!data.session_ended) loadStudents();
            return;
        }
        // For a typed number, a toast: a dialog would take the cursor out of
        // the box and swallow the next card. After a camera scan the cursor
        // goes back there without the page jumping away from the camera.
        const notice = how === 'typed' ? { toast: true, position: 'top-end' } : { returnFocus: false, didClose: readyToType };
        if (data.status === 'success') {
            Swal.fire({
                ...notice, icon: 'success', title: data.action === 'clock_in' ? (data.is_late ? 'In, late' : 'In') : 'Out',
                html: `<strong>${esc(data.student)}</strong><br>${esc(data.matricule)}<br><small>${esc(data.program)}</small><br>${esc(data.time)}`,
                timer: 1500, showConfirmButton: false,
            });
            recent(data);
            counts(data.stats);
            if (data.session_ended) return ended();
            loadStudents();
        } else if (data.status === 'pending_approval') {
            leaveEarly(data);
        } else {
            // Not recorded: the card may be tried again, at once when it was the
            // connection, and otherwise when it has been taken away.
            if (data.offline) cards.delete(code);
            else if (data.status === 'error' && cards.has(code)) cards.get(code).taken = 0;
            Swal.fire({ ...notice, icon: data.status === 'warning' ? 'info' : 'error', title: data.message, timer: 4000, showConfirmButton: false });
        }
    }

    function ended() {
        Swal.fire({ icon: 'info', title: 'The class has ended', text: 'A student scanned out after its end, or it was ended on another screen.', timer: 4000, showConfirmButton: false }).then(reload);
    }

    async function leaveEarly(data) {
        busy = true; // no other card is read while this is being decided
        const ask = await dialog({
            title: 'Leaving early?', icon: 'warning',
            html: `<strong>${esc(data.student)}</strong> (${esc(data.matricule)}) scanned again, ${data.remaining_minutes} minutes before the end at ${esc(data.scheduled_end_time)}.`,
            showCancelButton: true, showDenyButton: true,
            confirmButtonText: 'Let them leave', denyButtonText: 'End the class for all', cancelButtonText: 'They stay', focusCancel: true,
        });
        let type = ask.isConfirmed ? 'leave_permission' : null;
        if (ask.isDenied) {
            const sure = await dialog({ title: 'End the class for everyone?', icon: 'question', showCancelButton: true, confirmButtonText: 'Yes, end it' });
            if (sure.isConfirmed) type = 'end_class';
        }
        busy = false;
        if (!type) return;

        const result = await call('approve-early-clockout', { attendance_id: data.attendance_id, approval_type: type });
        if (result.status !== 'success') return problem(result.message);
        recent(result);
        if (result.session_ended) return reload();
        toast(result.message);
        loadStudents();
    }

    function recent(data) {
        const list = $id('recentScans');
        const item = document.createElement('div');
        const into = data.action === 'clock_in';
        item.className = 'student-item recent-scan ' + (into ? 'clocked-in' : 'clocked-out');
        item.innerHTML = `
            <div><strong>${esc(data.student)}</strong><br><small>${esc(data.matricule)}</small></div>
            <div class="text-right"><span class="badge ${into ? 'badge-success' : 'badge-secondary'}">${into ? 'IN' : 'OUT'}</span><br><small>${esc(data.time)}</small></div>`;
        list.prepend(item);
        while (list.children.length > 10) list.lastChild.remove();
    }

    // Typed, or sent by a handheld scanner, which types the number and Enter.
    on('typedScan', 'submit', event => {
        event.preventDefault();
        const box = $id('typedMatricule');
        const code = box.value.trim();
        box.value = '';
        box.focus();
        if (code) scan(code, 'typed');
    });

    // --------------------------------------------------------- the register

    function counts(stats) {
        if (!stats) return;
        $id('presentCount').textContent = stats.present;
        if (stats.late !== undefined) $id('lateCount').textContent = stats.late;
        if (stats.total !== undefined) $id('totalCount').textContent = stats.total;
        undoable();
    }

    async function loadStudents() {
        const data = await call(activeId + '/students');
        if (data.status !== 'success') return;

        const students = data.students.sort((a, b) => a.name.localeCompare(b.name));
        counts({ present: students.filter(s => s.clock_in_time).length, late: students.filter(s => s.is_late).length, total: students.length });

        const groups = {};
        students.forEach(s => (groups[data.is_joint_class ? s.program || 'Unknown' : ''] ||= []).push(s));
        const list = $id('studentList');
        list.innerHTML = students.length ? '' : '<p class="text-muted p-3 mb-0">Nobody is registered for this course.</p>';
        Object.keys(groups).sort().forEach(program => {
            if (program) {
                list.insertAdjacentHTML('beforeend', `<div class="program-header mt-2 mb-1"><strong class="text-info"><i class="fas fa-users"></i> ${esc(program)}</strong> <span class="badge badge-secondary">${groups[program].length}</span></div>`);
            }
            groups[program].forEach(s => list.insertAdjacentHTML('beforeend', studentRow(s)));
        });

        const rep = $id('classRepSelect');
        if (rep) {
            const chosen = rep.value || data.class_rep_enroll_id || '';
            rep.innerHTML = '<option value="">-- Select (Optional) --</option>'
                + students.map(s => `<option value="${s.enroll_id}">${esc(s.matricule)} - ${esc(s.name)}${data.is_joint_class ? ' (' + esc(s.program) + ')' : ''}</option>`).join('');
            rep.value = chosen;
            delegation();
        }

        const title = $id('activeSessionTitle');
        if (data.is_joint_class && !title.querySelector('.joint-badge')) {
            title.insertAdjacentHTML('beforeend', ` <span class="joint-badge badge badge-info"><i class="fas fa-users"></i> ${data.program_count} Programs</span>`);
        }
    }

    function studentRow(s) {
        const colour = { Present: 'badge-success', Late: 'badge-warning' }[s.status_label] || 'badge-secondary';
        const state = (s.has_clocked_out ? 'clocked-out' : s.clock_in_time ? 'clocked-in' : '') + (s.is_late ? ' late' : '');
        return `<div class="student-item ${state}">
            <div><strong>${esc(s.name)}</strong><br><small>${esc(s.matricule)}</small>
                ${s.portal_blocked_by_fees ? '<br><small class="text-warning" title="This student cannot open the Class Hub until their fees are settled. It does not stop you marking them present."><i class="fas fa-lock"></i> Portal locked (fees)</small>' : ''}</div>
            <div class="text-right"><span class="badge ${colour}">${s.clock_in_time ? esc(s.status_label) : 'Not yet in'}</span>
                ${s.clock_in_time ? `<br><small>In: ${esc(s.clock_in_time)}</small>` : ''}
                ${s.clock_out_time ? `<br><small>Out: ${esc(s.clock_out_time)}</small>` : ''}</div>
        </div>`;
    }

    // --------------------------------------------------- logbook, class rep

    const liveFields = { topic_covered: 'topicCovered', content_summary: 'contentSummary', assignments_given: 'assignmentsGiven', remarks: 'remarks' };

    // The class rep may be writing in the same book. Only what was changed on
    // this page is sent, so an empty box here never wipes what they wrote.
    async function saveLogbook() {
        const body = { session_id: activeId };
        Object.entries(liveFields).forEach(([field, id]) => {
            if ($id(id).value !== $id(id).defaultValue) body[field] = $id(id).value.trim();
        });
        const data = await call('update-logbook', body);
        if (data.status === 'success') Object.values(liveFields).forEach(id => { $id(id).defaultValue = $id(id).value; });
        return data;
    }

    /** Bring in what the class rep wrote, in the boxes not being changed here. */
    async function readLogbook() {
        const data = await call(activeId + '/details');
        if (data.status !== 'success') return;
        Object.entries(liveFields).forEach(([field, id]) => {
            const box = $id(id);
            const untouched = box.value === box.defaultValue;
            box.defaultValue = data.session[field] || '';
            if (untouched) box.value = box.defaultValue;
        });
    }

    on('logbookForm', 'submit', async event => {
        event.preventDefault();
        const data = await saveLogbook();
        data.status === 'success' ? toast(data.message, data.is_completed ? 'success' : 'info') : problem(data.message);
    });

    on('classRepSelect', 'change', async function () {
        const data = await call('update-class-rep', { session_id: activeId, class_rep_enroll_id: this.value || null });
        if (data.status !== 'success') return problem(data.message);
        // With nobody chosen, what was handed over comes back.
        if (!this.value) ['delegateLogbook', 'delegateAttendance'].forEach(id => { $id(id).checked = false; });
        $id('delegateCheckboxContainer').style.display = this.value ? 'block' : 'none';
        delegation();
        toast(this.value ? 'Class representative chosen' : 'No class representative');
    });

    [['delegateLogbook', 'logbook'], ['delegateAttendance', 'attendance']].forEach(([id, type]) => on(id, 'change', async function () {
        const data = await call('toggle-delegation', { session_id: activeId, type, delegated: this.checked });
        if (data.status !== 'success') {
            this.checked = !this.checked;
            return problem(data.message);
        }
        delegation();
        toast(data.message);
    }));

    function delegation() {
        const what = [$id('delegateLogbook').checked && 'Logbook', $id('delegateAttendance').checked && 'Attendance'].filter(Boolean);
        const rep = $id('classRepSelect');
        $id('delegationStatusText').textContent = what.length ? `${what.join(' and ')} handed to ${rep.options[rep.selectedIndex]?.text || 'the class rep'}` : '';
        $id('delegationStatus').style.display = what.length ? 'block' : 'none';
    }

    // ----------------------------------------------------------- extra class

    const allSemesters = @json($semesters);
    const lists = { extraSession: @json($academic_sessions), extraSection: @json($sections) };

    on('addExtraClassBtn', 'click', () => {
        $id('extraClassForm').reset();
        $('#extraSubject').trigger('change.select2');
        narrow();
        $('#extraClassModal').modal('show');
    });

    const programBoxes = () => [...document.querySelectorAll('.extra-program-checkbox')];
    const chosenPrograms = () => programBoxes().filter(b => b.checked).map(b => b.value);

    function countPrograms() {
        const n = chosenPrograms().length;
        $id('selectedProgramCount').textContent = n + ' program(s) selected';
        $id('selectedProgramCount').className = (n ? 'text-success' : 'text-info') + ' mt-1 d-block';
    }
    programBoxes().forEach(b => b.addEventListener('change', countPrograms));

    // Searchable course picker. It sits in a modal, so select2 must attach its
    // dropdown there or the search box cannot take focus. The listener on it is
    // native and never hears the jQuery change select2 fires, so a pick is
    // passed on as a native change.
    $('#extraSubject').select2({ dropdownParent: $('#extraClassModal'), width: '100%' })
        .on('select2:select select2:clear', function () { this.dispatchEvent(new Event('change')); });
    on('extraSubject', 'change', narrow);

    /** Only what this lecturer teaches the chosen course to. */
    function narrow() {
        const picked = $id('extraSubject').selectedOptions[0];
        const allowed = key => picked?.value ? JSON.parse(picked.dataset[key] || '[]') : null;
        const programs = allowed('programs');

        programBoxes().forEach(b => {
            const ok = !programs || programs.includes(Number(b.value));
            b.closest('.custom-control').style.display = ok ? 'block' : 'none';
            b.checked = ok && (b.checked || programs?.length === 1);
        });
        countPrograms();

        fill('extraSession', allowed('sessions'));
        fill('extraSection', allowed('sections'));
        const semesters = allowed('semesters');
        setExtraSemesters(semesters ? allSemesters.filter(s => semesters.includes(s.id)) : allSemesters);
    }

    function fill(id, allowed) {
        const select = $id(id);
        const rows = lists[id].filter(row => !allowed || allowed.includes(row.id));
        select.innerHTML = `<option value="">-- ${id === 'extraSection' ? 'All Sections' : 'Select'} --</option>`
            + rows.map(row => `<option value="${row.id}">${esc(row.title)}</option>`).join('');
        if (allowed && rows.length === 1) select.value = rows[0].id;
    }

    // #extraSemester is fronted by the shared Year select
    // (common/inc/semester_year_field), which publishes a handle on it. Every
    // refill must go through that handle: writing <option> in directly fills
    // the semesters and leaves the required Year select empty.
    function setExtraSemesters(rows) {
        const handle = $('#extraSemester').data('semesterYearHandle');
        if (handle) return handle.setLookup(rows);
        $id('extraSemester').innerHTML = '<option value="">-- Select --</option>' + rows.map(s => `<option value="${s.id}">${esc(s.title)}</option>`).join('');
    }

    on('createExtraClassBtn', 'click', async function () {
        const body = {
            subject_id: $id('extraSubject').value, program_ids: chosenPrograms(),
            session_id: $id('extraSession').value, semester_id: $id('extraSemester').value, section_id: $id('extraSection').value || null,
            start_time: $id('extraStartTime').value, end_time: $id('extraEndTime').value,
        };
        if (!body.subject_id || !body.program_ids.length || !body.session_id || !body.semester_id || !body.start_time || !body.end_time) {
            return problem('Fill in the course, at least one program, the academic year, the semester and both times.');
        }
        if (body.end_time <= body.start_time) return problem('The class must end after it starts.');

        this.disabled = true;
        const data = await call('create-extra', body);
        this.disabled = false;
        after(data);
    });

    // ------------------------------------------------ an ended class: Manage

    let managing = null;
    const outScanner = $id('completedSessionReader')
        ? camera('completedSessionReader', 'startClockOutScannerBtn', 'stopClockOutScannerBtn', 200, scanOut) : null;

    async function openManage(id) {
        managing = id;
        const data = await call(id + '/details');
        if (data.status !== 'success') return problem(data.message);
        showManage(data);
        $('#manageCompletedModal').modal('show');
    }

    const bookFields = {
        topic_covered: 'completedTopicCovered', content_summary: 'completedContentSummary', assignments_given: 'completedAssignments',
        learning_objectives: 'completedLearningObjectives', teaching_methods: 'completedTeachingMethods', remarks: 'completedRemarks',
    };

    function showManage(data) {
        const s = data.session;
        $id('completedSessionTitle').textContent = `${s.subject?.code || ''} - ${s.subject?.title || ''}` + (data.is_joint_class ? ` (${data.program_count} programs)` : '');
        $id('completedSessionTime').textContent = `${s.date}, ${s.actual_start_time?.slice(0, 5) || '-'} to ${s.actual_end_time?.slice(0, 5) || '-'}. ${s.hour_note}`;
        Object.entries(bookFields).forEach(([field, id]) => { $id(id).value = s[field] || ''; });

        // Only when there is somebody to scan out: students who came in and
        // left without scanning, at a school that does not close them itself.
        const left = data.students.filter(x => x.status === 'I');
        $id('clockOutCard').style.display = s.is_today && left.length ? '' : 'none';

        $id('completedStudentList').innerHTML = data.students.sort((a, b) => a.student_name.localeCompare(b.student_name)).map(x => `
            <tr><td>${esc(x.student_name)}${data.is_joint_class ? `<br><small class="text-muted">${esc(x.program)}</small>` : ''}</td>
                <td><code>${esc(x.matricule)}</code></td>
                <td>${esc(x.clock_in_time || '-')}</td><td>${esc(x.clock_out_time || '-')}</td>
                <td><span class="badge ${{ Present: 'badge-success', Late: 'badge-warning', Absent: 'badge-danger' }[x.status_label] || 'badge-secondary'}">${esc(x.status_label)}</span></td></tr>`).join('')
            || '<tr><td colspan="5" class="text-center text-muted">No students</td></tr>';
    }

    async function scanOut(code) {
        if (!fresh(code)) return;
        const data = await call('scan-clock-out', { session_id: managing, student_id: code });
        beep(data.status === 'success');
        $id('clockOutScanResult').innerHTML = `<span class="${data.status === 'success' ? 'text-success' : 'text-danger'}">${esc(data.message)}</span>`;
        if (data.status !== 'success') return;
        const details = await call(managing + '/details');
        if (details.status === 'success') showManage(details);
    }
    $('#manageCompletedModal').on('hidden.bs.modal', () => outScanner?.stop());

    on('completedLogbookForm', 'submit', async event => {
        event.preventDefault();
        const body = { session_id: managing };
        Object.entries(bookFields).forEach(([field, id]) => { body[field] = $id(id).value.trim(); });
        const data = await call('update-logbook', body);
        if (data.status !== 'success') return problem(data.message);
        await Swal.fire({ icon: data.is_completed ? 'success' : 'info', title: data.message, text: data.hour_note });
        reload();
    });

    // ------------------------------------------- chat, questions and alerts

    window.switchActivityTab = function (tab) {
        document.querySelectorAll('.activity-tab').forEach(t => t.classList.toggle('active', t.dataset.tab === tab));
        ['chat', 'questions', 'alerts'].forEach(t => { $id(t + 'Tab').style.display = t === tab ? 'block' : 'none'; });
    };

    const nothing = (icon, text) => `<div class="no-activity"><i class="fas ${icon}"></i><p>${text}</p></div>`;
    const tag = program => program ? `<span class="badge badge-info ml-1">${esc(program)}</span>` : '';

    async function loadActivity() {
        const data = await call(activeId + '/activity');
        if (data.status !== 'success') return;
        $id('chatCount').textContent = data.messages.length;
        $id('questionsCount').textContent = data.questions.length;
        $id('alertsCount').textContent = data.alerts.length;

        $id('chatMessagesList').innerHTML = data.messages.map(m => `
            <div class="chat-message-lecturer ${m.is_lecturer ? 'from-lecturer' : ''}">
                <div class="chat-avatar-sm ${m.is_lecturer ? 'lecturer' : ''}">${esc((m.sender_name || 'S').charAt(0).toUpperCase())}</div>
                <div class="chat-content">
                    <div class="chat-sender-name">${esc(m.sender_name)}${m.is_lecturer ? '<span class="badge badge-primary ml-1">Lecturer</span>' : tag(m.program)}</div>
                    <div class="chat-text">${esc(m.message)}</div>
                    <div class="chat-time">${esc(m.formatted_time)}</div>
                </div>
            </div>`).join('') || nothing('fa-comments', 'No messages yet');

        $id('questionsList').innerHTML = data.questions.map(q => `
            <div class="question-item ${q.is_answered ? 'answered' : ''}" ${q.is_answered ? '' : `data-question-id="${q.id}"`}>
                <div class="d-flex justify-content-between align-items-start">
                    <div><strong>${q.is_anonymous ? 'Anonymous' : esc(q.student_name)}</strong>${tag(q.program)}
                        <span class="badge question-badge ${q.is_answered ? 'badge-success' : 'badge-warning'} ml-2">${q.is_answered ? 'Answered' : 'Click to Answer'}</span></div>
                    <small class="text-muted">${esc(q.formatted_time)}</small>
                </div>
                <p class="mb-1 mt-2">${esc(q.question)}</p>
                ${q.is_answered && q.answer ? `<div class="alert alert-success py-1 px-2 mt-2 mb-0"><small><strong>Answer:</strong> ${esc(q.answer)}</small></div>` : ''}
            </div>`).join('') || nothing('fa-question-circle', 'No questions yet');

        const icons = { exam: 'fa-clipboard-list', assignment: 'fa-tasks', deadline: 'fa-calendar-times' };
        $id('alertsList').innerHTML = data.alerts.map(a => `
            <div class="alert-item ${esc(a.alert_type)}">
                <div class="alert-icon"><i class="fas ${icons[a.alert_type] || 'fa-bell'}"></i></div>
                <div class="flex-grow-1">
                    <div class="d-flex justify-content-between"><strong>${esc(a.title)}</strong><span class="badge badge-secondary">${Number(a.upvotes) || 0} upvotes</span></div>
                    <p class="mb-1 small">${esc(a.content)}</p>
                    ${a.due_date ? `<small class="text-muted"><i class="fas fa-clock mr-1"></i>Due: ${esc(a.due_date)} ${esc(a.due_time)}</small>` : ''}
                    <div class="small text-muted mt-1">By: ${esc(a.student_name)}${tag(a.program)}</div>
                </div>
            </div>`).join('') || nothing('fa-bell', 'No alerts yet');
    }

    const entered = fn => event => { if (event.key === 'Enter') { event.preventDefault(); fn(); } };

    async function sendMessage() {
        const box = $id('lecturerChatInput');
        const message = box.value.trim();
        if (!message) return;
        const data = await call('send-message', { session_id: activeId, message });
        if (data.status !== 'success') return problem(data.message);
        box.value = '';
        loadActivity();
    }
    on('lecturerSendBtn', 'click', sendMessage);
    on('lecturerChatInput', 'keydown', entered(sendMessage));

    let question = null;
    function chooseQuestion(id, text) {
        question = id;
        $id('answerSection').style.display = 'block';
        $id('answeringQuestion').textContent = 'Answering: ' + text;
        $id('lecturerAnswerInput').focus();
    }
    window.cancelAnswer = function () {
        question = null;
        $id('answerSection').style.display = 'none';
        $id('lecturerAnswerInput').value = '';
    };
    async function sendAnswer() {
        const answer = $id('lecturerAnswerInput').value.trim();
        if (!answer || !question) return;
        const data = await call('answer-question', { session_id: activeId, question_id: question, answer });
        if (data.status !== 'success') return problem(data.message);
        window.cancelAnswer();
        loadActivity();
        toast('Answer sent');
    }
    on('submitAnswerBtn', 'click', sendAnswer);
    on('lecturerAnswerInput', 'keydown', entered(sendAnswer));

    // ---------------------------------------------------------- while it runs

    if (activeId) {
        camera('reader', 'startScannerBtn', 'stopScannerBtn', 250, code => { if (!busy && !asking && fresh(code)) scan(code, 'camera'); }).start();
        loadStudents();
        loadActivity();
        readyToType();

        const every = (ms, fn) => setInterval(() => { if (!document.hidden) fn(); }, ms);
        every(10000, loadActivity);
        every(REFRESH, async () => {
            const data = await call(activeId + '/stats');
            if (data.status !== 'success') return;
            // Ended elsewhere: by the class rep's scanner, or on another screen.
            if (data.session_status === 'completed') return ended();
            // Somebody came in through the class rep's scanner.
            if (data.stats.present !== count('presentCount')) loadStudents();
        });
    }
})();
</script>
