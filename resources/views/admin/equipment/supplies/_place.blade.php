{{-- The room a form works on: the only one, or the one this person used last. --}}
@php $chosen = old('place_id', request('place') ?: ($places->contains('id', $usual ?? null) ? $usual : ($places->count() === 1 ? $places->first()->id : null))); @endphp
<label class="t" for="place_id">{{ $label }}</label>
<select class="eq-select select2" id="place_id" name="place_id" required><option value="">{{ __('Choose') }}</option>@foreach($places as $p)<option value="{{ $p->id }}" @selected($chosen == $p->id)>{{ $p->name }}</option>@endforeach</select>
@error('place_id')<span class="err">{{ $message }}</span>@enderror
@if($places->isEmpty())<span class="help">{{ __('There is no store or room yet.') }} @can('equipment-manage')<a href="{{ route('admin.equipment.places.index') }}">{{ __('Add one') }}</a>@endcan</span>@endif
