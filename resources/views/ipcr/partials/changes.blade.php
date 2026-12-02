{{--
    Changes made to the IPCR, from the saved submission and decision snapshots. Expects $ipcr.
    $show: which lists to show — 'employee' (changes by the employee since the previous submission),
    'reviewers' (rating/remark changes by reviewers since the latest submission), or both.
--}}
@php($changes = app(\App\Services\IpcrChanges::class))
@php($lists = [
    'employee' => ['Changes by the employee since the previous submission', 'The employee resubmitted this IPCR. These entries differ from what was handed in before.'],
    'reviewers' => ['Changes made by reviewers', 'Ratings and remarks changed since the latest submission. One rating is shared, so a change replaces the earlier value for everyone.'],
])
@foreach ($show ?? ['employee', 'reviewers'] as $key)
    @php($rows = $key === 'employee' ? $changes->byEmployee($ipcr) : $changes->byReviewers($ipcr))
    @if ($rows)
        <x-card :title="$lists[$key][0]" flush class="changes-card">
            <p class="small text-secondary px-3 pt-3 mb-2">{{ $lists[$key][1] }}</p>
            <div class="table-responsive">
                <table class="table table-eipcr mb-0">
                    <thead><tr><th>Target</th><th>Changed</th><th>Before</th><th>After</th><th>By</th></tr></thead>
                    <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <td class="small">{{ $row['target'] }}</td>
                            <td class="fw-semibold">{{ $row['what'] }}</td>
                            <td class="small text-secondary" style="white-space: pre-line">{{ $row['before'] === null || $row['before'] === '' ? '—' : $row['before'] }}</td>
                            <td class="small" style="white-space: pre-line">{{ $row['after'] === null || $row['after'] === '' ? '—' : $row['after'] }}</td>
                            <td class="small">{{ $row['by'] ?? '—' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </x-card>
    @endif
@endforeach
