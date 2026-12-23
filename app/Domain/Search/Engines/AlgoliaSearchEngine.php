<?php

namespace App\Domain\Search\Engines;

use App\Domain\Search\AlgoliaIndex;
use App\Domain\Search\Contracts\SearchEngine;

final class AlgoliaSearchEngine implements SearchEngine
{
    public function __construct(private AlgoliaIndex $index) {}

    public function name(): string
    {
        return 'algolia';
    }

    public function available(): bool
    {
        return $this->index->enabled();
    }

    public function searchIds(string $q, int $limit = 48): array
    {
        if (! $this->available()) {
            return [];
        }

        return $this->index->searchIds($q, $limit);
    }
}
