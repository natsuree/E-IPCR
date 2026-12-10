<?php

namespace Tests\Feature;

use App\Enums\IpcrStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\College;
use App\Models\Department;
use App\Models\Ipcr;
use App\Models\IpcrItem;
use App\Models\IpcrTemplate;
use App\Models\RatingPeriod;
use App\Models\User;
use App\Support\Csv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Fixes from the November 2026 audit, exercised through the normal application routes. */
class AuditFixesTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function user(string $first): User
    {
        return User::where('name', 'like', $first.' %')->firstOrFail();
    }

    private function currentIpcr(User $user): Ipcr
    {
        return $user->ipcrs()->where('rating_period_id', RatingPeriod::current()->id)->firstOrFail();
    }

    /** Start an IPCR through the route and fill every accomplishment through the form. */
    private function startAndFill(User $employee): Ipcr
    {
        $this->actingAs($employee)->post(route('employee.ipcrs.store'))->assertRedirect();
        $ipcr = $this->currentIpcr($employee);
        $this->actingAs($employee)->put(route('employee.ipcrs.update', $ipcr), [
            'action' => 'save',
            'items' => $ipcr->items->mapWithKeys(fn ($i) => [$i->id => ['actual_accomplishment' => 'Done: '.$i->id]])->all(),
        ])->assertSessionHasNoErrors();

        return $ipcr->fresh();
    }

    private function ratings(Ipcr $ipcr, int $value, ?string $remarks = null): array
    {
        return $ipcr->items()->get()->mapWithKeys(fn ($i) => [$i->id => ['rating' => $value, 'remarks' => $remarks]])->all();
    }

    private function details(IpcrTemplate $t, array $override): array
    {
        return $override + [
            'college_id' => '',
            'designation' => '',
            'commitment_period' => $t->commitment_period,
            'commitment_statement' => $t->commitment_statement,
            'rating_scale' => $t->scale(),
            'signatories' => collect(IpcrTemplate::SIGNATORY_FIELDS)->map(fn ($l, $k) => $t->signatory($k))->all(),
        ];
    }

    // ------------------------------------------------------------------ 1. template assignment

    public function test_hr_can_change_template_college_and_designation_through_the_form(): void
    {
        $mika = $this->user('Mika');
        $period = RatingPeriod::current();
        $v1 = IpcrTemplate::activeFor($period->id, 'teaching');
        $this->actingAs($mika)->post(route('hr.templates.store'), ['period' => $period->id, 'type' => 'teaching', 'copy_from' => $v1->id]);
        $draft = IpcrTemplate::for($period->id, 'teaching')->where('status', 'draft')->firstOrFail();
        $college = College::where('name', 'College of Engineering')->firstOrFail();

        $this->actingAs($mika)->put(route('hr.templates.update', $draft), $this->details($draft, ['college_id' => $college->id, 'designation' => 'Program Chair']))
            ->assertRedirect()->assertSessionHasNoErrors();

        $draft->refresh();
        $this->assertSame($college->id, $draft->college_id);
        $this->assertSame('Program Chair', $draft->designation);
        $log = $draft->changeLogs()->latest('id')->value('description');
        $this->assertStringContainsString('college/office assignment (College of Engineering)', $log);
        $this->assertStringContainsString('administrative designation (Program Chair)', $log);
        $this->assertTrue(AuditLog::where('event', 'template.changed')->where('description', 'like', '%college/office assignment (College of Engineering)%')->exists());

        // Clearing both back to "applies to everyone" is logged too.
        $this->actingAs($mika)->put(route('hr.templates.update', $draft), $this->details($draft, []))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($draft->fresh()->college_id);
        $this->assertStringContainsString('all colleges and offices', $draft->changeLogs()->latest('id')->value('description'));
        $this->actingAs($mika)->get(route('hr.templates', ['period' => $period->id, 'type' => 'teaching', 'version' => $draft->version]))->assertOk();
    }

    // ------------------------------------------------------------------ 2. draft synchronisation

    public function test_publication_moves_drafts_and_keeps_entries_added_targets_and_retired_rows(): void
    {
        $mika = $this->user('Mika');
        $sofia = $this->user('Sofia');
        $period = RatingPeriod::current();
        $v1 = IpcrTemplate::activeFor($period->id, 'teaching');
        $submitted = $this->currentIpcr($this->user('Diana'));
        $this->assertSame($v1->id, $submitted->ipcr_template_id);

        $draft = $this->startAndFill($sofia);
        $kept = $draft->items->firstWhere('indicator', 'Teaches according to one\'s field of specialization based on university academic workload');
        $dropped = $draft->items->firstWhere('indicator', 'Prepares or revises syllabi for courses handled following the outcomes-based education format');
        $this->actingAs($sofia)->put(route('employee.ipcrs.update', $draft), [
            'action' => 'add_target',
            'items' => [
                $kept->id => ['actual_accomplishment' => 'Taught 18 units'],
                $dropped->id => ['actual_accomplishment' => 'Revised 3 syllabi'],
            ],
            'mov_url' => 'https://drive.google.com/drive/folders/sofia',
            'new_target' => ['key' => (string) Str::uuid(), 'section' => 'support', 'indicator' => 'Mentors new faculty', 'target' => 'Mentors one new instructor'],
        ])->assertSessionHasNoErrors();
        $added = $draft->items()->whereNotNull('employee_target_key')->firstOrFail();
        $added->update(['actual_accomplishment' => 'Mentored Mia']);
        // Older per-target links (from before one MOV link per IPCR) must survive the update too.
        $kept->update(['evidence_url' => 'https://example.edu/kept']);
        $dropped->update(['evidence_url' => 'https://example.edu/dropped']);

        // Version 2: one indicator removed, one reworded.
        $this->actingAs($mika)->post(route('hr.templates.store'), ['period' => $period->id, 'type' => 'teaching', 'copy_from' => $v1->id]);
        $v2 = IpcrTemplate::for($period->id, 'teaching')->where('version', 2)->firstOrFail();
        $this->actingAs($mika)->delete(route('hr.templates.items.destroy', [$v2, $v2->items->firstWhere('indicator', $dropped->indicator)]))->assertRedirect();
        $this->actingAs($mika)->put(route('hr.templates.items.update', [$v2, $v2->items->firstWhere('indicator', $kept->indicator)]), [
            'program_outcome' => 'Instruction', 'indicator' => 'Teaches the assigned academic workload', 'target' => 'Teaches 18 units',
        ])->assertSessionHasNoErrors();
        $this->actingAs($mika)->post(route('hr.templates.publish', $v2))->assertRedirect()
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'unsubmitted drafts'));

        $draft->refresh()->load('items', 'retiredTargets');
        $this->assertSame($v2->id, $draft->ipcr_template_id);
        $this->assertSame('https://drive.google.com/drive/folders/sofia', $draft->mov_url);
        $this->assertSame($v1->id, $submitted->fresh()->ipcr_template_id, 'A submitted IPCR keeps its version.');
        $kept->refresh();
        $this->assertFalse($kept->retired);
        $this->assertSame('Teaches the assigned academic workload', $kept->indicator);
        $this->assertSame('Taught 18 units', $kept->actual_accomplishment);
        $this->assertSame('https://example.edu/kept', $kept->evidence_url);
        $this->assertSame('Mentored Mia', $added->fresh()->actual_accomplishment);
        $this->assertFalse($added->fresh()->retired);
        $dropped->refresh();
        $this->assertTrue($dropped->retired);
        $this->assertSame('Revised 3 syllabi', $dropped->actual_accomplishment);
        $this->actingAs($sofia)->get(route('employee.ipcrs.edit', $draft))->assertOk()->assertSee('Targets from an earlier template')->assertSee('Revised 3 syllabi');

        // Version 3 restores the dropped indicator: the retired row comes back with its entries.
        $this->actingAs($mika)->post(route('hr.templates.store'), ['period' => $period->id, 'type' => 'teaching', 'copy_from' => $v2->id]);
        $v3 = IpcrTemplate::for($period->id, 'teaching')->where('version', 3)->firstOrFail();
        $this->actingAs($mika)->post(route('hr.templates.items.store', $v3), ['section' => 'core', 'program_outcome' => 'Instruction', 'indicator' => $dropped->indicator, 'target' => 'Submits syllabi'])->assertSessionHasNoErrors();
        $this->actingAs($mika)->post(route('hr.templates.publish', $v3))->assertRedirect();
        $dropped->refresh();
        $this->assertFalse($dropped->retired);
        $this->assertSame('Revised 3 syllabi', $dropped->actual_accomplishment);
        $this->assertSame('https://example.edu/dropped', $dropped->evidence_url);
        $this->assertSame(1, $draft->items()->where('indicator', $dropped->indicator)->count());
    }

    // ------------------------------------------------------------------ 3. missing reviewers

    public function test_submission_without_a_department_is_refused_with_the_reason(): void
    {
        $mia = $this->user('Mia');
        $mia->update(['department_id' => null]);
        $ipcr = $this->startAndFill($mia);

        $this->actingAs($mia)->get(route('employee.ipcrs.confirm', $ipcr))->assertOk()
            ->assertSee('cannot be submitted yet')->assertSee('has no department assigned');
        $this->actingAs($mia)->post(route('employee.ipcrs.submit', $ipcr))
            ->assertRedirect(route('employee.ipcrs.edit', $ipcr))
            ->assertSessionHasErrors(['ipcr' => 'Your IPCR cannot be submitted yet. No Department Head can review it because Mia Domingo\'s account has no department assigned. The Administrator must assign a department under Users. Your entries are saved.']);
        $this->assertSame(IpcrStatus::Draft, $ipcr->fresh()->status);
        $this->assertSame(0, $ipcr->reviews()->count());
    }

    public function test_stalled_records_are_listed_for_hr_and_admin_and_tracking_is_accurate(): void
    {
        $diana = $this->user('Diana');
        $ipcr = $this->currentIpcr($diana);
        $this->assertSame(IpcrStatus::Submitted, $ipcr->status);
        $this->assertFalse(Ipcr::stalled()->whereKey($ipcr->id)->exists());

        // The only Information Technology Department Head is deactivated after Diana submitted.
        $this->user('Daniel')->update(['active' => false]);
        $this->assertTrue(Ipcr::stalled()->whereKey($ipcr->id)->exists());

        $this->actingAs($this->user('Mika'))->get(route('hr.dashboard'))->assertOk()
            ->assertSee('IPCRs waiting for a reviewer to be assigned')->assertSee('Diana Torres')
            ->assertSee('No active Department Head (other than the IPCR owner) is assigned to Information Technology');
        $this->actingAs($this->user('Alex'))->get(route('admin.dashboard'))->assertOk()
            ->assertSee('IPCRs waiting for a reviewer to be assigned')->assertSee(route('admin.users.edit', $diana), false);
        $this->actingAs($diana)->get(route('employee.tracking', ['ipcr' => $ipcr->id]))->assertOk()
            ->assertSee('No reviewer assigned')->assertSee('Waiting for a reviewer to be assigned')->assertDontSee('Reviewing now');
        // Employees and reviewers do not get the list.
        $this->actingAs($this->user('Elena'))->get(route('dean.dashboard'))->assertOk()->assertDontSee('IPCRs waiting for a reviewer to be assigned');
    }

    public function test_approval_is_refused_when_the_next_stage_has_no_reviewer(): void
    {
        $ipcr = $this->currentIpcr($this->user('Diana'));
        $this->user('Elena')->update(['active' => false]); // the only College of Computing and Information Sciences Dean

        $this->actingAs($this->user('Daniel'))->from(route('depthead.review', $ipcr))
            ->post(route('depthead.review.decide', $ipcr), ['action' => 'approve', 'items' => $this->ratings($ipcr, 4)])
            ->assertSessionHasErrors(['ipcr' => 'This IPCR cannot be forwarded yet. No active Dean/Director (other than the IPCR owner) is assigned to College of Computing and Information Sciences. The Administrator must assign one under Users. Your ratings were not saved; you can still return it to the employee.']);
        $this->assertSame(IpcrStatus::Submitted, $ipcr->fresh()->status);
        $this->assertSame(0, $ipcr->items()->whereNotNull('rating')->count());
    }

    // ------------------------------------------------------------------ 4. history and saved details

    public function test_past_period_totals_do_not_change_after_deactivation_or_role_change(): void
    {
        $mika = $this->user('Mika');
        $completed = Ipcr::where('status', 'completed')->whereHas('period', fn ($q) => $q->where('name', 'January – June 2025'))->with('user')->firstOrFail();
        $period = $completed->period;
        $summary = fn () => $this->actingAs($mika)->get(route('hr.reports', ['period' => $period->id]))->viewData('summary');
        $records = fn () => $this->actingAs($mika)->get(route('hr.records', ['period' => $period->id]))->viewData('summary')['records'];
        $before = $summary();
        $recordsBefore = $records();

        $completed->user->update(['active' => false]);
        $this->assertEquals($before, $summary(), 'Deactivation must not change the period totals.');
        $completed->user->update(['active' => true, 'role' => Role::DepartmentHead, 'employee_type' => null]);
        $after = $summary();
        $this->assertEquals($before, $after, 'A role change must not change the period totals.');
        $this->assertSame($after['completed'], $records() > 0 ? $after['completed'] : 0);
        $this->assertSame($recordsBefore, $records());

        // The type filter still finds them (from the IPCR's template), and the CSV still lists them.
        $teaching = $this->actingAs($mika)->get(route('hr.reports', ['period' => $period->id, 'type' => $completed->template->employee_type]))->viewData('summary');
        $this->assertGreaterThanOrEqual(1, $teaching['completed']);
        $csv = $this->actingAs($mika)->get(route('hr.reports.export', ['period' => $period->id]))->streamedContent();
        $this->assertStringContainsString($completed->user->name, $csv);
    }

    public function test_saved_roster_keeps_members_without_an_ipcr_after_deactivation(): void
    {
        $mika = $this->user('Mika');
        $period = RatingPeriod::current();
        $ids = User::whereIn('name', ['Mia Domingo', 'Sofia Mendoza', 'Diana Torres'])->pluck('id')->all();
        $this->actingAs($mika)->put(route('hr.periods.roster.save', $period), ['employees' => $ids])->assertRedirect();
        $summary = fn () => $this->actingAs($mika)->get(route('hr.reports', ['period' => $period->id]))->viewData('summary');
        $before = $summary();
        $this->assertSame(3, $before['employees']);
        $this->assertSame(2, $before['not_submitted']);

        $this->user('Mia')->update(['active' => false]);
        $this->assertEquals($before, $summary());
    }

    public function test_submission_saves_employee_details_for_reports_and_printed_records(): void
    {
        $sofia = $this->user('Sofia');
        $ipcr = $this->startAndFill($sofia);
        $this->actingAs($sofia)->post(route('employee.ipcrs.submit', $ipcr))->assertRedirect(route('employee.tracking', ['ipcr' => $ipcr->id]));
        $ipcr->refresh();
        $this->assertNotNull($ipcr->snapshot_taken_at);
        $this->assertSame('Sofia Mendoza', $ipcr->snapshot_name);
        $this->assertSame('Information Technology', $ipcr->snapshot_department_name);
        $this->assertSame('teaching', $ipcr->snapshot_employee_type);

        // Later account changes: new name, position and department.
        $civil = Department::where('name', 'Civil Engineering')->firstOrFail();
        $sofia->update(['name' => 'Sofia Mendoza-Cruz', 'position' => 'Instructor II', 'department_id' => $civil->id]);

        $this->actingAs($sofia)->get(route('employee.ipcrs.print', $ipcr))->assertOk()
            ->assertSee('Sofia Mendoza</strong>, Instructor I of College of Computing and Information Sciences · Information Technology', false)
            ->assertDontSee('Sofia Mendoza-Cruz');
        $daniel = $this->actingAs($this->user('Daniel'))->get(route('depthead.analytics', ['view' => 'employees']));
        $this->assertTrue(collect($daniel->viewData('table')->items())->contains('name', 'Sofia Mendoza'));
        $ivan = $this->actingAs($this->user('Ivan'))->get(route('depthead.analytics', ['view' => 'employees']));
        $this->assertFalse(collect($ivan->viewData('table')->items())->contains('id', $sofia->id));

        // Older records without saved details say so (simulate a record submitted before the upgrade).
        $legacy = Ipcr::where('status', 'completed')->firstOrFail();
        DB::table('ipcrs')->where('id', $legacy->id)->update(['snapshot_taken_at' => null, 'snapshot_name' => null]);
        $this->actingAs($this->user('Mika'))->get(route('hr.records.print', $legacy))->assertOk()->assertSee('Employee details are from the current account');
    }

    // ------------------------------------------------------------------ 5. review snapshots

    public function test_each_decision_keeps_its_ratings_and_older_decisions_are_labelled(): void
    {
        $diana = $this->user('Diana');
        $ipcr = $this->currentIpcr($diana);
        $this->actingAs($this->user('Daniel'))->post(route('depthead.review.decide', $ipcr), ['action' => 'approve', 'items' => $this->ratings($ipcr, 5, 'Head note')])->assertSessionHasNoErrors();
        $this->actingAs($this->user('Elena'))->post(route('dean.review.decide', $ipcr), ['action' => 'approve', 'items' => $this->ratings($ipcr, 3, 'Dean note')])->assertSessionHasNoErrors();

        $head = $ipcr->reviews()->where('role', 'depthead')->where('action', 'approved')->latest('id')->firstOrFail();
        $dean = $ipcr->reviews()->where('role', 'dean')->where('action', 'approved')->latest('id')->firstOrFail();
        $this->assertSame([5], collect($head->item_ratings)->pluck('rating')->unique()->values()->all());
        $this->assertSame(['Head note'], collect($head->item_ratings)->pluck('remarks')->unique()->values()->all());
        $this->assertSame([3], collect($dean->item_ratings)->pluck('rating')->unique()->values()->all());
        $this->assertSame($ipcr->items()->count(), count($head->item_ratings));
        $this->assertSame([3], $ipcr->items()->pluck('rating')->unique()->values()->all(), 'Current ratings are the latest decision.');

        // A decision recorded before snapshots existed.
        DB::table('ipcr_reviews')->insert(['ipcr_id' => $ipcr->id, 'user_id' => $this->user('Daniel')->id, 'role' => 'depthead', 'action' => 'returned', 'remarks' => 'Old return', 'created_at' => now()->subYear(), 'updated_at' => now()->subYear()]);

        $this->actingAs($diana)->get(route('employee.tracking', ['ipcr' => $ipcr->id]))->assertOk()
            ->assertSee('Ratings and remarks given with this decision')->assertSee('Head note')->assertSee('Dean note')
            ->assertSee('Per-target ratings were not recorded for this decision');
    }

    // ------------------------------------------------------------------ 6. promoted owner

    public function test_promoted_owner_can_correct_and_resubmit_but_never_review_their_own_ipcr(): void
    {
        $nina = $this->user('Nina'); // Civil Engineering, IPCR returned
        $ipcr = $this->currentIpcr($nina);
        $this->assertSame(IpcrStatus::Returned, $ipcr->status);
        $nina->update(['role' => Role::DepartmentHead, 'employee_type' => null]);

        $this->actingAs($nina)->get(route('depthead.dashboard'))->assertOk()->assertSee('My IPCRs');
        $this->actingAs($nina)->get(route('employee.ipcrs.edit', $ipcr))->assertOk();
        $this->actingAs($nina)->put(route('employee.ipcrs.update', $ipcr), [
            'action' => 'save', 'items' => [$ipcr->items->first()->id => ['actual_accomplishment' => 'Corrected after promotion']],
        ])->assertSessionHasNoErrors();
        $this->assertSame('Corrected after promotion', $ipcr->items()->first()->actual_accomplishment);

        // She is now the only Civil Engineering head besides Ivan; with Ivan inactive nobody else could review it.
        $ivan = $this->user('Ivan');
        $ivan->update(['active' => false]);
        $this->actingAs($nina)->post(route('employee.ipcrs.submit', $ipcr))->assertSessionHasErrors('ipcr');
        $this->assertStringContainsString('other than the IPCR owner', session('errors')->first('ipcr'));
        $this->assertSame(IpcrStatus::Returned, $ipcr->fresh()->status);

        $ivan->update(['active' => true]);
        $this->actingAs($nina)->post(route('employee.ipcrs.submit', $ipcr))->assertRedirect();
        $ipcr->refresh();
        $this->assertSame(IpcrStatus::Submitted, $ipcr->status);
        $this->assertSame('teaching', $ipcr->snapshot_employee_type);

        // Never her own review.
        $this->assertFalse(Ipcr::awaiting($nina->fresh())->whereKey($ipcr->id)->exists());
        $this->actingAs($nina)->get(route('depthead.review', $ipcr))->assertForbidden();
        $this->actingAs($nina)->post(route('depthead.review.decide', $ipcr), ['action' => 'approve', 'items' => $this->ratings($ipcr, 5)])->assertForbidden();
        $this->assertTrue(Ipcr::awaiting($ivan)->whereKey($ipcr->id)->exists());

        // Ownership still applies, and creating new IPCRs stays employee-only.
        $this->actingAs($nina)->get(route('employee.ipcrs.show', $this->currentIpcr($this->user('Diana'))))->assertForbidden();
        $this->actingAs($nina)->post(route('employee.ipcrs.store'))->assertForbidden();
        $this->actingAs($this->user('Daniel'))->get(route('employee.ipcrs.index'))->assertForbidden();
    }

    // ------------------------------------------------------------------ 7. target removal

    public function test_employee_can_remove_only_their_own_added_targets(): void
    {
        $sofia = $this->user('Sofia');
        $ipcr = $this->startAndFill($sofia);
        $this->actingAs($sofia)->put(route('employee.ipcrs.update', $ipcr), [
            'action' => 'add_target', 'new_target' => ['key' => (string) Str::uuid(), 'section' => 'core', 'indicator' => 'Extra indicator', 'target' => 'Extra target'],
        ])->assertSessionHasNoErrors();
        $added = $ipcr->items()->whereNotNull('employee_target_key')->firstOrFail();
        $hrRow = $ipcr->items()->whereNull('employee_target_key')->firstOrFail();
        $this->actingAs($sofia)->get(route('employee.ipcrs.edit', $ipcr))->assertSee('Remove target')->assertSee('id="remove-target-'.$added->id.'"', false);

        // Another employee, and HR template rows, are refused.
        $this->actingAs($this->user('Mia'))->delete(route('employee.ipcrs.targets.destroy', [$ipcr, $added->id]))->assertForbidden();
        $this->actingAs($sofia)->delete(route('employee.ipcrs.targets.destroy', [$ipcr, $hrRow->id]))->assertForbidden();
        $this->assertTrue(IpcrItem::whereKey($hrRow->id)->exists());
        // Tampered edits to HR rows are refused or ignored.
        $this->actingAs($sofia)->put(route('employee.ipcrs.update', $ipcr), ['action' => 'save', 'personal' => [$hrRow->id => ['indicator' => 'Changed', 'target' => 'Changed']]])->assertForbidden();
        $this->actingAs($sofia)->put(route('employee.ipcrs.update', $ipcr), ['action' => 'save', 'items' => [$hrRow->id => ['indicator' => 'Changed']]])->assertSessionHasErrors();
        $this->assertNotSame('Changed', $hrRow->fresh()->indicator);

        // Unreviewed added target: deleted.
        $this->actingAs($sofia)->delete(route('employee.ipcrs.targets.destroy', [$ipcr, $added->id]))->assertRedirect(route('employee.ipcrs.edit', $ipcr));
        $this->assertFalse(IpcrItem::whereKey($added->id)->exists());

        // After submission nothing can be removed.
        $this->actingAs($sofia)->post(route('employee.ipcrs.submit', $ipcr));
        $this->assertSame(IpcrStatus::Submitted, $ipcr->fresh()->status);
        $this->actingAs($sofia)->delete(route('employee.ipcrs.targets.destroy', [$ipcr, $hrRow->id]))->assertForbidden();
    }

    public function test_removing_a_reviewed_added_target_keeps_it_in_the_record(): void
    {
        $nina = $this->user('Nina');
        $ipcr = $this->currentIpcr($nina); // returned, so reviewers have seen it
        $added = $ipcr->items()->create(['employee_target_key' => (string) Str::uuid(), 'section' => 'support', 'indicator' => 'Reviewed extra', 'target' => 'Extra', 'actual_accomplishment' => 'Did it', 'remarks' => 'Seen by the Dean', 'sort_order' => 99]);

        $this->actingAs($nina)->delete(route('employee.ipcrs.targets.destroy', [$ipcr, $added->id]))->assertRedirect();
        $added->refresh();
        $this->assertTrue($added->retired);
        $this->assertNotNull($added->removed_at);
        $this->assertSame('Did it', $added->actual_accomplishment);
        $this->assertFalse($ipcr->items()->whereKey($added->id)->exists(), 'Excluded from the current form and rating.');
        $this->actingAs($nina)->get(route('employee.ipcrs.edit', $ipcr))->assertSee('Added targets you removed')->assertSee('Reviewed extra');
        $this->assertTrue(AuditLog::where('event', 'ipcr.target_removed')->exists());
    }

    // ------------------------------------------------------------------ 8. validation messages

    public function test_rating_errors_name_the_section_and_indicator(): void
    {
        $ipcr = $this->currentIpcr($this->user('Diana'));
        $ratings = $this->ratings($ipcr, 4);
        $core = $ipcr->items()->where('section', 'core')->orderBy('sort_order')->orderBy('id')->first();
        unset($ratings[$core->id]['rating']);

        $this->actingAs($this->user('Daniel'))->from(route('depthead.review', $ipcr))
            ->post(route('depthead.review.decide', $ipcr), ['action' => 'approve', 'items' => $ratings]);
        $message = session('errors')->first("items.{$core->id}.rating");
        $this->assertStringStartsWith('Give a rating from 1 to 5 for Core Functions indicator 1 ("Teaches according', $message);
    }

    public function test_every_missing_accomplishment_is_highlighted_and_entries_are_kept(): void
    {
        $sofia = $this->user('Sofia');
        $this->actingAs($sofia)->post(route('employee.ipcrs.store'));
        $ipcr = $this->currentIpcr($sofia);
        $bySection = $ipcr->items->groupBy('section')->map->values();
        $emptyCore = $bySection['core'][0];
        $emptySupport = $bySection['support'][1];
        $items = $ipcr->items->reject(fn ($i) => in_array($i->id, [$emptyCore->id, $emptySupport->id]))
            ->mapWithKeys(fn ($i) => [$i->id => ['actual_accomplishment' => 'Typed '.$i->id]])->all();

        $this->followingRedirects()->actingAs($sofia)->put(route('employee.ipcrs.update', $ipcr), ['action' => 'submit', 'items' => $items])
            ->assertOk()
            ->assertSee('2 still empty')
            ->assertSee('Enter the actual accomplishment for Core Functions indicator 1')
            ->assertSee('Enter the actual accomplishment for Support Functions indicator 2')
            ->assertSee('Typed '.$bySection['core'][1]->id)
            ->assertSee('id="actual-error-'.$emptyCore->id.'"', false)
            ->assertSee('id="actual-error-'.$emptySupport->id.'"', false);
        $this->assertSame(IpcrStatus::Draft, $ipcr->fresh()->status);

        // An invalid MOV link keeps the typed (unsaved) text in the form.
        $first = $ipcr->items->first();
        $this->actingAs($sofia)->from(route('employee.ipcrs.edit', $ipcr))->put(route('employee.ipcrs.update', $ipcr), [
            'action' => 'save', 'mov_url' => 'not a link', 'items' => [$first->id => ['actual_accomplishment' => 'Unsaved typing']],
        ])->assertSessionHasErrors('mov_url')->assertSessionHasInput("items.{$first->id}.actual_accomplishment", 'Unsaved typing');
    }

    // ------------------------------------------------------------------ MOV link and shared ratings (Dec 2026)

    public function test_one_mov_link_sits_below_the_additional_target_and_shows_everywhere(): void
    {
        $mov = 'https://drive.google.com/drive/folders/nina-mov';
        $before = fn (string $html, string $a, string $b) => $this->assertTrue(
            ($pa = strpos($html, $a)) !== false && ($pb = strpos($html, $b)) !== false && $pa < $pb,
            "Expected \"{$a}\" before \"{$b}\"."
        );

        $nina = $this->user('Nina');
        $returned = $this->currentIpcr($nina);
        $this->actingAs($nina)->put(route('employee.ipcrs.update', $returned), ['action' => 'save', 'mov_url' => $mov])->assertSessionHasNoErrors();
        $this->assertSame($mov, $returned->fresh()->mov_url);

        $html = $this->actingAs($nina)->get(route('employee.ipcrs.edit', $returned))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'name="mov_url"'), 'One MOV field for the whole IPCR.');
        $this->assertStringNotContainsString('[evidence_url]', $html);
        $before($html, 'Additional target', 'name="mov_url"');
        $before($html, 'name="mov_url"', 'Signatories');

        foreach ([route('employee.ipcrs.show', $returned), route('employee.ipcrs.print', $returned)] as $url) {
            $this->actingAs($nina)->get($url)->assertOk()->assertSee($mov);
        }
        $pdfHtml = view('ipcr.pdf', ['ipcr' => $returned->fresh()->load(['user.college', 'user.department', 'period', 'template', 'items', 'reviews.user']), 'seal' => null])->render();
        $this->assertStringContainsString('MOV (Means of Verification):</strong> <a href="'.$mov.'"', $pdfHtml);
        $this->actingAs($nina)->get(route('employee.ipcrs.pdf', $returned))->assertOk()->assertHeader('content-type', 'application/pdf');

        // An older record with per-target links keeps showing them.
        $diana = $this->currentIpcr($this->user('Diana'));
        $diana->items()->first()->update(['evidence_url' => 'https://example.edu/old-target-link']);
        $this->actingAs($this->user('Daniel'))->get(route('depthead.review', $diana))->assertOk()
            ->assertSee('Earlier per-target MOV links')->assertSee('https://example.edu/old-target-link');
    }

    public function test_reviewer_screen_has_no_per_target_remarks_but_keeps_decision_remarks(): void
    {
        $diana = $this->currentIpcr($this->user('Diana'));
        $old = $diana->items()->first();
        $old->update(['remarks' => 'Earlier item remark']);

        $html = $this->actingAs($this->user('Daniel'))->get(route('depthead.review', $diana))->assertOk()->getContent();
        $this->assertStringNotContainsString('][remarks]', $html);
        $this->assertStringContainsString('id="remarks" name="remarks"', $html);

        // Approving without per-target remarks leaves the earlier remark in place.
        $this->actingAs($this->user('Daniel'))->post(route('depthead.review.decide', $diana), [
            'action' => 'approve', 'remarks' => 'Looks complete.',
            'items' => $diana->items->mapWithKeys(fn ($i) => [$i->id => ['rating' => 4]])->all(),
        ])->assertSessionHasNoErrors();
        $this->assertSame('Earlier item remark', $old->fresh()->remarks);
        $this->assertSame('Looks complete.', $diana->reviews()->reorder()->latest('id')->value('remarks'));
    }

    public function test_teaching_self_rating_is_shared_with_head_and_dean_changes(): void
    {
        $sofia = $this->user('Sofia');
        $ipcr = $this->startAndFill($sofia);
        [$a, $b, $c] = $ipcr->items()->get()->take(3)->values()->all();

        // The teaching employee rates every target herself.
        $this->actingAs($sofia)->put(route('employee.ipcrs.update', $ipcr), [
            'action' => 'save', 'items' => $ipcr->items()->get()->mapWithKeys(fn ($i) => [$i->id => ['rating' => 5]])->all(),
        ])->assertSessionHasNoErrors();
        $this->assertSame('employee', $a->fresh()->rating_role);
        $this->actingAs($sofia)->post(route('employee.ipcrs.submit', $ipcr))->assertRedirect();
        $submission = $ipcr->reviews()->where('action', 'submitted')->firstOrFail();
        $this->assertSame([5], collect($submission->item_ratings)->pluck('rating')->unique()->values()->all());

        // The Department Head sees her ratings preselected and changes one.
        $daniel = $this->user('Daniel');
        $this->actingAs($daniel)->get(route('depthead.review', $ipcr))->assertOk()
            ->assertSee('name="items['.$a->id.'][rating]"', false)->assertSee('id="rating-'.$a->id.'-5" value="5" autocomplete="off" data-label="Outstanding" checked', false);
        $headRatings = $ipcr->items()->get()->mapWithKeys(fn ($i) => [$i->id => ['rating' => $i->id === $a->id ? 3 : 5]])->all();
        $this->actingAs($daniel)->post(route('depthead.review.decide', $ipcr), ['action' => 'approve', 'items' => $headRatings])->assertSessionHasNoErrors();
        $this->assertSame([3, 'depthead'], [$a->fresh()->rating, $a->fresh()->rating_role]);
        $this->assertSame([5, 'employee'], [$b->fresh()->rating, $b->fresh()->rating_role], 'Unchanged ratings keep their source.');

        // The Dean sees the Head's change and changes another.
        $elena = $this->user('Elena');
        $this->actingAs($elena)->get(route('dean.review', $ipcr))->assertOk()->assertSee('Set by: Department Head')->assertSee('Self-rating was 5');
        $deanRatings = collect($headRatings)->map(fn ($v, $id) => ['rating' => $id === $b->id ? 4 : $v['rating']])->all();
        $this->actingAs($elena)->post(route('dean.review.decide', $ipcr), ['action' => 'approve', 'items' => $deanRatings])->assertSessionHasNoErrors();
        $this->assertSame([4, 'dean'], [$b->fresh()->rating, $b->fresh()->rating_role]);

        // VPAA and HR see the ratings read-only; anything they send is ignored.
        $andrea = $this->user('Andrea');
        $vpaaPage = $this->actingAs($andrea)->get(route('vpaa.review', $ipcr))->assertOk()->getContent();
        $this->assertStringNotContainsString('][rating]', $vpaaPage);
        $this->actingAs($andrea)->post(route('vpaa.review.decide', $ipcr), ['action' => 'approve', 'items' => [$c->id => ['rating' => 1]]])->assertSessionHasNoErrors();
        $this->assertSame(5, $c->fresh()->rating);
        $this->actingAs($this->user('Mika'))->post(route('hr.review.decide', $ipcr), ['action' => 'approve'])->assertSessionHasNoErrors();
        $ipcr->refresh();
        $this->assertSame(IpcrStatus::Completed, $ipcr->status);

        // Everyone sees the same, connected values.
        $this->actingAs($sofia)->get(route('employee.ipcrs.show', $ipcr))->assertOk()
            ->assertSee('Set by: Department Head')->assertSee('Set by: Dean/Director')->assertSee('Set by: Self-rating');
        $this->actingAs($sofia)->get(route('employee.tracking', ['ipcr' => $ipcr->id]))->assertSee('Self-ratings submitted');
    }

    public function test_return_notifies_everyone_and_both_sides_see_what_changed(): void
    {
        $sofia = $this->user('Sofia');
        $daniel = $this->user('Daniel');
        $elena = $this->user('Elena');
        $ipcr = $this->startAndFill($sofia);
        [$a, $b, $c] = $ipcr->items()->get()->take(3)->values()->all();
        $messages = fn (User $u) => $u->fresh()->notifications->pluck('data.message')->implode(' | ');

        // Submitted with self-ratings of 5 and a first MOV folder.
        $this->actingAs($sofia)->put(route('employee.ipcrs.update', $ipcr), [
            'action' => 'save', 'mov_url' => 'https://drive.google.com/drive/folders/first',
            'items' => $ipcr->items()->get()->mapWithKeys(fn ($i) => [$i->id => ['rating' => 5]])->all(),
        ])->assertSessionHasNoErrors();
        $this->actingAs($sofia)->post(route('employee.ipcrs.submit', $ipcr))->assertRedirect();

        // Head lowers A and approves; Dean lowers B and returns.
        $rate = fn (array $changes) => $ipcr->items()->get()->mapWithKeys(fn ($i) => [$i->id => ['rating' => $changes[$i->id] ?? $i->rating ?? 4]])->all();
        $this->actingAs($daniel)->post(route('depthead.review.decide', $ipcr), ['action' => 'approve', 'items' => $rate([$a->id => 3])])->assertSessionHasNoErrors();
        $this->actingAs($elena)->post(route('dean.review.decide', $ipcr), ['action' => 'return', 'remarks' => 'List the syllabi you revised.', 'items' => $rate([$b->id => 4])])->assertSessionHasNoErrors();
        $this->assertSame(IpcrStatus::Returned, $ipcr->fresh()->status);

        // The employee and the Department Head who had approved it are notified.
        $this->assertStringContainsString('Your IPCR was returned by the Dean/Director', $messages($sofia));
        $this->assertStringContainsString('Sofia Mendoza\'s IPCR ('.$ipcr->period->name.') was returned to the employee by the Dean/Director', $messages($daniel));
        $this->actingAs($daniel)->get(route('depthead.ipcrs.show', $ipcr))->assertOk()->assertSee('Changes made by reviewers');

        // The employee sees the remarks and every change the reviewers made, and can edit again.
        $this->actingAs($sofia)->get(route('employee.ipcrs.edit', $ipcr))->assertOk()
            ->assertSee('List the syllabi you revised.')
            ->assertSee('Changes made by reviewers')
            ->assertSeeInOrder(['Rating', '5', '3', 'Department Head'])
            ->assertSeeInOrder(['Rating', '5', '4', 'Dean/Director']);

        // She corrects an accomplishment, changes the MOV folder, adds a target and resubmits.
        $this->actingAs($sofia)->put(route('employee.ipcrs.update', $ipcr), [
            'action' => 'add_target', 'mov_url' => 'https://drive.google.com/drive/folders/second',
            'items' => [$c->id => ['actual_accomplishment' => 'Revised the syllabi of CPE 101 and CPE 102']],
            'new_target' => ['key' => (string) Str::uuid(), 'section' => 'support', 'indicator' => 'Coaches the robotics team', 'target' => 'One competition'],
        ])->assertSessionHasNoErrors();
        $ipcr->items()->whereNotNull('employee_target_key')->update(['actual_accomplishment' => 'Coached for the regional meet']);
        $this->actingAs($sofia)->post(route('employee.ipcrs.submit', $ipcr))->assertRedirect();
        $this->assertSame(IpcrStatus::Submitted, $ipcr->fresh()->status);

        // The Department Head is told it is a resubmission and sees what the employee changed.
        $this->assertStringContainsString('A corrected IPCR is waiting for your review: Sofia Mendoza', $messages($daniel));
        $this->actingAs($daniel)->get(route('depthead.review', $ipcr))->assertOk()
            ->assertSee('Changes by the employee since the previous submission')
            ->assertSeeInOrder(['Accomplishment', 'Done: '.$c->id, 'Revised the syllabi of CPE 101 and CPE 102'])
            ->assertSee('Target added')->assertSee('One competition')
            ->assertSeeInOrder(['MOV link', 'https://drive.google.com/drive/folders/first', 'https://drive.google.com/drive/folders/second']);

        // ... and so does the Dean once it reaches her again.
        $this->actingAs($daniel)->post(route('depthead.review.decide', $ipcr), ['action' => 'approve', 'items' => $rate([])])->assertSessionHasNoErrors();
        $this->assertStringContainsString('A corrected IPCR is waiting for your review', $messages($elena));
        $this->actingAs($elena)->get(route('dean.review', $ipcr))->assertOk()
            ->assertSee('Changes by the employee since the previous submission')->assertSee('Revised the syllabi of CPE 101 and CPE 102');
    }

    // ------------------------------------------------------------------ 9. CSV

    public function test_csv_export_neutralises_formulas_and_keeps_readable_values(): void
    {
        $this->assertSame("'=HYPERLINK(\"http://x\")", Csv::cell('=HYPERLINK("http://x")'));
        $this->assertSame("'+63 912", Csv::cell('+63 912'));
        $this->assertSame("'@SUM(A1)", Csv::cell('@SUM(A1)'));
        $this->assertSame("'-cmd", Csv::cell('-cmd'));
        $this->assertSame('4.50', Csv::cell('4.50'));
        $this->assertSame('-1.5', Csv::cell('-1.5'));
        $this->assertSame('Sofia Mendoza', Csv::cell('Sofia Mendoza'));
        $this->assertSame('', Csv::cell(null));

        $this->user('Sofia')->update(['name' => '=HYPERLINK("http://evil.example","click")', 'employee_id' => '@2026-0001']);
        $csv = $this->actingAs($this->user('Mika'))->get(route('hr.reports.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK(\"\"http://evil.example\"\",\"\"click\"\")", $csv);
        $this->assertStringContainsString("'@2026-0001", $csv);
        $this->assertStringContainsString('Diana Torres', $csv);
        $this->assertStringNotContainsString(",=HYPERLINK", $csv);
        $this->assertStringNotContainsString('"=HYPERLINK', $csv);

        $analytics = $this->actingAs($this->user('Daniel'))->get(route('depthead.analytics.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $analytics);
    }
}
