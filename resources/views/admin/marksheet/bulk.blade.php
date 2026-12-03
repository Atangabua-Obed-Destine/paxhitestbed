<!DOCTYPE html>
<html lang="en-US">
<head>
    <meta charset="utf-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <meta name="viewport" content="width=device-width,maximum-scale=1.0">
    <title>{{ $title }}</title>

    @include('admin.marksheet.partials.styles')

    <style type="text/css">
    /* Each transcript is its own sheet of paper. Without this the next
       student's record continues down the same page as the previous one. */
    @media print {
      .tp-page { page-break-after: always; }
      .tp-page:last-of-type { page-break-after: auto; }

      /* One watermark for the run, not one per transcript.

         In print the watermark is position:fixed, which is what puts one on
         every sheet of a transcript that runs long. A fixed box belongs to the
         document rather than to the element it was written in, so a run of
         three students stamped three identical marks on top of each other on
         every page and the diagonal came out three times as dark -- measured
         at six text runs a page where there should be two.

         They all carry the same institution name, so the first one serves the
         whole run. The sibling combinator, not :first-of-type: the toolbar
         above is also a div, so the first .tp-page is not the first div. */
      .tp-page ~ .tp-page .tp-watermark { display: none; }
      /* ...and every page lets it through. Each transcript's white page
         painted over that one mark, so only the first student's sheet showed
         a watermark. The paper is white already. */
      .tp-page { background: transparent; }
    }
    @media screen {
      .bulk-bar {
        position: sticky;
        top: 0;
        z-index: 10;
        background: #1a1a1a;
        color: #fff;
        padding: 10px 18px;
        font-family: 'Source Sans Pro', Arial, sans-serif;
        font-size: 13px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
      }
      .bulk-bar button {
        background: #fff;
        color: #1a1a1a;
        border: 0;
        border-radius: 4px;
        padding: 6px 14px;
        font-weight: 700;
        cursor: pointer;
      }
      .bulk-actions { display: flex; align-items: center; gap: 16px; }
      .bulk-toggle { display: flex; align-items: center; gap: 6px; cursor: pointer; user-select: none; }
      .bulk-toggle input { width: 15px; height: 15px; cursor: pointer; }
      .bulk-missing {
        max-width: 210mm;
        margin: 16px auto 0;
        padding: 12px 16px;
        background: #f8ece8;
        border: 1px solid #e0bfb4;
        border-radius: 6px;
        font-family: 'Source Sans Pro', Arial, sans-serif;
        font-size: 12px;
        color: #7a2e1a;
      }
    }
    @media print {
      .bulk-bar, .bulk-missing { display: none; }
    }
    </style>
</head>

<body>

<div class="bulk-bar">
    <span>
        {{ trans_choice(':count transcript ready to print|:count transcripts ready to print', count($transcripts), ['count' => count($transcripts)]) }}
        @if(!empty($skipped))
            &middot; {{ count($skipped) }} {{ __('could not be included') }}
        @endif
    </span>
    <span class="bulk-actions">
        {{-- Reloads the run with or without the semesters that have no
             published marks yet, so the choice can be made after looking. --}}
        <label class="bulk-toggle">
            <input type="checkbox" id="published-only" data-param="published_only" @checked(request()->boolean('published_only'))>
            {{ __('Only semesters with published marks') }}
        </label>
        <label class="bulk-toggle">
            <input type="checkbox" data-param="no_letterhead" @checked(request()->boolean('no_letterhead'))>
            {{ __('Without letterhead') }}
        </label>
        {{-- Sideways transcripts only (Settings -> Marksheet): scales each
             one down just enough to fit on one sheet. See partials/shrink. --}}
        @if((bool) optional($marksheet ?? null)->landscape)
        <label class="bulk-toggle">
            <input type="checkbox" data-param="shrink" @checked(request()->boolean('shrink'))>
            {{ __('Shrink to one page') }}
        </label>
        @endif
        {{-- Saves the run as one PDF file, made on the server by the same
             engine that prints, so it matches the printout page for page.
             Only where the server has Chrome (App\Services\TranscriptPdf). --}}
        @if(app(\App\Services\TranscriptPdf::class)->available() && auth()->user()->can($access . '-download'))
        <button type="button" id="download-pdf" class="bulk-download" data-url="{{ route($route . '.bulk.pdf', request()->query()) }}">{{ __('Download PDF') }}</button>
        @endif
        {{-- The same run as a Word document with editable tables
             (App\Services\TranscriptWord). --}}
        @if(app(\App\Services\TranscriptWord::class)->available() && auth()->user()->can($access . '-download'))
        <button type="button" id="download-word" class="bulk-download" data-url="{{ route($route . '.bulk.word', request()->query()) }}">{{ __('Download Word') }}</button>
        @endif
        <button type="button" onclick="(window.tpShrinkReady || Promise.resolve()).then(function () { window.print(); });">{{ __('btn_print') }}</button>
    </span>
</div>

@if(!empty($skipped))
{{-- Named rather than silently dropped: a bulk run that quietly prints fewer
     transcripts than were selected is how someone hands out an incomplete set
     without noticing. --}}
<div class="bulk-missing">
    <strong>{{ __('Not included') }}:</strong>
    {{ implode(', ', $skipped) }}
</div>
@endif

@foreach($transcripts as $transcript)
    @include('admin.marksheet.partials.page', [
        'row' => $transcript['student'],
        'currentEnroll' => $transcript['enroll'],
        'selectedProgramId' => $transcript['program_id'],
        'transcriptRecord' => $transcript['record'],
    ])
@endforeach
@include('admin.marksheet.partials.shrink')

<!-- Bulk Print Js -->
<script src="{{ asset('dashboard/plugins/jquery/js/jquery.min.js') }}"></script>
<script>
    // Fetched rather than followed, so the button can say it is working (a
    // long run takes a while) and say so plainly if it fails.
    document.querySelectorAll('.bulk-download').forEach(function (btn) {
        var label = btn.textContent;
        btn.addEventListener('click', function () {
            if (btn.disabled) return;
            btn.disabled = true;
            btn.textContent = @json(__('Preparing...'));
            fetch(btn.dataset.url, { credentials: 'same-origin' })
                .then(function (res) {
                    if (!res.ok) throw new Error(res.status);
                    var cd = res.headers.get('Content-Disposition') || '';
                    var m = cd.match(/filename="([^"]+)"/);
                    return res.blob().then(function (blob) { return { blob: blob, name: m ? m[1] : 'transcripts' }; });
                })
                .then(function (file) {
                    var a = document.createElement('a');
                    a.href = URL.createObjectURL(file.blob);
                    a.download = file.name;
                    document.body.appendChild(a);
                    a.click();
                    setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
                })
                .catch(function () {
                    alert(@json(__('The file could not be made. Please try again, or use Print.')));
                })
                .then(function () { btn.disabled = false; btn.textContent = label; });
        });
    });

    document.querySelectorAll('.bulk-toggle input[data-param]').forEach(function (box) {
        box.addEventListener('change', function () {
            var url = new URL(window.location.href);
            if (this.checked) url.searchParams.set(this.dataset.param, '1');
            else url.searchParams.delete(this.dataset.param);
            window.location.href = url.toString();
        });
    });
</script>

</body>
</html>
