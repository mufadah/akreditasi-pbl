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
        return $this->findDoiInUrlEvidence($url)['doi'] ?? null;
    }

    /**
     * Cari DOI beserta tingkat kepercayaannya. DOI yang tercetak langsung di
     * halaman/PDF sumber dianggap terpercaya walau belum terdaftar di doi.org.
     *
     * @return array{doi: string, trusted: bool}|null
     */
    public function findDoiInUrlEvidence(string $url): ?array
    {
        $value = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if ($value === '') {
            return null;
        }

        if (($doi = $this->extractDoi($value)) !== null) {
            return ['doi' => $doi, 'trusted' => true];
        }

        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = parse_url($value, PHP_URL_SCHEME);

        if (! is_string($scheme) || ! in_array(strtolower($scheme), ['http', 'https'], true)) {
            return null;
        }

        $pageUrl = $value;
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
            return $this->findDoiInWayback($pageUrl);
        }

        if (! $response->successful()) {
            return $this->findDoiInWayback($pageUrl);
        }

        $body = $response->body();
        $contentType = mb_strtolower((string) $response->header('Content-Type'));

        if ($this->looksLikePdf($value, $contentType, $body)) {
            return $this->extractDoiFromPdfEvidence($body);
        }

        if (($evidence = $this->extractDoiFromHtmlEvidence($body)) !== null) {
            return $evidence;
        }

        if (($doi = $this->extractDoiFromLinkedPdf($body, $value)) !== null) {
            return ['doi' => $doi, 'trusted' => true];
        }

        return null;
    }

    /**
     * Cadangan saat halaman jurnal menolak akses: baca salinan arsip Wayback Machine.
     *
     * @return array{doi: string, trusted: bool}|null
     */
    private function findDoiInWayback(string $url): ?array
    {
        try {
            $availability = Http::withHeaders([
                'User-Agent' => 'akreditasi-pbl/1.0 (mailto:admin@polines.ac.id)',
                'Accept' => 'application/json',
            ])
                ->timeout(10)
                ->retry(1, 500, throw: false)
                ->get('https://archive.org/wayback/available', ['url' => $url]);
        } catch (\Throwable) {
            return null;
        }

        if (! $availability->successful()) {
            return null;
        }

        $snapshot = $availability->json('archived_snapshots.closest');

        if (! is_array($snapshot) || ($snapshot['available'] ?? false) !== true) {
            return null;
        }

        $snapshotUrl = $snapshot['url'] ?? null;

        if (! is_string($snapshotUrl) || filter_var($snapshotUrl, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => 'akreditasi-pbl/1.0 (mailto:admin@polines.ac.id)',
                'Accept' => 'text/html,application/xhtml+xml,application/pdf,application/xml;q=0.9,*/*;q=0.8',
            ])
                ->timeout(20)
                ->retry(2, 500, throw: false)
                ->get($snapshotUrl);
        } catch (\Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $body = $response->body();
        $contentType = mb_strtolower((string) $response->header('Content-Type'));

        if ($this->looksLikePdf($snapshotUrl, $contentType, $body)) {
            return $this->extractDoiFromPdfEvidence($body);
        }

        $evidence = $this->extractDoiFromHtmlEvidence($body);

        // Hanya DOI yang tercetak di metadata halaman arsip yang dianggap tepercaya.
        return $evidence !== null && $evidence['trusted'] ? $evidence : null;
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

    /**
     * @return array{doi: string, trusted: bool}|null
     */
    private function extractDoiFromHtmlEvidence(string $html): ?array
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
                    return ['doi' => $doi, 'trusted' => true];
                }
            }
        }

        if (preg_match_all('/<(?:a|link)\b[^>]*>/i', $html, $linkTags)) {
            foreach ($linkTags[0] as $tag) {
                $href = $this->htmlAttribute($tag, 'href');

                if ($href !== null && ($doi = $this->extractDoi($href)) !== null) {
                    return ['doi' => $doi, 'trusted' => false];
                }
            }
        }

        if (($doi = $this->extractDoi($html)) !== null) {
            return ['doi' => $doi, 'trusted' => false];
        }

        return null;
    }

    /**
     * Ikuti tautan PDF di halaman galley (misalnya OJS) lalu baca DOI dari PDF-nya.
     */
    private function extractDoiFromLinkedPdf(string $html, string $pageUrl): ?string
    {
        $pdfUrl = $this->findPdfUrl($html, $pageUrl);

        if ($pdfUrl === null || $pdfUrl === $pageUrl) {
            return null;
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => 'akreditasi-pbl/1.0 (mailto:admin@polines.ac.id)',
                'Accept' => 'application/pdf,*/*;q=0.8',
            ])
                ->timeout(20)
                ->retry(2, 500, throw: false)
                ->get($pdfUrl);
        } catch (\Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $body = $response->body();
        $contentType = mb_strtolower((string) $response->header('Content-Type'));

        if (! $this->looksLikePdf($pdfUrl, $contentType, $body)) {
            return null;
        }

        return $this->extractDoiFromPdf($body);
    }

    private function findPdfUrl(string $html, string $baseUrl): ?string
    {
        $candidates = [];

        if (preg_match_all('/<meta\b[^>]*>/i', $html, $tags)) {
            foreach ($tags[0] as $tag) {
                $name = mb_strtolower(trim((string) ($this->htmlAttribute($tag, 'name') ?? $this->htmlAttribute($tag, 'property'))));

                if (! in_array($name, ['bepress_citation_pdf_url', 'citation_pdf_url'], true)) {
                    continue;
                }

                $content = $this->htmlAttribute($tag, 'content');

                if ($content !== null) {
                    $candidates[] = $content;
                }
            }
        }

        if (preg_match_all('/<(?:a|iframe|embed|link|object)\b[^>]*>/i', $html, $tags)) {
            foreach ($tags[0] as $tag) {
                $type = mb_strtolower(trim((string) $this->htmlAttribute($tag, 'type')));
                $value = $this->htmlAttribute($tag, 'href')
                    ?? $this->htmlAttribute($tag, 'src')
                    ?? $this->htmlAttribute($tag, 'data');

                if ($value === null) {
                    continue;
                }

                $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

                if (str_contains($value, 'file=')) {
                    $query = parse_url($value, PHP_URL_QUERY);

                    if (is_string($query)) {
                        parse_str($query, $parameters);

                        if (isset($parameters['file']) && is_string($parameters['file'])) {
                            $candidates[] = $parameters['file'];
                        }
                    }
                }

                if ($type === 'application/pdf' || $this->looksLikePdfUrl($value)) {
                    $candidates[] = $value;
                }
            }
        }

        foreach ($candidates as $candidate) {
            $url = $this->absoluteUrl($candidate, $baseUrl);

            if ($url !== null && $url !== $baseUrl) {
                return $url;
            }
        }

        return null;
    }

    private function looksLikePdfUrl(string $url): bool
    {
        $path = parse_url($url, PHP_URL_PATH);

        if (is_string($path) && str_ends_with(mb_strtolower($path), '.pdf')) {
            return true;
        }

        return preg_match('~/article/download/~i', $url) === 1;
    }

    private function absoluteUrl(string $url, string $baseUrl): ?string
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if ($url === '' || str_starts_with($url, '#') || str_starts_with($url, 'data:')) {
            return null;
        }

        if (preg_match('~^https?://~i', $url) === 1) {
            return $url;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (is_string($scheme) && ! in_array(mb_strtolower($scheme), ['http', 'https'], true)) {
            return null;
        }

        $base = parse_url($baseUrl);

        if (! is_array($base) || empty($base['scheme']) || empty($base['host'])) {
            return null;
        }

        $origin = $base['scheme'].'://'.$base['host'].(isset($base['port']) ? ':'.$base['port'] : '');

        if (str_starts_with($url, '//')) {
            return $base['scheme'].':'.$url;
        }

        if (str_starts_with($url, '/')) {
            return $origin.$url;
        }

        $basePath = $base['path'] ?? '/';
        $directory = substr($basePath, 0, (int) strrpos($basePath, '/') + 1);

        if ($directory === '') {
            $directory = '/';
        }

        $parts = parse_url($directory.$url);
        $path = $parts['path'] ?? '/';
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        $resolved = $origin.'/'.implode('/', $segments);

        if (isset($parts['query'])) {
            $resolved .= '?'.$parts['query'];
        }

        if (isset($parts['fragment'])) {
            $resolved .= '#'.$parts['fragment'];
        }

        return $resolved;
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
     *
     * @return array{doi: string, trusted: bool}|null
     */
    private function extractDoiFromPdfEvidence(string $content): ?array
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
                return ['doi' => $doi, 'trusted' => true];
            }
        }

        try {
            $pages = $document->getPages();
            $firstPageText = isset($pages[0]) ? $pages[0]->getText() : '';
        } catch (\Throwable) {
            $firstPageText = '';
        }

        if (($doi = $this->extractDoi(mb_substr($firstPageText, 0, 2000))) !== null) {
            return ['doi' => $doi, 'trusted' => true];
        }

        try {
            $allText = $document->getText();
        } catch (\Throwable) {
            $allText = $firstPageText;
        }

        $firstPageDois = $this->collectDois($firstPageText);
        $allDois = $this->collectDois($allText);

        if (count($allDois) === 1 && count($firstPageDois) === 1) {
            return ['doi' => $firstPageDois[0], 'trusted' => true];
        }

        return null;
    }

    private function extractDoiFromPdf(string $content): ?string
    {
        return $this->extractDoiFromPdfEvidence($content)['doi'] ?? null;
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
