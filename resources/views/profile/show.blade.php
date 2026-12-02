@extends('layouts.app')
@section('title', 'Profile')
@section('subtitle', 'Your account details. Contact the Administrator to change your role or unit.')

@section('content')
    <div class="row g-4">
        <div class="col-lg-6">
            <x-card title="Account">
                <dl class="row mb-0">
                    <dt class="col-sm-4">Name</dt><dd class="col-sm-8">{{ $user->name }}</dd>
                    <dt class="col-sm-4">Email</dt><dd class="col-sm-8">{{ $user->email }}</dd>
                    <dt class="col-sm-4">Role</dt><dd class="col-sm-8">{{ $user->role->label() }}</dd>
                    <dt class="col-sm-4">Position</dt><dd class="col-sm-8">{{ $user->position ?? '—' }}</dd>
                    <dt class="col-sm-4">Unit</dt><dd class="col-sm-8">{{ $user->unitLabel() }}</dd>
                    @if ($user->employee_type)
                        <dt class="col-sm-4">Employee type</dt><dd class="col-sm-8">{{ $user->employeeTypeLabel() }}</dd>
                    @endif
                </dl>
            </x-card>
            <x-card title="Log out">
                <p class="text-secondary">To use another sample account, log out and log in again with that account.</p>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="btn btn-outline-danger"><i class="bi bi-box-arrow-right"></i> Log out</button>
                </form>
            </x-card>
        </div>
        <div class="col-lg-6">
            <x-card title="Change password">
                <form method="POST" action="{{ route($user->routePrefix().'.profile.password') }}" novalidate>
                    @csrf
                    @method('PUT')
                    <div class="mb-3">
                        <label for="current_password" class="form-label fw-semibold">Current password</label>
                        <input id="current_password" name="current_password" type="password" autocomplete="current-password" class="form-control @error('current_password') is-invalid @enderror">
                        @error('current_password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-3">
                        <label for="password" class="form-label fw-semibold">New password</label>
                        <input id="password" name="password" type="password" autocomplete="new-password" class="form-control @error('password') is-invalid @enderror">
                        @error('password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-3">
                        <label for="password_confirmation" class="form-label fw-semibold">Confirm new password</label>
                        <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" class="form-control">
                    </div>
                    <button class="btn btn-primary">Change password</button>
                </form>
            </x-card>

            <x-card title="E-signature" id="signature">
                @php($current = \App\Services\Signatures::dataUri($user->signature_path))
                <p class="small text-secondary">
                    Your e-signature is placed in the signatory block (screen, print preview and PDF) of every IPCR you submit or approve from now on.
                    IPCRs you already signed keep the signature they were signed with. It is stored privately and only shown on those IPCRs.
                </p>
                @if ($current)
                    <div class="border rounded p-2 mb-2 bg-white text-center">
                        <img src="{{ $current }}" alt="Your current e-signature" style="max-height:80px; max-width:100%">
                    </div>
                    <div class="small text-secondary mb-3">Saved {{ $user->signature_updated_at?->format('M j, Y g:i A') }}</div>
                @else
                    <div class="notice-soft small mb-3">You have no e-signature yet. Without one, your name is printed without a signature.</div>
                @endif

                @if ($errors->hasAny(['signature', 'drawn', 'confirm']))
                    <div class="alert alert-danger small">@foreach (['signature', 'drawn', 'confirm'] as $field)@error($field)<div>{{ $message }}</div>@enderror @endforeach</div>
                @endif

                <form method="POST" action="{{ route($user->routePrefix().'.profile.signature') }}" enctype="multipart/form-data" id="signature-form">
                    @csrf
                    <div class="mb-3">
                        <label for="signature-file" class="form-label fw-semibold">Upload an image</label>
                        <input type="file" id="signature-file" name="signature" accept="image/png,image/jpeg" class="form-control">
                        <div class="form-text">PNG or JPG, up to 1 MB. A signature on white or transparent background works best.</div>
                    </div>
                    <div class="mb-2 fw-semibold">…or draw it</div>
                    <canvas id="signature-pad" width="600" height="200" class="border rounded bg-white w-100" style="touch-action:none; cursor:crosshair; aspect-ratio:3/1" aria-label="Signature drawing pad"></canvas>
                    <input type="hidden" name="drawn" id="signature-drawn">
                    <button type="button" class="btn btn-sm btn-outline-secondary mt-2" id="signature-clear">Clear pad</button>
                    <div class="form-check mt-3">
                        <input class="form-check-input" type="checkbox" name="confirm" value="1" id="signature-confirm">
                        <label class="form-check-label small" for="signature-confirm">This is my own signature, and I authorize E-IPCR to place it on the IPCRs I submit or approve.</label>
                    </div>
                    <button class="btn btn-primary mt-3">Save e-signature</button>
                </form>
                @if ($current)
                    <form method="POST" action="{{ route($user->routePrefix().'.profile.signature.destroy') }}" class="mt-2" onsubmit="return confirm('Remove your e-signature? IPCRs you already signed keep it.')">
                        @csrf
                        @method('DELETE')
                        <button class="btn btn-link text-danger p-0 small">Remove my e-signature</button>
                    </form>
                @endif
            </x-card>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        // Signature pad: draw with mouse, pen or finger; the drawing is sent as a PNG only if something was drawn.
        document.addEventListener('DOMContentLoaded', function () {
            const canvas = document.getElementById('signature-pad');
            if (!canvas) return;
            const ctx = canvas.getContext('2d');
            ctx.lineWidth = 2.5; ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.strokeStyle = '#1b1b1b';
            let drawing = false, drawn = false;
            const point = (e) => { const r = canvas.getBoundingClientRect(); return [(e.clientX - r.left) * canvas.width / r.width, (e.clientY - r.top) * canvas.height / r.height]; };
            canvas.addEventListener('pointerdown', (e) => { drawing = true; drawn = true; canvas.setPointerCapture(e.pointerId); ctx.beginPath(); ctx.moveTo(...point(e)); });
            canvas.addEventListener('pointermove', (e) => { if (!drawing) return; ctx.lineTo(...point(e)); ctx.stroke(); });
            ['pointerup', 'pointercancel'].forEach((t) => canvas.addEventListener(t, () => { drawing = false; }));
            document.getElementById('signature-clear').addEventListener('click', () => { ctx.clearRect(0, 0, canvas.width, canvas.height); drawn = false; });
            document.getElementById('signature-form').addEventListener('submit', () => {
                document.getElementById('signature-drawn').value = drawn && !document.getElementById('signature-file').files.length ? canvas.toDataURL('image/png') : '';
            });
        });
    </script>
@endpush
