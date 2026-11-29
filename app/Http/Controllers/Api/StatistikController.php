<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Concerns\HasTridharmaResponse;
use App\Models\Dosen;
use App\Models\JabatanAkademik;
use App\Models\Kegiatan;
use App\Models\KerjaSama;
use App\Models\Luaran;
use App\Models\Penelitian;
use App\Models\Pkm;
use App\Models\Publikasi;
use App\Services\K1ApiService;
use App\Services\TridharmaAkreditasiService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class StatistikController extends Controller
{
    use HasTridharmaResponse;

    public function __construct(private readonly TridharmaAkreditasiService $akreditasiService)
    {
    }
    // Helper format response JSON standar
    private function respond(bool $success, int $code, string $message, mixed $data = null): JsonResponse
    {
        return response()->json([
            'success' => $success,
            'code' => $code,
            'message' => $message,
            'data' => $data,
        ], $code);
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
            'id_prodi' => ['nullable', 'integer', 'min:1'],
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

        $summary = $this->akreditasiService->summary([
            'id_prodi' => $request->filled('id_prodi') ? (int) $request->query('id_prodi') : null,
            'tahun' => $request->filled('tahun') ? (int) $request->query('tahun') : null,
        ]);

        return $this->respondWithMeta($request, [
            'id_prodi' => $summary['filter']['id_prodi'],
            'tahun' => $summary['filter']['tahun'],
            'endpoint_alias' => '/api/tridharma-summary',
        ], 'Ringkasan Tridharma berhasil dihitung.', $summary);
    }

    // Ambil daftar kerja sama yang masih aktif
    public function kerjasamaAktif(Request $request): JsonResponse
    {
        $today = Carbon::today()->toDateString();

        // Query kerja sama aktif dengan filter status 'Aktif' atau tanggal selesai >= hari ini
        $query = KerjaSama::with(['mitra', 'jenisKerjaSama', 'dosen'])
            ->where(function ($q) use ($today) {
                $q->where('status', 'Aktif')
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
