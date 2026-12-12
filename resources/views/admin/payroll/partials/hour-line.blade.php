@php
    // One line of hours on the payroll screen. $line is either a line the
    // calculator priced (saved, or from the attendance register) or a blank.
    $activity = $line['activity'] ?? 'lecture';
    $subjectId = $line['subject_id'] ?? null;
    $programId = $line['program_id'] ?? null;
    $typed = ($line['rate_source'] ?? null) === 'typed';
    $quantity = isset($line['quantity']) ? rtrim(rtrim(number_format((float) $line['quantity'], 2, '.', ''), '0'), '.') : '';
    $onCourse = $subjectId && isset($hour_subject_programs[$subjectId]) ? $hour_subject_programs[$subjectId]->all() : null;
@endphp
<tr class="hour-row">
    <td>
        <select class="form-control form-control-sm hour-activity" name="hour_activity[]">
            @foreach($hour_activities as $key => $a)
            <option value="{{ $key }}" data-unit="{{ $a['unit'] }}" @selected($key === $activity)>{{ __($a['label']) }}</option>
            @endforeach
        </select>
    </td>
    <td>
        <select class="form-control form-control-sm hour-subject" name="hour_subject[]">
            <option value="">{{ __('No particular course') }}</option>
            @if($hour_subjects_own->count())
            <optgroup label="{{ __('Their timetabled courses') }}">
                @foreach($hour_subjects_own as $s)
                <option value="{{ $s->id }}" @selected((int) $subjectId === $s->id)>{{ $s->code }} {{ $s->title }}</option>
                @endforeach
            </optgroup>
            @endif
            <optgroup label="{{ __('All courses') }}">
                @foreach($hour_subjects_other as $s)
                <option value="{{ $s->id }}" @selected((int) $subjectId === $s->id)>{{ $s->code }} {{ $s->title }}</option>
                @endforeach
            </optgroup>
        </select>
    </td>
    <td>
        <select class="form-control form-control-sm hour-program" name="hour_program[]">
            <option value="">{{ __('Not specified') }}</option>
            @foreach($hour_programs as $p)
                @if($onCourse === null || in_array($p->id, $onCourse) || (int) $programId === $p->id)
                <option value="{{ $p->id }}" @selected((int) $programId === $p->id)>{{ $p->shortcode ?: $p->title }}</option>
                @endif
            @endforeach
        </select>
    </td>
    <td>
        <input type="text" inputmode="decimal" class="form-control form-control-sm hour-qty" name="hour_quantity[]" value="{{ $quantity }}" placeholder="0" autocomplete="off">
    </td>
    <td>
        <input type="text" inputmode="decimal" class="form-control form-control-sm hour-rate" name="hour_rate[]" value="{{ $typed ? rtrim(rtrim(number_format((float) $line['rate'], 2, '.', ''), '0'), '.') : '' }}" placeholder="{{ isset($line['card_rate']) && $line['card_rate'] !== null ? number_format((float) $line['card_rate']) : __('auto') }}" autocomplete="off">
        <small class="hour-rate-source text-muted d-block" style="font-size: 11px; line-height: 1.2;">{{ $line['rate_label'] ?? '' }}</small>
    </td>
    <td class="text-right hour-amount" style="vertical-align: middle; font-weight: 600;">{{ isset($line['amount']) ? format_amount((float) $line['amount']) : '' }}</td>
    <td>
        <input type="text" class="form-control form-control-sm hour-note" name="hour_note[]" value="{{ $line['note'] ?? '' }}" maxlength="255" placeholder="{{ __('e.g. dates, or "October hours"') }}">
    </td>
    <td class="text-center">
        <button type="button" class="btn btn-outline-danger btn-sm btn-icon removeHourLine" title="{{ __('Remove') }}"><i class="fas fa-trash-alt"></i></button>
    </td>
</tr>
