<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Upload or draw your own e-signature. The image itself is checked again and re-encoded in App\Services\Signatures. */
class SignatureRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'signature' => ['nullable', 'required_without:drawn', 'file', 'mimes:png,jpg,jpeg', 'mimetypes:image/png,image/jpeg', 'max:1024'],
            'drawn' => ['nullable', 'required_without:signature', 'string', 'max:1500000'],
            'confirm' => ['accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            'signature.required_without' => 'Upload an image of your signature or draw it on the pad.',
            'drawn.required_without' => 'Upload an image of your signature or draw it on the pad.',
            'signature.mimes' => 'The signature must be a PNG or JPG image.',
            'signature.mimetypes' => 'The signature must be a PNG or JPG image.',
            'signature.max' => 'The signature image must be smaller than 1 MB.',
            'confirm.accepted' => 'Confirm that this is your own signature and that E-IPCR may place it on IPCRs you sign.',
        ];
    }
}
