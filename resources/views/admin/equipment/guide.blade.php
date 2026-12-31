@extends('admin.layouts.master')
@section('title', $title)
@section('content')
@include('admin.equipment._style')
<div class="main-body eq">
    <div class="page-wrapper">
        <div class="eq-head">
            <div>
                <h4 class="eq-title">{{ $title }}</h4>
                <p class="eq-sub">{{ __('Choose what you want to do. The steps are the same as on each page.') }}</p>
            </div>
            <div class="eq-head-side"><a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route('admin.equipment.home') }}">{{ __('Start page') }}</a></div>
        </div>
        <div class="eq-filters">
            <input class="eq-input" id="eq-gq" type="search" style="flex:1 1 220px;max-width:420px" placeholder="{{ __('What do you want to do? For example: repair') }}" aria-label="{{ __('Search the guide') }}">
        </div>
        <div class="eq-guide" id="eq-guide">
            @foreach($topics as $key => $t)
            <article class="eq-card" id="{{ $key }}">
                <h5><i class="fas {{ $t['icon'] }}" style="width:24px;color:var(--eq-accent)" aria-hidden="true"></i> {{ $t['title'] }}</h5>
                <p class="ask">{{ $t['asks'] }}</p>
                <ol>@foreach($t['steps'] as $s)<li>{{ $s }}</li>@endforeach</ol>
                <p class="tip">{{ $t['tip'] }}</p>
                <a class="eq-btn eq-btn-ghost eq-btn-sm" href="{{ route($t['to']) }}">{{ __('Take me there') }}</a>
            </article>
            @endforeach
        </div>
        <div class="eq-empty" id="eq-gnone" hidden>{{ __('Nothing in the guide matches. Try another word.') }}</div>
    </div>
</div>
@endsection

@section('page_js')
<script>
{
    const q = document.getElementById('eq-gq'), all = [...document.querySelectorAll('#eq-guide article')], none = document.getElementById('eq-gnone');
    q.addEventListener('input', () => {
        const words = q.value.toLowerCase().split(/\s+/).filter(Boolean);
        let n = 0;
        all.forEach(a => { const t = a.textContent.toLowerCase(); a.hidden = !words.every(w => t.includes(w)); if (!a.hidden) n++; });
        none.hidden = n > 0;
    });
}
</script>
@endsection
