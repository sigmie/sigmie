<?php

declare(strict_types=1);

namespace Sigmie\Analytics;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use Sigmie\Analytics\Enums\Metric;
use Sigmie\Analytics\Enums\Period;
use Sigmie\Analytics\Widgets\Breakdown;
use Sigmie\Analytics\Widgets\Cumulative;
use Sigmie\Analytics\Widgets\Distribution;
use Sigmie\Analytics\Widgets\Funnel;
use Sigmie\Analytics\Widgets\Geo;
use Sigmie\Analytics\Widgets\GroupedMetrics;
use Sigmie\Analytics\Widgets\GroupedTrend;
use Sigmie\Analytics\Widgets\Heatmap;
use Sigmie\Analytics\Widgets\HistogramMetric;
use Sigmie\Analytics\Widgets\Kpi;
use Sigmie\Analytics\Widgets\KpiDelta;
use Sigmie\Analytics\Widgets\MultiBreakdown;
use Sigmie\Analytics\Widgets\Percentiles;
use Sigmie\Analytics\Widgets\Retention;
use Sigmie\Analytics\Widgets\StatSummary;
use Sigmie\Analytics\Widgets\Table;
use Sigmie\Analytics\Widgets\Trend;
use Sigmie\Analytics\Widgets\UnionBreakdown;
use Sigmie\Analytics\Widgets\Widget;
use Sigmie\Mappings\NewProperties;
use Sigmie\Mappings\Properties;
use Sigmie\Mappings\Types\Date;
use Sigmie\Mappings\Types\Nested;
use Sigmie\Mappings\Types\Text;
use Sigmie\Mappings\Types\Type;
use Sigmie\Parse\FilterParser;
use Sigmie\Parse\SortParser;
use Sigmie\Query\Aggregations\Enums\CalendarInterval;
use Sigmie\Query\Aggs;
use Sigmie\Query\Contracts\QueryClause;
use Sigmie\Query\NewQuery;
use Sigmie\Query\Queries\Compound\Boolean;
use Sigmie\Query\Queries\Query;
use Sigmie\Query\Search;
use Sigmie\Search\Contracts\MultiSearchable;

use function Sigmie\Functions\keyed;
use function Sigmie\Functions\trim_text;

/**
 * Dashboard analytics for an index. Compose one or more widgets — KPIs, trends, breakdowns,
 * distributions — over a time window and an optional filter, then {@see get()} them all in a
 * single Elasticsearch request.
 *
 *   $index->analytics('created_at')
 *       ->from($start)->to($end)
 *       ->filters("status:'paid'")
 *       ->trend('revenue', Metric::Sum, 'amount', CalendarInterval::Day)
 *       ->breakdown('top_products', 'product_id', Metric::Sum, 'amount', limit: 5)
 *       ->get();
 *
 * "Per day → per month" is the same call with a different {@see CalendarInterval}.
 *
 * Implements {@see MultiSearchable}, so a whole dashboard can be added to a {@see newMultiSearch()}
 * (via newAnalytics()) and batched into one _msearch alongside other queries.
 */
class Analytics implements MultiSearchable
{
    /**
     * @var array<string, Widget>
     */
    protected array $widgets = [];

    protected string $filters = '';

    /**
     * @var list<QueryClause>
     */
    protected array $filterQueries = [];

    /**
     * Additional independent filter strings (e.g. server-controlled baseFilters) that must also
     * narrow nested items in {@see scopes()} without being concatenated with user {@see $filters}.
     *
     * @var list<string>
     */
    protected array $scopeFilters = [];

    /**
     * The filter string of each widget, by widget name.
     *
     * @var array<string, string>
     */
    protected array $widgetFilters = [];

    protected DateTimeImmutable $from;

    protected DateTimeImmutable $to;

    protected string $dateFormat = DateTimeInterface::ATOM;

    protected ?string $timeZone = null;

    protected ?Period $period = null;

    protected ?Search $compiledSearch = null;

    protected ?Properties $resolvedProperties = null;

    /**
     * @var list<callable(Search): void>
     */
    protected array $searchCallbacks = [];

    public function __construct(
        protected NewQuery $query,
        protected NewProperties $properties,
        protected string $dateField,
        ?DateTimeInterface $from = null,
        ?DateTimeInterface $to = null,
    ) {
        $this->to = $to instanceof DateTimeInterface ? WindowBound::copy($to) : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->from = $from instanceof DateTimeInterface ? WindowBound::copy($from) : $this->to->sub(new DateInterval('P30D'));
    }

    public function from(DateTimeInterface $from): static
    {
        $this->from = WindowBound::copy($from);
        $this->period = null;
        $this->compiledSearch = null;

        return $this;
    }

    public function to(DateTimeInterface $to): static
    {
        $this->to = WindowBound::copy($to);
        $this->period = null;
        $this->compiledSearch = null;

        return $this;
    }

    public function format(string $dateFormat): static
    {
        $this->dateFormat = $dateFormat;
        $this->compiledSearch = null;

        return $this;
    }

    /**
     * The index mapping, so the filter DSL is typed and keyword-like fields resolve to their
     * `.keyword` aggregatable path. Set automatically by SigmieIndex::analytics(); pass it
     * explicitly when entering through Sigmie::analytics().
     */
    public function properties(NewProperties $properties): static
    {
        $this->properties = $properties;
        $this->resolvedProperties = null;
        $this->compiledSearch = null;

        return $this;
    }

    public function filters(string $filters): static
    {
        $this->filters = $filters;
        $this->compiledSearch = null;

        return $this;
    }

    /**
     * AND a hard query clause into every widget's filter context, alongside the string filters().
     * Mirrors NewSearch::filterQuery() for callers composing a query object instead of the DSL.
     * When the clause came from a filter DSL string (such as server-controlled baseFilters), pass
     * $filterString so nested widgets also narrow their nested items to that scope.
     */
    public function filterQuery(QueryClause $query, ?string $filterString = null): static
    {
        $this->filterQueries[] = $query;

        if ($filterString !== null && $filterString !== '') {
            $this->scopeFilters[] = $filterString;
        }

        $this->compiledSearch = null;

        return $this;
    }

    /**
     * Customize the underlying Elasticsearch search used for this dashboard. This lets callers fetch
     * document hits and aggregations from the same request by overriding the default size(0), adding a
     * post_filter for rows, sorting, collapsing, tracking totals, or attaching raw search options.
     */
    public function search(callable $callback): static
    {
        $this->searchCallbacks[] = $callback;
        $this->compiledSearch = null;

        return $this;
    }

    public function hitsQuery(string $hitFilters): Query
    {
        [$from, $to] = $this->resolveWindow(null);
        $window = Widget::windowQuery($this->dateField, $from, $to, $this->dateFormat, $this->timelineUsesMilliseconds());

        if ($hitFilters === '') {
            return $window;
        }

        $hits = new Boolean;
        $hits->filter()->query($window);
        $hits->filter()->query((new FilterParser($this->properties))->parse($hitFilters));

        return $hits;
    }

    /**
     * Set the timezone as an offset in minutes east of UTC (Tokyo = 540, New York = -300, India = 330).
     * From a browser, pass `-new Date().getTimezoneOffset()`. Aligns calendar buckets and named
     * ranges to local time. For DST-correctness across a transition, prefer {@see timezone()}.
     */
    public function timezoneOffset(int $minutes): static
    {
        $sign = $minutes < 0 ? '-' : '+';
        $abs = abs($minutes);

        return $this->timezone(sprintf('%s%02d:%02d', $sign, intdiv($abs, 60), $abs % 60));
    }

    /**
     * Set the timezone as an Elasticsearch time zone — an IANA name ('Asia/Tokyo', DST-correct)
     * or a fixed offset ('+09:00').
     */
    public function timezone(string $timeZone): static
    {
        $this->timeZone = $timeZone;
        $this->compiledSearch = null;

        return $this->period instanceof Period ? $this->range($this->period) : $this;
    }

    /**
     * Set the window to a named relative period ("this month", "last 7 days"), resolved in the
     * configured timezone. A calendar period also makes a kpiDelta compare against the previous
     * instance of that period (this month vs last month).
     */
    public function range(Period $period): static
    {
        [$this->from, $this->to] = $period->resolve(new DateTimeImmutable('now', new DateTimeZone($this->timeZone ?? 'UTC')));
        $this->period = $period;
        $this->compiledSearch = null;

        return $this;
    }

    /**
     * Add a KPI widget. An optional per-widget $filter — a filter-DSL string ("status:'paid'") or a
     * query object — restricts this KPI to its own slice of the window, so a single query can hold a
     * whole funnel ("total", "engaged", "completed") of KPIs each counting a different slice. An
     * optional $window — a named {@see Period} or a [from, to] pair — scopes this widget to its own
     * time window instead of the analytics-wide one (an all-time headline next to a recent trend).
     */
    public function kpi(string $as, Metric $metric, string $field = '', Query|string|null $filter = null, Period|array|null $window = null): static
    {
        [$from, $to] = $this->resolveWindow($window);

        return $this->addMeasured(new Kpi($as, $this->dateField, $from, $to, $this->dateFormat, $metric, $this->metricField($metric, $field)), $metric, $field, $filter);
    }

    public function kpiDelta(string $as, Metric $metric, string $field = '', Query|string|null $filter = null, Period|array|null $window = null): static
    {
        [$from, $to] = $this->resolveWindow($window);
        [$previousFrom, $previousTo] = $this->previousWindow($from, $to, $window === null);

        return $this->addMeasured(new KpiDelta($as, $this->dateField, $from, $to, $this->dateFormat, $metric, $this->metricField($metric, $field), $previousFrom, $previousTo), $metric, $field, $filter);
    }

    public function trend(string $as, Metric $metric, string $field = '', CalendarInterval|string $interval = CalendarInterval::Day, Query|string|null $filter = null, Period|array|null $window = null, int $minDocCount = 0): static
    {
        [$from, $to] = $this->resolveWindow($window);

        return $this->addMeasured(new Trend($as, $this->dateField, $from, $to, $this->dateFormat, $metric, $this->metricField($metric, $field), $interval, $this->bucketTimeZone($this->dateField), $minDocCount), $metric, $field, $filter);
    }

    public function cumulative(string $as, Metric $metric, string $field = '', CalendarInterval|string $interval = CalendarInterval::Day, Query|string|null $filter = null, Period|array|null $window = null): static
    {
        [$from, $to] = $this->resolveWindow($window);

        return $this->addMeasured(new Cumulative($as, $this->dateField, $from, $to, $this->dateFormat, $metric, $this->metricField($metric, $field), $interval, $this->bucketTimeZone($this->dateField)), $metric, $field, $filter);
    }

    public function groupedTrend(string $as, Metric $metric, string $field, string $groupBy, CalendarInterval|string $interval = CalendarInterval::Day, int $limit = 5, Query|string|null $filter = null, Period|array|null $window = null): static
    {
        [$from, $to] = $this->resolveWindow($window);

        return $this->addMeasured(new GroupedTrend($as, $this->dateField, $from, $to, $this->dateFormat, $metric, $this->metricField($metric, $field), $this->aggregatableField($groupBy), $interval, $limit, $this->bucketTimeZone($this->dateField)), $metric, $field, $filter);
    }

    public function breakdown(string $as, string $groupBy, Metric $metric, string $field = '', int $limit = 10, string $direction = 'desc', Query|string|null $filter = null, Period|array|null $window = null, array $bucketAliases = []): static
    {
        [$from, $to] = $this->resolveWindow($window);

        $resolvedGroup = $this->aggregatableField($groupBy);

        return $this->addMeasured(new Breakdown($as, $this->dateField, $from, $to, $this->dateFormat, $resolvedGroup, $metric, $this->metricField($metric, $field), $limit, $direction, $bucketAliases, $this->resolvedProperties?->get($groupBy)), $metric, $field, $filter);
    }

    /**
     * Add a top-N ranked list over a composite key, such as product + channel by revenue.
     *
     * @param  list<string>  $groupBy
     */
    public function multiBreakdown(string $as, array $groupBy, Metric $metric, string $field = '', int $limit = 10, string $direction = 'desc', Query|string|null $filter = null, Period|array|null $window = null): static
    {
        [$from, $to] = $this->resolveWindow($window);

        $resolvedGroupBy = array_values(array_map(
            fn (string $field): string => $this->aggregatableField($field),
            $groupBy,
        ));

        return $this->addMeasured(new MultiBreakdown($as, $this->dateField, $from, $to, $this->dateFormat, $resolvedGroupBy, $metric, $this->metricField($metric, $field), $limit, $direction, $groupBy), $metric, $field, $filter);
    }

    /**
     * Add a top-N ranked list that unions the same labels across several grouping fields.
     *
     * @param  list<string>  $groupBy
     */
    public function unionBreakdown(string $as, array $groupBy, Metric $metric, string $field = '', int $limit = 10, string $direction = 'desc', Query|string|null $filter = null, Period|array|null $window = null): static
    {
        [$from, $to] = $this->resolveWindow($window);

        $resolvedGroupBy = array_values(array_map(
            fn (string $field): string => $this->aggregatableField($field),
            $groupBy,
        ));

        return $this->addMeasured(new UnionBreakdown($as, $this->dateField, $from, $to, $this->dateFormat, $resolvedGroupBy, $metric, $this->metricField($metric, $field), $limit, $direction), $metric, $field, $filter);
    }

    public function distribution(string $as, string $field, int $interval, Query|string|null $filter = null, Period|array|null $window = null): static
    {
        [$from, $to] = $this->resolveWindow($window);

        return $this->addFiltered(new Distribution($as, $this->dateField, $from, $to, $this->dateFormat, $this->aggregatableField($field), $interval), $filter);
    }

    public function histogramMetric(string $as, string $bucketField, int $interval, Metric $metric, string $field = '', Query|string|null $filter = null, Period|array|null $window = null): static
    {
        [$from, $to] = $this->resolveWindow($window);

        return $this->addMeasured(new HistogramMetric($as, $this->dateField, $from, $to, $this->dateFormat, $this->aggregatableField($bucketField), $interval, $metric, $this->metricField($metric, $field)), $metric, $field, $filter);
    }

    /**
     * @param  list<array{key: string, label?: string, metric: Metric, field?: string}>  $metrics
     */
    public function groupedMetrics(string $as, string $groupBy, array $metrics, string $sortMetric = 'count', int $limit = 10, string $direction = 'desc', ?int $minCount = null, Query|string|null $filter = null, Period|array|null $window = null, array $bucketAliases = [], bool $aliasesOnly = false): static
    {
        [$from, $to] = $this->resolveWindow($window);
        $resolvedMetrics = array_values(array_filter(array_map(
            fn (array $metric): ?array => $this->metricSpec($metric),
            $metrics,
        )));
        $resolvedMetrics = $resolvedMetrics !== [] ? $resolvedMetrics : [[
            'key' => 'count',
            'label' => 'Count',
            'metric' => Metric::Count,
            'field' => '',
        ]];
        $sortMetric = $this->groupedMetricsSortMetric($resolvedMetrics, $sortMetric);

        $resolvedGroup = $this->aggregatableField($groupBy);

        return $this->addFiltered(new GroupedMetrics($as, $this->dateField, $from, $to, $this->dateFormat, $resolvedGroup, $resolvedMetrics, $sortMetric, $limit, $direction, $minCount, $bucketAliases, $aliasesOnly, $this->resolvedProperties?->get($groupBy)), $filter);
    }

    /**
     * @param  list<array{key: string, label: string, metric: Metric, field: string}>  $metrics
     */
    protected function groupedMetricsSortMetric(array $metrics, string $sortMetric): string
    {
        $metricKeys = array_column($metrics, 'key');

        if (in_array($sortMetric, $metricKeys, true)) {
            return $sortMetric;
        }

        if ($sortMetric === 'count') {
            $countMetric = array_values(array_filter(
                $metrics,
                fn (array $metric): bool => $metric['metric'] === Metric::Count,
            ))[0] ?? null;

            if (is_array($countMetric)) {
                return $countMetric['key'];
            }
        }

        return (string) ($metricKeys[0] ?? 'count');
    }

    /**
     * @param  list<int|float>  $percents
     */
    public function percentiles(string $as, string $field, array $percents = [50, 75, 95, 99], Query|string|null $filter = null, Period|array|null $window = null): static
    {
        [$from, $to] = $this->resolveWindow($window);

        return $this->addFiltered(new Percentiles($as, $this->dateField, $from, $to, $this->dateFormat, $this->aggregatableField($field), $percents), $filter);
    }

    /**
     * Add a table of the actual matching documents — the rows behind a number, not a metric. $fields
     * limits the returned source (empty returns the full document); $sort is a "field:dir" string
     * ("amount:desc", defaults to descending) sorting the rows before $limit is applied. $except drops
     * source fields from every row, even when $fields includes their parent.
     */
    public function table(string $as, array $fields = [], int $limit = 10, ?string $sort = null, Query|string|null $filter = null, Period|array|null $window = null, array $except = []): static
    {
        [$from, $to] = $this->resolveWindow($window);

        $this->resolvedProperties ??= $this->properties->get();

        return $this->addFiltered(new Table($as, $this->dateField, $from, $to, $this->dateFormat, $fields, $limit, $this->sortClause($sort), $this->resolvedProperties, $except), $filter);
    }

    /**
     * Add the five-number summary (count, min, max, avg, sum) of a numeric field.
     */
    public function stats(string $as, string $field, Query|string|null $filter = null, Period|array|null $window = null): static
    {
        [$from, $to] = $this->resolveWindow($window);

        return $this->addFiltered(new StatSummary($as, $this->dateField, $from, $to, $this->dateFormat, $this->aggregatableField($field)), $filter);
    }

    /**
     * Add an ordered step funnel. $steps is an ordered map of label => slice, where each slice is a
     * filter-DSL string ("event:'signup'") or a query object; the result reports each step's count
     * and its conversion against both the first and the previous step.
     *
     * @param  array<string, Query|string>  $steps
     */
    public function funnel(string $as, array $steps, Query|string|null $filter = null, Period|array|null $window = null): static
    {
        [$from, $to] = $this->resolveWindow($window);

        $resolved = [];

        foreach ($steps as $label => $step) {
            $resolved[] = ['label' => (string) $label, 'query' => $this->resolveQuery($step)];
        }

        return $this->addFiltered(new Funnel($as, $this->dateField, $from, $to, $this->dateFormat, $resolved), $filter);
    }

    /**
     * Add a two-dimensional matrix — $rowField by $colField, each cell carrying $metric of $field.
     * Defaults to a count of documents per cell.
     */
    public function heatmap(string $as, string $rowField, string $colField, Metric $metric = Metric::Count, string $field = '', int $rowLimit = 10, int $colLimit = 10, Query|string|null $filter = null, Period|array|null $window = null): static
    {
        [$from, $to] = $this->resolveWindow($window);

        return $this->addMeasured(new Heatmap($as, $this->dateField, $from, $to, $this->dateFormat, $this->aggregatableField($rowField), $this->aggregatableField($colField), $metric, $this->metricField($metric, $field), $rowLimit, $colLimit), $metric, $field, $filter);
    }

    /**
     * Add a cohort retention grid — entities (identified by $idField) grouped by the period of their
     * $cohortField date, counted distinct across each later $dateField period.
     */
    public function retention(string $as, string $cohortField, string $idField, CalendarInterval|string $interval = CalendarInterval::Day, Query|string|null $filter = null, Period|array|null $window = null): static
    {
        [$from, $to] = $this->resolveWindow($window);

        return $this->addFiltered(new Retention($as, $this->dateField, $from, $to, $this->dateFormat, $this->aggregatableField($cohortField), $this->aggregatableField($idField), $interval, $this->bucketTimeZone($cohortField), $this->bucketTimeZone($this->dateField)), $filter);
    }

    /**
     * Add a map heatmap — $metric bucketed into geohash cells of a geo_point $field. Higher
     * $precision means smaller, more granular cells. Defaults to a count of documents per cell.
     */
    public function geo(string $as, string $field, int $precision = 5, ?int $size = null, Metric $metric = Metric::Count, string $metricField = '', Query|string|null $filter = null, Period|array|null $window = null): static
    {
        [$from, $to] = $this->resolveWindow($window);

        return $this->addMeasured(new Geo($as, $this->dateField, $from, $to, $this->dateFormat, $this->aggregatableField($field), $precision, $size, $metric, $this->metricField($metric, $metricField)), $metric, $metricField, $filter);
    }

    /**
     * Turn a "field:dir" string into an Elasticsearch sort clause, resolving the field to its
     * sortable path. The direction is optional and defaults to descending.
     */
    protected function sortClause(?string $sort): ?array
    {
        if ($sort === null) {
            return null;
        }

        $sort = trim_text($sort);

        if ($sort === '') {
            return null;
        }

        $normalized = preg_replace_callback('/\[[^\[\]]*\]/u', fn (array $m): string => preg_replace('/\s+/u', '', $m[0]), $sort) ?? $sort;

        if (preg_match('/\s/u', $normalized) === 1) {
            throw new InvalidArgumentException('Table sort must contain exactly one field.');
        }

        [$field, $direction] = array_pad(explode(':', $sort, 2), 2, 'desc');

        if (! in_array($field, ['_score', '_doc'], true) && ! str_contains($field, '[')) {
            if ($field === '') {
                throw new InvalidArgumentException(sprintf('Invalid table sort [%s].', $sort));
            }

            if (! in_array($direction, ['asc', 'desc'], true)) {
                throw new InvalidArgumentException(sprintf('Unsupported table sort direction [%s].', $direction));
            }

            $this->resolvedProperties ??= $this->properties->get();

            if (! $this->resolvedProperties->get($field) instanceof Type) {
                return [keyed($field, ['order' => $direction])];
            }

            $sort = $field.':'.$direction;
        }

        return (new SortParser($this->properties))->parse($sort);
    }

    /**
     * Resolve a per-step slice to a query: a query object as-is, or a filter-DSL string parsed with
     * the same {@see FilterParser} as the analytics-wide filters().
     */
    protected function resolveQuery(Query|string $query): Query
    {
        return $query instanceof Query ? $query : (new FilterParser($this->properties))->parse($query);
    }

    /**
     * Register a widget, first attaching an optional per-widget filter — a filter-DSL string
     * ("status:'paid'") or a query object — that scopes this widget to its own slice of the window.
     * A string is parsed with the same {@see FilterParser} as the analytics-wide filters().
     */
    protected function addFiltered(Widget $widget, Query|string|null $filter): static
    {
        if ($filter !== null) {
            $resolved = $filter instanceof Query ? $filter : (new FilterParser($this->properties))->parse($filter);

            $widget->filter($resolved);
        }

        $this->widgetFilters[$widget->name()] = is_string($filter) ? $filter : '';

        return $this->add($widget);
    }

    /**
     * Run every registered widget in one request and return a map of widget name => normalised result.
     */
    public function get(): array
    {
        return $this->mapWidgets($this->run());
    }

    /**
     * Run the analytics search and return both normalized widgets and the Elasticsearch hits block.
     * Use {@see Search()} to configure hit pagination, sorting, collapse, post_filter, and total hits.
     *
     * @return array{widgets: array<string, mixed>, hits: array<string, mixed>, took: int|null, timed_out: bool}
     */
    public function getWithHits(): array
    {
        $response = $this->compile()->response()->json() ?? [];

        return $this->formatResponseWithHits($response);
    }

    /**
     * Turn a raw search response into the map of widget name => normalised result. Public so a
     * multi-search caller that batched {@see toSearch()} into one _msearch can format that response
     * slot directly, instead of going through {@see get()} (which runs its own request).
     */
    public function formatResponse(array $response): array
    {
        return $this->mapWidgets($response['aggregations'] ?? []);
    }

    /**
     * Format a raw search response when the analytics request also fetches document hits.
     *
     * @return array{widgets: array<string, mixed>, hits: array<string, mixed>, took: int|null, timed_out: bool}
     */
    public function formatResponseWithHits(array $response): array
    {
        $hits = $response['hits'] ?? [];
        $this->resolvedProperties ??= $this->properties->get();

        foreach ($hits['hits'] ?? [] as $key => $hit) {
            if (isset($hit['_source'])) {
                $hits['hits'][$key]['_source'] = $this->resolvedProperties->sourceObject($hit['_source']);
            }
        }

        return [
            'widgets' => $this->formatResponse($response),
            'hits' => $hits,
            'took' => $response['took'] ?? null,
            'timed_out' => $response['timed_out'] ?? false,
        ];
    }

    /**
     * The whole dashboard as a single MultiSearchable query — size(0), the analytics-wide filter, and
     * every widget's aggregations. Add it to a newMultiSearch() to batch the dashboard into one
     * _msearch round-trip alongside other searches (e.g. a paginated rows query that can't fold into
     * aggregations), then feed the matching response slot back through {@see formatResponse()}.
     *
     *   $multi = $sigmie->newMultiSearch();
     *   $multi->addQuery($analytics->toSearch(), 'metrics');
     *   $multi->newSearch($index, 'rows')->queryString('…')->size(20);
     *   [$metrics, $rows] = $multi->get();
     *   $dashboard = $analytics->formatResponse($metrics);
     */
    public function toSearch(): NewQuery
    {
        $this->compile();

        return $this->query;
    }

    /**
     * {@see MultiSearchable}: the _msearch header + body for this dashboard, so newMultiSearch() can
     * batch it. The response slot comes back through {@see formatResponses()} as the widget map.
     */
    public function toMultiSearch(): array
    {
        return $this->toSearch()->toMultiSearch();
    }

    public function multisearchResCount(): int
    {
        return 1;
    }

    public function formatResponses(...$responses): array
    {
        return $this->formatResponse($responses[0] ?? []);
    }

    protected function run(): array
    {
        return $this->compile()->response()->json('aggregations') ?? [];
    }

    protected function mapWidgets(array $aggregations): array
    {
        $result = [];

        foreach ($this->widgets as $name => $widget) {
            $result[$name] = $widget->extract($aggregations);
        }

        return $result;
    }

    /**
     * Configure the underlying search once and memoise it, so the single-request {@see run()} and the
     * multi-search {@see toSearch()} paths share one body and the widget aggregations are added once.
     */
    protected function compile(): Search
    {
        if ($this->compiledSearch instanceof Search) {
            return $this->compiledSearch;
        }

        $query = clone $this->query;
        $search = $query
            ->properties($this->properties)
            ->bool(function (Boolean $boolean): void {
                $filter = $boolean->filter();

                $this->filters !== '' ? $filter->parse($this->filters) : $filter->matchAll();

                foreach ($this->filterQueries as $query) {
                    $filter->query($query);
                }
            })
            ->size(0)
            ->aggregate(function (Aggs $aggs): void {
                $millisecondBounds = $this->timelineUsesMilliseconds();
                foreach ($this->widgets as $name => $widget) {
                    $widget->scopes($this->scopes($this->widgetFilters[$name]));
                    $aggs->add($millisecondBounds ? $widget->withMillisecondBounds() : $widget);
                }
            });

        foreach ($this->searchCallbacks as $callback) {
            $callback($search);
        }

        $this->query = $query;

        return $this->compiledSearch = $search;
    }

    /**
     * Resolve an optional per-widget window override to a [from, to] pair, falling back to the
     * analytics-wide window. A {@see Period} is resolved in the configured timezone (so the query stays
     * cacheable); a [from, to] array is copied into immutable dates.
     *
     * @param  Period|array{0: DateTimeInterface, 1: DateTimeInterface}|null  $window
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
     */
    protected function resolveWindow(Period|array|null $window): array
    {
        if ($this->nestedFieldOf($this->dateField) instanceof Type) {
            throw new InvalidArgumentException(sprintf('Analytics timeline [%s] is inside nested documents. The timeline must be a date field of the document.', $this->dateField));
        }

        [$from, $to] = match (true) {
            $window === null => [$this->from, $this->to],
            $window instanceof Period => $window->resolve(new DateTimeImmutable('now', new DateTimeZone($this->timeZone ?? 'UTC'))),
            default => [WindowBound::copy($window[0]), WindowBound::copy($window[1])],
        };

        return [$this->onTimeline($from), $this->onTimeline($to)];
    }

    /**
     * A day on a date-only timeline is UTC midnight. The bound moves by its offset, so a day
     * falls in the window when its local midnight does.
     */
    private function onTimeline(DateTimeImmutable $time): DateTimeImmutable
    {
        if (! $this->holdsCalendarDays($this->dateField)) {
            return $time;
        }

        $offset = (new DateTimeZone($this->timeZone ?? 'UTC'))->getOffset($time);
        $local = $time->setTimezone(new DateTimeZone('UTC'))->modify(sprintf('%+d seconds', $offset));

        return WindowBound::withRemainder($local, WindowBound::remainder($time));
    }

    /**
     * A calendar day buckets in UTC, where the engine stores it.
     */
    private function bucketTimeZone(string $field): ?string
    {
        return $this->holdsCalendarDays($field) ? null : $this->timeZone;
    }

    private function holdsCalendarDays(string $field): bool
    {
        $this->resolvedProperties ??= $this->properties->get();
        $type = $this->resolvedProperties->get($field);

        return $type instanceof Date && $type->holdsCalendarDays();
    }

    /**
     * The window to compare a kpiDelta against: the previous instance of a named calendar period
     * (this month → last month) when the widget uses the analytics-wide range, or the immediately
     * preceding equal-duration window otherwise (including any per-widget window override).
     *
     * DateTime::modify() keeps the wall clock across a DST gap. A calendar step therefore
     * returns to local midnight, and an equal-length step subtracts the elapsed time in UTC.
     * modify() of the raw duration drops an hour when the zone springs forward.
     *
     * @return array{0: DateTimeInterface, 1: DateTimeInterface} [previousFrom, previousTo]
     */
    protected function previousWindow(DateTimeInterface $from, DateTimeInterface $to, bool $usePeriod): array
    {
        $previousTo = WindowBound::copy($from);

        $modifier = $usePeriod ? $this->period?->previousModifier() : null;

        if ($modifier !== null) {
            return [Period::startOfDay($previousTo->modify($modifier)), $previousTo];
        }

        $seconds = $to->getTimestamp() - $from->getTimestamp();
        $microseconds = (int) $to->format('u') - (int) $from->format('u');
        $remainder = 2 * WindowBound::remainder($from) - WindowBound::remainder($to);
        $carry = (int) floor($remainder / 1000);
        $previousFrom = $previousTo->setTimezone(new DateTimeZone('UTC'))
            ->modify(sprintf('%+d seconds %+d microseconds', -$seconds, $carry - $microseconds))
            ->setTimezone($previousTo->getTimezone());

        return [WindowBound::withRemainder($previousFrom, $remainder - $carry * 1000), $previousTo];
    }

    /**
     * Where the fields of a widget live, and the items of each nested field that its filter
     * strings admit. A positive clause on the fields of a nested field narrows its items, as it
     * does for facets. A query object cannot be split, so it selects documents only.
     */
    private function scopes(string $widgetFilter): Scopes
    {
        $this->resolvedProperties ??= $this->properties->get();

        $nested = array_values(array_filter(
            $this->resolvedProperties->fieldsOfType(Nested::class)->keys(),
            fn (string $path): bool => $this->resolvedProperties->get($path)?->nestedPath() === null,
        ));
        $filters = array_filter([...$this->scopeFilters, $this->filters, $widgetFilter], fn (string $filter): bool => $filter !== '');
        $parser = new FilterParser($this->resolvedProperties);

        $items = [];
        foreach ($filters === [] ? [] : $nested as $path) {
            $items[$path] = new Boolean;

            foreach ($filters as $filter) {
                $items[$path]->filter()->query($parser->nestedFacetFilters(null, $filter, $path)[$path]);
            }
        }

        return new Scopes($nested, $items);
    }

    protected function add(Widget $widget): static
    {
        $this->widgets[$widget->name()] = $widget;
        $this->compiledSearch = null;

        return $this;
    }

    /**
     * A count reads the values of a field. Without a field, or for a text field without doc
     * values, it counts documents instead ({@see countedText()}).
     */
    protected function metricField(Metric $metric, string $field): string
    {
        // Resolved first, so a field too deep in nested documents is rejected even when the count only tests that it exists.
        $aggregatable = $this->aggregatableField($field);

        return $this->countedText($metric, $field) === null ? $aggregatable : '';
    }

    /**
     * The text field a count measures by the documents that contain it.
     */
    private function countedText(Metric $metric, string $field): ?string
    {
        if ($metric !== Metric::Count || $field === '') {
            return null;
        }

        $this->resolvedProperties ??= $this->properties->get();

        return $this->resolvedProperties->get($field) instanceof Text ? $field : null;
    }

    private function addMeasured(Widget $widget, Metric $metric, string $field, Query|string|null $filter): static
    {
        $text = $this->countedText($metric, $field);

        return $this->addFiltered($text === null ? $widget : $widget->countingDocumentsWith($text), $filter);
    }

    private function timelineUsesMilliseconds(): bool
    {
        $this->resolvedProperties ??= $this->properties->get();

        return $this->resolvedProperties->get($this->dateField)?->type() === 'date';
    }

    /**
     * @param  array{key: string, label?: string, metric: Metric, field?: string}  $metric
     * @return array{key: string, label: string, metric: Metric, field: string, counted?: string}|null
     */
    protected function metricSpec(array $metric): ?array
    {
        $key = trim((string) ($metric['key'] ?? ''));

        if ($key === '') {
            return null;
        }

        $metricType = $metric['metric'];
        $field = (string) ($metric['field'] ?? '');

        if (! $metricType instanceof Metric) {
            return null;
        }

        $label = trim_text((string) ($metric['label'] ?? $key));
        $counted = $this->countedText($metricType, $field);

        return [
            'key' => $key,
            'label' => $label === '' ? $key : $label,
            'metric' => $metricType,
            'field' => $this->metricField($metricType, $field),
            ...($counted === null ? [] : ['counted' => $counted]),
        ];
    }

    /**
     * Resolve a field to the name Elasticsearch can aggregate/sort on: keyword-like text fields
     * (e.g. a category) aggregate on their `.keyword` sub-field, everything else on itself.
     */
    protected function aggregatableField(string $field): string
    {
        if ($field === '') {
            return $field;
        }

        $this->resolvedProperties ??= $this->properties->get();

        if ($this->nestedFieldOf($field)?->nestedPath() !== null) {
            throw new InvalidArgumentException(sprintf('Analytics field [%s] is in nested documents inside other nested documents. Widgets read one nested level.', $field));
        }

        $type = $this->resolvedProperties->get($field);

        if ($type instanceof Text) {
            return $type->keywordName() ?? $field;
        }

        return $field;
    }

    /**
     * The innermost nested field that holds $field. The path decides, not the mapped type: a
     * sub-field such as `.keyword`, and a field that the mapping does not list, are still in the
     * items of the nested field that their path starts with.
     */
    private function nestedFieldOf(string $field): ?Type
    {
        $this->resolvedProperties ??= $this->properties->get();

        $paths = array_filter(
            $this->resolvedProperties->fieldsOfType(Nested::class)->keys(),
            fn (string $path): bool => str_starts_with($field, $path.'.'),
        );

        // Each path is a prefix of the next, so the greatest is the innermost.
        return $paths === [] ? null : $this->resolvedProperties->get(max($paths));
    }
}
