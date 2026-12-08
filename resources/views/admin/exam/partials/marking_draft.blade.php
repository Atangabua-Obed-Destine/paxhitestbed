{{--
  The "Save draft" button of the marks sheet (ExamMarkingController::draft).

  Kept apart from marking_aids, which never saves anything.
--}}

@push('scripts')
<script>
(function () {
    'use strict';

    var form = document.getElementById('marksForm');

    if (!form) { return; }

    /* Keeps what is typed without submitting it. The page stays where it is, so
       a lost connection costs nothing: what was typed is still in the boxes and
       the button can be pressed again. */
    var btnDraft = document.getElementById('btnSaveDraft');
    var elState = document.getElementById('exmDraftState');

    if (btnDraft) {
        btnDraft.addEventListener('click', function () {
            var label = btnDraft.innerHTML;
            var say = function (text, bad) {
                elState.textContent = text;
                elState.className = bad ? 'exm-count-bad' : 'exm-count-ok';
            };
            var edits = 0;
            var watch = function () { edits++; };

            btnDraft.disabled = true;
            btnDraft.textContent = btnDraft.getAttribute('data-saving');
            form.addEventListener('input', watch);

            fetch(btnDraft.getAttribute('data-url'), {
                method: 'POST', body: new FormData(form), credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            }).then(function (res) {
                return res.json().catch(function () { return {}; }).then(function (data) {
                    if (!res.ok || !data.ok) {
                        say(data.message || btnDraft.getAttribute('data-failed'), true);
                        return;
                    }
                    var refused = data.refused || [];
                    say(data.message + (refused.length ? ' ' + btnDraft.getAttribute('data-refused') + ' ' + refused.slice(0, 3).join(' ') : '')
                        + (data.closed ? ' ' + data.closed : ''), refused.length > 0 || !!data.closed);
                    if (!refused.length && !data.closed && edits === 0) {
                        form.dispatchEvent(new Event('exm:kept'));
                    }
                });
            }).catch(function () {
                say(btnDraft.getAttribute('data-failed'), true);
            }).then(function () {
                form.removeEventListener('input', watch);
                btnDraft.disabled = false;
                btnDraft.innerHTML = label;
            });
        });
    }
})();
</script>
@endpush
