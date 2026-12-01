<?php

declare(strict_types=1);

namespace Sigmie\Analytics\Widgets;

use DateTimeInterface;
use Sigmie\Analytics\Enums\Metric;
use Sigmie\Query\Aggs;
use Sigmie\Shared\Collection;

/**
 * A numeric histogram where each bucket carries a metric, such as average rating by calorie bucket.
 */
class HistogramMetric extends Widget
{
    public function __construct(
        string $name,
        string $dateField,
        DateTimeInterface $from,
        DateTimeInterface $to,
        string $dateFormat,
        protected string $bucketField,
        protected int $interval,
        protected Metric $metric,
        protected string $field,
    ) {
        parent::__construct($name, $dateField, $from, $to, $dateFormat);
    }

    public function toRaw(): array
    {
        return $this->scoped($this->name, $this->from, $this->to, function (Aggs $aggs): void {
            $this->scopes->enter($aggs, $this->dateField, $this->bucketField)->histogram('buckets', $this->bucketField, $this->interval, minDocCount: 1)
                ->aggregate(fn (Aggs $sub) => $this->metric->apply($this->scopes->enter($sub, $this->bucketField, $this->measured($this->metric, $this->field)), 'metric', $this->field, $this->countedField()));
        })->toRaw();
    }

    public function extract(array $aggregations): array
    {
        $measured = $this->measured($this->metric, $this->field);
        $buckets = (new Collection($this->scopes->read($aggregations[$this->name] ?? [], $this->dateField, $this->bucketField)['buckets']['buckets'] ?? []))
            ->map(fn (array $bucket): array => [
                'label' => $bucket['key'],
                'value' => $this->metric->extract($this->scopes->read($bucket, $this->bucketField, $measured)['metric'] ?? []),
                'count' => $bucket['doc_count'] ?? 0,
            ])
            ->filter(fn (array $bucket): bool => $bucket['count'] > 0)
            ->values();

        return [
            'type' => 'histogram_metric',
            'metric' => $this->metric->value,
            'field' => $measured,
            'bucket_field' => $this->bucketField,
            'interval' => $this->interval,
            'series' => array_map(fn (array $bucket): array => [
                'label' => $bucket['label'],
                'value' => $bucket['value'],
                'count' => $bucket['count'],
            ], $buckets),
            'rows' => array_map(fn (array $bucket): array => [
                'key' => $bucket['label'],
                'value' => $bucket['value'],
                'count' => $bucket['count'],
            ], $buckets),
        ];
    }
}
