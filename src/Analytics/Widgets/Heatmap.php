<?php

declare(strict_types=1);

namespace Sigmie\Analytics\Widgets;

use DateTimeInterface;
use InvalidArgumentException;
use Sigmie\Analytics\Enums\Metric;
use Sigmie\Query\Aggs;
use Sigmie\Shared\Collection;

/**
 * A two-dimensional matrix — one dimension by another, each cell carrying a metric
 * ("country × device by revenue", "status × priority by count"). Backed by nested `terms`
 * buckets with a metric sub-aggregation on each cell.
 */
class Heatmap extends Widget
{
    public function __construct(
        string $name,
        string $dateField,
        DateTimeInterface $from,
        DateTimeInterface $to,
        string $dateFormat,
        protected string $rowField,
        protected string $colField,
        protected Metric $metric,
        protected string $field,
        protected int $rowLimit,
        protected int $colLimit,
    ) {
        parent::__construct($name, $dateField, $from, $to, $dateFormat);
    }

    public function toRaw(): array
    {
        $measured = $this->measured($this->metric, $this->field);

        if ($this->scopes->rejoins($this->rowField, $this->colField, $measured)) {
            throw new InvalidArgumentException(sprintf('Heatmap field [%s] is in the nested items of its row [%s]. The column [%s] between them leaves those items, and Elasticsearch cannot return to them.', $measured, $this->rowField, $this->colField));
        }

        return $this->scoped($this->name, $this->from, $this->to, function (Aggs $aggs) use ($measured): void {
            $this->scopes->enter($aggs, $this->dateField, $this->rowField)->terms('rows', $this->rowField)
                ->size($this->rowLimit)
                ->aggregate(function (Aggs $sub) use ($measured): void {
                    $this->scopes->enter($sub, $this->rowField, $this->colField)->terms('cols', $this->colField)
                        ->size($this->colLimit)
                        ->aggregate(fn (Aggs $m) => $this->metric->apply($this->scopes->enter($m, $this->colField, $measured), 'metric', $this->field, $this->countedField()));
                });
        })->toRaw();
    }

    public function extract(array $aggregations): array
    {
        $rows = new Collection($this->scopes->read($aggregations[$this->name] ?? [], $this->dateField, $this->rowField)['rows']['buckets'] ?? []);
        $measured = $this->measured($this->metric, $this->field);

        return [
            'type' => 'heatmap',
            'metric' => $this->metric->value,
            'field' => $measured,
            'row_field' => $this->rowField,
            'col_field' => $this->colField,
            'rows' => $rows->map(fn (array $row): array => [
                'key' => self::termsKey($row),
                'count' => $row['doc_count'] ?? 0,
                'cells' => array_map(fn (array $cell): array => [
                    'key' => self::termsKey($cell),
                    'value' => $this->metric->extract($this->scopes->read($cell, $this->colField, $measured)['metric'] ?? []),
                    'count' => $cell['doc_count'] ?? 0,
                ], $this->scopes->read($row, $this->rowField, $this->colField)['cols']['buckets'] ?? []),
            ])->toArray(),
        ];
    }
}
