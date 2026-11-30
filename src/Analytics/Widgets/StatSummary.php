<?php

declare(strict_types=1);

namespace Sigmie\Analytics\Widgets;

use DateTimeInterface;
use Sigmie\Query\Aggs;

/**
 * The five-number summary of a numeric field in one tile — count, min, max, avg and sum
 * ("order-size summary", "response-time summary"). Backed by the `stats` aggregation.
 */
class StatSummary extends Widget
{
    public function __construct(
        string $name,
        string $dateField,
        DateTimeInterface $from,
        DateTimeInterface $to,
        string $dateFormat,
        protected string $field,
    ) {
        parent::__construct($name, $dateField, $from, $to, $dateFormat);
    }

    public function toRaw(): array
    {
        return $this->scoped($this->name, $this->from, $this->to, function (Aggs $aggs): void {
            $this->scopes->enter($aggs, $this->dateField, $this->field)->stats('stats', $this->field);
        })->toRaw();
    }

    public function extract(array $aggregations): array
    {
        $stats = $this->scopes->read($aggregations[$this->name] ?? [], $this->dateField, $this->field)['stats'] ?? [];

        $summary = [
            'type' => 'stats',
            'field' => $this->field,
            'count' => $stats['count'] ?? 0,
        ];

        foreach (['min', 'max', 'avg', 'sum'] as $name) {
            $value = $stats[$name] ?? null;
            $summary[$name] = (is_int($value) || is_float($value)) && is_finite($value) ? $value : null;
        }

        return $summary;
    }
}
