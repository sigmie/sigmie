<?php

declare(strict_types=1);

namespace Sigmie\Analytics\Widgets;

use DateTimeInterface;
use InvalidArgumentException;
use Sigmie\Analytics\Enums\Metric;
use Sigmie\Query\Aggs;
use Sigmie\Shared\Collection;

use function Sigmie\Functions\object_map;

class MultiBreakdown extends Widget
{
    /**
     * Names the caller passed. The aggregation fields may be `.keyword` subfields.
     *
     * @var list<string>
     */
    protected array $keyNames;

    /**
     * @param  list<string>  $groupBy
     * @param  list<string>|null  $keyNames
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
        ?array $keyNames = null,
    ) {
        parent::__construct($name, $dateField, $from, $to, $dateFormat);

        $this->keyNames = $keyNames ?? $groupBy;
    }

    public function toRaw(): array
    {
        if (! $this->scopes->share(...$this->groupBy)) {
            throw new InvalidArgumentException(sprintf('Multi breakdown fields [%s] are not in the same documents. One multi_terms aggregation reads the fields of one document or of one nested item.', implode(', ', $this->keyNames)));
        }

        return $this->scoped($this->name, $this->from, $this->to, function (Aggs $aggs): void {
            $measured = $this->measured($this->metric, $this->field);
            $path = $this->scopes->path($this->group(), $measured);

            $terms = $this->scopes->enter($aggs, $this->dateField, $this->group())->multiTerms('groups', $this->groupBy)
                ->size($this->limit)
                ->aggregate(function (Aggs $sub) use ($measured): void {
                    $metric = $this->scopes->enter($sub, $this->group(), $measured);
                    $this->metric->apply($metric, 'metric', $this->field, $this->countedField());
                    $this->metric->presence($metric, $this->field, $this->direction);
                });
            $this->metric->rank($terms, $path.'metric', $this->direction, $path.'metric_present');
        })->toRaw();
    }

    public function extract(array $aggregations): array
    {
        $groups = new Collection($this->scopes->read($aggregations[$this->name] ?? [], $this->dateField, $this->group())['groups']['buckets'] ?? []);

        return [
            'type' => 'multi_breakdown',
            'metric' => $this->metric->value,
            'field' => $this->measured($this->metric, $this->field),
            'group_by' => $this->groupBy,
            'rows' => $groups->map(fn (array $bucket): array => $this->row($bucket))->toArray(),
        ];
    }

    /**
     * @return array{key: array<string, mixed>, key_values: list<mixed>, label: string, value: int|float|null, count: int}
     */
    protected function row(array $bucket): array
    {
        $values = (array) ($bucket['key'] ?? []);

        return [
            'key' => object_map(array_combine($this->keyNames, $values) ?: []),
            'key_values' => array_values($values),
            'label' => implode(' / ', array_map(self::bucketLabel(...), $values)),
            'value' => $this->metric->extract($this->scopes->read($bucket, $this->group(), $this->measured($this->metric, $this->field))['metric'] ?? []),
            'count' => $bucket['doc_count'] ?? 0,
        ];
    }

    /**
     * A field of the group. Every field of the group is in its scope.
     */
    private function group(): string
    {
        return $this->groupBy[0] ?? '';
    }
}
