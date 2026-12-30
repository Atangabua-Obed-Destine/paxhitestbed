@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.whatsapp._style')
@php
    $training = \App\Models\WhatsAppAccount::training();
    $tone = ['waiting' => 'acc', 'sending' => 'acc', 'sent' => 'good', 'delivered' => 'good', 'read' => 'good', 'failed' => 'bad', 'unsure' => 'warn', 'skipped' => 'muted', 'opened' => 'muted'];
    $limit = $account->dailyLimit();
@endphp
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ __('WhatsApp messages') }}</h4>
                <p class="eq-sub">
                    @if($training) {{ __('Training copy: messages are prepared here, but nothing is ever really sent.') }}
                    @elseif(!$account->connected()) {{ __('The school\'s number is not connected yet, so the system sends nothing by itself.') }}
                    @elseif(!$account->enabled) {{ __('Switched off: the system sends nothing by itself.') }}
                    @else {{ __('The system writes from :number.', ['number' => $account->display_number ?: __('the school\'s number')]) }}
                    @endif
                </p>
            </div>
            @can('whatsapp-setting')
            <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.whatsapp-office.settings') }}"><i class="fas fa-cog" aria-hidden="true"></i> {{ __('Settings') }}</a></div>
            @endcan
        </div>

        @if($account->problem && !$training)
        <div class="eq-stop" role="alert" style="margin:0 0 16px">
            <b>{{ __('Sending has stopped.') }}</b> {{ $account->problem }}
            @can('whatsapp-setting') <a href="{{ route('admin.whatsapp-office.settings') }}#connection">{{ __('Put it right') }}</a> @else {{ __('Tell whoever looks after the WhatsApp settings.') }} @endcan
        </div>
        @endif

        <div class="eq-sum">
            <span><b>{{ $waiting }}</b> {{ __('waiting to go') }}</span>
            @if($account->ready())<span><b>{{ $today }}</b> {{ $limit === PHP_INT_MAX ? __('people written to in the last 24 hours') : __('of :n people allowed in 24 hours', ['n' => number_format($limit)]) }}</span>@endif
            <span title="{{ __(':n said no', ['n' => $students['no']]) }}"><b>{{ $students['yes'] }}</b> {{ __('of :n active students said yes', ['n' => number_format($students['all'])]) }}</span>
        </div>
        @if($waiting && $closed)<div class="eq-info" style="margin-bottom:16px">{{ $closed }} {{ __('What is waiting goes after that.') }}</div>@endif

        @if($lists->isNotEmpty())
        <section class="eq-section" style="margin-top:0">
            <h5>{{ __('Lists to check') }}</h5>
            <div class="wo-lists">
                @foreach($lists as $list)
                <div class="eq-card wo-list">
                    <div>
                        <b>{{ $list->title }}</b>
                        <small>{{ trans_choice('{1} 1 message|[2,*] :count messages', $list->messages_count, ['count' => $list->messages_count]) }}@if($list->left_out), {{ trans_choice('{1} 1 person left out|[2,*] :count people left out', count($list->left_out), ['count' => count($list->left_out)]) }}@endif.
                        {{ __('Made :when. Dropped by itself if nobody checks it by :date.', ['when' => $list->created_at->diffForHumans(), 'date' => $list->created_at->copy()->addDays(\App\Models\WhatsAppBatch::KEEP_DAYS + 1)->format('d M')]) }}</small>
                    </div>
                    <a class="eq-btn eq-btn-primary" href="{{ route('admin.whatsapp-office.batch', $list) }}">{{ auth()->user()->can('whatsapp-send') ? __('Check the list') : __('See the list') }}</a>
                </div>
                @endforeach
            </div>
        </section>
        @endif

        @if($replies->isNotEmpty())
        <section class="eq-section" id="replies">
            <h5>{{ __('What people wrote back') }}</h5>
            <div class="eq-card" style="padding:2px 16px">
                @foreach($replies as $r)
                @php $open = $r->sent_at && $r->sent_at->gt(now()->subHours(24)) && $account->ready(); @endphp
                <div class="wo-reply">
                    <b style="color:var(--eq-ink)">{{ $r->personName() ?: __('Unknown number') }}{{ $r->to_parent ? ' (' . __('parent') . ')' : '' }}</b>
                    <span class="wo-small">{{ \App\Support\WhatsAppNumber::show($r->number) }}, {{ optional($r->sent_at)->format('d M H:i') }}</span>
                    <blockquote>{{ $r->body }}</blockquote>
                    @can('whatsapp-send')
                    @if($open)
                    <form method="post" action="{{ route('admin.whatsapp-office.reply', $r) }}" style="margin-bottom:8px">
                        @csrf
                        <textarea class="eq-textarea" name="text" rows="1" maxlength="1000" required aria-label="{{ __('Your answer to :name', ['name' => $r->personName() ?: $r->number]) }}" placeholder="{{ __('Write an answer. It goes at once, from the school\'s number.') }}">{{ old('for') == $r->id ? old('text') : '' }}</textarea>
                        <input type="hidden" name="for" value="{{ $r->id }}">
                        <button class="eq-btn eq-btn-good">{{ __('Send answer') }}</button>
                    </form>
                    @else
                    <p class="wo-small" style="margin:0 0 8px">{{ __('WhatsApp only lets the school answer within a day of their message. Phone them instead.') }}</p>
                    @endif
                    <form method="post" action="{{ route('admin.whatsapp-office.seen', $r) }}">@csrf<button class="eq-btn eq-btn-ghost eq-btn-sm">{{ __('Done, no answer needed') }}</button></form>
                    @endcan
                </div>
                @endforeach
            </div>
        </section>
        @endif

        <section class="eq-section">
            <h5>{{ __('Every message') }}</h5>
            <div class="eq-filters">
                <nav class="wo-tabs" aria-label="{{ __('Show') }}">
                    @foreach([null => __('All'), 'waiting' => __('Waiting'), 'gone' => __('Sent'), 'problems' => __('Not sent'), 'hand' => __('Opened by hand')] as $key => $label)
                    <a href="{{ route('admin.whatsapp-office.index', array_filter(['show' => $key, 'q' => request('q')])) }}" @if((string) $show === (string) $key) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                </nav>
                <form method="get" action="{{ route('admin.whatsapp-office.index') }}" class="eq-inline" style="flex:1 1 240px">
                    @if($show)<input type="hidden" name="show" value="{{ $show }}">@endif
                    <input class="eq-input" type="search" name="q" value="{{ request('q') }}" placeholder="{{ __('Name or phone number') }}" aria-label="{{ __('Name or phone number') }}">
                    <button class="eq-btn eq-btn-ghost eq-btn-sm">{{ __('Search') }}</button>
                </form>
            </div>

            <div class="eq-card" style="padding:0">
                <div class="eq-table-wrap">
                    <table class="eq-table">
                        <thead><tr><th>{{ __('When') }}</th><th>{{ __('To') }}</th><th>{{ __('Message') }}</th><th>{{ __('What became of it') }}</th></tr></thead>
                        <tbody>
                        @forelse($messages as $m)
                            <tr>
                                <td class="nw">{{ ($m->sent_at ?: $m->created_at)->format('d M Y') }}<small>{{ ($m->sent_at ?: $m->created_at)->format('H:i') }}</small></td>
                                <td>{{ $m->personName() ?: '—' }}{{ $m->to_parent ? ' (' . __('parent') . ')' : '' }}<small class="nw">{{ $m->number ? \App\Support\WhatsAppNumber::show($m->number) : '' }}</small></td>
                                <td style="min-width:220px">
                                    <details class="eq-act"><summary>{{ \App\Services\WhatsApp\Texts::label($m->kind) }}</summary><div class="wo-say">{{ $m->body }}</div></details>
                                </td>
                                <td style="min-width:170px">
                                    <span class="eq-pill {{ $tone[$m->status] ?? '' }}">{{ $m->statusLabel() }}</span>
                                    @if($m->error)<small>{{ $m->error }}</small>@endif
                                    @if($m->status === 'waiting' && $m->send_after && $m->send_after->isFuture())<small>{{ __('Not before :time', ['time' => $m->send_after->format('d M H:i')]) }}</small>@endif
                                    @if($m->status === 'opened')<small>{{ __('by :name, in their own WhatsApp', ['name' => trim(optional($m->creator)->first_name . ' ' . optional($m->creator)->last_name) ?: '—']) }}</small>@endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="eq-empty">{{ $show || request('q') ? __('No message like that.') : __('No message yet.') }}</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            @if($messages->hasPages())<div style="margin-top:14px">{{ $messages->links('pagination::bootstrap-4') }}</div>@endif
        </section>
    </div>
</div>
@endsection
