<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Ipcr;
use App\Models\RatingPeriod;
use App\Models\User;
use App\Services\Signatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** E-signatures: set on the Profile page, placed on IPCRs when the person submits or approves. */
class ESignatureTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function user(string $first): User
    {
        return User::where('name', 'like', $first.' %')->firstOrFail();
    }

    private function upload(User $user, int $width = 900, int $height = 300): void
    {
        $this->actingAs($user)->post(route($user->routePrefix().'.profile.signature'), [
            'signature' => UploadedFile::fake()->image('signature.png', $width, $height), 'confirm' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    /** A tiny real PNG drawn on the pad, as the browser sends it. */
    private function drawnPng(): string
    {
        $img = imagecreatetruecolor(60, 20);
        imageline($img, 0, 10, 59, 10, imagecolorallocate($img, 255, 255, 255));
        ob_start();
        imagepng($img);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    public function test_every_signatory_role_can_upload_or_draw_their_own_signature(): void
    {
        foreach (['Sofia', 'Daniel', 'Elena', 'Andrea', 'Mika'] as $name) {
            $user = $this->user($name);
            $this->upload($user);
            $user->refresh();
            $this->assertNotNull($user->signature_path);
            $this->assertStringStartsWith('signatures/', $user->signature_path);
            Storage::disk('local')->assertExists($user->signature_path);

            // Re-encoded as a PNG of at most 600 × 200.
            [$w, $h, $type] = getimagesizefromstring(Storage::disk('local')->get($user->signature_path));
            $this->assertSame(IMAGETYPE_PNG, $type);
            $this->assertLessThanOrEqual(600, $w);
            $this->assertLessThanOrEqual(200, $h);

            $this->actingAs($user)->get(route($user->routePrefix().'.profile'))->assertOk()
                ->assertSee('Your current e-signature')->assertSee('data:image/png;base64,', false);
        }

        $luis = $this->user('Luis');
        $this->actingAs($luis)->post(route('employee.profile.signature'), ['drawn' => $this->drawnPng(), 'confirm' => '1'])->assertSessionHasNoErrors();
        $this->assertNotNull($luis->fresh()->signature_path);
        $this->assertTrue(AuditLog::where('event', 'user.signature_set')->exists());
        // The file is never in the public folder, and the path is not exposed in JSON.
        $this->assertArrayNotHasKey('signature_path', $luis->fresh()->toArray());
    }

    public function test_bad_or_unconfirmed_signatures_are_refused(): void
    {
        $sofia = $this->user('Sofia');
        $route = route('employee.profile.signature');

        $this->actingAs($sofia)->post($route, ['signature' => UploadedFile::fake()->image('s.png'), 'confirm' => ''])->assertSessionHasErrors('confirm');
        $this->actingAs($sofia)->post($route, ['confirm' => '1'])->assertSessionHasErrors('signature');
        $this->actingAs($sofia)->post($route, ['signature' => UploadedFile::fake()->createWithContent('s.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), 'confirm' => '1'])->assertSessionHasErrors('signature');
        $this->actingAs($sofia)->post($route, ['signature' => UploadedFile::fake()->createWithContent('s.png', 'not really an image'), 'confirm' => '1'])->assertSessionHasErrors('signature');
        $this->actingAs($sofia)->post($route, ['signature' => UploadedFile::fake()->image('s.png')->size(2048), 'confirm' => '1'])->assertSessionHasErrors('signature');
        $this->actingAs($sofia)->post($route, ['drawn' => 'data:image/png;base64,bm90IGFuIGltYWdl', 'confirm' => '1'])->assertSessionHasErrors('drawn');
        $this->actingAs($sofia)->post($route, ['drawn' => 'javascript:alert(1)', 'confirm' => '1'])->assertSessionHasErrors('drawn');
        $this->assertNull($sofia->fresh()->signature_path);
    }

    public function test_signatures_are_placed_when_signing_and_kept_after_a_change(): void
    {
        $sofia = $this->user('Sofia');
        $daniel = $this->user('Daniel');
        $elena = $this->user('Elena');
        $this->upload($sofia);
        $this->upload($daniel);
        // Elena has no e-signature.

        $this->actingAs($sofia)->post(route('employee.ipcrs.store'));
        $ipcr = $sofia->ipcrs()->where('rating_period_id', RatingPeriod::current()->id)->firstOrFail();
        $this->actingAs($sofia)->put(route('employee.ipcrs.update', $ipcr), ['action' => 'save',
            'items' => $ipcr->items->mapWithKeys(fn ($i) => [$i->id => ['actual_accomplishment' => 'Done', 'rating' => 4]])->all()]);
        $this->actingAs($sofia)->get(route('employee.ipcrs.confirm', $ipcr))->assertSee('Your e-signature will be placed');
        $this->actingAs($sofia)->post(route('employee.ipcrs.submit', $ipcr))->assertRedirect();

        $this->actingAs($elena)->get(route('dean.profile'))->assertOk();
        $ratings = fn () => $ipcr->items()->get()->mapWithKeys(fn ($i) => [$i->id => ['rating' => $i->rating ?? 4]])->all();
        $this->actingAs($daniel)->post(route('depthead.review.decide', $ipcr), ['action' => 'approve', 'items' => $ratings()])->assertSessionHasNoErrors();
        $this->actingAs($elena)->get(route('dean.review', $ipcr))->assertSee('You have no e-signature');
        $this->actingAs($elena)->post(route('dean.review.decide', $ipcr), ['action' => 'approve', 'items' => $ratings()])->assertSessionHasNoErrors();

        $ipcr = Ipcr::find($ipcr->id);
        $submission = $ipcr->reviews()->where('action', 'submitted')->firstOrFail();
        $head = $ipcr->reviews()->where('role', 'depthead')->where('action', 'approved')->firstOrFail();
        $dean = $ipcr->reviews()->where('role', 'dean')->where('action', 'approved')->firstOrFail();
        $this->assertSame($sofia->fresh()->signature_path, $submission->signature_path);
        $this->assertSame($daniel->fresh()->signature_path, $head->signature_path);
        $this->assertNull($dean->signature_path);

        $sofiaImg = Signatures::dataUri($submission->signature_path);
        $danielImg = Signatures::dataUri($head->signature_path);
        foreach ([route('employee.ipcrs.show', $ipcr), route('employee.ipcrs.print', $ipcr)] as $url) {
            $html = $this->actingAs($sofia)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString($sofiaImg, $html);
            $this->assertStringContainsString($danielImg, $html);
            $this->assertSame(2, substr_count($html, 'alt="E-signature'));
        }
        $pdfHtml = view('ipcr.pdf', ['ipcr' => $ipcr->load(['user.college', 'user.department', 'period', 'template', 'items', 'reviews.user']), 'seal' => null])->render();
        $this->assertStringContainsString($danielImg, $pdfHtml);
        $this->actingAs($sofia)->get(route('employee.ipcrs.pdf', $ipcr))->assertOk()->assertHeader('content-type', 'application/pdf');

        // Daniel changes, then removes, his signature: the IPCR he signed keeps the original.
        $this->upload($daniel, 500, 120);
        $this->assertNotSame($head->signature_path, $daniel->fresh()->signature_path);
        Storage::disk('local')->assertExists($head->signature_path);
        $this->actingAs($daniel)->delete(route('depthead.profile.signature.destroy'))->assertRedirect();
        $this->assertNull($daniel->fresh()->signature_path);
        $this->assertStringContainsString($danielImg, $this->actingAs($sofia)->get(route('employee.ipcrs.print', $ipcr))->getContent());
    }

    public function test_returning_an_ipcr_is_not_a_signature(): void
    {
        $daniel = $this->user('Daniel');
        $this->upload($daniel);
        $ipcr = $this->user('Diana')->ipcrs()->where('status', 'submitted')->firstOrFail();
        $this->actingAs($daniel)->post(route('depthead.review.decide', $ipcr), ['action' => 'return', 'remarks' => 'Add details.'])->assertSessionHasNoErrors();
        $this->assertNull($ipcr->reviews()->where('action', 'returned')->reorder()->latest('id')->value('signature_path'));
    }

    public function test_unused_replaced_signature_files_are_deleted(): void
    {
        $mika = $this->user('Mika');
        $this->upload($mika);
        $first = $mika->fresh()->signature_path;
        $this->upload($mika);
        Storage::disk('local')->assertMissing($first);
    }
}
