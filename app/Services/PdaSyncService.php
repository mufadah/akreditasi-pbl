<?php

namespace App\Services;

use App\Models\AnggotaKegiatan;
use App\Models\Dosen;
use App\Models\JabatanAkademik;
use App\Models\JenisKegiatan;
use App\Models\JenisLuaran;
use App\Models\Kegiatan;
use App\Models\Luaran;
use App\Models\Pendidikan;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PdaSyncService
{
    protected string $pdaBaseUrl = 'https://pda.polines.ac.id/dosen';

    protected array $pdaHeaders = [
        'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        'X-Inertia' => 'true',
        'X-Inertia-Version' => '84dd22c9ccf465fddc4ae4edcf19656a',
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'application/json',
    ];

    /**
     * Cache in-memory mapping slug dosen.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $slugMapping = null;

    /**
     * Ambil detail data portofolio dosen langsung dari PDA Polines via Inertia JSON endpoint atau HTML data-page.
     */
    public function fetchLecturerFromPda(string $slug): ?array
    {
        try {
            $url = "{$this->pdaBaseUrl}/{$slug}";
            $response = Http::withOptions([
                'version' => 2.0,
            ])->withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language' => 'id,en-US;q=0.7,en;q=0.3',
            ])->timeout(20)->get($url);

            if (! $response->successful()) {
                Log::warning("Fetch profil PDA gagal [{$url}] HTTP {$response->status()}");

                return null;
            }

            // Coba ambil dari JSON langsung jika Inertia request
            $props = $response->json('props');

            // Fallback: ekstrak data-page dari HTML jika menerima full HTML
            if (! is_array($props)) {
                if (preg_match('/data-page="([^"]+)"/', $response->body(), $matches)) {
                    $pageData = json_decode(html_entity_decode($matches[1]), true);
                    $props = $pageData['props'] ?? [];
                }
            }

            if (! is_array($props)) {
                return null;
            }

            return [
                'slug' => $slug,
                'fullName' => $props['fullName'] ?? null,
                'jabatan' => $props['jabatan'] ?? null,
                'pendidikan' => $props['pendidikanFormals'] ?? [],
                'sertifikasi_dosen' => $props['sertifikasi_dosen'] ?? $props['status_serdos'] ?? $props['serdos'] ?? null,
                'penelitian' => $props['allPenelitian'] ?? [],
                'pengabdian' => $props['allPengabdians'] ?? [],
                'publikasi' => $props['allPublikasis'] ?? [],
                'hki' => $props['allHakis'] ?? [],
                'sintaScore' => $props['sintaScore'] ?? null,
                'scopusH' => $props['scopusH'] ?? null,
                'scholarH' => $props['scholarH'] ?? null,
            ];
        } catch (\Throwable $e) {
            Log::warning("Gagal fetch data PDA untuk slug [{$slug}]: ".$e->getMessage());

            return null;
        }
    }

    /**
     * Impor atau sinkronisasi daftar master dosen dari data PDA Polines ke tabel dosen.
     *
     * @return array{total_dataset: int, created: int, updated: int, skipped: int}
     */
    public function importDosenMasterList(?string $prodi = null, bool $includePengajarLuar = true, bool $liveScan = false): array
    {
        if ($prodi !== null && $prodi !== '') {
            $list = $this->fetchLecturersListFromPda($prodi);
            foreach ($list as &$item) {
                $item['status_dosen'] = 'DTPS';
            }
            unset($item);

            $isTrk = str_contains(strtolower($prodi), 'rekayasa komputer');
            if ($isTrk && $includePengajarLuar) {
                $pengajarLuar = $this->fetchOutsideTrkTeachingLecturers($liveScan);
                $list = array_merge($list, $pengajarLuar);
            }
        } else {
            $this->ensureSlugMappingLoaded();
            $list = $this->slugMapping['list'] ?? [];

            if (empty($list)) {
                $list = $this->fetchLecturersListFromPda();
            }

            foreach ($list as &$item) {
                $item['status_dosen'] = 'DTPS';
            }
            unset($item);
        }

        if (empty($list)) {
            return [
                'total_dataset' => 0,
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
            ];
        }

        // Ambil default jabatan dan pendidikan
        $defaultJabatan = JabatanAkademik::firstOrCreate(['nama_jabatan' => 'Tenaga Pengajar']);
        $defaultPendidikanS2 = Pendidikan::firstOrCreate(
            ['jenjang' => 'S2', 'program_studi' => 'Magister Terapan'],
            ['universitas' => 'Politeknik Negeri Semarang', 'tahun_lulus' => 2020]
        );
        $pendidikanS3 = Pendidikan::where('jenjang', 'S3')->first() ?? $defaultPendidikanS2;

        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($list as $item) {
            $rawNama = trim((string) ($item['Nama_dosen'] ?? ''));
            if ($rawNama === '') {
                $skipped++;

                continue;
            }

            $gelarDepan = trim((string) ($item['gelar_depan'] ?? ''));
            $gelarBelakang = trim((string) ($item['gelar_belakang'] ?? ''));

            $fullNameParts = array_filter([$gelarDepan, $rawNama, $gelarBelakang]);
            $formattedName = implode(' ', $fullNameParts);
            $formattedName = preg_replace('/\s+,\s+/', ', ', $formattedName);
            $formattedName = preg_replace('/\s+/', ' ', trim($formattedName));

            $rawNidn = trim((string) ($item['NIDN'] ?? ''));
            $rawNip = trim((string) ($item['NIP'] ?? ''));
            $slug = trim((string) ($item['slug'] ?? ''));

            $nidn = $rawNidn !== '' ? $rawNidn : ($rawNip !== '' ? 'NIP_'.$rawNip : 'PDA_'.substr(md5($formattedName), 0, 10));
            $email = ($slug !== '' ? $slug : 'dosen_'.substr(md5($formattedName), 0, 8)).'@polines.ac.id';

            $isS3 = (bool) preg_match('/\b(dr|ph\.d|doktor|prof)\b/i', $formattedName);
            $idPendidikan = $isS3 ? $pendidikanS3->id_pendidikan : $defaultPendidikanS2->id_pendidikan;
            $pendidikanLevel = $this->highestEducationLevel($item['pendidikan_terakhir'] ?? $item['pendidikan'] ?? null);
            $pdaPendidikan = $pendidikanLevel
                ? Pendidikan::where('jenjang', $pendidikanLevel)->orderByDesc('tahun_lulus')->first()
                : null;
            $pdaJabatan = trim((string) ($item['jabatan_akademik'] ?? $item['jabatan'] ?? ''));
            $pdaJabatan = $pdaJabatan !== ''
                ? JabatanAkademik::where('nama_jabatan', $pdaJabatan)->first()
                : null;

            $existing = Dosen::withTrashed()
                ->where('nidn', $nidn)
                ->orWhere('email', $email)
                ->when($rawNip !== '', fn ($q) => $q->orWhere('nuptk', $rawNip))
                ->first();

            $targetStatus = $item['status_dosen'] ?? ($existing ? $existing->status_dosen : 'DTPS');

            $data = [
                'nama_dosen' => $formattedName,
                'nidn' => $nidn,
                'nuptk' => $rawNip !== '' ? $rawNip : null,
                'email' => $existing ? $existing->email : $email,
                'id_jabatan' => $pdaJabatan?->id_jabatan ?? $existing?->id_jabatan ?? $defaultJabatan->id_jabatan,
                'id_pendidikan' => $pdaPendidikan?->id_pendidikan ?? $existing?->id_pendidikan ?? $idPendidikan,
                'status_dosen' => $targetStatus,
            ];

            $pdaCertification = $item['sertifikasi_dosen'] ?? $item['status_serdos'] ?? $item['serdos'] ?? null;
            if (is_scalar($pdaCertification) && trim((string) $pdaCertification) !== '') {
                $data['sertifikasi'] = trim((string) $pdaCertification);
            }

            if ($existing) {
                if ($existing->trashed()) {
                    $existing->restore();
                }
                $existing->update($data);
                if ($existing->wasChanged(['id_jabatan', 'id_pendidikan', 'sertifikasi'])) {
                    $existing->recordHistory('PDA');
                }
                $updated++;
            } else {
                Dosen::create($data)->recordHistory('PDA');
                $created++;
            }
        }

        return [
            'total_dataset' => count($list),
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
        ];
    }

    /**
     * Cari slug dosen di PDA Polines berdasarkan NIDN atau Nama Dosen.
     */
    public function resolvePdaSlug(Dosen $dosen): ?string
    {
        $this->ensureSlugMappingLoaded();

        $nidn = trim((string) ($dosen->nidn ?? ''));
        $nama = strtolower(trim((string) ($dosen->nama_dosen ?? '')));

        // 1. Cek langsung via NIDN
        if ($nidn !== '' && isset($this->slugMapping['by_nidn'][$nidn])) {
            return $this->slugMapping['by_nidn'][$nidn];
        }

        // 2. Bersihkan gelar nama (dr, ir, s.t., m.t., dsb)
        $cleanName = preg_replace('/\b(dr|ir|prof|s\.t|m\.t|s\.pd|m\.pd|s\.kom|m\.kom|s\.st|m\.eng|m\.sc|s\.si|m\.s\.i|ph\.d)\b/i', '', $nama);
        $cleanName = trim(preg_replace('/[.,]/', ' ', (string) $cleanName));
        $cleanName = preg_replace('/\s+/', ' ', (string) $cleanName);

        if ($cleanName !== '' && isset($this->slugMapping['by_name'][$cleanName])) {
            return $this->slugMapping['by_name'][$cleanName];
        }

        // 3. Fuzzy search substring pada list nama
        if (! empty($this->slugMapping['list'])) {
            foreach ($this->slugMapping['list'] as $item) {
                $pdaNama = strtolower(trim($item['Nama_dosen'] ?? ''));
                if ($cleanName !== '' && (str_contains($pdaNama, (string) $cleanName) || str_contains((string) $cleanName, $pdaNama))) {
                    return $item['slug'] ?? null;
                }
            }
        }

        // 4. Fallback slugify nama
        $fallbackSlug = preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $cleanName));
        $fallbackSlug = trim((string) $fallbackSlug, '-');

        return ! empty($fallbackSlug) ? $fallbackSlug : null;
    }

    /**
     * Ambil seluruh direktori dosen langsung dari PDA secara live (opsional filter prodi).
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchLecturersListFromPda(?string $prodi = null): array
    {
        try {
            $firstPage = $this->fetchLecturerPage(1, $prodi);
            if (! $firstPage) {
                return [];
            }

            $lastPage = (int) ($firstPage['last_page'] ?? 1);
            $allDosen = $firstPage['data'] ?? [];

            for ($page = 2; $page <= $lastPage; $page++) {
                $p = $this->fetchLecturerPage($page, $prodi);
                if ($p && ! empty($p['data'])) {
                    $allDosen = array_merge($allDosen, $p['data']);
                }
            }

            return $allDosen;
        } catch (\Throwable $e) {
            Log::warning('Gagal fetch daftar dosen live dari PDA: '.$e->getMessage());

            return [];
        }
    }

    /**
     * Ambil daftar dosen dari luar prodi TRK yang memiliki penugasan mengajar di kelas TRK (kode kelas TI-).
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchOutsideTrkTeachingLecturers(bool $liveScan = false): array
    {
        // ponytail: daftar slug terverifikasi pengajar kelas TRK (TI-) dari prodi/jurusan lain
        $fallbackSlugs = [
            'afandi-nur-aziz-thohari',
            'aisyatul-karima',
            'amran-yobioktabera',
            'arif-fitra-setyawan',
            'filda-hulwani-dewi',
            'idhawati-hestiningsih',
            'iswanti',
            'muttabik-fathul-lathief',
            'netty-nurdiyani',
            'nur-hidayati',
            'sirli-fahriah',
            'slamet-handoko',
            'sukamto',
        ];

        try {
            $response = Http::withOptions(['version' => 2.0])
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
                    'Referer' => 'https://pda.polines.ac.id/dosen',
                    'X-Requested-With' => 'XMLHttpRequest',
                ])->timeout(10)->get('https://pda.polines.ac.id/internal/dosen/list?limit=500');

            if (! $response->successful()) {
                return $this->formatLecturersFromSlugs($fallbackSlugs);
            }

            $allDosen = $response->json('data') ?? [];
            $dosenBySlug = [];
            $candidates = [];

            foreach ($allDosen as $d) {
                $slug = (string) ($d['slug'] ?? '');
                if ($slug === '') {
                    continue;
                }
                $dosenBySlug[$slug] = $d;

                $prodi = (string) ($d['effective_homebase_prodi_nama'] ?? $d['homebase_prodi_nama'] ?? '');
                if (! str_contains(strtolower($prodi), 'rekayasa komputer')) {
                    $candidates[] = $slug;
                }
            }

            $matchedSlugs = $fallbackSlugs;

            if ($liveScan) {
                $chunks = array_chunk($candidates, 40);
                $liveMatched = [];

                foreach ($chunks as $chunk) {
                    $responses = Http::pool(fn ($pool) => array_map(fn ($s) => $pool->as($s)->withOptions(['version' => 2.0])
                        ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36'])
                        ->timeout(10)->get("{$this->pdaBaseUrl}/{$s}"), $chunk)
                    );

                    foreach ($responses as $slug => $resp) {
                        if ($resp instanceof Response && $resp->successful()) {
                            if (preg_match('/data-page="([^"]+)"/', $resp->body(), $m)) {
                                $pData = json_decode(html_entity_decode($m[1]), true);
                                $pengajaran = $pData['props']['pengajaranTerbaru'] ?? [];
                                foreach ($pengajaran as $p) {
                                    if (str_starts_with((string) ($p['kelas'] ?? ''), 'TI-')) {
                                        $liveMatched[] = $slug;
                                        break;
                                    }
                                }
                            }
                        }
                    }
                }

                if (! empty($liveMatched)) {
                    $matchedSlugs = array_values(array_unique($liveMatched));
                }
            }

            $results = [];
            foreach ($matchedSlugs as $slug) {
                $raw = $dosenBySlug[$slug] ?? null;
                if ($raw) {
                    $results[] = [
                        'Nama_dosen' => $raw['nama'] ?? '',
                        'gelar_depan' => $raw['gelar_depan'] ?? '',
                        'gelar_belakang' => $raw['gelar_belakang'] ?? '',
                        'NIDN' => $raw['nidn'] ?? '',
                        'NIP' => $raw['nip'] ?? '',
                        'slug' => $slug,
                        'status_dosen' => 'Tidak Tetap',
                    ];
                }
            }

            return ! empty($results) ? $results : $this->formatLecturersFromSlugs($fallbackSlugs);
        } catch (\Throwable $e) {
            Log::warning('Gagal memindai dosen pengajar luar TRK: '.$e->getMessage());

            return $this->formatLecturersFromSlugs($fallbackSlugs);
        }
    }

    /**
     * Format fallback daftar dosen pengajar dari slug.
     *
     * @param  array<int, string>  $slugs
     * @return array<int, array<string, mixed>>
     */
    protected function formatLecturersFromSlugs(array $slugs): array
    {
        return array_map(fn ($slug) => [
            'Nama_dosen' => ucwords(str_replace('-', ' ', $slug)),
            'gelar_depan' => '',
            'gelar_belakang' => '',
            'NIDN' => '',
            'NIP' => '',
            'slug' => $slug,
            'status_dosen' => 'Tidak Tetap',
        ], $slugs);
    }

    /**
     * Ambil data satu halaman tabel dosen PDA Polines.
     *
     * @return array{total?: int, last_page?: int, data?: array<int, array<string, mixed>>}|null
     */
    protected function fetchLecturerPage(int $page, ?string $prodi = null): ?array
    {
        try {
            $url = "{$this->pdaBaseUrl}?mode=tabel&page={$page}";
            if ($prodi !== null && $prodi !== '') {
                $url .= '&prodi='.urlencode($prodi);
            }

            $response = Http::withOptions(['version' => 2.0])
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
                    'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language' => 'id,en-US;q=0.7,en;q=0.3',
                ])->timeout(15)->get($url);

            if (! $response->successful()) {
                return null;
            }

            $props = $response->json('props.listDosen');
            if (! is_array($props)) {
                if (preg_match('/data-page="([^"]+)"/', $response->body(), $m)) {
                    $pageData = json_decode(html_entity_decode($m[1]), true);
                    $props = $pageData['props']['listDosen'] ?? null;
                }
            }

            return is_array($props) ? $props : null;
        } catch (\Throwable $e) {
            Log::warning("Gagal fetch tabel dosen PDA halaman [{$page}]: ".$e->getMessage());

            return null;
        }
    }

    /**
     * Muat dataset mapping dosen dari scraper lokal jika tersedia.
     */
    protected function ensureSlugMappingLoaded(): void
    {
        if ($this->slugMapping !== null) {
            return;
        }

        $candidates = [
            storage_path('app/dosen_polines.json'),
            base_path('dosen_polines.json'),
            '/home/fayra/Documents/pda-scraper/dosen_polines.json',
            base_path('../pda-scraper/dosen_polines.json'),
        ];

        $list = [];
        foreach ($candidates as $path) {
            if (file_exists($path)) {
                $raw = file_get_contents($path);
                $list = json_decode((string) $raw, true) ?? [];
                if (! empty($list)) {
                    break;
                }
            }
        }

        // Jika mapping lokal belum tersedia (mis. di server production),
        // ambil direktori dosen langsung dari PDA sekali lalu simpan sebagai cache.
        if ($list === []) {
            $list = $this->fetchLecturersListFromPda();

            if ($list !== []) {
                @file_put_contents(
                    storage_path('app/dosen_polines.json'),
                    json_encode($list, JSON_UNESCAPED_UNICODE)
                );
            }
        }

        $byNidn = [];
        $byName = [];

        foreach ($list as $item) {
            $slug = $item['slug'] ?? null;
            if (! $slug) {
                continue;
            }

            if (! empty($item['NIDN'])) {
                $byNidn[trim((string) $item['NIDN'])] = $slug;
            }

            $nama = strtolower(trim((string) ($item['Nama_dosen'] ?? '')));
            $clean = preg_replace('/\b(dr|ir|prof|s\.t|m\.t|s\.pd|m\.pd|s\.kom|m\.kom|s\.st|m\.eng|m\.sc|s\.si|m\.s\.i|ph\.d)\b/i', '', $nama);
            $clean = trim(preg_replace('/[.,]/', ' ', (string) $clean));
            $clean = preg_replace('/\s+/', ' ', (string) $clean);

            if ($clean !== '') {
                $byName[$clean] = $slug;
            }
        }

        $this->slugMapping = [
            'list' => $list,
            'by_nidn' => $byNidn,
            'by_name' => $byName,
        ];
    }

    /**
     * Sinkronkan portofolio Tridharma dari PDA Polines langsung ke database backend.
     *
     * @return array{success: bool, message: string, synced: array{penelitian: int, pengabdian: int, publikasi: int, hki: int}, errors: array<string>}
     */
    public function syncDosen(int|string $dosenId): array
    {
        $dosen = Dosen::find($dosenId);
        if (! $dosen) {
            return [
                'success' => false,
                'message' => "Dosen dengan ID [{$dosenId}] tidak ditemukan.",
                'synced' => ['penelitian' => 0, 'pengabdian' => 0, 'publikasi' => 0, 'hki' => 0],
                'errors' => ['Dosen tidak ditemukan'],
            ];
        }

        $slug = $this->resolvePdaSlug($dosen);
        if (! $slug) {
            return [
                'success' => false,
                'message' => "Profil PDA Polines tidak dapat ditemukan untuk dosen [{$dosen->nama_dosen}].",
                'synced' => ['penelitian' => 0, 'pengabdian' => 0, 'publikasi' => 0, 'hki' => 0],
                'errors' => ['Tidak dapat memetakan slug PDA'],
            ];
        }

        $pdaDetail = $this->fetchLecturerFromPda($slug);
        if (! $pdaDetail) {
            return [
                'success' => false,
                'message' => "Gagal mengambil data dari PDA Polines untuk profil [{$slug}].",
                'synced' => ['penelitian' => 0, 'pengabdian' => 0, 'publikasi' => 0, 'hki' => 0],
                'errors' => ['Koneksi ke pda.polines.ac.id gagal atau proteksi bot aktif'],
            ];
        }

        $this->syncAcademicAttributes($dosen, $pdaDetail);

        $synced = [
            'penelitian' => 0,
            'pengabdian' => 0,
            'publikasi' => 0,
            'hki' => 0,
        ];
        $errors = [];

        // Ambil ID jenis kegiatan & jenis luaran dinamis
        $idPenelitian = JenisKegiatan::where('nama_jenis_kegiatan', 'like', '%penelitian%')->value('id_jenis_kegiatan') ?? 1;
        $idPkm = JenisKegiatan::where('nama_jenis_kegiatan', 'like', '%pkm%')->value('id_jenis_kegiatan') ?? 2;
        $idJurnalScopus = JenisLuaran::where('nama_jenis_luaran', 'like', '%jurnal%')->where('indeks', 'Scopus')->value('id_jenis_luaran') ?? 2;
        $idJurnalSinta = JenisLuaran::where('nama_jenis_luaran', 'like', '%jurnal%')->where('indeks', 'Sinta')->value('id_jenis_luaran') ?? 3;
        $idProsiding = JenisLuaran::where('nama_jenis_luaran', 'like', '%prosiding%')->value('id_jenis_luaran') ?? 5;
        $idHki = JenisLuaran::where('nama_jenis_luaran', 'like', '%hki%')->value('id_jenis_luaran') ?? 7;

        // Kumpulan judul yang sudah tersimpan di database untuk menghindari duplikasi
        $existingKegiatan = Kegiatan::whereHas('anggotaKegiatan', function ($q) use ($dosen) {
            $q->where('id_dosen', $dosen->id_dosen);
        })->pluck('judul_kegiatan')
            ->map(fn ($j) => strtolower(trim((string) $j)))
            ->all();

        $existingLuaran = Luaran::where('id_dosen', $dosen->id_dosen)
            ->get()
            ->map(fn ($l) => strtolower(trim((string) ($l->nama_jurnal ?? ($l->nama_seminar ?? ($l->judul_hak_cipta ?? ($l->judul_buku ?? '')))))))
            ->filter()
            ->all();

        // 1. Sinkronisasi PENELITIAN
        foreach ($this->filterCurrentSemesterItems($pdaDetail['penelitian']) as $item) {
            $judul = trim((string) ($item['judul'] ?? ''));
            if ($judul === '' || in_array(strtolower($judul), $existingKegiatan, true)) {
                continue;
            }

            $tahun = (int) ($item['tahun_pelaksanaan'] ?? ($item['tahun_kegiatan'] ?? ($item['tahun_usulan'] ?? date('Y'))));
            if ($tahun < 1900 || $tahun > 2100) {
                $tahun = (int) date('Y');
            }

            try {
                DB::transaction(function () use ($dosen, $idPenelitian, $judul, $tahun, $item, &$synced, &$existingKegiatan) {
                    $kegiatan = Kegiatan::create([
                        'id_jenis_kegiatan' => $idPenelitian,
                        'judul_kegiatan' => $judul,
                        'tahun_usulan' => (int) ($item['tahun_usulan'] ?? $tahun),
                        'tahun_kegiatan' => (int) ($item['tahun_kegiatan'] ?? $tahun),
                        'tahun_pelaksanaan' => $tahun,
                        'status_kegiatan' => 'Selesai',
                    ]);

                    AnggotaKegiatan::create([
                        'id_kegiatan' => $kegiatan->id_kegiatan,
                        'jenis_anggota' => 'dosen',
                        'id_dosen' => $dosen->id_dosen,
                        'peran' => 'Ketua',
                    ]);

                    $synced['penelitian']++;
                    $existingKegiatan[] = strtolower($judul);
                });
            } catch (\Throwable $e) {
                $errors[] = "Gagal simpan penelitian [{$judul}]: ".$e->getMessage();
            }
        }

        // 2. Sinkronisasi PENGABDIAN (PkM)
        foreach ($this->filterCurrentSemesterItems($pdaDetail['pengabdian']) as $item) {
            $judul = trim((string) ($item['judul'] ?? ''));
            if ($judul === '' || in_array(strtolower($judul), $existingKegiatan, true)) {
                continue;
            }

            $tahun = (int) ($item['tahun'] ?? date('Y'));
            if ($tahun < 1900 || $tahun > 2100) {
                $tahun = (int) date('Y');
            }

            try {
                DB::transaction(function () use ($dosen, $idPkm, $judul, $tahun, $item, &$synced, &$existingKegiatan) {
                    $kegiatan = Kegiatan::create([
                        'id_jenis_kegiatan' => $idPkm,
                        'judul_kegiatan' => $judul,
                        'lokasi_kegiatan' => $item['lokasi'] ?? 'Semarang',
                        'tahun_usulan' => $tahun,
                        'tahun_kegiatan' => $tahun,
                        'tahun_pelaksanaan' => $tahun,
                        'status_kegiatan' => 'Selesai',
                    ]);

                    AnggotaKegiatan::create([
                        'id_kegiatan' => $kegiatan->id_kegiatan,
                        'jenis_anggota' => 'dosen',
                        'id_dosen' => $dosen->id_dosen,
                        'peran' => 'Ketua',
                    ]);

                    $synced['pengabdian']++;
                    $existingKegiatan[] = strtolower($judul);
                });
            } catch (\Throwable $e) {
                $errors[] = "Gagal simpan pengabdian [{$judul}]: ".$e->getMessage();
            }
        }

        // 3. Sinkronisasi PUBLIKASI
        foreach ($this->filterCurrentSemesterItems($pdaDetail['publikasi']) as $item) {
            $judul = trim((string) ($item['judul'] ?? ''));
            if ($judul === '' || in_array(strtolower($judul), $existingLuaran, true)) {
                continue;
            }

            $jenisPublikasi = strtolower(trim((string) ($item['jenis_publikasi'] ?? '')));
            $isProsiding = str_contains($jenisPublikasi, 'prosiding') || str_contains($jenisPublikasi, 'seminar');

            try {
                if ($isProsiding) {
                    Luaran::create([
                        'id_dosen' => $dosen->id_dosen,
                        'id_jenis_luaran' => $idProsiding,
                        'nama_seminar' => $judul,
                        'nama_prosiding' => ! empty($item['kategori_kegiatan']) ? substr((string) $item['kategori_kegiatan'], 0, 250) : 'Prosiding Seminar',
                    ]);
                } else {
                    $isScopus = str_contains($jenisPublikasi, 'internasional') || str_contains(strtolower((string) ($item['kategori_kegiatan'] ?? '')), 'scopus');
                    Luaran::create([
                        'id_dosen' => $dosen->id_dosen,
                        'id_jenis_luaran' => $isScopus ? $idJurnalScopus : $idJurnalSinta,
                        'nama_jurnal' => $judul,
                        'indeksasi' => $isScopus ? 'Scopus' : 'SINTA',
                    ]);
                }

                $synced['publikasi']++;
                $existingLuaran[] = strtolower($judul);
            } catch (\Throwable $e) {
                $errors[] = "Gagal simpan publikasi [{$judul}]: ".$e->getMessage();
            }
        }

        // 4. Sinkronisasi HKI
        foreach ($this->filterCurrentSemesterItems($pdaDetail['hki']) as $item) {
            $judul = trim((string) ($item['judul'] ?? ''));
            if ($judul === '' || in_array(strtolower($judul), $existingLuaran, true)) {
                continue;
            }

            try {
                Luaran::create([
                    'id_dosen' => $dosen->id_dosen,
                    'id_jenis_luaran' => $idHki,
                    'judul_hak_cipta' => $judul,
                    'jenis_hki' => ! empty($item['jenis']) ? (string) $item['jenis'] : 'Hak Cipta',
                    'status_hki' => 'Bersertifikat',
                ]);

                $synced['hki']++;
                $existingLuaran[] = strtolower($judul);
            } catch (\Throwable $e) {
                $errors[] = "Gagal simpan HKI [{$judul}]: ".$e->getMessage();
            }
        }

        $totalSynced = array_sum($synced);

        return [
            'success' => true,
            'message' => $totalSynced > 0
                ? "Berhasil menyinkronkan {$totalSynced} portofolio dari PDA Polines untuk [{$dosen->nama_dosen}]."
                : "Data Tridharma dosen [{$dosen->nama_dosen}] sudah mutakhir.",
            'synced' => $synced,
            'errors' => $errors,
        ];
    }

    /**
     * Impor seluruh riwayat penelitian & pengabdian (semua tahun) dari data PDA satu dosen.
     *
     * Dedup global per (jenis, judul, tahun pelaksanaan): kegiatan yang sudah ada hanya
     * ditambah anggota dosennya. Data list PDA tidak memuat ketua, sehingga peran
     * yang disimpan adalah "Anggota Dosen" (ketua dapat diisi manual lewat aplikasi).
     *
     * @param  array<string, mixed>  $pdaDetail  Hasil fetchLecturerFromPda().
     * @return array{penelitian: int, pengabdian: int, anggota_ditambahkan: int, dilewati: int}
     */
    public function syncKegiatanHistory(Dosen $dosen, array $pdaDetail): array
    {
        $result = ['penelitian' => 0, 'pengabdian' => 0, 'anggota_ditambahkan' => 0, 'dilewati' => 0];

        $jenisKegiatan = [
            'penelitian' => JenisKegiatan::where('nama_jenis_kegiatan', 'like', '%penelitian%')->value('id_jenis_kegiatan') ?? 1,
            'pengabdian' => JenisKegiatan::where('nama_jenis_kegiatan', 'like', '%pkm%')->value('id_jenis_kegiatan') ?? 2,
        ];

        foreach ($jenisKegiatan as $tipe => $idJenis) {
            foreach ($pdaDetail[$tipe] ?? [] as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $judul = trim((string) ($item['judul'] ?? ''));
                $tahun = $this->tahunKegiatanValid($item['tahun_pelaksanaan'] ?? $item['tahun'] ?? $item['tahun_kegiatan'] ?? $item['tahun_usulan'] ?? null);

                if ($judul === '' || $tahun === null) {
                    $result['dilewati']++;

                    continue;
                }

                try {
                    DB::transaction(function () use ($dosen, $tipe, $idJenis, $judul, $tahun, $item, &$result): void {
                        $kegiatan = Kegiatan::where('id_jenis_kegiatan', $idJenis)
                            ->where('tahun_pelaksanaan', $tahun)
                            ->whereRaw('LOWER(TRIM(judul_kegiatan)) = ?', [mb_strtolower($judul)])
                            ->first();

                        $baru = $kegiatan === null;

                        if ($baru) {
                            $kegiatan = Kegiatan::create(array_filter([
                                'id_jenis_kegiatan' => $idJenis,
                                'judul_kegiatan' => $judul,
                                'lokasi_kegiatan' => $tipe === 'pengabdian' ? ($item['lokasi'] ?? null) : null,
                                'tahun_usulan' => $this->tahunKegiatanValid($item['tahun_usulan'] ?? null) ?? $tahun,
                                'tahun_kegiatan' => $this->tahunKegiatanValid($item['tahun_kegiatan'] ?? null) ?? $tahun,
                                'tahun_pelaksanaan' => $tahun,
                                'status_kegiatan' => $this->statusDariTahun($tahun),
                                'afiliasi' => $tipe === 'penelitian' ? ($item['afiliasi'] ?? null) : null,
                            ], fn (mixed $value): bool => $value !== null && $value !== ''));
                            $result[$tipe]++;
                        }

                        $sudahAnggota = AnggotaKegiatan::where('id_kegiatan', $kegiatan->id_kegiatan)
                            ->where('id_dosen', $dosen->id_dosen)
                            ->exists();

                        if (! $sudahAnggota) {
                            AnggotaKegiatan::create([
                                'id_kegiatan' => $kegiatan->id_kegiatan,
                                'jenis_anggota' => 'dosen',
                                'id_dosen' => $dosen->id_dosen,
                                'peran' => 'Anggota Dosen',
                            ]);

                            if (! $baru) {
                                $result['anggota_ditambahkan']++;
                            }
                        }
                    });
                } catch (\Throwable $e) {
                    $result['dilewati']++;
                    Log::warning("Gagal impor {$tipe} [{$judul}] untuk dosen {$dosen->id_dosen}: ".$e->getMessage());
                }
            }
        }

        return $result;
    }

    private function tahunKegiatanValid(mixed $value): ?int
    {
        if (! is_scalar($value) || ! is_numeric($value)) {
            return null;
        }

        $tahun = (int) $value;

        return $tahun >= 1990 && $tahun <= (int) now()->format('Y') + 1 ? $tahun : null;
    }

    private function statusDariTahun(int $tahun): string
    {
        $sekarang = (int) now()->format('Y');

        return match (true) {
            $tahun < $sekarang => 'Selesai',
            $tahun === $sekarang => 'Berjalan',
            default => 'Pengajuan',
        };
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array<int, array<string, mixed>>
     */
    private function filterCurrentSemesterItems(array $items): array
    {
        [$semesterStart, $semesterEnd] = $this->currentSemesterWindow();

        return array_values(array_filter(
            $items,
            fn (mixed $item): bool => is_array($item)
                && $this->isCurrentSemesterItem($item, $semesterStart, $semesterEnd)
        ));
    }

    /**
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function currentSemesterWindow(): array
    {
        $now = CarbonImmutable::now();

        if ($now->month >= 8) {
            $start = $now->startOfYear()->month(8)->startOfDay();
        } elseif ($now->month === 1) {
            $start = $now->subYear()->startOfYear()->month(8)->startOfDay();
        } else {
            $start = $now->startOfYear()->month(2)->startOfDay();
        }

        return [$start, $start->addMonths(6)];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function isCurrentSemesterItem(array $item, CarbonImmutable $semesterStart, CarbonImmutable $semesterEnd): bool
    {
        $currentTerm = $semesterStart->month === 8 ? 'ganjil' : 'genap';
        $hasActiveSemesterMarker = false;

        foreach (['semester_aktif', 'semester'] as $semesterKey) {
            $value = $item[$semesterKey] ?? null;
            if (! is_scalar($value) || trim((string) $value) === '') {
                continue;
            }

            if ($semesterKey === 'semester_aktif'
                && (is_bool($value) || (is_numeric($value) && in_array((int) $value, [0, 1], true)))) {
                if (! (bool) $value) {
                    return false;
                }

                $hasActiveSemesterMarker = true;

                continue;
            }

            $normalized = strtolower(trim((string) $value));
            $term = match (true) {
                preg_match('/ganjil|gasal|odd|semester\s*1/', $normalized) === 1,
                $normalized === '1' => 'ganjil',
                preg_match('/genap|even|semester\s*2/', $normalized) === 1,
                $normalized === '2' => 'genap',
                default => null,
            };

            if ($term !== null) {
                if ($term !== $currentTerm) {
                    return false;
                }

                $hasActiveSemesterMarker = true;

                continue;
            }

            if ($semesterKey === 'semester_aktif') {
                if (in_array($normalized, ['false', '0', 'no', 'tidak', 'inactive'], true)) {
                    return false;
                }

                if (in_array($normalized, ['true', 'yes', 'ya', 'aktif', 'active', 'berjalan', 'current'], true)) {
                    $hasActiveSemesterMarker = true;
                }
            }
        }

        $yearValues = [];
        foreach ([
            'tahun_ajaran',
            'tahun_pelajaran',
            'academic_year',
            'semester_aktif',
            'semester',
            'tahun_pelaksanaan',
            'tahun_kegiatan',
            'tahun_usulan',
            'tahun_terbit',
            'tahun',
            'year',
        ] as $yearKey) {
            $value = $item[$yearKey] ?? null;
            if (! is_scalar($value)) {
                continue;
            }

            preg_match_all('/(?<!\d)(?:19|20)\d{2}(?!\d)/', (string) $value, $matches);
            foreach ($matches[0] as $year) {
                $yearValues[] = (int) $year;
            }
        }

        $academicYears = [$semesterStart->year, $semesterEnd->subDay()->year];
        if ($yearValues !== [] && array_intersect($yearValues, $academicYears) === []) {
            return false;
        }

        foreach ([
            'tanggal_pelaksanaan',
            'tanggal_kegiatan',
            'tanggal_mulai',
            'tanggal_terbit',
            'tanggal_publikasi',
            'tanggal_pendaftaran',
            'tanggal',
            'date',
        ] as $dateKey) {
            $value = $item[$dateKey] ?? null;
            if (! is_scalar($value) || trim((string) $value) === '') {
                continue;
            }

            $dateValue = trim((string) $value);
            if (preg_match('/^(?:19|20)\d{2}$/', $dateValue) === 1) {
                return in_array((int) $dateValue, $academicYears, true);
            }

            try {
                $date = CarbonImmutable::parse($dateValue);
            } catch (\Throwable) {
                continue;
            }

            return $date->greaterThanOrEqualTo($semesterStart)
                && $date->lessThan($semesterEnd);
        }

        return ($yearValues !== [] && array_intersect($yearValues, $academicYears) !== [])
            || $hasActiveSemesterMarker;
    }

    /**
     * @param  array<string, mixed>  $pdaDetail
     */
    private function syncAcademicAttributes(Dosen $dosen, array $pdaDetail): void
    {
        $attributes = [];

        $jabatan = $pdaDetail['jabatan'] ?? null;
        if (is_string($jabatan) && trim($jabatan) !== '') {
            $jabatan = JabatanAkademik::where('nama_jabatan', trim($jabatan))->first();
            if ($jabatan && $jabatan->id_jabatan !== $dosen->id_jabatan) {
                $attributes['id_jabatan'] = $jabatan->id_jabatan;
            }
        }

        $pendidikanLevel = $this->highestEducationLevel($pdaDetail['pendidikan'] ?? null);
        if ($pendidikanLevel !== null) {
            $pendidikan = Pendidikan::where('jenjang', $pendidikanLevel)
                ->orderByDesc('tahun_lulus')
                ->first();
            if ($pendidikan && $pendidikan->id_pendidikan !== $dosen->id_pendidikan) {
                $attributes['id_pendidikan'] = $pendidikan->id_pendidikan;
            }
        }

        $sertifikasi = $pdaDetail['sertifikasi_dosen'] ?? null;
        if (is_bool($sertifikasi)) {
            $sertifikasi = $sertifikasi ? 'Tersertifikasi' : 'Belum Tersertifikasi';
        }
        if (is_scalar($sertifikasi) && trim((string) $sertifikasi) !== '') {
            $sertifikasi = trim((string) $sertifikasi);
            if ($sertifikasi !== $dosen->sertifikasi) {
                $attributes['sertifikasi'] = $sertifikasi;
            }
        }

        if ($attributes === []) {
            return;
        }

        DB::transaction(function () use ($dosen, $attributes): void {
            $dosen->update($attributes);

            if ($dosen->wasChanged(['id_jabatan', 'id_pendidikan', 'sertifikasi'])) {
                $dosen->recordHistory('PDA');
            }
        });
    }

    private function highestEducationLevel(mixed $education): ?string
    {
        $educationValues = [];
        if (is_array($education)) {
            array_walk_recursive($education, function (mixed $value) use (&$educationValues): void {
                if (is_scalar($value)) {
                    $educationValues[] = (string) $value;
                }
            });
        } elseif (is_scalar($education)) {
            $educationValues[] = (string) $education;
        }

        $educationText = implode(' ', $educationValues);
        $levels = [];

        if (preg_match_all('/\bS[\s-]*([123])\b/i', $educationText, $matches)) {
            $levels = array_merge($levels, array_map(fn (string $level): string => 'S'.$level, $matches[1]));
        }
        if (preg_match('/doktor|doctor|ph\.?d/i', $educationText) === 1) {
            $levels[] = 'S3';
        } elseif (preg_match('/magister|master/i', $educationText) === 1) {
            $levels[] = 'S2';
        } elseif (preg_match('/sarjana|bachelor/i', $educationText) === 1) {
            $levels[] = 'S1';
        }

        if ($levels === []) {
            return null;
        }

        usort($levels, fn (string $left, string $right): int => (int) substr($right, 1) <=> (int) substr($left, 1));

        return $levels[0];
    }
}
