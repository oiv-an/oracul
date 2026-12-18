<?php

declare(strict_types=1);

namespace App\Service;

use App\Service\Billing\UsageMeter;
use App\Service\Keys\KeyRing;
use Psr\Log\LoggerInterface;

/**
 * Provides live web search for any LLM seat at the table.
 * Primary provider: Exa API (https://api.exa.ai/search).
 * Fallback provider: Parallel API (https://api.parallel.ai/v1/search).
 */
final class WebSearchService
{
    private readonly KeyRing $keys;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ?UsageMeter $meter = null,
        ?KeyRing $keys = null,
    ) {
        // Standalone use (probes) without the container: server keys from env
        $this->keys = $keys ?? new KeyRing();
    }

    /**
     * Executes a web search query and returns normalized results.
     *
     * @return array{
     *   provider: string,
     *   query: string,
     *   results: list<array{title: string, url: string, published?: string, snippet: string}>
     * }
     */
    public function search(string $query, int $maxResults = 5): array
    {
        $cleanQuery = trim($query);
        if ($cleanQuery === '') {
            return [
                'provider' => 'none',
                'query' => '',
                'results' => [],
            ];
        }

        $limit = max(1, min(8, $maxResults));

        if ($this->keys->exa() !== '') {
            $exaResults = $this->searchWithExa($cleanQuery, $limit);
            if ($exaResults !== null && count($exaResults) > 0) {
                return [
                    'provider' => 'exa',
                    'query' => $cleanQuery,
                    'results' => $exaResults,
                ];
            }
        }

        if ($this->keys->parallel() !== '') {
            $parallelResults = $this->searchWithParallel($cleanQuery, $limit);
            if ($parallelResults !== null && count($parallelResults) > 0) {
                return [
                    'provider' => 'parallel',
                    'query' => $cleanQuery,
                    'results' => $parallelResults,
                ];
            }
        }

        return [
            'provider' => 'none',
            'query' => $cleanQuery,
            'results' => [],
        ];
    }

    /**
     * Formats search output into compact plain text for LLM tool consumption.
     *
     * @param array{
     *   provider: string,
     *   query: string,
     *   results: list<array{title: string, url: string, published?: string, snippet: string}>
     * } $searchResponse
     */
    public function formatForPrompt(array $searchResponse): string
    {
        $results = $searchResponse['results'] ?? [];
        if (count($results) === 0) {
            return sprintf('No web search results found for query "%s".', $searchResponse['query']);
        }

        $lines = [
            sprintf('Web search results for "%s" (source: %s):', $searchResponse['query'], $searchResponse['provider']),
        ];

        foreach ($results as $idx => $item) {
            $num = $idx + 1;
            $dateSuffix = !empty($item['published']) ? ' [' . $item['published'] . ']' : '';
            $lines[] = sprintf(
                "%d. %s%s\n   URL: %s\n   Excerpt: %s",
                $num,
                $item['title'],
                $dateSuffix,
                $item['url'],
                $item['snippet']
            );
        }

        return implode("\n\n", $lines);
    }

    /**
     * @return list<array{title: string, url: string, published?: string, snippet: string}>|null
     */
    private function searchWithExa(string $query, int $limit): ?array
    {
        $payload = json_encode([
            'query' => $query,
            'type' => 'auto',
            'numResults' => $limit,
            'contents' => [
                'highlights' => [
                    'numSentences' => 3,
                    'highlightsPerUrl' => 2,
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);

        if ($payload === false) {
            return null;
        }

        $ch = curl_init('https://api.exa.ai/search');
        if ($ch === false) {
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-api-key: ' . $this->keys->exa(),
            ],
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if (!is_string($raw) || $status < 200 || $status >= 300) {
            $this->logger->warning('Exa search request failed', [
                'status' => $status,
                'curl_error' => $err,
            ]);
            return null;
        }

        // A successful request is paid even when it found nothing
        $this->meter?->search('exa');

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['results']) || !is_array($decoded['results'])) {
            return null;
        }

        $items = [];
        foreach ($decoded['results'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $highlights = [];
            if (isset($row['highlights']) && is_array($row['highlights'])) {
                foreach ($row['highlights'] as $h) {
                    if (is_string($h) && trim($h) !== '') {
                        $highlights[] = trim($h);
                    }
                }
            }
            $snippet = count($highlights) > 0
                ? implode(' ... ', $highlights)
                : trim((string) ($row['text'] ?? ''));

            if (mb_strlen($snippet) > 650) {
                $snippet = mb_substr($snippet, 0, 650) . '...';
            }

            $published = trim((string) ($row['publishedDate'] ?? ''));
            if ($published !== '' && strlen($published) >= 10) {
                $published = substr($published, 0, 10);
            }

            $items[] = [
                'title' => trim((string) ($row['title'] ?? 'Untitled')),
                'url' => trim((string) ($row['url'] ?? '')),
                'published' => $published,
                'snippet' => $snippet,
            ];
        }

        return $items;
    }

    /**
     * @return list<array{title: string, url: string, published?: string, snippet: string}>|null
     */
    private function searchWithParallel(string $query, int $limit): ?array
    {
        $payload = json_encode([
            'search_queries' => [$query],
            'objective' => 'Find accurate, up-to-date facts, numbers, and context for: ' . $query,
            'mode' => 'fast',
            'advanced_settings' => [
                'max_results' => $limit,
            ],
        ], JSON_UNESCAPED_UNICODE);

        if ($payload === false) {
            return null;
        }

        $ch = curl_init('https://api.parallel.ai/v1/search');
        if ($ch === false) {
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-api-key: ' . $this->keys->parallel(),
            ],
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if (!is_string($raw) || $status < 200 || $status >= 300) {
            $this->logger->warning('Parallel search request failed', [
                'status' => $status,
                'curl_error' => $err,
            ]);
            return null;
        }

        $this->meter?->search('parallel');

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['results']) || !is_array($decoded['results'])) {
            return null;
        }

        $items = [];
        foreach ($decoded['results'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $excerpts = [];
            if (isset($row['excerpts']) && is_array($row['excerpts'])) {
                foreach ($row['excerpts'] as $ex) {
                    if (is_string($ex) && trim($ex) !== '') {
                        $excerpts[] = trim($ex);
                    }
                }
            }
            $snippet = implode(' ... ', $excerpts);
            if (mb_strlen($snippet) > 650) {
                $snippet = mb_substr($snippet, 0, 650) . '...';
            }

            $items[] = [
                'title' => trim((string) ($row['title'] ?? 'Untitled')),
                'url' => trim((string) ($row['url'] ?? '')),
                'published' => trim((string) ($row['publish_date'] ?? '')),
                'snippet' => $snippet,
            ];
        }

        return $items;
    }
}
