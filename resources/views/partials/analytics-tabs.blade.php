{{--
    Section tabs under the Filters card. Each tab is a link that keeps the current filters
    (?view=…), so a tab can be bookmarked or shared. Expects $tabs (key => [label, icon, badge|null]),
    $view (current key), $route and $filters.
--}}
@php($keep = array_diff_key($filters, array_flip(['page', 'missing_page', 'view'])))
<nav class="analytics-tabs no-print" aria-label="Analytics sections">
    <ul class="nav nav-pills flex-nowrap">
        @foreach ($tabs as $key => [$label, $icon, $badge])
            <li class="nav-item">
                <a href="{{ route($route, $keep + ['view' => $key]) }}"
                   @class(['nav-link', 'active' => $view === $key]) @if ($view === $key) aria-current="page" @endif>
                    <i class="bi bi-{{ $icon }}" aria-hidden="true"></i> {{ $label }}
                    @if ($badge !== null)<span class="badge rounded-pill tab-badge">{{ $badge }}</span>@endif
                </a>
            </li>
        @endforeach
    </ul>
</nav>
