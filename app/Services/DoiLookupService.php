<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class DoiLookupService
{
    private const CROSSREF_URL = 'https://api.crossref.org/works';

    private const OPENALEX_URL = 'https://api.openalex.org/works';

    private const MIN_TITLE_LENGTH = 15;

    private const MIN_SIMILARITY = 0.9;

    /**
     * Cari DOI dari judul publikasi lewat Crossref, lalu OpenAlex sebagai cadangan.
     */
    public function lookup(string $title, ?int $year = null): ?string
    {
        $title = trim($title);

        if (mb_strlen($title) < self::MIN_TITLE_LENGTH) {
            return null;
        }

        return $this->lookupCrossref($title, $year) ?? $this->lookupOpenAlex($title, $year);
    }

    /**
     * Cek apakah DOI benar-benar terdaftar di sistem handle doi.org.
     */
    public function isRegistered(string $doi): bool
    {
        $doi = $this->normalizeDoi($doi);

        if ($doi === '') {
            return false;
        }

        $response = Http::withHeaders([
            'User-Agent' => 'akreditasi-pbl/1.0 (mailto:admin@polines.ac.id)',
            'Accept' => 'application/json',
        ])
            ->timeout(15)
            ->retry(2, 500, throw: false)
            ->get('https://doi.org/api/handles/'.$doi);

        return $response->successful();
    }

    private function lookupCrossref(string $title, ?int $year): ?string
    {
        $response = $this->request(self::CROSSREF_URL, [
            'query.bibliographic' => $title,
            'rows' => 5,
            'select' => 'DOI,title,issued,container-title',
        ]);

        if (! $response) {
            return null;
        }

        $items = $response->json('message.items');

        if (! is_array($items)) {
            return null;
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $candidateTitle = $item['title'][0] ?? null;
            $candidateYear = $item['issued']['date-parts'][0][0] ?? null;
            $doi = $item['DOI'] ?? null;

            if (! is_string($candidateTitle) || ! is_string($doi) || $doi === '') {
                continue;
            }

            if ($this->matches($title, $candidateTitle, $year, is_numeric($candidateYear) ? (int) $candidateYear : null)) {
                return $this->normalizeDoi($doi);
            }
        }

        return null;
    }

    private function lookupOpenAlex(string $title, ?int $year): ?string
    {
        $response = $this->request(self::OPENALEX_URL, [
            'search' => $title,
            'per_page' => 5,
            'select' => 'doi,display_name,publication_year',
        ]);

        if (! $response) {
            return null;
        }

        $items = $response->json('results');

        if (! is_array($items)) {
            return null;
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $candidateTitle = $item['display_name'] ?? null;
            $candidateYear = $item['publication_year'] ?? null;
            $doi = $item['doi'] ?? null;

            if (! is_string($candidateTitle) || ! is_string($doi) || $doi === '') {
                continue;
            }

            if ($this->matches($title, $candidateTitle, $year, is_numeric($candidateYear) ? (int) $candidateYear : null)) {
                return $this->normalizeDoi($doi);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function request(string $url, array $query): ?Response
    {
        $response = Http::withHeaders([
            'User-Agent' => 'akreditasi-pbl/1.0 (mailto:admin@polines.ac.id)',
            'Accept' => 'application/json',
        ])
            ->timeout(20)
            ->retry(3, 1000, throw: false)
            ->get($url, $query);

        return $response->successful() ? $response : null;
    }

    private function matches(string $title, string $candidateTitle, ?int $year, ?int $candidateYear): bool
    {
        if ($year !== null && $candidateYear !== null && abs($year - $candidateYear) > 1) {
            return false;
        }

        return $this->similarity($title, $candidateTitle) >= self::MIN_SIMILARITY;
    }

    private function similarity(string $left, string $right): float
    {
        $left = $this->normalizeTitle($left);
        $right = $this->normalizeTitle($right);

        if ($left === '' || $right === '') {
            return 0.0;
        }

        if ($left === $right) {
            return 1.0;
        }

        $longest = max(mb_strlen($left), mb_strlen($right));

        if (abs(mb_strlen($left) - mb_strlen($right)) / $longest > 0.35) {
            return 0.0;
        }

        return 1 - (levenshtein($left, $right) / $longest);
    }

    private function normalizeTitle(string $title): string
    {
        $title = mb_strtolower($title);
        $title = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $title) ?? '';

        return trim($title);
    }

    private function normalizeDoi(string $doi): string
    {
        return preg_replace('~^https?://(dx\.)?doi\.org/~i', '', trim($doi)) ?? trim($doi);
    }
}
