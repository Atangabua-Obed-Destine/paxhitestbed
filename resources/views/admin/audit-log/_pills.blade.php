@php $flags = array_filter(explode(',', (string) $row->flags)); @endphp
@if($row->outcome === 'stopped' && !in_array($row->event, ['failed_login', 'login_blocked'], true))<span class="eq-pill muted">{{ __('Not done') }}</span>
@elseif($row->outcome === 'unfinished')<span class="eq-pill bad">{{ __('Never finished') }}</span>@endif
@foreach($flags as $f)
<span class="eq-pill {{ in_array($f, ['deleted', 'refused', 'failed'], true) ? 'bad' : 'warn' }}">{{ __(\App\Services\Audit\Catalogue::FLAGS[$f] ?? $f) }}</span>
@endforeach
