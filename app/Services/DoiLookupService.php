<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Smalot\PdfParser\Parser;

class DoiLookupService
{
    private const CROSSREF_URL = 'https://api.crossref.org/works';

    private const OPENALEX_URL = 'https://api.openalex.org/works';

    private const DOI_PATTERN = '~(10\.\d{4,9}/[^\s<>"\'&?#]+)~i';

    private const MAX_PDF_BYTES = 20 * 1024 * 1024;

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
     * Cari DOI di halaman tujuan sebuah tautan jurnal, buku, prosiding, atau keluaran lain.
     */
    public function findDoiInUrl(string $url): ?string
    {
        $value = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if ($value === '') {
            return null;
        }

        if (($doi = $this->extractDoi($value)) !== null) {
            return $doi;
        }

        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = parse_url($value, PHP_URL_SCHEME);

        if (! is_string($scheme) || ! in_array(strtolower($scheme), ['http', 'https'], true)) {
            return null;
        }

        $value = $this->directDownloadUrl($value);

        try {
            $response = Http::withHeaders([
                'User-Agent' => 'akreditasi-pbl/1.0 (mailto:admin@polines.ac.id)',
                'Accept' => 'text/html,application/xhtml+xml,application/pdf,application/xml;q=0.9,*/*;q=0.8',
            ])
                ->timeout(20)
                ->retry(2, 500, throw: false)
                ->get($value);
        } catch (\Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $body = $response->body();
        $contentType = mb_strtolower((string) $response->header('Content-Type'));

        if ($this->looksLikePdf($value, $contentType, $body)) {
            return $this->extractDoiFromPdf($body);
        }

        return $this->extractDoiFromHtml($body);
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

    private function extractDoiFromHtml(string $html): ?string
    {
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $wantedMetaNames = [
            'bepress_citation_doi',
            'citation_doi',
            'citation_publication_doi',
            'dc.identifier',
            'dc.identifier.doi',
            'dc.identifier.uri',
            'doi',
            'prism.doi',
        ];

        if (preg_match_all('/<meta\b[^>]*>/i', $html, $metaTags)) {
            foreach ($metaTags[0] as $tag) {
                $name = $this->htmlAttribute($tag, 'name')
                    ?? $this->htmlAttribute($tag, 'property')
                    ?? $this->htmlAttribute($tag, 'itemprop');

                if (! in_array(strtolower(trim($name ?? '')), $wantedMetaNames, true)) {
                    continue;
                }

                $content = $this->htmlAttribute($tag, 'content');

                if ($content !== null && ($doi = $this->extractDoi($content)) !== null) {
                    return $doi;
                }
            }
        }

        if (preg_match_all('/<(?:a|link)\b[^>]*>/i', $html, $linkTags)) {
            foreach ($linkTags[0] as $tag) {
                $href = $this->htmlAttribute($tag, 'href');

                if ($href !== null && ($doi = $this->extractDoi($href)) !== null) {
                    return $doi;
                }
            }
        }

        return $this->extractDoi($html);
    }

    private function directDownloadUrl(string $url): string
    {
        if (preg_match('~^https?://drive\.google\.com/file/d/([^/?#]+)~i', $url, $matches) === 1) {
            return 'https://drive.google.com/uc?export=download&id='.$matches[1];
        }

        if (preg_match('~^https?://drive\.google\.com/open\?(?:[^#]*&)?id=([^&#]+)~i', $url, $matches) === 1) {
            return 'https://drive.google.com/uc?export=download&id='.$matches[1];
        }

        return $url;
    }

    private function looksLikePdf(string $url, string $contentType, string $body): bool
    {
        if (str_contains($contentType, 'pdf')) {
            return true;
        }

        $trimmed = ltrim($body);

        if (str_starts_with($trimmed, '%PDF')) {
            return true;
        }

        if (str_starts_with($trimmed, '<')) {
            return false;
        }

        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) && str_ends_with(mb_strtolower($path), '.pdf');
    }

    /**
     * Ambil DOI dari PDF: metadata, header halaman pertama, atau DOI tunggal yang juga ada di halaman pertama.
     */
    private function extractDoiFromPdf(string $content): ?string
    {
        if ($content === '' || strlen($content) > self::MAX_PDF_BYTES) {
            return null;
        }

        try {
            $document = (new Parser)->parseContent($content);
        } catch (\Throwable) {
            return null;
        }

        try {
            $details = $document->getDetails();
        } catch (\Throwable) {
            $details = [];
        }

        foreach (['Subject', 'Keywords', 'Title', 'doi', 'DOI'] as $key) {
            $value = $details[$key] ?? null;

            if (is_array($value)) {
                $value = implode(' ', array_filter($value, 'is_string'));
            }

            if (is_string($value) && ($doi = $this->extractDoi($value)) !== null) {
                return $doi;
            }
        }

        try {
            $pages = $document->getPages();
            $firstPageText = isset($pages[0]) ? $pages[0]->getText() : '';
        } catch (\Throwable) {
            $firstPageText = '';
        }

        if (($doi = $this->extractDoi(mb_substr($firstPageText, 0, 2000))) !== null) {
            return $doi;
        }

        try {
            $allText = $document->getText();
        } catch (\Throwable) {
            $allText = $firstPageText;
        }

        $firstPageDois = $this->collectDois($firstPageText);
        $allDois = $this->collectDois($allText);

        if (count($allDois) === 1 && count($firstPageDois) === 1) {
            return $firstPageDois[0];
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function collectDois(string $text): array
    {
        if (preg_match_all(self::DOI_PATTERN, $text, $matches) === false) {
            return [];
        }

        $dois = [];

        foreach ($matches[1] as $raw) {
            $doi = $this->trimDoi($raw);

            if ($doi !== '') {
                $dois[mb_strtolower($doi)] = $doi;
            }
        }

        return array_values($dois);
    }

    private function htmlAttribute(string $tag, string $attribute): ?string
    {
        $attributeName = preg_quote($attribute, '~');
        $patterns = [
            '~\b'.$attributeName.'\s*=\s*"([^"]*)"~i',
            "~\b".$attributeName."\s*=\s*'([^']*)'~i",
            '~\b'.$attributeName.'\s*=\s*([^\s>]+)~i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $tag, $matches) === 1) {
                return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return null;
    }

    private function extractDoi(string $value): ?string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (preg_match(self::DOI_PATTERN, $value, $matches) !== 1) {
            return null;
        }

        $doi = $this->trimDoi($matches[1]);

        return $doi !== '' ? $doi : null;
    }

    private function trimDoi(string $doi): string
    {
        $doi = rtrim($doi, " \t\r\n.,;&?#");

        foreach ([')' => '(', ']' => '[', '}' => '{'] as $closing => $opening) {
            if (str_ends_with($doi, $closing) && ! str_contains($doi, $opening)) {
                $doi = rtrim($doi, $closing);
            }
        }

        return $doi;
    }

    private function normalizeDoi(string $doi): string
    {
        $trimmed = trim($doi);

        if (($extracted = $this->extractDoi($trimmed)) !== null) {
            return $extracted;
        }

        $trimmed = preg_replace('~^https?://(dx\.)?doi\.org/~i', '', $trimmed) ?? $trimmed;
        $trimmed = preg_replace('~^doi:\s*~i', '', $trimmed) ?? $trimmed;

        return rtrim($trimmed, '.,;');
    }
}
