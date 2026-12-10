<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Analytics and HR reports show one section at a time, picked with tabs under the filters. */
class AnalyticsTabsTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function user(string $first): User
    {
        return User::where('name', 'like', $first.' %')->firstOrFail();
    }

    public function test_tabs_sit_under_the_filters_and_keep_the_filters(): void
    {
        $daniel = $this->user('Daniel');
        $html = $this->actingAs($daniel)->get(route('depthead.analytics', ['status' => 'submitted']))->assertOk()->getContent();

        // Order: Filters card, then the tab bar, then the open section.
        $filters = strpos($html, 'Filters</h2>');
        $tabs = strpos($html, 'aria-label="Analytics sections"');
        $section = strpos($html, 'Submission progress');
        $this->assertTrue($filters !== false && $tabs !== false && $section !== false && $filters < $tabs && $tabs < $section);

        foreach (['Overview', 'Ratings', 'Trends', 'My review step', 'Employees', 'Not submitted'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        // Each tab link keeps the current filters; the open tab is marked.
        $this->assertStringContainsString(e(route('depthead.analytics', ['status' => 'submitted', 'view' => 'employees'])), $html);
        $this->assertMatchesRegularExpression('/class="nav-link active"\s+aria-current="page"/', $html);
        // Applying filters stays on the open tab.
        $this->assertStringContainsString('<input type="hidden" name="view" value="overview">', $html);
        // Teaching-only: the one-choice "Employee type" filter is not shown.
        $this->assertStringNotContainsString('id="type"', $html);

        // Only the open section's data is computed.
        $overview = $this->actingAs($daniel)->get(route('depthead.analytics'));
        $this->assertArrayNotHasKey('table', $overview->original->getData());
        $this->assertArrayNotHasKey('trends', $overview->original->getData());
        $employees = $this->actingAs($daniel)->get(route('depthead.analytics', ['view' => 'employees']));
        $this->assertNotNull($employees->viewData('table'));
        $employees->assertSee('Diana Torres')->assertDontSee('Submission progress');

        // An unknown tab falls back to the overview; a malformed one is refused.
        $this->actingAs($daniel)->get(route('depthead.analytics', ['view' => 'nope']))->assertOk()->assertSee('Submission progress');
        $this->actingAs($daniel)->get(route('depthead.analytics', ['view' => '<script>']))->assertSessionHasErrors('view');
    }

    public function test_hr_reports_are_split_into_tabs(): void
    {
        $mika = $this->user('Mika');
        $views = [
            'overview' => 'Status distribution',
            'units' => 'Progress by college and office',
            'ratings' => 'Final rating distribution',
            'trends' => 'Average final rating by rating period',
            'employees' => 'Diana Torres',
            'not-submitted' => 'Has not submitted (',
        ];
        foreach ($views as $view => $text) {
            $html = $this->actingAs($mika)->get(route('hr.reports', ['view' => $view]))->assertOk()->assertSee($text)->getContent();
            foreach (array_diff($views, [$text]) as $other) {
                if ($other !== 'Diana Torres') {
                    $this->assertStringNotContainsString($other, $html, "'{$other}' belongs to another tab than {$view}");
                }
            }
        }
        // CSV export and the print preview ignore the tab and still use the filters.
        $this->actingAs($mika)->get(route('hr.reports.export', ['view' => 'trends']))->assertOk();
        $this->actingAs($mika)->get(route('hr.reports', ['view' => 'trends', 'preview' => 1]))->assertOk()->assertSee('Employee progress');
    }

    public function test_hr_department_filter_lists_only_the_chosen_college(): void
    {
        $college = \App\Models\College::has('departments')->firstOrFail();
        $other = \App\Models\Department::where('college_id', '!=', $college->id)->firstOrFail();
        $own = $college->departments()->firstOrFail();

        $html = $this->actingAs($this->user('Mika'))->get(route('hr.reports', ['college' => $college->id]))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<option value="'.$own->id.'" data-college="'.$college->id.'"\s*>/', $html);
        $this->assertMatchesRegularExpression('/<option value="'.$other->id.'" data-college="'.$other->college_id.'"\s*hidden disabled\s*>/', $html);

        // The page heading shows "&" once escaped, not "&amp;amp;".
        $this->assertStringContainsString('<h1 class="page-title">Reports &amp; Analytics</h1>', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);

        // With no college chosen, every department is listed.
        $all = $this->actingAs($this->user('Mika'))->get(route('hr.reports'))->assertOk()->getContent();
        $this->assertStringNotContainsString('hidden disabled', $all);
    }
}
