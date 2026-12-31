{{-- "How this page works": the steps of one job from the guide, on the screen
     where it is done. Open until the person closes it, then it stays closed on
     that device. Give it $topic. --}}
@php $g = \App\Support\PropertyGuide::topics()[$topic]; @endphp
<details class="eq-help" data-eq-help="{{ $topic }}" open>
    <summary><i class="fas fa-lightbulb" aria-hidden="true"></i> <span>{{ __('How this page works') }}</span></summary>
    <div class="eq-help-body">
        <ol>@foreach($g['steps'] as $s)<li>{{ $s }}</li>@endforeach</ol>
        <p>{{ $g['tip'] }} <a href="{{ route('admin.equipment.guide') }}{{ $g['rights'] ? '#' . $topic : '' }}">{{ __('See the whole guide') }}</a></p>
    </div>
</details>
<script>
(function () {
    var d = document.currentScript.previousElementSibling, k = 'eq-help-' + d.getAttribute('data-eq-help');
    try { if (localStorage.getItem(k) === 'closed') { d.open = false; } } catch (e) {}
    d.addEventListener('toggle', function () { try { localStorage.setItem(k, d.open ? 'open' : 'closed'); } catch (e) {} });
})();
</script>
