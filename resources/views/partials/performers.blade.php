{{--
    Most and less performing employees. Expects $performers (from IpcrAnalytics::performers()),
    $showRoute (route name of the read-only IPCR page) and $period.
--}}
<p class="small text-secondary mb-3">
    <i class="bi bi-info-circle"></i>
    Provisional ranking until MMSU confirms the ranking rules: completed IPCRs with a final rating approved by HR in {{ $period->name }},
    within the filters above. Equal ratings share a rank; ties at the cut-off are all listed. Nobody appears in both lists.
</p>
@if ($performers['ranked'] === 0)
    <x-card title="Performance">
        <div class="empty-state"><i class="bi bi-trophy"></i>No completed IPCRs with an HR final rating yet for {{ $period->name }}.</div>
    </x-card>
@else
    <div class="row g-4">
        @foreach (['most' => ['Most performing', 'trophy', 'Highest final rating first.'], 'less' => ['Less performing', 'arrow-down-circle', 'Lowest final rating first. Use it to plan coaching and support, not as a judgment on its own.']] as $key => [$title, $icon, $hint])
            <div class="col-lg-6">
                <x-card :title="$title.' ('.$performers[$key]->count().')'" flush>
                    @if ($performers[$key]->isEmpty())
                        <div class="empty-state"><i class="bi bi-{{ $icon }}"></i>
                            {{ $key === 'less' ? 'Everyone ranked is already in the Most performing list.' : 'No one ranked yet.' }}</div>
                    @else
                        <div class="table-responsive">
                            <table class="table table-eipcr">
                                <thead><tr><th class="text-end">Rank</th><th>Employee</th><th>Unit</th><th class="text-end">Final rating</th><th>Adjectival rating</th></tr></thead>
                                <tbody>
                                @foreach ($performers[$key] as $row)
                                    <tr>
                                        <td class="text-end fw-semibold">{{ $row->rank }}</td>
                                        <td><a href="{{ route($showRoute, $row->ipcr_id) }}" class="fw-semibold">{{ $row->name }}</a></td>
                                        <td class="small">{{ $row->department_name ?? $row->college_name ?? '—' }}</td>
                                        <td class="text-end fw-semibold">{{ number_format($row->final_rating, 2) }}</td>
                                        <td>{{ $row->adjectival_rating ?? '—' }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                        <p class="small text-secondary px-3 py-2 mb-0">{{ $hint }} {{ $performers['ranked'] }} employee(s) ranked.</p>
                    @endif
                </x-card>
            </div>
        @endforeach
    </div>
@endif
