<?php

declare(strict_types=1);

namespace Sigmie\Analytics\Widgets;

use DateTimeInterface;
use Sigmie\Analytics\Enums\Metric;
use Sigmie\Query\Aggs;

/**
 * A single scalar number for the period — the "big number" on a dashboard
 * (gross volume, total errors, distinct users…).
 */
class Kpi extends Widget
{
    public function __construct(
        string $name,
        string $dateField,
        DateTimeInterface $from,
        DateTimeInterface $to,
        string $dateFormat,
        protected Metric $metric,
        protected string $field,
    ) {
        parent::__construct($name, $dateField, $from, $to, $dateFormat);
    }

    public function toRaw(): array
    {
        return $this->scoped(
            $this->name,
            $this->from,
            $this->to,
            fn (Aggs $aggs) => $this->metric->apply($this->scopes->enter($aggs, $this->dateField, $this->measured($this->metric, $this->field)), 'metric', $this->field, $this->countedField()),
        )->toRaw();
    }

    public function extract(array $aggregations): array
    {
        $bucket = $aggregations[$this->name] ?? [];
        $measured = $this->measured($this->metric, $this->field);

        return [
            'type' => 'kpi',
            'metric' => $this->metric->value,
            'field' => $measured,
            'value' => $this->metric->extract($this->scopes->read($bucket, $this->dateField, $measured)['metric'] ?? []),
            'count' => $bucket['doc_count'] ?? 0,
        ];
    }
}
