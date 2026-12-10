<?php

namespace App\Http\Controllers\Review;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\AnalyticsFilterRequest;
use App\Models\Department;
use App\Models\RatingPeriod;
use App\Services\AnalyticsScope;
use App\Services\Audit;
use App\Services\IpcrAnalytics;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Analytics for the Department Head (own department) and the Dean/Director
 * (own college or office, optionally one department in it).
 */
class AnalyticsController extends Controller
{
    public function show(AnalyticsFilterRequest $request): View
    {
        $user = $request->user();
        $analytics = $this->analytics($request);
        $filters = $request->filters();
        if ($request->boolean('preview')) {
            return view('review.report-preview', [
                'route' => $user->routePrefix().'.analytics', 'analytics' => $analytics,
                'filters' => $filters, 'summary' => $analytics->summary(),
                'rows' => $analytics->employeeTable(sort: $filters['sort'] ?? 'name', direction: $filters['dir'] ?? 'asc')->cursor(),
            ]);
        }

        $summary = $analytics->summary();
        $isDean = $user->role === Role::Dean;
        $showDepartments = $isDean && ! $analytics->scope->isDepartment();

        // One section at a time, chosen with the tabs under the filters (?view=…).
        $tabs = [
            'overview' => ['Overview', 'speedometer2', null],
            'ratings' => ['Ratings', 'star-half', null],
            'performance' => ['Performance', 'trophy', null],
            'trends' => ['Trends', 'graph-up', null],
            'review' => ['My review step', 'inbox', null],
        ] + ($showDepartments ? ['departments' => ['Departments', 'diagram-3', null]] : []) + [
            'employees' => ['Employees', 'people', $summary['employees']],
            'not-submitted' => ['Not submitted', 'hourglass-split', $summary['not_submitted']],
        ];
        $view = array_key_exists($filters['view'] ?? '', $tabs) ? $filters['view'] : 'overview';

        // Only the open tab's figures are computed.
        $data = match ($view) {
            'overview' => ['daysToDeadline' => $analytics->daysToDeadline()],
            'ratings' => ['ratings' => $analytics->ratingDistribution(), 'sections' => $analytics->sectionAverages(), 'lowest' => $analytics->lowestIndicators()],
            'performance' => ['performers' => $analytics->performers()],
            'trends' => ['trends' => $analytics->trends()],
            'review' => ['performance' => $analytics->reviewPerformance($user->role)],
            'departments' => ['byDepartment' => $analytics->groupedProgress('department')],
            'employees' => ['table' => $analytics->employeeTable($filters['status'] ?? null, $filters['q'] ?? null, $filters['sort'] ?? 'name', $filters['dir'] ?? 'asc')
                ->paginate(20, pageName: 'page')->withQueryString()],
            'not-submitted' => ['notSubmitted' => $analytics->notSubmitted()->paginate(20, pageName: 'missing_page')->withQueryString()],
        };

        return view('review.analytics', [
            'analytics' => $analytics,
            'period' => $analytics->period,
            'summary' => $summary,
            'filters' => $filters,
            'periods' => RatingPeriod::orderByDesc('starts_on')->get(),
            'departments' => $isDean ? Department::where('college_id', $user->college_id)->orderBy('name')->get() : collect(),
            'isDean' => $isDean,
            'tabs' => $tabs,
            'view' => $view,
            ...$data,
        ]);
    }

    public function export(AnalyticsFilterRequest $request): StreamedResponse
    {
        $analytics = $this->analytics($request);
        $filters = $request->filters();
        $rows = $analytics->employeeTable($filters['status'] ?? null, $filters['q'] ?? null, $filters['sort'] ?? 'name', $filters['dir'] ?? 'asc');

        Audit::log('ipcr.exported', "{$request->user()->name} exported the analytics employee list for {$analytics->scope->label}, "
            .($analytics->period?->name ?? 'no period').' ('.(clone $rows)->count().' employees).', changes: ['filters' => $filters]);

        return $analytics->csv($rows, 'eipcr-analytics-'.Str::slug($analytics->scope->label).'-'.Str::slug($analytics->period?->name ?? 'none').'.csv');
    }

    private function analytics(AnalyticsFilterRequest $request): IpcrAnalytics
    {
        $scope = AnalyticsScope::forUser($request->user(), $request->intOrNull('college'), $request->intOrNull('department'));
        $period = $request->filled('period') ? RatingPeriod::findOrFail($request->integer('period')) : RatingPeriod::current();

        return new IpcrAnalytics($scope, $period, $request->validated('type'), $request->validated('status'), $request->validated('q'));
    }
}
