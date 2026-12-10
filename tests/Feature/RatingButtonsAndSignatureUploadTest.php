<?php

namespace Tests\Feature;

use App\Models\RatingPeriod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Ratings are chosen with 1–5 buttons (no dropdown); signers can upload their e-signature where they sign. */
class RatingButtonsAndSignatureUploadTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function user(string $first): User
    {
        return User::where('name', 'like', $first.' %')->firstOrFail();
    }

    public function test_ratings_are_buttons_not_a_dropdown(): void
    {
        $sofia = $this->user('Sofia');
        $this->actingAs($sofia)->post(route('employee.ipcrs.store'));
        $ipcr = $sofia->ipcrs()->where('rating_period_id', RatingPeriod::current()->id)->firstOrFail();
        $item = $ipcr->items()->first();

        $html = $this->actingAs($sofia)->get(route('employee.ipcrs.edit', $ipcr))->assertOk()->getContent();
        $this->assertStringNotContainsString('<select id="rating-', $html);
        for ($value = 1; $value <= 5; $value++) {
            $this->assertStringContainsString('type="radio" class="btn-check" name="items['.$item->id.'][rating]" id="rating-'.$item->id.'-'.$value.'"', $html);
        }
        $this->assertStringContainsString('title="4 – Very Satisfactory"', $html);
        $this->assertStringContainsString('Rate yourself', $html);

        // Choosing a button saves the same value the dropdown did, and it shows as chosen.
        $this->actingAs($sofia)->put(route('employee.ipcrs.update', $ipcr), ['action' => 'save', 'items' => [$item->id => ['rating' => 4]]])->assertSessionHasNoErrors();
        $this->assertSame(4, $item->fresh()->rating);
        $this->actingAs($sofia)->get(route('employee.ipcrs.edit', $ipcr))
            ->assertSee('id="rating-'.$item->id.'-4" value="4" autocomplete="off" data-label="Very Satisfactory" checked', false);

        // Department Head: buttons with the current value chosen; missing rating flagged on the buttons.
        $diana = $this->user('Diana')->ipcrs()->where('status', 'submitted')->firstOrFail();
        $first = $diana->items()->first();
        $review = $this->actingAs($this->user('Daniel'))->get(route('depthead.review', $diana))->assertOk()->getContent();
        $this->assertStringContainsString('id="rating-'.$first->id.'-1"', $review);
        $this->assertStringNotContainsString('<select id="rating-', $review);
        $this->actingAs($this->user('Daniel'))->from(route('depthead.review', $diana))
            ->post(route('depthead.review.decide', $diana), ['action' => 'approve'])->assertSessionHasErrors("items.{$first->id}.rating");
        $this->followRedirects($this->actingAs($this->user('Daniel'))->from(route('depthead.review', $diana))->post(route('depthead.review.decide', $diana), ['action' => 'approve']))
            ->assertSee('id="rating-error-'.$first->id.'"', false);
    }

    public function test_signers_can_upload_their_signature_on_the_page_where_they_sign(): void
    {
        Storage::fake('local');
        $daniel = $this->user('Daniel');
        $diana = $this->user('Diana')->ipcrs()->where('status', 'submitted')->firstOrFail();
        $reviewUrl = route('depthead.review', $diana);

        $this->actingAs($daniel)->get($reviewUrl)->assertOk()
            ->assertSee('id="upload-signature"', false)
            ->assertSee('You have no e-signature yet')
            ->assertSee('Upload your e-signature below')
            ->assertSee('action="'.route('depthead.profile.signature').'"', false);

        $this->actingAs($daniel)->from($reviewUrl)->post(route('depthead.profile.signature'), [
            'signature' => UploadedFile::fake()->image('signature.png', 400, 120), 'confirm' => '1',
        ])->assertRedirect($reviewUrl)->assertSessionHasNoErrors();
        $this->assertNotNull($daniel->fresh()->signature_path);
        $this->actingAs($daniel->fresh())->get($reviewUrl)->assertOk()
            ->assertSee('Your current e-signature')->assertSee('will be placed on this IPCR');

        // Without the confirmation it is refused, and the error shows on the same page.
        $this->followRedirects($this->actingAs($daniel)->from($reviewUrl)->post(route('depthead.profile.signature'), [
            'signature' => UploadedFile::fake()->image('other.png'),
        ]))->assertSee('Confirm that this is your own signature');

        // The employee can do the same on the submit confirmation page.
        $sofia = $this->user('Sofia');
        $this->actingAs($sofia)->post(route('employee.ipcrs.store'));
        $ipcr = $sofia->ipcrs()->where('rating_period_id', RatingPeriod::current()->id)->firstOrFail();
        $ipcr->items()->update(['actual_accomplishment' => 'Done']);
        $this->actingAs($sofia)->get(route('employee.ipcrs.confirm', $ipcr))->assertOk()->assertSee('id="upload-signature"', false);
    }
}
