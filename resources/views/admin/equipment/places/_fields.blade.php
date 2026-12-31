<div>
    <label class="t" for="name">{{ __('Name') }} <span style="color:var(--eq-bad)">*</span></label>
    <input class="eq-input" id="name" name="name" value="{{ old('name', $place->name) }}" required maxlength="120" placeholder="{{ __('Computer lab 1') }}">
    @error('name')<span class="err">{{ $message }}</span>@enderror
</div>
<div>
    <label class="t" for="kind">{{ __('What kind of place') }}</label>
    <select class="eq-select" id="kind" name="kind">@foreach($kinds as $k => $v)<option value="{{ $k }}" @selected(old('kind', $place->kind) === $k)>{{ $v }}</option>@endforeach</select>
</div>
<div>
    <label class="t" for="keeper_id">{{ __('Who looks after it') }}</label>
    <select class="eq-select select2" id="keeper_id" name="keeper_id">
        <option value="">{{ __('Nobody yet') }}</option>
        @foreach($staff as $u)<option value="{{ $u->id }}" @selected(old('keeper_id', $place->keeper_id) == $u->id)>{{ $u->name }}{{ $u->staff_id ? ' (' . $u->staff_id . ')' : '' }}</option>@endforeach
    </select>
    <span class="help">{{ __('This person answers for everything in the room.') }}</span>
</div>
<div>
    <label class="t" for="notes">{{ __('Notes') }}</label>
    <input class="eq-input" id="notes" name="notes" value="{{ old('notes', $place->notes) }}" maxlength="500" placeholder="{{ __('Block B, first floor') }}">
</div>
