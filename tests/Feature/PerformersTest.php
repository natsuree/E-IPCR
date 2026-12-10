<?php

namespace Tests\Feature;

use App\Models\Ipcr;
use App\Models\RatingPeriod;
use App\Models\User;
use App\Services\AnalyticsScope;
use App\Services\IpcrAnalytics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Most / less performing employees (provisional ranking) on the Performance tab. */
class PerformersTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function user(string $first): User
    {
        return User::where('name', 'like', $first.' %')->firstOrFail();
    }

    private function busiestPastPeriod(): RatingPeriod
    {
        return RatingPeriod::where('status', 'closed')->withCount(['ipcrs as done' => fn ($q) => $q->where('status', 'completed')])
            ->orderByDesc('done')->firstOrFail();
    }

    public function test_lists_are_ordered_disjoint_and_include_ties(): void
    {
        $hr = $this->user('Mika');
        $period = $this->busiestPastPeriod();
        $analytics = new IpcrAnalytics(AnalyticsScope::forUser($hr), $period);
        $limit = 3;
        $result = $analytics->performers($limit);

        $completed = Ipcr::where('rating_period_id', $period->id)->where('status', 'completed')->pluck('final_rating')->map(fn ($r) => round((float) $r, 2));
        $this->assertSame($completed->count(), $result['ranked']);
        $most = $result['most'];
        $less = $result['less'];

        // Highest first / lowest first.
        $this->assertSame($completed->max(), $most->first()->final_rating);
        $this->assertSame($completed->min(), $less->first()->final_rating);
        $this->assertSame($most->pluck('final_rating')->sortDesc()->values()->all(), $most->pluck('final_rating')->all());
        $this->assertSame($less->pluck('final_rating')->sort()->values()->all(), $less->pluck('final_rating')->all());

        // Nobody in both lists; everyone in "most" rates at least as high as everyone in "less".
        $this->assertEmpty(array_intersect($most->pluck('ipcr_id')->all(), $less->pluck('ipcr_id')->all()));
        if ($less->isNotEmpty()) {
            $this->assertGreaterThanOrEqual($less->max('final_rating'), $most->min('final_rating'));
        }

        // Ties at the cut-off are all included, and equal ratings share a rank.
        $cut = $most->last()->final_rating;
        $this->assertSame($completed->filter(fn ($r) => $r >= $cut)->count(), $most->count());
        $this->assertGreaterThanOrEqual(min($limit, $completed->count()), $most->count());
        foreach ($most->groupBy(fn ($r) => number_format($r->final_rating, 2)) as $same) {
            $this->assertCount(1, $same->pluck('rank')->unique());
        }
    }

    public function test_only_hr_approved_ratings_are_ranked_and_scope_applies(): void
    {
        $period = $this->busiestPastPeriod();
        $hr = $this->user('Mika');
        $before = (new IpcrAnalytics(AnalyticsScope::forUser($hr), $period))->performers();

        // An IPCR with no recorded HR final approval drops out of the ranking.
        $ipcr = Ipcr::where('rating_period_id', $period->id)->where('status', 'completed')->firstOrFail();
        DB::table('ipcr_reviews')->where('ipcr_id', $ipcr->id)->where('action', 'completed')->delete();
        $after = (new IpcrAnalytics(AnalyticsScope::forUser($hr), $period))->performers();
        $this->assertSame($before['ranked'] - 1, $after['ranked']);
        $this->assertNotContains($ipcr->id, $after['most']->pluck('ipcr_id')->merge($after['less']->pluck('ipcr_id'))->all());

        // A Department Head only sees their own department.
        $daniel = $this->user('Daniel');
        $mine = (new IpcrAnalytics(AnalyticsScope::forUser($daniel), $period))->performers();
        $ids = $mine['most']->pluck('ipcr_id')->merge($mine['less']->pluck('ipcr_id'));
        $this->assertTrue(Ipcr::whereKey($ids)->with('user')->get()->every(fn ($i) => $i->snapshot_department_id === $daniel->department_id || $i->user->department_id === $daniel->department_id));
    }

    public function test_performance_tab_on_both_pages(): void
    {
        $period = $this->busiestPastPeriod();

        $this->actingAs($this->user('Mika'))->get(route('hr.reports', ['period' => $period->id, 'view' => 'performance']))->assertOk()
            ->assertSee('Most performing')->assertSee('Less performing')->assertSee('Provisional ranking')
            ->assertSee(route('hr.ipcrs.show', Ipcr::where('rating_period_id', $period->id)->where('status', 'completed')->orderByDesc('final_rating')->value('id')), false);

        $this->actingAs($this->user('Elena'))->get(route('dean.analytics', ['period' => $period->id, 'view' => 'performance']))->assertOk()
            ->assertSee('Most performing')->assertSee('Less performing')->assertSee('aria-label="Analytics sections"', false);

        // A period with nothing completed shows an empty state, not an error.
        $this->actingAs($this->user('Mika'))->get(route('hr.reports', ['view' => 'performance', 'status' => 'draft']))->assertOk()
            ->assertSee('No completed IPCRs with an HR final rating yet');
    }
}
