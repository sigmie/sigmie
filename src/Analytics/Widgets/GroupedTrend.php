<?php

declare(strict_types=1);

namespace Sigmie\Analytics\Widgets;

use DateTimeInterface;
use InvalidArgumentException;
use Sigmie\Analytics\Enums\Metric;
use Sigmie\Query\Aggregations\Enums\CalendarInterval;
use Sigmie\Query\Aggs;
use Sigmie\Shared\Collection;

/**
 * A trend split into one series per value of a dimension — the stacked/grouped chart
 * ("errors by level over time", "revenue by product over time").
 */
class GroupedTrend extends Widget
{
    public function __construct(
        string $name,
        string $dateField,
        DateTimeInterface $from,
        DateTimeInterface $to,
        string $dateFormat,
        protected Metric $metric,
        protected string $field,
        protected string $groupBy,
        protected CalendarInterval|string $interval,
        protected int $limit,
        protected ?string $timeZone = null,
    ) {
        parent::__construct($name, $dateField, $from, $to, $dateFormat);
    }

    public function toRaw(): array
    {
        $measured = $this->measured($this->metric, $this->field);

        if ($this->scopes->rejoins($this->groupBy, $this->dateField, $measured)) {
            throw new InvalidArgumentException(sprintf('Grouped trend field [%s] is in the nested items of its group [%s]. The timeline between them leaves those items, and Elasticsearch cannot return to them.', $measured, $this->groupBy));
        }

        return $this->scoped($this->name, $this->from, $this->to, function (Aggs $aggs) use ($measured): void {
            $this->scopes->enter($aggs, $this->dateField, $this->groupBy)->terms('groups', $this->groupBy)
                ->size($this->limit)
                ->aggregate(function (Aggs $sub) use ($measured): void {
                    $this->windowHistogram($this->scopes->enter($sub, $this->groupBy, $this->dateField), 'series', $this->interval, $this->timeZone)
                        ->aggregate(fn (Aggs $m) => $this->metric->apply($this->scopes->enter($m, $this->dateField, $measured), 'metric', $this->field, $this->countedField()));
                });
        })->toRaw();
    }

    public function extract(array $aggregations): array
    {
        $groups = new Collection($this->scopes->read($aggregations[$this->name] ?? [], $this->dateField, $this->groupBy)['groups']['buckets'] ?? []);
        $measured = $this->measured($this->metric, $this->field);

        return [
            'type' => 'grouped_trend',
            'metric' => $this->metric->value,
            'field' => $measured,
            'group_by' => $this->groupBy,
            'interval' => $this->interval instanceof CalendarInterval ? $this->interval->name : $this->interval,
            'groups' => $groups->map(fn (array $group): array => [
                'group' => self::termsKey($group),
                'series' => array_map(fn (array $bucket): array => [
                    'label' => $bucket['key_as_string'],
                    'value' => $this->metric->extract($this->scopes->read($bucket, $this->dateField, $measured)['metric'] ?? []),
                ], $this->scopes->read($group, $this->groupBy, $this->dateField)['series']['buckets'] ?? []),
            ])->toArray(),
        ];
    }
}
