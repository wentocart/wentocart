<?php

namespace App\Domain\Search;

use App\Domain\Settings\ShopSetting;
use Illuminate\Support\Facades\Http;

class AlgoliaIndex
{
    public function enabled(): bool
    {
        return $this->appId() !== '' && $this->apiKey() !== '';
    }

    /**
     * @return list<int>
     */
    public function searchIds(string $q, int $limit = 48): array
    {
        if (! $this->enabled() || trim($q) === '') {
            return [];
        }

        $resp = Http::withHeaders([
            'X-Algolia-Application-Id' => $this->appId(),
            'X-Algolia-API-Key' => $this->apiKey(),
        ])->timeout(4)->post($this->baseUrl().'/1/indexes/'.urlencode($this->indexName()).'/query', [
            'query' => $q,
            'hitsPerPage' => max(1, min(100, $limit)),
            'attributesToRetrieve' => ['objectID', 'id'],
        ]);

        if (! $resp->successful()) {
            return [];
        }

        $hits = $resp->json('hits') ?? [];
        $ids = [];
        foreach ($hits as $hit) {
            $id = (int) ($hit['id'] ?? $hit['objectID'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    public function upsertRecords(array $records): bool
    {
        if (! $this->enabled() || $records === []) {
            return false;
        }

        $requests = array_map(fn (array $rec) => [
            'action' => 'updateObject',
            'body' => $rec + ['objectID' => (string) ($rec['id'] ?? $rec['objectID'] ?? '')],
        ], $records);

        $resp = Http::withHeaders([
            'X-Algolia-Application-Id' => $this->appId(),
            'X-Algolia-API-Key' => $this->apiKey(),
        ])->timeout(8)->post($this->baseUrl().'/1/indexes/'.urlencode($this->indexName()).'/batch', [
            'requests' => $requests,
        ]);

        return $resp->successful();
    }

    protected function appId(): string
    {
        return trim((string) (ShopSetting::get('search.algolia_app_id', '') ?: env('ALGOLIA_APP_ID', '')));
    }

    protected function apiKey(): string
    {
        return trim((string) (ShopSetting::get('search.algolia_api_key', '') ?: env('ALGOLIA_API_KEY', '')));
    }

    protected function indexName(): string
    {
        return trim((string) (ShopSetting::get('search.algolia_index', '') ?: env('ALGOLIA_INDEX', 'wentocart_products')));
    }

    protected function baseUrl(): string
    {
        return 'https://'.strtolower($this->appId()).'-dsn.algolia.net';
    }
}
