{{--
    The IPCR's single MOV (Means of Verification) link: the Google Drive folder where the evidence is kept.
    $editable: true on the employee form (input named mov_url inside the surrounding form).
    Older records may still have per-target links from before; they are listed read-only.
--}}
@php($legacy = $ipcr->legacyMovLinks())
<x-card title="MOV (Means of Verification)" id="mov">
    @if ($editable ?? false)
        <label for="mov_url" class="form-label">Google Drive link to your MOV folder</label>
        <input type="url" id="mov_url" name="mov_url" placeholder="https://drive.google.com/drive/folders/…"
               @class(['form-control', 'is-invalid' => $errors->has('mov_url')]) value="{{ old('mov_url', $ipcr->mov_url) }}" maxlength="2048">
        @error('mov_url')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text">One link for the whole IPCR. Put all your evidence in that folder and share it with your reviewers.</div>
        @if ($ipcr->mov_url)
            <a href="{{ $ipcr->mov_url }}" target="_blank" rel="noopener noreferrer" class="small d-inline-block mt-2"><i class="bi bi-box-arrow-up-right"></i> Open the current link</a>
        @endif
    @elseif ($ipcr->mov_url)
        <a href="{{ $ipcr->mov_url }}" target="_blank" rel="noopener noreferrer" class="mov-link"><i class="bi bi-folder2-open"></i> Open the MOV folder</a>
        <div class="small text-secondary text-break">{{ $ipcr->mov_url }}</div>
    @else
        <span class="text-secondary">No MOV link was provided.</span>
    @endif

    @if ($legacy->isNotEmpty())
        <div class="small mt-3">
            <div class="fw-semibold">Earlier per-target MOV links</div>
            <ul class="mb-0">
                @foreach ($legacy as $item)
                    <li>{{ \Illuminate\Support\Str::limit($item->indicator, 70) }}: <a href="{{ $item->evidence_url }}" target="_blank" rel="noopener noreferrer">{{ $item->evidence_url }}</a></li>
                @endforeach
            </ul>
        </div>
    @endif
</x-card>
