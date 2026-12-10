{{--
    The three function tables.
    $mode: 'employee' (accomplishment, and the self-rating on teaching IPCRs, editable),
           'review' (rating editable when $canRate: Department Head and Dean) or 'readonly'.
    There is one shared rating per target: the employee's self-rating, which the Department Head
    and the Dean can change; the cell shows who set the current value.
    The MOV link is one per IPCR (ipcr.partials.mov), not per target.
    Per-target remarks are no longer entered; the column appears outside the review screen only
    when an older record has some. Inputs are named items[<id>][field]; the view supplies the <form>.
--}}
@php($scale = $ipcr->template->scale())
@php($canRate = $mode === 'employee' ? $ipcr->allowsSelfRating() : ($mode === 'review' && ($canRate ?? false)))
@php($showRemarks = $mode !== 'review' && $ipcr->items->contains(fn ($i) => filled($i->remarks)))
@php($selfRatings = $ipcr->submittedSelfRatings())
@foreach ($ipcr->itemsBySection() as $section => $items)
    <x-card :title="\App\Models\Ipcr::SECTIONS[$section]" :id="$section" flush>
        <div class="table-responsive">
            <table class="table table-eipcr table-bordered align-top">
                <thead>
                <tr>
                    <th style="width:3%">#</th>
                    <th style="width:14%">Program / outcome</th>
                    <th style="width:20%">Performance indicator</th>
                    <th style="width:19%">Target</th>
                    <th style="width:{{ $showRemarks ? 22 : 28 }}%">Actual accomplishment</th>
                    <th style="width:16%">Rating</th>
                    @if ($showRemarks)<th style="width:6%">Remarks</th>@endif
                </tr>
                </thead>
                <tbody>
                @forelse ($items as $item)
                    @php($n = $loop->iteration)
                    @php($label = \App\Models\Ipcr::SECTIONS[$section].' indicator '.$n)
                    <tr>
                        <td class="text-secondary">{{ $n }}</td>
                        @if ($mode === 'employee' && $item->employee_target_key)
                            @foreach (['program_outcome' => 'Program / outcome', 'indicator' => 'Performance indicator', 'target' => 'Target'] as $field => $fieldLabel)
                                <td>
                                    <textarea @class(['form-control form-control-sm', 'is-invalid' => $errors->has("personal.{$item->id}.{$field}")]) aria-label="{{ $fieldLabel }} for {{ $label }} (added target)" name="personal[{{ $item->id }}][{{ $field }}]">{{ old("personal.{$item->id}.{$field}", $item->$field) }}</textarea>
                                    @if ($field === 'program_outcome')
                                        <span class="badge text-bg-light mt-1">Added by you</span>
                                        <button type="submit" form="remove-target-{{ $item->id }}" class="btn btn-link btn-sm text-danger p-0 d-block mt-1">
                                            <i class="bi bi-trash"></i> Remove target
                                        </button>
                                    @endif
                                </td>
                            @endforeach
                        @else
                            <td>{{ $item->program_outcome ?? '—' }}</td>
                            <td>{{ $item->indicator }}@if ($item->employee_target_key)<div><span class="badge text-bg-light">Added by employee</span></div>@endif</td>
                            <td>{{ $item->target }}</td>
                        @endif
                        <td>
                            @if ($mode === 'employee')
                                <label class="visually-hidden" for="actual-{{ $item->id }}">Actual accomplishment for {{ $label }}</label>
                                <textarea id="actual-{{ $item->id }}" name="items[{{ $item->id }}][actual_accomplishment]" rows="3"
                                          @class(['form-control', 'is-invalid' => $errors->has("items.{$item->id}.actual_accomplishment")])
                                          @if ($errors->has("items.{$item->id}.actual_accomplishment")) aria-invalid="true" aria-describedby="actual-error-{{ $item->id }}" @endif
                                          placeholder="Describe what you accomplished for this indicator">{{ old("items.{$item->id}.actual_accomplishment", $item->actual_accomplishment) }}</textarea>
                                @error("items.{$item->id}.actual_accomplishment")<div class="invalid-feedback" id="actual-error-{{ $item->id }}">{{ $message }}</div>@enderror
                            @else
                                {{ $item->actual_accomplishment ?: '—' }}
                            @endif
                        </td>
                        <td class="rating-cell">
                            @if ($canRate)
                                {{-- One wide button per rating, highest first, each showing its number and meaning. Not a dropdown. --}}
                                @php($chosen = (string) old("items.{$item->id}.rating", $item->rating))
                                <fieldset class="rating-choice" @error("items.{$item->id}.rating") aria-invalid="true" aria-describedby="rating-error-{{ $item->id }}" @enderror>
                                    <legend class="visually-hidden">{{ $mode === 'employee' ? 'Self-rating' : 'Rating' }} for {{ $label }}</legend>
                                    @if ($chosen === '')<div class="small text-secondary rating-hint">{{ $mode === 'employee' ? 'Rate yourself' : 'Choose a rating' }}</div>@endif
                                    <div @class(['rating-buttons', 'is-invalid' => $errors->has("items.{$item->id}.rating")]) role="group">
                                        @foreach (collect($scale)->sortKeysDesc() as $value => $scaleLabel)
                                            <input type="radio" class="btn-check" name="items[{{ $item->id }}][rating]" id="rating-{{ $item->id }}-{{ $value }}" value="{{ $value }}" autocomplete="off" data-label="{{ $scaleLabel }}" @checked($chosen === (string) $value)>
                                            <label class="btn rating-option" for="rating-{{ $item->id }}-{{ $value }}" title="{{ $value }} – {{ $scaleLabel }}"><span class="rating-num">{{ $value }}</span><span class="rating-label">{{ $scaleLabel }}</span></label>
                                        @endforeach
                                    </div>
                                </fieldset>
                                @error("items.{$item->id}.rating")<div class="text-danger small" id="rating-error-{{ $item->id }}">{{ $message }}</div>@enderror
                            @elseif ($item->rating)
                                <span class="fw-semibold">{{ $item->rating }}</span>
                                <div class="small text-secondary">{{ $scale[$item->rating] ?? '' }}</div>
                            @else
                                <span class="text-secondary">Not rated</span>
                            @endif
                            @if ($item->rating && $item->ratingSourceLabel())
                                <div class="small text-secondary rating-source">Set by: {{ $item->ratingSourceLabel() }}</div>
                            @endif
                            @if (isset($selfRatings[$item->id]) && $selfRatings[$item->id] !== null && $selfRatings[$item->id] !== $item->rating)
                                <div class="small text-warning-emphasis">Self-rating was {{ $selfRatings[$item->id] }}</div>
                            @endif
                        </td>
                        @if ($showRemarks)
                            <td class="small">{{ $item->remarks ?: '—' }}</td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="{{ $showRemarks ? 7 : 6 }}" class="text-secondary">This template has no indicators in this section.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </x-card>
@endforeach

@once
    @push('scripts')
        <script>
            // Once a rating is picked, the "Rate yourself" hint goes away.
            document.addEventListener('change', function (e) {
                const input = e.target;
                if (!input.matches || !input.matches('.rating-buttons .btn-check')) return;
                input.closest('.rating-choice')?.querySelector('.rating-hint')?.remove();
            });
        </script>
    @endpush
@endonce
