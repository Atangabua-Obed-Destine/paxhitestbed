@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.whatsapp._style')
@php
    $toCheck = $batch->status === \App\Models\WhatsAppBatch::CHECK;
    $may = $toCheck && auth()->user()->can('whatsapp-send');
    $left = collect($batch->left_out ?? [])->groupBy('why')->sortByDesc(fn ($g) => $g->count());
    $closed = \App\Services\WhatsApp\Outbox::closedNow($account, now());
    $tone = ['waiting' => 'acc', 'sending' => 'acc', 'sent' => 'good', 'delivered' => 'good', 'read' => 'good', 'failed' => 'bad', 'unsure' => 'warn', 'skipped' => 'muted'];
@endphp
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ $batch->title }}</h4>
                <p class="eq-sub">
                    @if($toCheck) {{ __('Nothing has been sent. Untick whoever should not get it, then let it go.') }}
                    @elseif($batch->status === \App\Models\WhatsAppBatch::DROPPED) {{ __('Dropped :when. Nobody was written to.', ['when' => optional($batch->decided_at)->format('d M Y H:i')]) }}
                    @elseif($batch->decider) {{ __('Let go by :name, :when.', ['name' => trim($batch->decider->first_name . ' ' . $batch->decider->last_name), 'when' => optional($batch->decided_at)->format('d M Y H:i')]) }}
                    @else {{ __('Sent by itself, :when.', ['when' => $batch->created_at->format('d M Y H:i')]) }}
                    @endif
                </p>
            </div>
            <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.whatsapp-office.index') }}">{{ __('All messages') }}</a></div>
        </div>

        @error('messages')<div class="eq-stop" role="alert" style="margin:0 0 14px">{{ $message }}</div>@enderror
        @if($toCheck && !$account->ready())<div class="eq-stop" style="margin:0 0 14px">{{ $account->problem ?: __('WhatsApp is switched off, so these messages would wait until it is on again.') }}</div>@endif

        <form method="post" action="{{ route('admin.whatsapp-office.send', $batch) }}" id="woForm">
            @csrf
            <div class="eq-card" style="padding:0">
                <div class="eq-table-wrap">
                    <table class="eq-table wo-batch {{ $may ? '' : 'plain' }}">
                        <thead><tr>
                            @if($may)<th style="width:44px"><input class="wo-tick" type="checkbox" id="woAll" checked aria-label="{{ __('Tick everybody') }}"></th>@endif
                            <th>{{ __('To') }}</th><th>{{ __('What they will read') }}</th>@unless($toCheck)<th>{{ __('What became of it') }}</th>@endunless
                        </tr></thead>
                        <tbody>
                        @foreach($messages as $m)
                            <tr>
                                @if($may)<td><input class="wo-tick wo-one" type="checkbox" name="messages[]" value="{{ $m->id }}" id="m{{ $m->id }}" checked></td>@endif
                                <td style="min-width:150px"><label for="m{{ $m->id }}" style="margin:0;color:var(--eq-ink);font-weight:600">{{ $m->personName() ?: '—' }}{{ $m->to_parent ? ' (' . __('parent') . ')' : '' }}</label><small class="nw">{{ \App\Support\WhatsAppNumber::show($m->number) }}</small></td>
                                <td class="wo-say" style="min-width:260px;max-width:70ch">{{ trim(str_replace(\App\Services\WhatsApp\Texts::FOOTER, '', $m->body)) }}</td>
                                @unless($toCheck)<td><span class="eq-pill {{ $tone[$m->status] ?? '' }}">{{ $m->statusLabel() }}</span>@if($m->error)<small>{{ $m->error }}</small>@endif</td>@endunless
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                @if($may)
                <div class="wo-send">
                    <button class="eq-btn eq-btn-good" id="woGo">{{ __('Send to :n people', ['n' => $messages->count()]) }}</button>
                    <span class="wo-small">{{ $closed ? $closed . ' ' . __('They will go after that.') : __('They leave one after the other over the next minutes. Whoever has paid by then is left out.') }}</span>
                </div>
                @endif
            </div>
        </form>

        @if($may)
        <form method="post" action="{{ route('admin.whatsapp-office.drop', $batch) }}" style="margin-top:12px" onsubmit="return confirm({{ json_encode(__('Drop the whole list? Nobody on it will be written to.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }})">
            @csrf
            <button class="eq-btn eq-btn-bad eq-btn-sm">{{ __('Drop the whole list') }}</button>
        </form>
        @endif

        @if($left->isNotEmpty())
        <section class="eq-section">
            <h5>{{ __('Left out') }}</h5>
            <div class="eq-card">
                @foreach($left as $why => $people)
                <details class="wo-more"><summary>{{ $why }} ({{ $people->count() }})</summary><p class="wo-say" style="margin:4px 0 10px">{{ $people->pluck('name')->sort()->implode(', ') }}</p></details>
                @endforeach
            </div>
        </section>
        @endif
    </div>
</div>
@if($may)
<script>
(function () {
    var all = document.getElementById('woAll'), ones = [].slice.call(document.querySelectorAll('.wo-one')), go = document.getElementById('woGo');
    var T = {!! json_encode(['one' => __('Send to 1 person'), 'many' => __('Send to :n people'), 'none' => __('Tick at least one person')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};
    function count() {
        var n = ones.filter(function (o) { return o.checked; }).length;
        go.disabled = !n;
        go.textContent = n ? (n === 1 ? T.one : T.many.replace(':n', n)) : T.none;
        all.checked = n === ones.length;
        all.indeterminate = n > 0 && n < ones.length;
    }
    all.addEventListener('change', function () { ones.forEach(function (o) { o.checked = all.checked; }); count(); });
    ones.forEach(function (o) { o.addEventListener('change', count); });
    count();
})();
</script>
@endif
@endsection
