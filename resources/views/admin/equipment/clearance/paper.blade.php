<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $title }}</title>
<style>
    @page { size: A4; margin: 16mm; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: Arial, Helvetica, sans-serif; font-size: 11pt; line-height: 1.45; color: #182b49; background: #eef1f6; }
    .bar { display: flex; justify-content: flex-end; gap: 8px; padding: 12px 16px; background: #fff; border-bottom: 1px solid #e3e7ee; }
    .bar button, .bar a { min-height: 40px; padding: 8px 18px; border: 1px solid #c7d2e1; border-radius: 8px; background: #fff; color: #1f5fa8; font-size: 15px; font-weight: 700; text-decoration: none; cursor: pointer; }
    .bar .go { background: #1f5fa8; color: #fff; }
    .page { max-width: 190mm; margin: 14px auto; padding: 14mm; background: #fff; }
    h1 { margin: 0; font-size: 18pt; text-align: center; } h2 { margin: 2mm 0 8mm; font-size: 14pt; text-align: center; font-weight: 400; }
    .facts { display: grid; grid-template-columns: 1fr 1fr; gap: 4mm 10mm; margin-bottom: 7mm; } .facts small { display: block; color: #5f6f86; font-size: 9pt; }
    table { width: 100%; margin: 3mm 0; border-collapse: collapse; } th, td { border: 0.3mm solid #9fb0c8; padding: 1.8mm 2mm; text-align: left; vertical-align: top; } th { background: #f1f4f9; font-size: 9.5pt; }
    .void { margin: 0 0 6mm; padding: 4mm; border: 0.6mm solid #b3261e; color: #b3261e; font-weight: 700; }
    .sign { display: grid; grid-template-columns: 1fr 1fr; gap: 16mm; margin-top: 24mm; } .sign div { border-top: 0.3mm solid #182b49; padding-top: 2mm; font-size: 9.5pt; }
    @media (max-width: 600px) { .facts, .sign { grid-template-columns: 1fr; } .page { margin: 0; padding: 18px; } .wrap { overflow-x: auto; } }
    @media print { body { background: #fff; } .bar { display: none; } .page { margin: 0; padding: 0; max-width: none; } }
</style>
</head>
<body>
<div class="bar"><a href="{{ route('admin.equipment.clearance.person', $c->person()) }}">{{ __('Back') }}</a><button type="button" class="go" onclick="window.print()">{{ __('Print') }}</button></div>
<div class="page">
    <h1>{{ $school->title ?? config('app.name') }}</h1><h2>{{ __('Clearance') }} {{ $c->number() }}</h2>
    @if($c->undone_at)<p class="void">{{ __('CANCELLED on :date. This paper is no longer good.', ['date' => $c->undone_at->format('d/m/Y')]) }}</p>@endif
    <div class="facts">
        <div><small>{{ $c->person_type === 'student' ? __('Student') : __('Member of staff') }}</small><b>{{ $person['name'] }}</b></div>
        <div><small>{{ $c->person_type === 'student' ? __('Matricule') : __('Staff number') }}</small><b>{{ $person['code'] }}</b></div>
        <div><small>{{ $c->person_type === 'student' ? __('Programme') : __('Position') }}</small>{{ $person['role'] }}</div>
        <div><small>{{ __('Why they leave') }}</small>{{ $c->reasonLabel() }}</div>
        <div><small>{{ __('Given on') }}</small>{{ $c->created_at->format('d/m/Y H:i') }}</div>
        @if($c->note)<div><small>{{ __('Note') }}</small>{{ $c->note }}</div>@endif
    </div>
    @if($c->left_open)
        <p>{{ __('The person named above may leave. On that day the following was still open, and it remains to be settled with the school:') }}</p>
        <div class="wrap"><table><thead><tr><th>{{ __('What') }}</th><th>{{ __('Details') }}</th><th>{{ __('Where to settle it') }}</th></tr></thead>
            <tbody>@foreach($c->left_open as $r)<tr><td>{{ $r['what'] }}</td><td>{{ empty($r['rights']) ? $r['detail'] : $r['plain'] }}</td><td>{{ $r['where'] }}</td></tr>@endforeach</tbody></table></div>
        <p>{{ __('Allowed because: :why', ['why' => $c->allowed_because]) }}</p>
    @else
        <p>{{ $c->person_type === 'student'
            ? __('According to the records of the school, the student named above has no borrowed item, no library book, no money to hand in, no hostel room and no school fees left, and is free to leave.')
            : __('According to the records of the school, the member of staff named above has no borrowed item, no library book, no money to hand in, no room or property to answer for and no salary advance left, and is free to leave.') }}</p>
    @endif
    <div class="sign"><div>{{ __('Given by :name: signature and stamp', ['name' => $c->giver?->name]) }}</div><div>{{ __('Signature of :name', ['name' => $person['name']]) }}</div></div>
</div>
</body>
</html>
