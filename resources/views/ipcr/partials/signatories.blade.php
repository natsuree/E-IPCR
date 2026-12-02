{{--
    Signatory block filled from the current review cycle. Expects $ipcr.
    Each signer's e-signature is the one recorded with their submission or approval.
--}}
@php($signoffs = $ipcr->signoffs())
<div class="signatories">
    @foreach (\App\Models\IpcrTemplate::SIGNATORY_FIELDS + ($signoffs['vpaa'] ? ['vpaa' => 'VPAA'] : []) as $key => $fallback)
        @php($review = $signoffs[$key])
        @php($signature = \App\Services\Signatures::dataUri($review?->signature_path))
        <div>
            <div class="signatory">
                <div class="signature-slot" style="min-height:52px">
                    @if ($signature)
                        <img src="{{ $signature }}" alt="E-signature of {{ $key === 'ratee' ? $ipcr->employeeName() : $review->user?->name }}" class="signature-img" style="max-height:50px; max-width:170px">
                    @endif
                </div>
                <div class="who">{{ $key === 'ratee' ? $ipcr->employeeName() : ($review?->user?->name ?? 'Pending') }}</div>
                <div class="label">{{ $key === 'vpaa' ? 'Approved by (VPAA)' : $ipcr->template->signatory($key) }}</div>
                <div class="label">Date: {{ $review?->created_at?->format('M j, Y') ?? '__________' }}</div>
            </div>
        </div>
    @endforeach
</div>
