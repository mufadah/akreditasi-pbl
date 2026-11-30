<?php

namespace App\Http\Controllers\Api;

use App\Http\Concerns\HandlesTridharmaQueries;
use App\Http\Controllers\Controller;
use App\Http\Concerns\HasTridharmaResponse;
use App\Models\AnggotaKegiatan;
use App\Models\Dosen;
use App\Models\JabatanAkademik;
use App\Models\Kegiatan;
use App\Models\KerjaSama;
use App\Models\Luaran;
use App\Models\PendanaanKegiatan;
use App\Models\Penelitian;
use App\Models\Pkm;
use App\Models\Publikasi;
use App\Services\K1ApiService;
use App\Services\TridharmaAkreditasiService;
use App\Support\TridharmaData;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class StatistikController extends Controller
{
    use HandlesTridharmaQueries;
    use HasTridharmaResponse;

    public function __construct(private readonly TridharmaAkreditasiService $akreditasiService)
    {
    }

    // Helper format response JSON standar
    private function respond(bool $success, int $code, string $message, mixed $data = null, ?array $meta = null): JsonResponse
    {
        $payload = [
            'success' => $success,
            'code' => $code,
            'message' => $message,
            'data' => $data,
        ];

        if ($meta !== null) {
            $payload['meta'] = $meta;
        }

        return response()->json($payload, $code);
    }

    // Statistik demografi, status, jabatan, dan jenjang pendidikan dosen
    public function dosenStatistik(): JsonResponse
    {
        $totalDosen = Dosen::count();
        $totalAktif = Dosen::where('status_dosen', 'DTPS')->count();

        $sebaranStatus = Dosen::select('status_dosen', DB::raw('count(*) as total'))
            ->groupBy('status_dosen')
            ->pluck('total', 'status_dosen');

        $sebaranJabatan = JabatanAkademik::withCount([
            'dosen' => fn ($q) => $q->whereNull('deleted_at'),
        ])
            ->get()
            ->map(fn ($j) => [
                'id_jabatan' => $j->id_jabatan,
                'nama_jabatan' => $j->nama_jabatan,
                'total_dosen' => $j->dosen_count,
            ]);

        $sebaranPendidikan = DB::table('dosen')
            ->join('pendidikan', 'dosen.id_pendidikan', '=', 'pendidikan.id_pendidikan')
            ->whereNull('dosen.deleted_at')
            ->select('pendidikan.jenjang', DB::raw('count(dosen.id_dosen) as total_dosen'))
            ->groupBy('pendidikan.jenjang')
            ->orderBy('pendidikan.jenjang')
            ->get();

        return $this->respond(true, 200, 'Statistik data dosen berhasil dihitung.', [
            'total_dosen' => $totalDosen,
            'total_aktif' => $totalAktif,
            'sebaran_status' => $sebaranStatus,
            'sebaran_jabatan' => $sebaranJabatan,
            'sebaran_pendidikan' => $sebaranPendidikan,
        ]);
    }

    // Ringkasan Tridharma untuk API Akreditasi. Path lama /v1/tridharma/summary
    // tetap didukung; alias /tridharma-summary mengikuti kontrak lampiran.
    public function tridharmaSummary(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id_prodi' => ['nullable', 'string', 'max:100'],
            'tahun' => ['nullable', 'integer', 'digits:4'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'is_simulation' => ['nullable', function ($attribute, $value, $fail) {
                if (! in_array(mb_strtolower((string) $value), ['true', 'false', '1', '0'], true)) {
                    $fail(' is_simulation harus true atau false.');
                }
            }],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'code' => 422,
                'message' => 'Validasi gagal.',
                'data' => $validator->errors(),
            ], 422);
        }

        $tahun = $request->filled('tahun') ? (int) $request->query('tahun') : null;
        $prodiParam = $request->filled('id_prodi') ? trim((string) $request->query('id_prodi')) : null;
        // ID numerik dipertahankan sebagai int agar kompatibel dengan kontrak lama;
        // teks prodi tetap diterima untuk data yang belum punya id_prodi kanonik.
        $idProdi = $prodiParam !== null && is_numeric($prodiParam) ? (int) $prodiParam : $prodiParam;
        $prodiFilter = function ($q) use ($idProdi) {
            $q->where(function ($w) use ($idProdi) {
                $w->where('id_prodi', $idProdi)
                    ->orWhere('prodi', 'like', '%'.$idProdi.'%');
            });
        };

        // 1. Kegiatan Penelitian dan PkM dari tabel terunifikasi
        $kegiatanQuery = Kegiatan::query();

        if ($tahun) {
            $kegiatanQuery->where(function ($q) use ($tahun) {
                $q->where('tahun_kegiatan', $tahun)
                    ->orWhere('tahun_pelaksanaan', $tahun)
                    ->orWhere('tahun_usulan', $tahun);
            });
        }

        if ($idProdi) {
            $kegiatanQuery->whereHas('anggota.dosen', $prodiFilter);
        }

        $penelitianQuery = (clone $kegiatanQuery)->whereHas('jenisKegiatan', function ($q) {
            $q->whereRaw('LOWER(nama_jenis_kegiatan) LIKE ?', ['%penelitian%']);
        });

        $pkmQuery = (clone $kegiatanQuery)->whereHas('jenisKegiatan', function ($q) {
            $q->whereRaw('LOWER(nama_jenis_kegiatan) LIKE ?', ['%pkm%'])
                ->orWhereRaw('LOWER(nama_jenis_kegiatan) LIKE ?', ['%pengabdian%']);
        });

        $totalPenelitian = (clone $penelitianQuery)->count();
        $penelitianByStatus = (clone $penelitianQuery)
            ->select('status_kegiatan', DB::raw('count(*) as total'))
            ->groupBy('status_kegiatan')
            ->pluck('total', 'status_kegiatan');

        $totalPkm = (clone $pkmQuery)->count();
        $pkmByStatus = (clone $pkmQuery)
            ->select('status_kegiatan', DB::raw('count(*) as total'))
            ->groupBy('status_kegiatan')
            ->pluck('total', 'status_kegiatan');

        $hitungMahasiswa = function ($query) {
            return (clone $query)->whereHas('anggota', function ($q) {
                $q->whereRaw('LOWER(jenis_anggota) = ?', ['mahasiswa'])
                    ->orWhereNotNull('id_mahasiswa');
            })->get(['id_kegiatan'])->unique('id_kegiatan')->count();
        };

        $mahasiswaPenelitian = $hitungMahasiswa($penelitianQuery);
        $mahasiswaPkm = $hitungMahasiswa($pkmQuery);
        $penelitianIds = (clone $penelitianQuery)->pluck('id_kegiatan');
        $pkmIds = (clone $pkmQuery)->pluck('id_kegiatan');

        // 2. Luaran unified (jurnal, prosiding, buku, HKI, produk)
        $luaranQuery = Luaran::query();

        if ($tahun) {
            $luaranQuery->where(function ($q) use ($tahun) {
                $q->where('luaran.tahun_terbit', $tahun)
                    ->orWhereYear('luaran.tanggal_terbit', $tahun)
                    ->orWhereYear('luaran.tanggal_seminar', $tahun)
                    ->orWhereYear('luaran.tanggal_pendaftaran_hki', $tahun)
                    ->orWhereYear('luaran.tanggal_terbit_sertifikat_hki', $tahun)
                    ->orWhereYear('luaran.tanggal_pembuatan', $tahun)
                    ->orWhereYear('luaran.created_at', $tahun);
            });
        }

        if ($idProdi) {
            $luaranQuery->whereHas('dosen', $prodiFilter);
        }

        $luaran = (clone $luaranQuery)->with(['jenisLuaran', 'evidence'])->get();
        $totalLuaran = $luaran->count();
        $luaranByJenis = $luaran->countBy(fn (Luaran $item) => $item->jenisLuaran?->nama_jenis_luaran ?? 'Lainnya');

        // Fallback data lama hanya bila tabel terunifikasi masih kosong
        $legacyUsed = false;
        if ($totalPenelitian === 0 && $totalPkm === 0 && $totalLuaran === 0) {
            $hasLegacy = Schema::hasTable('penelitian')
                && Schema::hasTable('pkm')
                && Schema::hasTable('publikasi');

            if ($hasLegacy) {
                $legacyPenelitian = Penelitian::when($tahun, fn ($q) => $q->where('tahun', $tahun));
                $legacyPkm = Pkm::when($tahun, fn ($q) => $q->where('tahun', $tahun));
                $legacyPublikasi = Publikasi::when($tahun, fn ($q) => $q->where('tahun', $tahun));

                if ($legacyPenelitian->exists() || $legacyPkm->exists() || $legacyPublikasi->exists()) {
                    $totalPenelitian = (clone $legacyPenelitian)->count();
                    $penelitianByStatus = (clone $legacyPenelitian)->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status');
                    $totalPkm = (clone $legacyPkm)->count();
                    $pkmByStatus = (clone $legacyPkm)->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status');
                    $totalLuaran = (clone $legacyPublikasi)->count();
                    $legacyUsed = true;
                }
            }
        }

        // 3. Dosen, kerja sama, dan pendanaan/hibah
        $dosenQuery = Dosen::query();
        if ($idProdi) {
            $dosenQuery->where($prodiFilter);
        }
        $totalDosen = $dosenQuery->count();

        $kerjaSamaQuery = KerjaSama::query();
        if ($tahun) {
            $kerjaSamaQuery->where(function ($q) use ($tahun) {
                $q->where('tahun', $tahun)
                    ->orWhereYear('tanggal_mulai', $tahun)
                    ->orWhereYear('tanggal_selesai', $tahun);
            });
        }
        if ($idProdi) {
            $kerjaSamaQuery->whereHas('dosen', $prodiFilter);
        }

        $totalKerjaSama = (clone $kerjaSamaQuery)->count();
        $kerjaSamaAktif = (clone $kerjaSamaQuery)
            ->whereRaw('LOWER(status) = ?', ['aktif'])
            ->where(function ($q) {
                $q->whereNull('tanggal_selesai')
                    ->orWhere('tanggal_selesai', '>=', now()->toDateString());
            })
            ->count();
        $kerjaSamaByKategori = (clone $kerjaSamaQuery)
            ->get()
            ->countBy(fn (KerjaSama $item) => TridharmaData::presentKerjaSama($item)['kategori_kerja_sama']);

        $pendanaanQuery = PendanaanKegiatan::query()->whereHas('kegiatan', function ($q) use ($tahun, $idProdi, $prodiFilter) {
            if ($tahun) {
                $q->where(function ($w) use ($tahun) {
                    $w->where('tahun_kegiatan', $tahun)
                        ->orWhere('tahun_pelaksanaan', $tahun)
                        ->orWhere('tahun_usulan', $tahun);
                });
            }
            if ($idProdi) {
                $q->whereHas('anggota.dosen', $prodiFilter);
            }
        });
        $pendanaan = $pendanaanQuery->with('kegiatan.jenisKegiatan')->get();
        $pendanaanIds = $pendanaan->pluck('id_kegiatan')->unique()->values();
        $tingkatDanaByKategori = $pendanaan->countBy(fn (PendanaanKegiatan $item) => TridharmaData::normalizeTingkatDana($item->tingkat_dana ?? $item->jenis_pendanaan));

        $teksPendanaan = fn (PendanaanKegiatan $item) => Str::lower(implode(' ', [
            (string) $item->sumber_dana,
            (string) $item->jenis_pendanaan,
            (string) $item->jenis_kegiatan,
        ]));

        $hibahNasionalBima = $pendanaan
            ->filter(fn (PendanaanKegiatan $item) => TridharmaData::normalizeTingkatDana($item->tingkat_dana ?? $item->jenis_pendanaan) === 'nasional'
                && str_contains($teksPendanaan($item), 'hibah'))
            ->pluck('id_kegiatan')->unique()->count();

        $hibahInternalPolines = $pendanaan
            ->filter(fn (PendanaanKegiatan $item) => TridharmaData::normalizeTingkatDana($item->tingkat_dana ?? $item->jenis_pendanaan) === 'internal'
                && str_contains($teksPendanaan($item), 'hibah'))
            ->pluck('id_kegiatan')->unique()->count();

        $mandiriIds = $pendanaan
            ->filter(fn (PendanaanKegiatan $item) => str_contains($teksPendanaan($item), 'mandiri'))
            ->pluck('id_kegiatan')->unique();

        $hitungMandiri = function ($ids) use ($pendanaanIds, $mandiriIds) {
            return collect($ids)->filter(function ($id) use ($pendanaanIds, $mandiriIds) {
                if (! $pendanaanIds->contains($id)) {
                    return true;
                }

                return $mandiriIds->contains($id);
            })->count();
        };

        // 4. Publikasi dan HKI dengan kategori yang diminta K3
        $publikasi = $luaran->filter(fn (Luaran $item) => in_array(
            TridharmaData::kategoriPublikasi($item),
            TridharmaData::KATEGORI_PUBLIKASI,
            true,
        ));
        $publikasiByKategori = $publikasi->countBy(fn (Luaran $item) => TridharmaData::kategoriPublikasi($item));

        $jurnalScopus = $publikasi
            ->filter(fn (Luaran $item) => TridharmaData::kategoriPublikasi($item) === 'internasional_bereputasi'
                || str_contains(Str::lower((string) $item->indeksasi), 'scopus'))
            ->count();

        $jurnalSinta = $publikasi
            ->filter(fn (Luaran $item) => TridharmaData::kategoriPublikasi($item) === 'nasional_terakreditasi'
                || str_contains(Str::lower((string) $item->indeksasi), 'sinta'))
            ->count();

        $prosidingIeee = $publikasi
            ->filter(fn (Luaran $item) => TridharmaData::kategoriPublikasi($item) === 'prosiding')
            ->count();

        $bukuIsbn = $luaran
            ->filter(fn (Luaran $item) => filled($item->judul_buku) && filled($item->isbn))
            ->count();

        $hki = $luaran->filter(function (Luaran $item) {
            $namaJenis = Str::lower((string) ($item->jenisLuaran?->nama_jenis_luaran ?? ''));

            return TridharmaData::kategoriHki($item) !== null
                || str_contains($namaJenis, 'hki')
                || str_contains($namaJenis, 'hak cipta');
        });
        $hkiByKategori = $hki->countBy(fn (Luaran $item) => TridharmaData::kategoriHki($item) ?? 'lainnya');

        $patenTerdaftar = $hki
            ->filter(fn (Luaran $item) => TridharmaData::kategoriHki($item) === 'paten'
                && (filled($item->nomor_pendaftaran_hki) || filled($item->nomor_sertifikat_hki)))
            ->count();

        $hakCiptaKomputer = $hki
            ->filter(fn (Luaran $item) => TridharmaData::kategoriHki($item) === 'hak_cipta')
            ->count();

        $grandTotal = $totalPenelitian + $totalPkm + $totalLuaran;

        // Agregasi kanonik dari service QA melengkapi field yang tidak dihitung inline.
        $summary = $this->akreditasiService->summary([
            'id_prodi' => $idProdi,
            'tahun' => $tahun,
        ]);

        $data = array_replace_recursive([
            'filter_tahun' => $tahun,
            'filter_id_prodi' => $idProdi,
            'kegiatan' => [
                'total' => $totalPenelitian + $totalPkm,
                'penelitian' => [
                    'total' => $totalPenelitian,
                    'by_status' => [
                        'berjalan' => $penelitianByStatus['Berjalan'] ?? 0,
                        'selesai' => $penelitianByStatus['Selesai'] ?? 0,
                        'usulan' => $penelitianByStatus['Usulan'] ?? 0,
                        'lainnya' => $penelitianByStatus->except(['Berjalan', 'Selesai', 'Usulan'])->sum(),
                    ],
                ],
                'pkm' => [
                    'total' => $totalPkm,
                    'by_status' => [
                        'berjalan' => $pkmByStatus['Berjalan'] ?? 0,
                        'selesai' => $pkmByStatus['Selesai'] ?? 0,
                        'usulan' => $pkmByStatus['Usulan'] ?? 0,
                        'lainnya' => $pkmByStatus->except(['Berjalan', 'Selesai', 'Usulan'])->sum(),
                    ],
                ],
            ],
            'dosen' => [
                'total' => $totalDosen,
            ],
            'luaran' => [
                'total' => $totalLuaran,
                'by_jenis' => $luaranByJenis,
            ],
            'hibah' => [
                'total' => $pendanaanIds->count(),
                'by_tingkat' => $tingkatDanaByKategori,
            ],
            'kerja_sama' => [
                'total' => $totalKerjaSama,
                'aktif' => $kerjaSamaAktif,
                'by_kategori' => $kerjaSamaByKategori,
            ],
            // Kompatibilitas respons lama
            'penelitian' => [
                'total' => $totalPenelitian,
                'by_status' => [
                    'berjalan' => $penelitianByStatus['Berjalan'] ?? 0,
                    'selesai' => $penelitianByStatus['Selesai'] ?? 0,
                    'lainnya' => $penelitianByStatus->except(['Berjalan', 'Selesai'])->sum(),
                ],
                'total_kegiatan' => $totalPenelitian,
                'melibatkan_mahasiswa' => $mahasiswaPenelitian,
                'hibah_nasional_bima' => $hibahNasionalBima,
                'hibah_internal_polines' => $hibahInternalPolines,
                'mandiri' => $hitungMandiri($penelitianIds),
            ],
            'pkm' => [
                'total' => $totalPkm,
                'by_status' => [
                    'berjalan' => $pkmByStatus['Berjalan'] ?? 0,
                    'selesai' => $pkmByStatus['Selesai'] ?? 0,
                    'lainnya' => $pkmByStatus->except(['Berjalan', 'Selesai'])->sum(),
                ],
                'total_kegiatan' => $totalPkm,
                'melibatkan_mahasiswa' => $mahasiswaPkm,
                'hibah_pkm_nasional' => $hibahNasionalBima,
                'hibah_internal' => $hibahInternalPolines,
                'mandiri' => $hitungMandiri($pkmIds),
            ],
            'publikasi' => [
                'total' => $publikasi->count(),
                'by_kategori' => $publikasiByKategori,
                'jurnal_internasional_scopus' => $jurnalScopus,
                'jurnal_nasional_sinta' => $jurnalSinta,
                'prosiding_seminar_ieee' => $prosidingIeee,
                'buku_isbn' => $bukuIsbn,
            ],
            'hki' => [
                'total' => $hki->count(),
                'by_kategori' => $hkiByKategori,
                'paten_terdaftar' => $patenTerdaftar,
                'hak_cipta_program_komputer' => $hakCiptaKomputer,
            ],
            'kerjasama_dudika_aktif' => $kerjaSamaAktif,
            'grand_total' => $grandTotal,
        ], $summary);

        $meta = $this->metaForSummary($request);
        $meta['source'] = $legacyUsed ? 'legacy_fallback' : 'unified';
        $meta['id_prodi'] = $idProdi;
        $meta['tahun'] = $tahun;
        $meta['endpoint_alias'] = '/api/tridharma-summary';

        return $this->respond(true, 200, 'Ringkasan kegiatan Tridharma berhasil dihitung.', $data, $meta);
    }


    // Ambil daftar kerja sama yang masih aktif
    public function kerjasamaAktif(Request $request): JsonResponse
    {
        $today = Carbon::today()->toDateString();

        // Query kerja sama aktif dengan filter status 'Aktif' atau tanggal selesai >= hari ini
        $query = KerjaSama::with(['mitra', 'jenisKerjaSama', 'dosen'])
            ->where(function ($q) use ($today) {
                $q->whereRaw('LOWER(status) = ?', ['aktif'])
                    ->orWhereNull('tanggal_selesai')
                    ->orWhere('tanggal_selesai', '>=', $today);
            });

        // Filter pencarian judul, nomor dokumen, atau nama mitra
        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('judul_kerja_sama', 'like', "%{$search}%")
                    ->orWhere('nomor_dokumen', 'like', "%{$search}%")
                    ->orWhere('jenis_dokumen', 'like', "%{$search}%")
                    ->orWhereHas('mitra', function ($m) use ($search) {
                        $m->where('nama_instansi', 'like', "%{$search}%")
                            ->orWhere('nama_mitra', 'like', "%{$search}%");
                    });
            });
        }

        $totalAktif = (clone $query)->count();

        // Paginasi data berdasarkan tanggal selesai terdekat
        $perPage = $request->integer('per_page', 10);
        $paginated = $query->orderBy('tanggal_selesai', 'asc')->paginate($perPage);

        return $this->respond(true, 200, 'Daftar kerja sama aktif berhasil diambil.', [
            'total_aktif' => $totalAktif,
            'kerjasama' => $paginated,
        ]);
    }

    // TUGAS 7: Kalkulasi Rasio Dosen : Mahasiswa via API K1 & Sebaran Jabatan
    public function rasioDosenMahasiswa(Request $request, K1ApiService $k1): JsonResponse
    {
        $tahun = $request->query('tahun', date('Y'));
        $prodi = $request->query('prodi', 'Teknologi Rekayasa Komputer');

        $totalDtps = Dosen::where('status_dosen', 'DTPS')->whereNull('deleted_at')->count();
        $totalDosenAktif = Dosen::whereNull('deleted_at')->count();

        $dataK1 = $k1->getStatistikMahasiswa(['tahun' => $tahun, 'prodi' => $prodi]);
        $totalMahasiswa = $dataK1['total_mahasiswa'] ?? null;

        $rasio = null;

        if ($totalMahasiswa !== null && $totalDtps > 0) {
            $rasio = round($totalMahasiswa / $totalDtps, 2);
            $statusRasio = 'Tersedia';
        } elseif ($totalDtps === 0) {
            $statusRasio = 'Peringatan: Belum ada data Dosen DTPS di database untuk menghitung rasio.';
        } else {
            $statusRasio = 'Peringatan: Data mahasiswa dari API K1 belum tersedia.';
        }

        $sebaranJabatan = JabatanAkademik::withCount(['dosen' => fn ($q) => $q->whereNull('deleted_at')])
            ->get()
            ->map(fn ($j) => [
                'nama_jabatan' => $j->nama_jabatan,
                'total_dosen' => $j->dosen_count,
            ]);

        return $this->respond(true, 200, 'Kalkulasi rasio dosen:mahasiswa dan sebaran jabatan berhasil diambil.', [
            'tahun' => (int) $tahun,
            'program_studi' => $prodi,
            'total_mahasiswa_k1' => $totalMahasiswa,
            'total_dtps' => $totalDtps,
            'total_dosen_aktif' => $totalDosenAktif,
            'rasio_dosen_mahasiswa' => $rasio,
            'status_rasio' => $statusRasio,
            'sebaran_jabatan' => $sebaranJabatan,
        ]);
    }

    // TUGAS 8: Kalkulasi Produktivitas Dosen (Rata-rata Tridharma per Dosen DTPS)
    public function produktivitasDosen(Request $request): JsonResponse
    {
        $tahun = $request->query('tahun');

        $dtpsQuery = Dosen::where('status_dosen', 'DTPS')->whereNull('deleted_at');
        $totalDtps = $dtpsQuery->count();

        $penelitianQuery = Kegiatan::whereHas('jenisKegiatan', fn ($q) => $q->where('nama_jenis_kegiatan', 'Penelitian'));
        $pkmQuery = Kegiatan::whereHas('jenisKegiatan', fn ($q) => $q->where('nama_jenis_kegiatan', 'PkM'));
        $luaranQuery = Luaran::query();

        if ($tahun) {
            $penelitianQuery->where('tahun_kegiatan', $tahun);
            $pkmQuery->where('tahun_kegiatan', $tahun);
            $luaranQuery->whereYear('created_at', $tahun);
        }

        $totalPenelitian = $penelitianQuery->count();
        $totalPkm = $pkmQuery->count();
        $totalLuaran = $luaranQuery->count();

        $rataPenelitian = $totalDtps > 0 ? round($totalPenelitian / $totalDtps, 2) : 0;
        $rataPkm = $totalDtps > 0 ? round($totalPkm / $totalDtps, 2) : 0;
        $rataLuaran = $totalDtps > 0 ? round($totalLuaran / $totalDtps, 2) : 0;
        $skorTotal = round($rataPenelitian + $rataPkm + $rataLuaran, 2);

        $dosenList = Dosen::where('status_dosen', 'DTPS')
            ->whereNull('deleted_at')
            ->withCount(['luaran'])
            ->get()
            ->map(fn ($d) => [
                'id_dosen' => $d->id_dosen,
                'nama_dosen' => $d->nama_dosen,
                'nidn' => $d->nidn,
                'jumlah_luaran' => $d->luaran_count,
            ]);

        return $this->respond(true, 200, 'Kalkulasi produktivitas dosen berhasil dihitung.', [
            'tahun' => $tahun ? (int) $tahun : 'Semua Periode',
            'total_dtps' => $totalDtps,
            'rata_penelitian_dtps' => $rataPenelitian,
            'rata_pkm_dtps' => $rataPkm,
            'rata_luaran_dtps' => $rataLuaran,
            'skor_produktivitas_avg' => $skorTotal,
            'daftar_dosen' => $dosenList,
        ]);
    }

    public function trenTriDharma(Request $request): JsonResponse
    {
        $ts = (int) $request->query('ts', date('Y'));
        $n = (int) $request->query('rentang', 4);

        $tren = [];

        for ($i = $n; $i >= 0; $i--) {
            $tahunHitung = $ts - $i;
            $label = $i === 0 ? 'TS' : "TS-{$i}";

            $penelitian = Kegiatan::whereHas('jenisKegiatan', fn ($q) => $q->where('nama_jenis_kegiatan', 'Penelitian'))
                ->where('tahun_kegiatan', $tahunHitung)->count();
            $pkm = Kegiatan::whereHas('jenisKegiatan', fn ($q) => $q->where('nama_jenis_kegiatan', 'PkM'))
                ->where('tahun_kegiatan', $tahunHitung)->count();
            $luaran = Luaran::whereYear('created_at', $tahunHitung)->count();
            $kerjaSama = KerjaSama::whereYear('tanggal_mulai', '<=', $tahunHitung)
                ->where(function ($q) use ($tahunHitung) {
                    $q->whereNull('tanggal_selesai')
                        ->orWhereYear('tanggal_selesai', '>=', $tahunHitung);
                })
                ->count();

            $tren[] = [
                'label' => $label,
                'tahun' => $tahunHitung,
                'penelitian' => $penelitian,
                'pkm' => $pkm,
                'luaran' => $luaran,
                'kerjasama' => $kerjaSama,
                'total' => $penelitian + $pkm + $luaran,
            ];
        }

        return $this->respond(true, 200, 'Analitik tren TS sampai TS-n berhasil dihitung.', [
            'tahun_sekarang' => $ts,
            'rentang_tahun' => $n,
            'tren_data' => $tren,
        ]);
    }

    // Endpoint Dashboard Terpadu (4 Tab Sesuai Flowchart 14)
    public function dashboard(Request $request, K1ApiService $k1): JsonResponse
    {
        $tab = $request->query('tab', 'ringkasan');

        return match ($tab) {
            'produktivitas' => $this->produktivitasDosen($request),
            'rasio_jabatan' => $this->rasioDosenMahasiswa($request, $k1),
            'tren' => $this->trenTriDharma($request),
            default => $this->tridharmaSummary($request),
        };
    }
}