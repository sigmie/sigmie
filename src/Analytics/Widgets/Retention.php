<?php

declare(strict_types=1);

namespace Sigmie\Analytics\Widgets;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use Sigmie\Analytics\Enums\Metric;
use Sigmie\Query\Aggregations\Enums\CalendarInterval;
use Sigmie\Query\Aggs;
use Sigmie\Shared\Collection;

/**
 * A cohort retention grid — entities grouped by the period of their cohort date (e.g. sign-up),
 * then counted, distinct, across each later activity period. Reads as the classic triangular
 * retention table: one row per cohort, one cell per period.
 *
 * Backed by a `date_histogram` on the cohort field, a nested `date_histogram` on the activity
 * field, and a `cardinality` of the entity id so each cell counts distinct entities, not events.
 */
class Retention extends Widget
{
    public function __construct(
        string $name,
        string $dateField,
        DateTimeInterface $from,
        DateTimeInterface $to,
        string $dateFormat,
        protected string $cohortField,
        protected string $idField,
        protected CalendarInterval|string $interval,
        protected ?string $cohortTimeZone = null,
        protected ?string $timeZone = null,
    ) {
        parent::__construct($name, $dateField, $from, $to, $dateFormat);
    }

    public function toRaw(): array
    {
        if ($this->scopes->rejoins($this->cohortField, $this->dateField, $this->idField)) {
            throw new InvalidArgumentException(sprintf('Retention id field [%s] is in the nested items of its cohort [%s]. The timeline between them leaves those items, and Elasticsearch cannot return to them.', $this->idField, $this->cohortField));
        }

        return $this->scoped($this->name, $this->from, $this->to, function (Aggs $aggs): void {
            $this->scopes->enter($aggs, $this->dateField, $this->cohortField)->dateHistogram('cohorts', $this->cohortField, $this->interval, minDocCount: 1, timeZone: $this->cohortTimeZone)
                ->aggregate(function (Aggs $sub): void {
                    Metric::Unique->apply($this->scopes->enter($sub, $this->cohortField, $this->idField), 'size', $this->idField);
                    $this->windowHistogram($this->scopes->enter($sub, $this->cohortField, $this->dateField), 'periods', $this->interval, $this->timeZone)
                        ->aggregate(function (Aggs $periods): void {
                            Metric::Unique->apply($this->scopes->enter($periods, $this->dateField, $this->idField), 'users', $this->idField);
                        });
                });
        })->toRaw();
    }

    public function extract(array $aggregations): array
    {
        $cohorts = new Collection($this->scopes->read($aggregations[$this->name] ?? [], $this->dateField, $this->cohortField)['cohorts']['buckets'] ?? []);

        return [
            'type' => 'retention',
            'cohort_field' => $this->cohortField,
            'interval' => $this->interval instanceof CalendarInterval ? $this->interval->name : $this->interval,
            'cohorts' => $cohorts->map(fn (array $cohort): array => [
                'cohort' => $cohort['key_as_string'],
                'size' => $this->scopes->read($cohort, $this->cohortField, $this->idField)['size']['value'] ?? 0,
                'periods' => (new Collection($this->scopes->read($cohort, $this->cohortField, $this->dateField)['periods']['buckets'] ?? []))
                    ->filter(fn (array $bucket): bool => $this->bucketAtOrAfterCohort($bucket, $cohort))
                    ->map(fn (array $bucket): array => [
                        'label' => $bucket['key_as_string'],
                        'value' => $this->scopes->read($bucket, $this->dateField, $this->idField)['users']['value'] ?? 0,
                    ])
                    ->values(),
            ])->toArray(),
        ];
    }

    private function bucketAtOrAfterCohort(array $bucket, array $cohort): bool
    {
        if ($this->cohortTimeZone === $this->timeZone) {
            return $bucket['key'] >= $cohort['key'];
        }

        return self::wallClockMillis($bucket['key'], $this->timeZone) >= self::wallClockMillis($cohort['key'], $this->cohortTimeZone);
    }

    private static function wallClockMillis(int|float $epochMillis, ?string $timeZone): int|float
    {
        if ($timeZone === null) {
            return $epochMillis;
        }

        $seconds = (int) floor($epochMillis / 1000);
        $offset = (new DateTimeZone($timeZone))->getOffset(new DateTimeImmutable('@'.$seconds));

        return $epochMillis + $offset * 1000;
    }
}
