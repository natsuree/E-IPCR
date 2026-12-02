<?php

namespace Tests\Feature;

use App\Enums\IpcrStatus;
use App\Enums\Role;
use App\Models\College;
use App\Models\Ipcr;
use App\Models\RatingPeriod;
use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** E-IPCR serves MMSU's teaching personnel, with MMSU's colleges and departments and the MMSU look. */
class TeachingOnlyTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function user(string $first): User
    {
        return User::where('name', 'like', $first.' %')->firstOrFail();
    }

    /** A non-teaching account and draft IPCR from before the system became teaching-only. */
    private function legacyNonTeaching(): array
    {
        $period = RatingPeriod::open();
        $template = ReferenceDataSeeder::template($period, 'nonteaching', 'published');
        $template->items()->create(['section' => 'core', 'indicator' => 'Routes documents', 'target' => 'Within one day', 'sort_order' => 1]);
        $ccis = College::where('code', 'CCIS')->firstOrFail();
        $user = User::create([
            'name' => 'Rosa Legacy', 'email' => 'rosa.legacy@mmsu.test', 'password' => 'password', 'role' => 'nonteaching',
            'employee_type' => 'nonteaching', 'college_id' => $ccis->id, 'department_id' => $ccis->departments()->first()->id,
        ]);
        $ipcr = Ipcr::create(['user_id' => $user->id, 'rating_period_id' => $period->id, 'ipcr_template_id' => $template->id, 'status' => IpcrStatus::Draft]);
        $ipcr->items()->create(['section' => 'core', 'indicator' => 'Routes documents', 'target' => 'Within one day', 'sort_order' => 1]);

        return [$user, $ipcr];
    }

    public function test_all_mmsu_colleges_and_departments_are_available(): void
    {
        foreach (ReferenceDataSeeder::UNITS as [$name, $code, $kind, $departments]) {
            $college = College::where('name', $name)->firstOrFail();
            $this->assertSame($code, $college->code);
            foreach ($departments as $department) {
                $this->assertTrue($college->departments()->where('name', $department)->exists(), "{$name}: {$department}");
            }
        }
        $this->assertSame(14, College::where('kind', 'college')->count(), '13 colleges and the Graduate School');
        $this->assertSame(['Computer Science', 'Information Technology'], College::where('code', 'CCIS')->first()->departments()->orderBy('name')->pluck('name')->all());
        $this->assertSame(20, College::where('code', 'COM')->first()->departments()->count());
        $this->assertFalse(College::where('name', 'Records Office')->exists());
        $this->assertTrue(College::where('code', 'HRMO')->exists(), 'HR accounts belong to HRMO.');

        // The seeder is safe to run again and never duplicates.
        $before = [College::count(), \App\Models\Department::count()];
        $this->seed(ReferenceDataSeeder::class);
        $this->assertSame($before, [College::count(), \App\Models\Department::count()]);

        $this->actingAs($this->user('Alex'))->get(route('admin.units.index'))->assertOk()
            ->assertSee('College of Agriculture, Food and Sustainable Development')->assertSee('Graduate School');
    }

    public function test_no_new_non_teaching_accounts_templates_or_ipcrs(): void
    {
        $alex = $this->user('Alex');
        $ccis = College::where('code', 'CCIS')->firstOrFail();

        $this->actingAs($alex)->get(route('admin.users.create'))->assertOk()->assertDontSee('Non-Teaching Employee');
        $this->actingAs($alex)->post(route('admin.users.store'), ['name' => 'New Staff', 'email' => 'new.staff@mmsu.test', 'role' => 'nonteaching', 'college_id' => $ccis->id, 'active' => '1'])
            ->assertSessionHasErrors(['role' => 'E-IPCR covers teaching personnel only. Choose Teaching Employee or a reviewer/administrator role.']);
        $this->assertFalse(User::where('email', 'new.staff@mmsu.test')->exists());

        $mika = $this->user('Mika');
        $period = RatingPeriod::open();
        $this->actingAs($mika)->post(route('hr.templates.store'), ['period' => $period->id, 'type' => 'nonteaching'])->assertSessionHasErrors('type');
        $this->actingAs($mika)->get(route('hr.templates'))->assertOk()->assertDontSee('value="nonteaching"', false);
        $this->actingAs($mika)->get(route('hr.reports'))->assertOk()->assertDontSee('value="nonteaching"', false);

        // The roster and reminders cover teaching personnel only.
        [$legacy] = $this->legacyNonTeaching();
        $this->assertFalse($period->candidates()->whereKey($legacy->id)->exists());
        $this->assertSame([Role::Teaching], Role::filingRoles());
    }

    public function test_earlier_non_teaching_records_stay_usable_but_no_new_ones(): void
    {
        [$legacy, $ipcr] = $this->legacyNonTeaching();
        $item = $ipcr->items()->first();

        // The account and its existing IPCR are kept: it can still open and finish it (no self-rating).
        $this->actingAs($legacy)->get(route('employee.ipcrs.edit', $ipcr))->assertOk()->assertDontSee('name="items['.$item->id.'][rating]"', false);
        $this->actingAs($legacy)->put(route('employee.ipcrs.update', $ipcr), ['action' => 'save', 'items' => [$item->id => ['rating' => 5]]])
            ->assertSessionHasErrors("items.{$item->id}.rating");
        $this->actingAs($legacy)->put(route('employee.ipcrs.update', $ipcr), ['action' => 'save', 'items' => [$item->id => ['actual_accomplishment' => 'Routed all documents']]])
            ->assertSessionHasNoErrors();
        $this->assertSame('Routed all documents', $item->fresh()->actual_accomplishment);

        // The Administrator can still edit the account without changing its role.
        $this->actingAs($this->user('Alex'))->put(route('admin.users.update', $legacy), [
            'name' => 'Rosa Legacy-Cruz', 'email' => $legacy->email, 'role' => 'nonteaching', 'college_id' => $legacy->college_id, 'department_id' => $legacy->department_id, 'active' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertSame(Role::NonTeaching, $legacy->fresh()->role);

        // A new period: no new non-teaching IPCR.
        $ipcr->delete();
        $this->actingAs($legacy->fresh())->post(route('employee.ipcrs.store'))
            ->assertSessionHasErrors(['ipcr' => 'E-IPCR covers MMSU teaching personnel only, so a new non-teaching IPCR cannot be created. Your earlier IPCRs are still available under My IPCRs.']);
    }

    public function test_pages_use_the_mmsu_seal_name_and_look(): void
    {
        $this->assertFileExists(public_path('images/mmsu-seal.png'));
        $this->get(route('login'))->assertOk()
            ->assertSee('Mariano Marcos State University')
            ->assertSee('images/mmsu-seal.png', false)
            ->assertSee('family=Figtree', false)
            ->assertSee('TEACHING PERSONNEL');
        $this->actingAs($this->user('Sofia'))->get(route('employee.dashboard'))->assertOk()
            ->assertSee('alt="Mariano Marcos State University seal"', false)
            ->assertSee('E-IPCR · TEACHING PERSONNEL');
    }
}
