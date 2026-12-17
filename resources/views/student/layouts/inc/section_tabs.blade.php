{{--
  The screens beside this one, on a phone.

  A laptop has the sidebar for this. Which links, and in what order, is
  App\Support\StudentNav's answer.
--}}
@php $appSections = \App\Support\StudentNav::sections(); @endphp

@if(count($appSections) > 1)
<nav class="app-chips ph-only" aria-label="{{ __('In this section') }}">
    @foreach($appSections as $chip)
    <a href="{{ $chip['url'] }}" class="app-chip {{ $chip['active'] ? 'is-on' : '' }}"
       @if($chip['active']) aria-current="page" @endif>
        <i class="{{ $chip['icon'] }}" aria-hidden="true"></i>{{ $chip['label'] }}
    </a>
    @endforeach
</nav>
@endif
