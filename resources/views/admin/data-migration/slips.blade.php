<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} - {{ institution_name() }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: "Segoe UI", Arial, sans-serif; color: #1d2433; background: #eef0f4; }
        .toolbar { padding: 12px 16px; background: #fff; border-bottom: 1px solid #d8dce4; display: flex; gap: 12px; align-items: center; }
        .toolbar button { padding: 6px 14px; font-size: 14px; cursor: pointer; }
        .sheet { width: 210mm; margin: 12px auto; background: #fff; padding: 8mm; display: grid; grid-template-columns: 1fr 1fr; gap: 0; }
        .slip { border: 1px dashed #9aa3b2; padding: 5mm 6mm; min-height: 64mm; page-break-inside: avoid; break-inside: avoid; display: flex; flex-direction: column; gap: 2.2mm; }
        .school { font-weight: 700; font-size: 12.5px; text-transform: uppercase; letter-spacing: .03em; }
        .who { font-size: 13px; }
        .who strong { font-size: 14.5px; }
        .row { display: grid; grid-template-columns: 30mm 1fr; font-size: 12.5px; align-items: baseline; }
        .row .k { color: #5b6476; }
        .row .v { font-weight: 600; word-break: break-all; }
        .pw { font-family: Consolas, "Courier New", monospace; font-size: 18px; letter-spacing: .12em; }
        .note { font-size: 11px; color: #3d4556; border-top: 1px solid #e1e4ea; padding-top: 2mm; margin-top: auto; line-height: 1.4; }
        .empty { width: 210mm; margin: 24px auto; background: #fff; padding: 16px; }
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .sheet { margin: 0; width: auto; padding: 0; }
            @page { size: A4; margin: 8mm; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <button type="button" onclick="window.print()">{{ __('Print') }}</button>
        <span>{{ __(':n slips · group #:id: :group', ['n' => $students->count(), 'id' => $activation->id, 'group' => $activation->groupLabel()]) }}</span>
    </div>

    @if($students->isEmpty())
        <div class="empty">{{ __('No slip to print: everyone in this group has already chosen their own password.') }}</div>
    @else
    <div class="sheet">
        @foreach($students as $s)
            @php $pw = \App\Services\Migration\LoginActivation::slipPassword($s); @endphp
            <div class="slip">
                <div class="school">{{ institution_name() }} · {{ __('Student portal') }}</div>
                <div class="who"><strong>{{ $s->last_name }} {{ $s->first_name }}</strong><br>{{ optional($s->program)->title }}</div>
                <div class="row"><span class="k">{{ __('Sign in at') }}</span><span class="v">{{ route('student.login') }}</span></div>
                <div class="row"><span class="k">{{ __('Matricule') }}</span><span class="v">{{ $s->student_id }}</span></div>
                @if($s->email)
                    <div class="row"><span class="k">{{ __('or email') }}</span><span class="v">{{ $s->email }}</span></div>
                @endif
                <div class="row"><span class="k">{{ __('Temporary password') }}</span><span class="v pw">{{ $pw ?? '—' }}</span></div>
                <div class="note">{{ __('The first time you sign in you will choose your own password; this one then stops working. Keep this slip to yourself. Lost it? Ask the Registry for a new one.') }}</div>
            </div>
        @endforeach
    </div>
    @endif
</body>
</html>
