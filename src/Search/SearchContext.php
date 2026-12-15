<?php

declare(strict_types=1);

namespace Sigmie\Search;

class SearchContext
{
    public function __construct(
        public array $queryStrings = [],
        public array $queryImages = [],
        public string $filterString = '',
        public string $facetFilterString = '',
        public string $sortString = '',
        public string $facetString = '',
        public array $facetFields = [],
        public int $size = 20,
        public int $from = 0,
        public ?array $searchAfter = null,
        public array $autocompletePrefixStrings = [],
        public InnerHits $innerHits = new InnerHits,
        public ?string $collapseField = null,
        public ?array $highlightTags = null,
        public ?array $highlightEscapeTags = null,
    ) {}

    public function __clone(): void
    {
        $this->innerHits = clone $this->innerHits;
        $this->queryStrings = array_map(static fn (QueryString $query): QueryString => clone $query, $this->queryStrings);
        $this->queryImages = array_map(static fn (QueryImage $query): QueryImage => clone $query, $this->queryImages);
    }
}
