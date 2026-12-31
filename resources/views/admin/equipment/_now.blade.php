@if($item->openLoan)<span class="eq-pill {{ $item->openLoan->isOverdue() ? 'bad' : 'acc' }}">{{ $item->openLoan->isOverdue() ? __('Overdue') : __('Signed out') }}</span>
@elseif($item->state !== 'active')<span class="eq-pill {{ $item->state === 'lost' ? 'bad' : 'warn' }}">{{ $item->stateLabel() }}</span>
@else<span class="eq-pill good">{{ __('In its place') }}</span>@endif
