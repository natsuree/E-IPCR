{{--
    Upload your own e-signature right where you sign (submit / approve pages).
    Uses the same route and checks as the Profile page (App\Services\Signatures re-encodes it).
    Render it OUTSIDE other forms: it is a form of its own.
--}}
@php($me = auth()->user())
@php($current = \App\Services\Signatures::dataUri($me->signature_path))
<x-card title="Your e-signature" id="upload-signature">
    @if ($current)
        <div class="d-flex flex-wrap align-items-center gap-3 mb-2">
            <div class="border rounded p-2 bg-white"><img src="{{ $current }}" alt="Your current e-signature" style="max-height:56px; max-width:220px"></div>
            <div class="small text-secondary">This signature will be placed on the signatory block when you sign. Saved {{ $me->signature_updated_at?->format('M j, Y') }}.</div>
        </div>
    @else
        <p class="small mb-2">You have no e-signature yet. Upload an image of your signature so it appears on this IPCR when you sign.</p>
    @endif

    @if ($errors->hasAny(['signature', 'confirm']))
        <div class="alert alert-danger small py-2">@foreach (['signature', 'confirm'] as $field)@error($field)<div>{{ $message }}</div>@enderror @endforeach</div>
    @endif

    <details @if (! $current || $errors->hasAny(['signature', 'confirm'])) open @endif>
        <summary class="small fw-semibold mb-2">{{ $current ? 'Upload a different signature' : 'Upload your signature' }}</summary>
        <form method="POST" action="{{ route($me->routePrefix().'.profile.signature') }}" enctype="multipart/form-data" class="row g-2 align-items-end">
            @csrf
            <div class="col-md-6">
                <label for="inline-signature-file" class="form-label small mb-1">Signature image (PNG or JPG, up to 1 MB)</label>
                <input type="file" id="inline-signature-file" name="signature" accept="image/png,image/jpeg" required
                       @class(['form-control form-control-sm', 'is-invalid' => $errors->has('signature')])>
            </div>
            <div class="col-md-6">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="confirm" value="1" id="inline-signature-confirm" required>
                    <label class="form-check-label small" for="inline-signature-confirm">This is my own signature, and I authorize E-IPCR to place it on the IPCRs I sign.</label>
                </div>
            </div>
            <div class="col-12">
                <button class="btn btn-sm btn-primary"><i class="bi bi-upload"></i> Upload e-signature</button>
                <a href="{{ route($me->routePrefix().'.profile') }}#signature" class="small ms-2">Draw it instead (Profile)</a>
            </div>
        </form>
    </details>
</x-card>
