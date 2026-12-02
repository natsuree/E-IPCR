{{-- Whether the signed-in user's e-signature will be placed when they act. --}}
<p class="small mb-3 signature-note">
    @if (auth()->user()->signature_path)
        <i class="bi bi-pen"></i> Your e-signature will be placed on this IPCR's signatory block when you {{ $verb }}.
    @else
        <i class="bi bi-pen"></i> You have no e-signature, so only your name will appear in the signatory block.
        <a href="{{ route(auth()->user()->routePrefix().'.profile') }}#signature">Add one in your Profile</a>.
    @endif
</p>
