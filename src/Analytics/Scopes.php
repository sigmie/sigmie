<?php

declare(strict_types=1);

namespace Sigmie\Analytics;

use Closure;
use Sigmie\Query\Aggregations\Bucket\Bucket;
use Sigmie\Query\Aggregations\Bucket\Filter;
use Sigmie\Query\Aggregations\Bucket\Nested;
use Sigmie\Query\Aggregations\Bucket\ReverseNested;
use Sigmie\Query\Aggs;
use Sigmie\Query\Queries\Query;
use WeakMap;

/**
 * Where the fields of a widget live: in the document, or in the items of a nested field. An
 * aggregation reads the fields of its own scope only, so a widget enters the scope of a field
 * before it aggregates that field:
 *
 *   from       to         wrappers
 *   document   document   none
 *   document   tickets    nested.tickets > items
 *   tickets    document   reverse_nested.root
 *   tickets    orders     reverse_nested.root > nested.orders > items
 *
 * `items` is the filter that the items of a nested field pass. It is there when a filter
 * string narrows them.
 */
final class Scopes
{
    // A dot keeps these two names apart from the names a widget gives its own aggregations.
    private const ROOT = 'reverse_nested.root';

    private const NESTED = 'nested.';

    // The only aggregation inside its nested wrapper.
    private const ITEMS = 'items';

    /** @var WeakMap<Aggs, array<string, Aggs>> */
    private WeakMap $entered;

    /**
     * @param  list<string>  $nested  The paths of the nested fields of the document.
     * @param  array<string, Query>  $items  The filter that the items of a nested path pass.
     */
    public function __construct(
        private readonly array $nested = [],
        private readonly array $items = [],
    ) {
        $this->entered = new WeakMap;
    }

    /**
     * The nested path that holds $field, or null for a field of the document.
     */
    public function of(string $field): ?string
    {
        foreach ($this->nested as $path) {
            if (str_starts_with($field, $path.'.')) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Whether one aggregation can read every field: they all live in one scope.
     */
    public function share(string ...$fields): bool
    {
        return count(array_unique(array_map(fn (string $field): string => (string) $this->of($field), $fields))) <= 1;
    }

    /**
     * Whether a chain of aggregations over $fields leaves the items of a nested field and enters
     * them again. Back inside, it reads every item of the documents, not the items it left.
     */
    public function rejoins(string ...$fields): bool
    {
        $left = [];
        $current = $this->of(array_shift($fields) ?? '');

        foreach ($fields as $field) {
            $scope = $this->of($field);

            if ($scope === $current) {
                continue;
            }

            if ($scope !== null && in_array($scope, $left, true)) {
                return true;
            }

            $left[] = $current;
            $current = $scope;
        }

        return false;
    }

    /**
     * The aggregations that read $to, inside aggregations that read $from. Hops from the same
     * $aggs share their common wrappers: Elasticsearch keeps one aggregation per name, so a
     * second wrapper of that name would replace the first.
     */
    public function enter(Aggs $aggs, string $from, string $to): Aggs
    {
        foreach ($this->wrappers($from, $to) as $name => $wrapper) {
            $entered = $this->entered[$aggs] ?? [];
            $entered[$name] ??= $this->inside($aggs, $wrapper());
            $this->entered[$aggs] = $entered;
            $aggs = $entered[$name];
        }

        return $aggs;
    }

    /**
     * The bucket path from a bucket that reads $from to its aggregations that read $to, to
     * prefix an order key or a pipeline path with.
     */
    public function path(string $from, string $to): string
    {
        return implode('', array_map(fn (string $name): string => $name.'>', array_keys($this->wrappers($from, $to))));
    }

    /**
     * The response of the aggregations that read $to, in a bucket that reads $from.
     */
    public function read(array $bucket, string $from, string $to): array
    {
        foreach (array_keys($this->wrappers($from, $to)) as $name) {
            $bucket = $bucket[$name] ?? [];
        }

        return $bucket;
    }

    /**
     * @return array<string, Closure(): Bucket> The wrappers from the scope of $from to the scope of $to, outermost first.
     */
    private function wrappers(string $from, string $to): array
    {
        $from = $this->of($from);
        $to = $this->of($to);

        if ($from === $to) {
            return [];
        }

        $wrappers = $from === null ? [] : [self::ROOT => fn (): Bucket => new ReverseNested(self::ROOT)];

        if ($to === null) {
            return $wrappers;
        }

        $wrappers[self::NESTED.$to] = fn (): Bucket => new Nested(self::NESTED.$to, $to, new Aggs);

        if (isset($this->items[$to])) {
            $wrappers[self::ITEMS] = fn (): Bucket => new Filter(self::ITEMS, $this->items[$to]);
        }

        return $wrappers;
    }

    private function inside(Aggs $aggs, Bucket $wrapper): Aggs
    {
        $aggs->add($wrapper);
        $wrapper->aggregate(function (Aggs $inner) use (&$aggs): void {
            $aggs = $inner;
        });

        return $aggs;
    }
}
