<?php

namespace App\Services;

use App\Models\IpcrReview;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * E-signatures. Every image (uploaded or drawn) is decoded and re-encoded as a PNG of
 * at most 600 × 200 px, which drops metadata and anything else hidden in the file, then
 * stored in private storage (storage/app/private/signatures) under a random name. Pages
 * embed it as a data URI, so there is no public URL. A replaced signature file is kept
 * while any signed IPCR action still uses it.
 */
class Signatures
{
    public const DIR = 'signatures';

    public const MAX_BYTES = 1024 * 1024;

    private const MAX_WIDTH = 600;

    private const MAX_HEIGHT = 200;

    public function storeUpload(User $user, UploadedFile $file): string
    {
        return $this->save($user, (string) file_get_contents($file->getRealPath()), 'uploaded');
    }

    /** A PNG drawn on the profile page's signature pad, as a data URL. */
    public function storeDrawn(User $user, string $dataUrl): string
    {
        if (! preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m) || ($bytes = base64_decode($m[1], true)) === false) {
            throw ValidationException::withMessages(['drawn' => 'The drawn signature could not be read. Clear the pad and draw it again.']);
        }

        return $this->save($user, $bytes, 'drew');
    }

    public function remove(User $user): void
    {
        $old = $user->signature_path;
        $user->forceFill(['signature_path' => null, 'signature_updated_at' => now()])->save();
        $this->deleteIfUnused($old);
        Audit::log('user.signature_removed', "{$user->name} removed their e-signature. IPCRs already signed keep it.", $user, by: $user);
    }

    /** data:image/png;base64,… for an <img>, or null when there is no (readable) file. */
    public static function dataUri(?string $path): ?string
    {
        if (! $path || ! str_starts_with($path, self::DIR.'/') || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode(Storage::disk('local')->get($path));
    }

    private function save(User $user, string $bytes, string $how): string
    {
        $fail = fn (string $message) => throw ValidationException::withMessages([$how === 'drew' ? 'drawn' : 'signature' => $message]);

        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            $fail('The signature image must be smaller than 1 MB.');
        }
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            $fail('The signature must be a PNG or JPG image.');
        }
        $source = @imagecreatefromstring($bytes);
        if (! $source) {
            $fail('The signature image could not be read. Try another file.');
        }

        // Re-encode: scaled down to fit, transparent background kept.
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, self::MAX_WIDTH / $width, self::MAX_HEIGHT / $height);
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $image = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 255, 255, 127));
        imagecopyresampled($image, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);
        imagedestroy($source);

        $path = self::DIR.'/'.Str::uuid().'.png';
        Storage::disk('local')->put($path, $png);

        $old = $user->signature_path;
        $user->forceFill(['signature_path' => $path, 'signature_updated_at' => now()])->save();
        $this->deleteIfUnused($old);
        Audit::log('user.signature_set', "{$user->name} {$how} a new e-signature. It is placed on IPCRs they submit or approve from now on.", $user, by: $user);

        return $path;
    }

    /** Keep a replaced file while any signed IPCR action uses it. */
    private function deleteIfUnused(?string $path): void
    {
        if ($path && ! IpcrReview::where('signature_path', $path)->exists() && ! User::where('signature_path', $path)->exists()) {
            Storage::disk('local')->delete($path);
        }
    }
}
