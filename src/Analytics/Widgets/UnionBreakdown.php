<?php

declare(strict_types=1);

namespace Sigmie\Analytics\Widgets;

use DateTimeInterface;
use InvalidArgumentException;
use Sigmie\Analytics\Enums\Metric;
use Sigmie\Query\Aggs;
use Sigmie\Shared\Collection;

class UnionBreakdown extends Widget
{
    /**
     * @param  list<string>  $groupBy
     */
    public function __construct(
        string $name,
        string $dateField,
        DateTimeInterface $from,
        DateTimeInterface $to,
        string $dateFormat,
        protected array $groupBy,
        protected Metric $metric,
        protected string $field,
        protected int $limit,
        protected string $direction,
    ) {
        parent::__construct($name, $dateField, $from, $to, $dateFormat);
    }

    public function toRaw(): array
    {
        if (! $this->scopes->share(...$this->groupBy)) {
            throw new InvalidArgumentException(sprintf('Union breakdown fields [%s] are not in the same documents. One terms aggregation reads the fields of one document or of one nested item.', implode(', ', $this->groupBy)));
        }

        return $this->scoped($this->name, $this->from, $this->to, function (Aggs $aggs): void {
            $path = $this->scopes->path($this->group(), $this->measured($this->metric, $this->field));

            $terms = $this->scopes->enter($aggs, $this->dateField, $this->group())->unionTerms('groups', $this->groupBy)
                ->size($this->limit)
                ->aggregate(fn (Aggs $sub) => $this->metric->presence($this->addMetric($sub), $this->field, $this->direction));
            $this->metric->rank($terms, $path.'metric', $this->direction, $path.'metric_present');
        })->toRaw();
    }

    public function extract(array $aggregations): array
    {
        $groups = new Collection($this->scopes->read($aggregations[$this->name] ?? [], $this->dateField, $this->group())['groups']['buckets'] ?? []);
        $measured = $this->measured($this->metric, $this->field);

        return [
            'type' => 'union_breakdown',
            'metric' => $this->metric->value,
            'field' => $measured,
            'group_by_fields' => $this->groupBy,
            'rows' => $groups->map(function (array $bucket) use ($measured): array {
                $metric = $this->scopes->read($bucket, $this->group(), $measured);

                return [
                    'key' => $bucket['key'],
                    'value' => $this->metric->extract($metric['metric'] ?? []),
                    'count' => $bucket['doc_count'] ?? 0,
                    'population' => $this->metric->population($metric, $measured),
                ];
            })->toArray(),
        ];
    }

    /**
     * Add the metric in the scope of the field it reads, and return the aggregations it is in.
     */
    protected function addMetric(Aggs $aggs): Aggs
    {
        $aggs = $this->scopes->enter($aggs, $this->group(), $this->measured($this->metric, $this->field));
        $this->metric->apply($aggs, 'metric', $this->field, $this->countedField());

        if ($this->metric !== Metric::Count) {
            $aggs->valueCount('metric_population', $this->field);
        }

        return $aggs;
    }

    /**
     * A field of the group. Every field of the group is in its scope.
     */
    private function group(): string
    {
        return $this->groupBy[0] ?? '';
    }
}
