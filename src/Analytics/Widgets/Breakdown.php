<?php

declare(strict_types=1);

namespace Sigmie\Analytics\Widgets;

use DateTimeInterface;
use Sigmie\Analytics\Enums\Metric;
use Sigmie\Mappings\Types\Type;
use Sigmie\Query\Aggs;
use Sigmie\Query\Queries\Term\Terms;
use Sigmie\Shared\Collection;

use function Sigmie\Functions\object_map;

/**
 * A top-N ranked list — a dimension ranked by a metric ("top products by revenue",
 * "top issues by event count").
 */
class Breakdown extends Widget
{
    /** @var array<string, array{label: string, values: list<string|bool>}> */
    protected array $aliases;

    public function __construct(
        string $name,
        string $dateField,
        DateTimeInterface $from,
        DateTimeInterface $to,
        string $dateFormat,
        protected string $groupBy,
        protected Metric $metric,
        protected string $field,
        protected int $limit,
        protected string $direction,
        protected array $bucketAliases = [],
        protected ?Type $groupType = null,
    ) {
        parent::__construct($name, $dateField, $from, $to, $dateFormat);
        $this->aliases = $this->normalizeBucketAliases($this->bucketAliases, $groupType);
    }

    public function toRaw(): array
    {
        return $this->scoped($this->name, $this->from, $this->to, function (Aggs $aggs): void {
            $groups = $this->scopes->enter($aggs, $this->dateField, $this->groupBy);
            $path = $this->scopes->path($this->groupBy, $this->measured($this->metric, $this->field));

            $terms = $groups->terms('groups', $this->groupBy)
                ->size($this->limit)
                ->aggregate(fn (Aggs $sub) => $this->metric->presence($this->addMetric($sub), $this->field, $this->direction));
            $this->metric->rank($terms, $path.'metric', $this->direction, $path.'metric_present');

            $terms->exclude($this->excludedAliasValues($this->aliases, $this->groupType));

            foreach ($this->aliases as $key => $alias) {
                $groups->filter($key, new Terms($this->groupBy, $alias['values']))
                    ->aggregate(fn (Aggs $sub): Aggs => $this->addMetric($sub));
            }
        })->toRaw();
    }

    public function extract(array $aggregations): array
    {
        $groups = $this->scopes->read($aggregations[$this->name] ?? [], $this->dateField, $this->groupBy);

        $rows = [
            ...(new Collection($groups['groups']['buckets'] ?? []))->map(fn (array $bucket): array => [
                'key' => self::termsKey($bucket),
                ...$this->measure($bucket),
            ])->toArray(),
            ...$this->aliasRows($groups),
        ];

        usort($rows, fn (array $a, array $b): int => self::compareRankedRows($a, $b, $this->direction));

        return [
            'type' => 'breakdown',
            'metric' => $this->metric->value,
            'field' => $this->measured($this->metric, $this->field),
            'group_by' => $this->groupBy,
            'rows' => array_slice($rows, 0, $this->limit),
            ...($this->bucketAliases !== [] ? ['bucket_aliases' => object_map($this->bucketAliases)] : []),
        ];
    }

    /**
     * Add the metric in the scope of the field it reads, and return the aggregations it is in.
     */
    protected function addMetric(Aggs $aggs): Aggs
    {
        $aggs = $this->scopes->enter($aggs, $this->groupBy, $this->measured($this->metric, $this->field));
        $this->metric->apply($aggs, 'metric', $this->field, $this->countedField());

        if ($this->metric !== Metric::Count) {
            $aggs->valueCount('metric_population', $this->field);
        }

        return $aggs;
    }

    /**
     * @return array{value: int|float|null, count: int, population: array{document_count: int, value_count: int, field: string}}
     */
    protected function measure(array $bucket): array
    {
        $measured = $this->measured($this->metric, $this->field);
        $metric = $this->scopes->read($bucket, $this->groupBy, $measured);

        return [
            'value' => $this->metric->extract($metric['metric'] ?? []),
            'count' => $bucket['doc_count'] ?? 0,
            'population' => $this->metric->population($metric, $measured),
        ];
    }

    /**
     * @return list<array{key: string, value: int|float|null, count: int, source_keys: list<string|bool>}>
     */
    protected function aliasRows(array $groups): array
    {
        return (new Collection($this->aliases))
            ->map(fn (array $alias, string $key): array => [
                'key' => $alias['label'],
                ...$this->measure($groups[$key] ?? []),
                'source_keys' => $alias['values'],
            ])
            ->filter(fn (array $row): bool => $row['count'] > 0)
            ->values();
    }
}
