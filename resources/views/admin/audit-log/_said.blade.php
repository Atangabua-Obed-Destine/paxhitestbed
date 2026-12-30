{{-- What an action did, in a few words: its main changes, then the others by kind. --}}
@php
    $isAction = in_array($row->event, ['action', 'downloaded', 'refused'], true);
    $shown = collect($changes->get($row->id) ?? []);
    if (!$isAction) { $shown = $shown->prepend($row); }
    $lines = collect();
    foreach ($shown as $c) {
        if ($lines->count() >= 2) { break; }
        $brief = $say->brief($c);
        if ($brief === '' && $c->id === $row->id) { continue; }
        $named = $c->subject && $c->subject !== $row->subject ? ' ' . $c->subject : '';
        $what = $say->what($c) . $named;
        // the heading above has already said it
        if ($brief === '' && in_array($c->event, ['impersonated', 'impersonation_ended'], true)) { continue; }
        $lines[$c->id] = [($c->id === $row->id && $row->changes < 2) || $what === $say->headline($row) ? '' : $what, $brief];
    }
    // everything else, counted: "also added receipt, 2 journal lines"
    $also = [];
    foreach ($rest->get($row->id) ?? [] as $r) {
        if (!in_array($r->event, ['created', 'updated', 'deleted'], true)) { continue; }
        $n = (int) $r->n - $shown->filter(fn ($c) => $lines->has($c->id) && $c->id !== $row->id && $c->event === $r->event && $c->table_name === $r->table_name)->count();
        if ($n > 0) {
            $verb = ['created' => __('added'), 'updated' => __('changed'), 'deleted' => __('deleted')][$r->event] ?? str_replace('_', ' ', $r->event);
            $also[$verb][] = ($n > 1 ? number_format($n) . ' × ' : '') . __(\App\Services\Audit\Catalogue::label($r->table_name));
        }
    }
    $also = collect($also)->map(fn ($w, $v) => $v . ' ' . implode(', ', $w))->implode('; ');
@endphp
@if($row->subject && !in_array($row->event, ['logged_in', 'logged_out'], true))<span class="au-subj">{{ $row->subject }}</span>@endif
@foreach($lines as [$what, $brief])
@continue($what === '' && $brief === '')
<span class="au-brief">{{ $what }}{{ $what && $brief ? ': ' : '' }}{{ $brief }}</span>
@endforeach
@if($also)<small>{{ __('Also :what', ['what' => $also]) }}</small>@endif
@if($row->event === 'downloaded' && $row->note)<small>{{ $row->note }}</small>
@elseif(in_array($row->outcome, ['stopped', 'failed'], true) && $row->note && $row->event !== 'failed_login')<small>{{ __('The system answered: :what', ['what' => $row->note]) }}</small>@endif
