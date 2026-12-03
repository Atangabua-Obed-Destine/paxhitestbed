{{--
    The transcript stylesheet, shared by the three views
    that show one: download, print, and the bulk print of many.

    They were near-identical copies of ~870 lines before this - the two that
    existed differed by nine, all of them in the closing script block - so a
    fix applied to one silently missed the other. A bulk view would have made
    that three.
--}}
    <style type="text/css">
    /* ===============================================
       {{ institution_name() }} — Official Transcript Print
       =============================================== */

    @import url('https://fonts.googleapis.com/css2?family=Merriweather:wght@400;700;900&family=Source+Sans+Pro:wght@400;600;700&display=swap');

    @php
        // Settings -> Marksheet. Off by default, so a school that never touches
        // it keeps the portrait transcript registrars and embassies expect.
        $tpLandscape = (bool) (optional($marksheet ?? null)->landscape);
    @endphp
    @page {
      size: A4 {{ $tpLandscape ? 'landscape' : 'portrait' }};
      margin: 0;
    }
    @page :footer { display: none; }
    @page :header { display: none; }

    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

    body {
      margin: 0;
      padding: 0;
      background: #f5f5f5;
      font-family: 'Source Sans Pro', 'Segoe UI', Arial, sans-serif;
      font-size: 11px;
      color: #1a1a1a;
      -webkit-print-color-adjust: exact !important;
      print-color-adjust: exact !important;
    }

    /* --- Page container --- */
    .tp-page {
      position: relative;
      width: {{ $tpLandscape ? '297mm' : '210mm' }};
      min-height: {{ $tpLandscape ? '210mm' : '297mm' }};
      margin: 0 auto;
      background: #fff;
      overflow: hidden;
    }

    /* --- Letterhead ---
       The institution's letterhead is shared with every other document, so it
       is not changed at the source. On a transcript it was taking 56mm of a
       297mm page — a fifth of the sheet before a single mark was printed — so
       it is scaled down here only, where the space is needed. */
    /* --- The sheet, as a table, so the letterhead repeats ---
       .tp-sheet holds the whole transcript: its <thead> is the letterhead and
       its one body cell is the record. A table header is drawn again at the
       top of every page the table breaks onto, so a transcript that runs to a
       second or third sheet carries the institution's name on each of them.

       table-layout is fixed on purpose. The letterhead HTML a school pastes
       into Academic -> Letterhead can carry its own table at a width over
       100% (this install's is 109.167%); with automatic layout that widens
       the column the record sits in, and the marks drift off the right edge
       rather than being clipped at the page boundary as they are now. */
    .tp-sheet {
      width: 100%;
      table-layout: fixed;
      border-collapse: collapse;
      border-spacing: 0;
    }
    .tp-sheet > thead > tr > td,
    .tp-sheet > tbody > tr > td {
      padding: 0;
      border: 0;
      vertical-align: top;
    }
    /* Above the watermark rather than behind it. The band is the one part of
       the page a reader uses to tell whose document this is, and on a second
       sheet it lands where the diagonal is at its darkest. */
    .tp-sheet-head {
      position: relative;
      z-index: 1;
    }

    .tp-page .letterhead {
      /* Not scaled down. A zoom here shrank the institution's name and address
         to three-quarters size, which left them looking small and marooned in
         the middle of a full-width band - the letterhead stopped reading as a
         letterhead. The space it was buying is found in the margins instead. */
      width: 100%;
      /* Inside the paper's margins. The page prints edge to edge (@page margin
         is 0, so the watermark can be placed) and the record below keeps 36px
         of side padding, but the letterhead had none: the name, address and
         crest ran to the top and to both edges of the sheet. The sides now
         line up with the record's, and the top is clear of the printer's
         unprintable strip. The letterhead is the sheet's repeated <thead>, so
         every page gets this top margin, not only the first. */
      padding: 8mm 36px 0 36px;
    }

    /* --- Letterhead background --- */
    .tp-letterhead {
      position: absolute;
      top: 0; left: 0;
      width: 100%;
      height: auto;
      z-index: 0;
      pointer-events: none;
    }

    /* --- Verification QR ---
       Generated locally, not fetched from an image service: a transcript has
       to verify in an office with no internet, and the address of every
       document issued should not be handed to a third party. */
    .tp-verify {
      display: flex;
      align-items: center;
      gap: 12px;
      flex: 1 1 auto;
      min-width: 0;
    }
    /* 70px still scans reliably at this error-correction level; the code is
       only carrying a short verification URL. */
    .tp-verify-qr {
      width: 70px;
      height: 70px;
      flex: 0 0 70px;
    }
    .tp-verify-qr svg { width: 100%; height: 100%; display: block; }
    .tp-verify-text {
      font-size: 8.5px;
      color: #444;
      line-height: 1.5;
    }
    .tp-verify-text strong {
      display: block;
      font-size: 9px;
      text-transform: uppercase;
      letter-spacing: 0.6px;
      color: #1a1a1a;
      margin-bottom: 2px;
    }
    .tp-verify-code {
      font-family: 'Consolas', 'Courier New', monospace;
      letter-spacing: 0.6px;
      color: #1a1a1a;
      font-weight: 700;
    }

    /* --- Watermark ---
       The institution's name, from Settings, laid diagonally behind the record.
       Light enough to read straight through: a transcript has to stay legible
       when photocopied, and a watermark that fights the marks defeats itself.

       One per sheet of paper, which took three attempts to get right, each one
       measured off the printed PDF rather than reasoned about:

         - absolute, inset 0 on .tp-page -- one mark stretched over the whole
           record and centred in it, so on a two-page transcript it sat across
           the fold and page 2 came out with none at all. This is what it was.
         - inside the repeated letterhead header, so it would repeat with it --
           Chrome clips a repeated header's overflow to the table fragment, and
           page 2's came out sliced down the diagonal with its left third gone.
         - fixed, in print only. A fixed box is laid out against the page box,
           so the printer draws one on every sheet, in the same place on each.

       On screen there are no pages to be fixed to, and a viewport-pinned
       watermark would follow the reader down a scrolling document, so the
       screen keeps the old absolute mark inside the page it belongs to.

       z-index 0 against .tp-content's z-index 1: genuinely behind the record
       rather than over it.

       It is centred on the upper part of the sheet, not the middle of it, and
       `bottom` is what does that. The foot of the page carries the signature
       rules and the verification block, and a watermark glyph sharing a
       baseline with 8px type does not sit politely behind it -- the two sets
       of glyphs collide and the printed page reads VERIFYTHISTRANSCRIPT, with
       the spaces gone. scripts/transcript_layout_test.php checks for exactly
       that. A transcript that runs long is a nuisance; one whose verification
       cannot be read is not a verifiable document. */
    .tp-watermark {
      position: absolute;
      top: 0; left: 0; right: 0; bottom: 22%;
      z-index: 0;
      display: flex;
      align-items: center;
      justify-content: center;
      pointer-events: none;
      overflow: hidden;
    }
    @media print {
      .tp-watermark {
        position: fixed;
        top: 0; left: 0; right: 0; bottom: 22%;
      }
    }
    .tp-watermark span {
      transform: rotate(-32deg);
      font-family: 'Merriweather', Georgia, serif;
      font-weight: 900;
      text-transform: uppercase;
      letter-spacing: 6px;
      text-align: center;
      line-height: 1.15;
      /* Wraps rather than scaling to fit, so a long diocesan name stays
         readable instead of shrinking to nothing on a wide page. */
      width: 150mm;
      color: rgba(26, 26, 26, 0.055);
      -webkit-print-color-adjust: exact;
      print-color-adjust: exact;
    }

    /* --- Content overlay --- */
    .tp-content {
      position: relative;
      z-index: 1;
      /* Was 190px, reserving room for a letterhead that used to be
         absolutely positioned at the top of the page. The letterhead is
         now normal flow content rendered above this block, so that
         reservation became an empty band sitting under it. */
      /* Tightened so two semesters of marks fit on the sheet with the
         letterhead, details and signatures. The side margins are kept wide
         enough to bind or hole-punch without cutting into the record. */
      padding: 14px 36px 16px 36px;
    }

    /* --- Document title --- */
    .tp-doc-title {
      text-align: center;
      margin-bottom: 6px;
      padding-bottom: 4px;
      border-bottom: 2.5px double #1a1a1a;
    }
    .tp-doc-title h2 {
      font-family: 'Merriweather', Georgia, serif;
      font-size: 16px;
      font-weight: 900;
      letter-spacing: 4px;
      text-transform: uppercase;
      color: #1a1a1a;
      margin: 0;
    }
    .tp-doc-title .tp-doc-subtitle {
      font-size: 9.5px;
      letter-spacing: 1.5px;
      color: #555;
      text-transform: uppercase;
      margin-top: 3px;
    }

    /* --- Student Information Grid --- */
    .tp-info-section {
      margin-bottom: 8px;
    }
    .tp-info-grid {
      display: table;
      width: 100%;
      border-collapse: collapse;
    }
    .tp-info-row {
      display: table-row;
    }
    .tp-info-cell {
      display: table-cell;
      padding: 1.5px 0;
      font-size: 10.5px;
      vertical-align: top;
    }
    /* The label column shrinks to its widest label rather than taking a fixed
       22%, so the colon sits against the word instead of stranded across the
       page after a short one like SEX - and every colon still lines up, because
       a table column is one width for all its rows. */
    .tp-info-label {
      width: 1%;
      white-space: nowrap;
      font-weight: 700;
      color: #333;
      text-transform: uppercase;
      font-size: 9.5px;
      letter-spacing: 0.4px;
      padding-right: 8px;
    }
    /* The colon belongs to the label. On the value it pushed the first line in
       by two characters, so a wrapping programme title had its second line
       hanging out to the left of its own first line. */
    .tp-info-label::after {
      content: ':';
      color: #555;
      font-weight: 400;
      margin-left: 6px;
    }
    .tp-info-value {
      font-weight: 600;
      color: #1a1a1a;
      padding-right: 26px;
    }
    /* Nothing to separate from on the right-hand pair. */
    .tp-info-row .tp-info-value:last-child {
      padding-right: 0;
    }
    .tp-info-divider {
      height: 1px;
      background: #ccc;
      margin: 6px 0;
    }

    /* --- Matricule highlight --- */
    .tp-matricule {
      font-family: 'Consolas', 'Courier New', monospace;
      font-weight: 700;
      letter-spacing: 1.2px;
      color: #1a1a1a;
    }

    /* --- Summary bar --- */
    .tp-summary-bar {
      display: flex;
      justify-content: space-between;
      align-items: center;
      padding: 5px 14px;
      /* Below the results table now, so it needs room above rather than below. */
      margin-top: 9px;
      margin-bottom: 0;
      page-break-inside: avoid;
      border: 1.5px solid #1a1a1a;
      background: transparent;
    }
    .tp-summary-item {
      text-align: center;
      flex: 1;
    }
    .tp-summary-item + .tp-summary-item {
      border-left: 1px solid #999;
    }
    .tp-summary-label {
      display: block;
      font-size: 8px;
      text-transform: uppercase;
      letter-spacing: 0.8px;
      color: #555;
      font-weight: 600;
    }
    .tp-summary-value {
      display: block;
      font-size: 14px;
      font-weight: 900;
      font-family: 'Merriweather', serif;
      color: #1a1a1a;
      line-height: 1.3;
    }
    .tp-summary-value.tp-gpa-big {
      font-size: 18px;
    }

    /* A semester is kept whole: on a four-semester transcript the page break
       used to fall in the middle of one, so a reader saw half its courses, its
       subtotal on the next sheet, and no indication that the two belonged
       together. A semester that will not fit in the space left moves down
       intact instead. */
    .tp-records-table tbody {
      break-inside: avoid;
      page-break-inside: avoid;
    }

    @if($tpLandscape)
    /* --- The semesters in two columns ---
       Each semester is a table of its own; the page splits them, in order,
       into two columns of about equal height (see the page), so a short
       resit sits under its semester rather than beside a long one with blank
       space below it. Every tbody carries its own column headers, so a
       standalone table still reads correctly on its own. */
    .tp-sem-cols {
      display: flex;
      gap: 5mm;
      align-items: flex-start;
    }
    .tp-sem-col {
      /* min-width:0 stops a long course title forcing a column wider than
         its half. */
      flex: 1 1 0;
      min-width: 0;
      display: flex;
      flex-direction: column;
      gap: 3mm;
    }
    .tp-sem-cell > table {
      width: 100%;
      border-collapse: collapse;
    }
    /* Half the width means half the room for a course title, so the type scale
       comes down with it rather than wrapping every title onto three lines. */
    .tp-sem-cell .tp-records-table tbody td { font-size: 9px; }
    .tp-sem-cell .tp-col-headers th { font-size: 7px; }
    .tp-sem-cell .tp-sem-header td { font-size: 9px; }
    /* Rows set close, single-spaced, as a register is: the padding and the
       font's own leading were half of every row's height. */
    .tp-sem-cell .tp-records-table tbody td { padding: 0 3px; line-height: 1.15; }
    .tp-sem-cell .tp-col-headers th { padding: 1px 3px; line-height: 1.1; }
    .tp-sem-cell .tp-sem-header td { padding: 2px 3px 1px; }
    .tp-sem-cell .tp-sem-subtotal td { padding: 1.5px 3px 0; }
    .tp-sem-cell .tp-sem-gpa td { padding: 0 3px 2px; }
    /* The course title takes the width the figures do not need, so fewer
       titles wrap onto a second line. */
    .tp-sem-cell .tp-col-code { width: 11%; }
    .tp-sem-cell .tp-col-title { width: 36%; }
    .tp-sem-cell .tp-col-type { width: 5%; }
    .tp-sem-cell .tp-col-cv { width: 7%; }
    .tp-sem-cell .tp-col-att { width: 9%; }
    .tp-sem-cell .tp-col-ern { width: 8%; }
    .tp-sem-cell .tp-col-gpt { width: 8%; }
    .tp-sem-cell .tp-col-grd { width: 6%; }
    .tp-sem-cell .tp-col-qpt { width: 10%; }
    @endif

    @if($tpLandscape)
    /* The page is 87mm shorter on its side, so the bands between the letterhead
       and the marks are tightened to earn that back. Measured, not guessed: it
       is what puts the whole record - both semesters and the cumulative GPA -
       on the first sheet instead of spilling the totals onto the second. */
    .tp-page .letterhead { margin-bottom: 3px; }
    .tp-content { padding-top: 6px; }
    .tp-doc-title { margin-bottom: 3px; padding-bottom: 2px; }
    .tp-info-section { margin-bottom: 4px; }
    .tp-grade-scale-top { margin-bottom: 3px; }
    .tp-grade-scale-item { font-size: 8.5px; padding: 1px 0; }
    .tp-summary-bar { margin-top: 5px; padding: 3px 14px; }
    .tp-info-cell { padding: 0.5px 0; }
    .tp-grade-scale-title { margin-bottom: 2px; padding-bottom: 1px; }
    .tp-key-grid { column-count: 4; }

    /* The details in two wide rows (see the page): five pairs across, so each
       value gets a little room off its colon and a gutter before the next. */
    .tp-info-wide .tp-info-label { padding-right: 0; }
    .tp-info-wide .tp-info-label::after { margin-left: 3px; }
    .tp-info-wide .tp-info-value { padding-left: 5px; padding-right: 14px; white-space: nowrap; }
    /* Only the programme title is long enough to need a second line; the rest
       stay whole, so a name or a date never breaks in two. */
    .tp-info-wide .tp-info-value.tp-info-wrap { white-space: normal; }

    /* The foot in one band: the key on the left, the verification above the
       Registrar's line on the right. Two bands (key, then verification and
       signature) were what carried the foot of a long record onto a second
       sheet. */
    .tp-bottom {
      display: flex;
      gap: 8mm;
      align-items: stretch;
      margin-top: 5px;
      page-break-inside: avoid;
      break-inside: avoid;
    }
    .tp-bottom-key { flex: 1 1 58%; min-width: 0; }
    .tp-bottom .tp-key { margin-top: 0; }
    .tp-bottom .tp-key-grid { column-count: 2; }
    .tp-bottom .tp-footer-section { flex: 1 1 42%; min-width: 0; margin-top: 0; display: flex; }
    .tp-bottom .tp-foot {
      flex-direction: column;
      align-items: stretch;
      justify-content: space-between;
      gap: 6px;
      width: 100%;
      margin-top: 0;
      padding-top: 0;
      border-top: 0;
    }
    .tp-bottom .tp-signatures { flex: 0 0 auto; width: 100%; }
    .tp-bottom .tp-sig-block { padding-top: 22px; }
    @endif

    /* --- Academic Records Table --- */
    .tp-records-table {
      width: 100%;
      border-collapse: collapse;
      margin-bottom: 0;
      font-size: 10px;
    }
    .tp-records-table thead th {
      background: transparent;
      border-top: 2.5px solid #1a1a1a;
      border-bottom: 2.5px double #1a1a1a;
      padding: 5px 4px;
      font-size: 8.5px;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      color: #1a1a1a;
      text-align: center;
      vertical-align: bottom;
    }
    .tp-records-table thead th.tp-col-left {
      text-align: left;
    }

    /* Semester header row */
    .tp-sem-header td {
      padding: 5px 4px 2.5px;
      font-size: 10px;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.8px;
      color: #1a1a1a;
      border-bottom: 1px solid #999;
      text-align: left;
      background: transparent;
    }

    /* Per-semester column headers */
    .tp-col-headers th {
      padding: 1.5px 4px;
      font-size: 8px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      color: #444;
      border-bottom: 1px solid #bbb;
      text-align: center;
      background: #f8f8f8;
    }
    .tp-col-headers th.tp-col-left {
      text-align: left;
    }

    /* Course rows */
    /* 1.5px rather than 3px: on a 39-row transcript the row padding alone
       was costing about 31mm of page, which is what pushed the second
       semester across the page break. */
    .tp-records-table tbody td {
      padding: 1px 4px;
      border-bottom: 0.5px solid #ddd;
      text-align: center;
      font-size: 10px;
      color: #1a1a1a;
      vertical-align: middle;
      background: transparent;
    }
    .tp-records-table tbody td.tp-td-left {
      text-align: left;
    }
    .tp-records-table tbody td.tp-td-code {
      text-align: left;
      font-family: 'Consolas', 'Courier New', monospace;
      font-weight: 600;
      letter-spacing: 0.3px;
    }
    .tp-records-table tbody td.tp-td-title {
      text-align: left;
      font-weight: 500;
    }
    .tp-records-table tbody td.tp-td-type {
      font-size: 9px;
      font-weight: 600;
    }
    .tp-records-table tbody td.tp-td-grade {
      font-weight: 800;
    }

    /* Semester subtotal rows */
    .tp-sem-subtotal td {
      padding: 4px 4px;
      border-top: 1px solid #999;
      border-bottom: none;
      font-weight: 700;
      font-size: 9.5px;
      color: #1a1a1a;
      background: transparent;
    }
    .tp-sem-gpa td {
      padding: 2px 4px 6px;
      border-bottom: 2px solid #1a1a1a;
      font-weight: 700;
      font-size: 9.5px;
      color: #1a1a1a;
      background: transparent;
    }
    .tp-sem-gpa-val {
      font-family: 'Merriweather', serif;
      font-weight: 900;
      font-size: 11px;
    }

    /* Column widths */
    .tp-col-code { width: 9%; }
    .tp-col-title { width: 26%; }
    .tp-col-type { width: 6%; }
    .tp-col-cv { width: 8%; }
    .tp-col-att { width: 9%; }
    .tp-col-ern { width: 9%; }
    .tp-col-gpt { width: 9%; }
    .tp-col-grd { width: 7%; }
    .tp-col-qpt { width: 9%; }

    /* --- Grading Scale --- */
    .tp-grade-scale {
      margin-top: 16px;
      page-break-inside: avoid;
    }
    /* The scale now sits above the results, so its spacing is below it. */
    .tp-grade-scale-top {
      margin-top: 0;
      margin-bottom: 7px;
    }

    /* --- Key to the transcript --- */
    .tp-key {
      margin-top: 16px;
      page-break-inside: avoid;
    }
    /* Columns rather than a wrapping row: the entries then read down one
       column and on to the next, and a line that wraps cannot push the entry
       beside it out of line. */
    /* Three columns, not two: fourteen short definitions in two columns ran to
       35mm of a page whose marks only need 90mm. The entries still read down
       one column and on to the next. */
    .tp-key-grid {
      column-count: 3;
      column-gap: 16px;
    }
    .tp-key-item {
      break-inside: avoid;
      page-break-inside: avoid;
      padding: 0.5px 0;
      font-size: 8px;
      color: #333;
      line-height: 1.3;
    }
    .tp-key-term {
      font-weight: 800;
      color: #1a1a1a;
      display: inline-block;
      /* Narrower columns, so the term no longer reserves 74px it does not need. */
      min-width: 56px;
    }
    .tp-grade-scale-title {
      font-size: 9px;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 1px;
      color: #1a1a1a;
      text-align: center;
      margin-bottom: 5px;
      border-bottom: 1px solid #999;
      padding-bottom: 3px;
    }
    /* Centred under its title. The entries used to take a fixed share of the
       width each, which filled the row from the left and left each grade
       pushed to the left of its own cell; they now take the width they need
       and the row is centred, so a scale of five grades or of ten sits in the
       middle of the page either way. */
    .tp-grade-scale-grid {
      display: flex;
      flex-wrap: wrap;
      justify-content: center;
      column-gap: 14px;
      row-gap: 0;
    }
    .tp-grade-scale-item {
      flex: 0 0 auto;
      display: flex;
      align-items: baseline;
      gap: 4px;
      padding: 2px 0;
      font-size: 9px;
    }
    .tp-grade-scale-item .tp-gs-grade {
      font-weight: 800;
      min-width: 14px;
    }
    .tp-grade-scale-item .tp-gs-range {
      color: #555;
    }
    .tp-grade-scale-item .tp-gs-point {
      font-weight: 700;
    }

    /* --- The foot: verification and signature on one band ---
       One signatory, the Registrar, so one rule, set at the right where the
       issuing officer signs and stamps; the verification code sits at the
       left of the same band. They were two bands, three signature rules
       across the page and the verification underneath, and the second band
       was what carried a two-semester transcript's foot onto a second sheet.
       Side by side, the clear space to sign in is above the rule as before,
       and the band is only as tall as the taller of the two. */
    .tp-footer-section {
      margin-top: 12px;
      page-break-inside: avoid;
    }
    .tp-foot {
      display: flex;
      justify-content: space-between;
      align-items: flex-end;
      gap: 24px;
      margin-top: 10px;
      padding-top: 7px;
      border-top: 1px solid #ccc;
    }
    .tp-signatures {
      display: flex;
      justify-content: flex-end;
      flex: 0 0 36%;
    }
    /* Still a clear hand's width above the rule to sign in and set a stamp. */
    .tp-sig-block {
      text-align: center;
      width: 100%;
      padding-top: 46px;
    }
    .tp-sig-line {
      border-top: 1.5px solid #1a1a1a;
      margin-bottom: 4px;
      width: 100%;
    }
    .tp-sig-label {
      font-size: 9px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      color: #333;
    }
    .tp-sig-sublabel {
      font-size: 8px;
      color: #666;
      font-style: italic;
    }

    /* --- End-of-document marker --- */
    .tp-end-marker {
      text-align: center;
      margin-top: 8px;
      font-size: 8px;
      color: #999;
      letter-spacing: 3px;
      text-transform: uppercase;
    }
    .tp-end-marker::before,
    .tp-end-marker::after {
      content: '———';
      margin: 0 6px;
    }

    /* --- Print overrides --- */
    @media print {
      body { background: #fff; margin: 0; padding: 0; }
      .tp-page {
        width: 100%;
        margin: 0;
        box-shadow: none;
        page-break-after: always;
      }
      .tp-content { padding-top: 24px; }
      .tp-letterhead { display: block; }
      .tp-summary-bar { border-color: #1a1a1a !important; }
      .tp-records-table thead th { border-color: #1a1a1a !important; }
      .tp-sem-header td { border-color: #999 !important; }
      .tp-col-headers th { border-color: #bbb !important; background: #f5f5f5 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
      .tp-sem-gpa td { border-color: #1a1a1a !important; }
      .tp-sig-line { border-color: #1a1a1a !important; }
    }
    @media screen {
      .tp-page { box-shadow: 0 2px 20px rgba(0,0,0,0.12); margin: 20px auto; }
    }
@if(!$tpLandscape)
    /* --- Portrait: earning room for a signature -------------------------
       Measured on a 32-course record: the sheet ran to 1325px against A4's
       1123px, so the key, the totals and the signature lines were pushed
       onto a second page, and the signature block itself was 28px of margin
       above a hairline -- no room to sign, let alone stamp.

       The marks are not touched: the table is already 16px rows of 10px type
       with 1px padding, and squeezing a transcript's actual content to make
       room for furniture is the wrong trade. Everything that is NOT the marks
       is tightened instead, and what that frees is given to the signatures. */

    /* One row, centred; the entries are sized to their text (see above). */
    .tp-grade-scale-item { padding: 1px 0; font-size: 8.5px; }
    .tp-grade-scale-top { margin-bottom: 2px; }
    .tp-grade-scale-title { margin-bottom: 2px; padding-bottom: 1px; }

    /* Student details: the rows carry two short lines of text each, so the
       leading was doing more work than it needed to. */
    /* Five rows of two short fields. The value keeps its 10px -- a matricule
       and a date of birth are the two things a registrar reads off a
       transcript -- but the leading was set for prose it does not contain. */
    .tp-info-cell { padding: 0; font-size: 10px; line-height: 1.18; }
    .tp-info-label { font-size: 9px; }
    .tp-info-section { margin-bottom: 4px; }

    .tp-doc-title { margin-bottom: 3px; padding-bottom: 2px; }
    .tp-content { padding: 8px 36px 4px 36px; }

    /* The cumulative GPA still reads as the headline figure at 16px; it does
       not need to be half again the size of the numbers beside it. */
    .tp-summary-bar { margin-top: 4px; padding: 2px 14px; }
    .tp-summary-value { font-size: 13px; line-height: 1.2; }
    .tp-summary-value.tp-gpa-big { font-size: 16px; }
    .tp-end-marker { margin-top: 6px; }

    /* Four columns and a tighter line: fourteen short definitions do not need
       five rows. */
    .tp-key { margin-top: 6px; }
    /* Three columns, not four: narrower columns wrap the definitions more and
       the key got TALLER at four. The height came out of the wording instead. */
    .tp-key-grid { column-count: 3; column-gap: 14px; }
    .tp-key-item { font-size: 7.5px; line-height: 1.25; padding: 0.25px 0; }
    .tp-key-term { min-width: 0; margin-right: 3px; }

    /* The letterhead's own height is left alone.

       Capping the crest to 68px was tried and reclaimed 58px -- the single
       biggest saving available, and enough to put a 32-course transcript on
       one sheet. It is not worth it: shrinking the letterhead lifts everything
       below it, and at the new height the verification block lands under the
       diagonal watermark. The URL and reference stop being readable, and
       scripts/transcript_layout_test.php catches it -- "Verify this
       transcript" comes out of the printed page as VERIFYTHISTRANSCRIPT,
       the spaces lost where the two sets of glyphs collide.

       A transcript that runs to a second sheet is a nuisance. One whose
       verification cannot be read is not a verifiable document. Only the
       margin below the letterhead is tightened. */
    .tp-page .letterhead { margin-bottom: 2px; }

    /* Three course titles were wrapping to a second line and costing 13px
       each. Widening the title column unwraps them -- cheaper than shrinking
       the type, and it is the one column whose content is prose. The width
       comes from the numeric columns, which were padded well past the width
       of the figures they hold. */
    .tp-col-title { width: 32%; }
    .tp-col-code { width: 8%; }
    .tp-col-type { width: 5%; }
    .tp-col-cv { width: 7%; }

    /* 15px rows rather than 16: still 1.5 line-height on 10px type, which is
       ordinary density for a transcript, and it is 29 rows. */
    .tp-records-table tbody td { padding: 0.5px 4px; }

    /* What all of the above bought, spent where it was wanted: a clear band
       to sign across and set a stamp in, above the rule. */
    .tp-footer-section { margin-top: 6px; }
    .tp-sig-block { padding-top: 62px; }
@endif

    </style>
@php
    $version = App\Models\Language::version();
@endphp
@if($version->direction == 1)
<style type="text/css">
.tp-page { direction: rtl; }
.tp-info-label { text-align: right; }
.tp-info-value { text-align: right; padding-right: 0; padding-left: 26px; }
.tp-info-row .tp-info-value:last-child { padding-left: 0; }
/* The colon moved onto the label, so the right-to-left sheet has to space it
   on the other side too. Leaving the old rule here would have printed a second
   colon on the value. */
.tp-info-label { padding-right: 0; padding-left: 8px; }
.tp-info-label::after { margin-left: 0; margin-right: 6px; }
.tp-records-table thead th.tp-col-left,
.tp-col-headers th.tp-col-left,
.tp-records-table tbody td.tp-td-left,
.tp-records-table tbody td.tp-td-code,
.tp-records-table tbody td.tp-td-title { text-align: right; }
.tp-sem-header td { text-align: right; }
.tp-col-headers th { text-align: right; }
</style>
@endif
