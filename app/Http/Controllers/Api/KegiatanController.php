<?php

namespace App\Http\Controllers\Api;

use App\Exports\KegiatanExport;
use App\Http\Concerns\HandlesTridharmaQueries;
use App\Http\Concerns\HasTridharmaResponse;
use App\Http\Controllers\Controller;
use App\Http\Middleware\JwtAuthenticate;
use App\Http\Middleware\RoleMiddleware;
use App\Imports\KegiatanImport;
use App\Models\Kegiatan;
use App\Support\TridharmaData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class KegiatanController extends Controller
{
    use HandlesTridharmaQueries;
    use HasTridharmaResponse;

    /**
     * Relasi yang selalu dimuat untuk mencegah N+1 query.
     */
    private array $relations = [
        'jenisKegiatan',
        'anggota.dosen',
        'pendanaan',
        'luaran',
        'evidence',
    ];

    /**
     * Helper format response JSON standar.
     */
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

    /**
     * Aturan validasi data kegiatan, anggota, dan pendanaan.
     */
    private function rules(bool $isUpdate = false): array
    {
        $req = $isUpdate ? ['sometimes', 'required'] : ['required'];

        return [
            // Data utama Kegiatan
            'id_jenis_kegiatan' => [...$req, 'integer', Rule::exists('jenis_kegiatan', 'id_jenis_kegiatan')],
            'judul_kegiatan' => [...$req, 'string', 'max:255'],
            'lokasi_kegiatan' => ['nullable', 'string', 'max:255'],
            'afiliasi' => ['nullable', 'string', 'max:255'],
            'jenis_skim' => ['nullable', 'string', 'max:255'],
            'tahun_usulan' => ['nullable', 'integer', 'digits:4'],
            'tahun_kegiatan' => ['nullable', 'integer', 'digits:4'],
            'tahun_pelaksanaan' => ['nullable', 'integer', 'digits:4'],
            'lama_kegiatan' => ['nullable', 'string', 'max:100'],
            'status_kegiatan' => ['sometimes', 'string', 'max:50'],
            'in_kind' => ['nullable', 'string', 'max:255'],

            // Validasi anggota kegiatan (opsional/nested)
            'anggota' => ['sometimes', 'array'],
            'anggota.*.jenis_anggota' => ['required_with:anggota', 'string', 'in:dosen,mahasiswa,Dosen,Mahasiswa'],
            'anggota.*.id_dosen' => [
                'nullable',
                'required_if:anggota.*.jenis_anggota,dosen,Dosen',
                'integer',
                Rule::exists('dosen', 'id_dosen')->whereNull('deleted_at'),
            ],
            'anggota.*.id_mahasiswa' => ['nullable'],
            'anggota.*.peran' => ['required_with:anggota', 'string', 'max:50'],

            // Validasi pendanaan kegiatan (opsional/nested)
            'pendanaan' => ['sometimes', 'array'],
            'pendanaan.*.sumber_dana' => ['required_with:pendanaan', 'string', 'max:255'],
            'pendanaan.*.jumlah_dana' => ['required_with:pendanaan', 'numeric', 'min:0'],
            'pendanaan.*.tahun_pendanaan' => ['nullable', 'integer', 'digits:4'],
            'pendanaan.*.tahun' => ['nullable', 'integer', 'digits:4'],
            'pendanaan.*.tingkat_dana' => ['nullable', Rule::in(config('tridharma.pendanaan.tingkat', []))],
            'pendanaan.*.jenis_kegiatan' => ['nullable', 'string', 'max:100'],
            'pendanaan.*.jenis_pendanaan' => ['nullable', 'string', 'max:100'],
            'pendanaan.*.bukti_dokumen' => ['nullable', 'string', 'max:2048'],
            'pendanaan.*.keterangan' => ['nullable', 'string'],
            'id_prodi' => ['nullable', 'integer', 'min:1'],
            'tahun' => ['nullable', 'integer', 'digits:4'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'is_simulation' => ['nullable', function ($attribute, $value, $fail) {
                if (! in_array(mb_strtolower((string) $value), ['true', 'false', '1', '0'], true)) {
                    $fail(' is_simulation harus true atau false.');
                }
            }],
        ];
    }

    /**
     * Terima nama field lama dan baru; normalisasi sebelum validasi.
     *
     * @return array<string, mixed>
     */
    private function requestData(Request $request): array
    {
        $input = $request->all();

        foreach ($input['pendanaan'] ?? [] as $index => $item) {
            if (! is_array($item)) {
                continue;
            }
            if (! isset($item['tahun_pendanaan']) && isset($item['tahun'])) {
                $input['pendanaan'][$index]['tahun_pendanaan'] = $item['tahun'];
            }
            if (isset($item['tingkat_dana']) && is_string($item['tingkat_dana'])) {
                $input['pendanaan'][$index]['tingkat_dana'] = mb_strtolower($item['tingkat_dana']);
            }
        }

        return $input;
    }

    /**
     * Ambil daftar kegiatan dengan filter pencarian dan paginasi.
     */
    public function listing(Request $request, Pipeline $pipeline): Response
    {
        if (! $request->headers->has('Authorization') && $request->query('id_jenis_kegiatan') === '1') {
            $kegiatan = Kegiatan::query()
                ->select(['id_kegiatan', 'id_jenis_kegiatan', 'judul_kegiatan', 'tahun_kegiatan'])
                ->where('id_jenis_kegiatan', 1)
                ->latest()
                ->paginate(max(1, min(100, $request->integer('per_page', 10))))
                ->appends(['id_jenis_kegiatan' => 1]);

            return $this->respond(true, 200, 'Data kegiatan berhasil diambil.', $kegiatan);
        }

        return $pipeline->send($request)
            ->through([JwtAuthenticate::class, RoleMiddleware::class.':ADMINISTRATOR,KAPRODI,DOSEN,ASESOR'])
            ->then(fn (Request $request) => $this->index($request));
    }

    public function index(Request $request): JsonResponse
    {
        $query = $this->filteredQuery($request)->with($this->relations);

        $kegiatan = $this->transformPaginator(
            $this->paginateForApi($query->latest(), $request),
            fn (Kegiatan $item) => TridharmaData::presentKegiatan($item),
        );

        return $this->respond(
            true,
            200,
            'Data kegiatan berhasil diambil.',
            $kegiatan,
            $this->metaForPagination($kegiatan, $request),
        );
    }

    /**
     * Unduh daftar kegiatan (sesuai filter yang sama dengan index) sebagai file Excel.
     */
    public function export(Request $request): BinaryFileResponse
    {
        $jenis = $request->filled('jenis') ? Str::slug((string) $request->query('jenis')) : 'kegiatan';

        return Excel::download(
            new KegiatanExport($this->filteredQuery($request)),
            $jenis.'_'.now()->format('Ymd_His').'.xlsx',
        );
    }

    /**
     * Query kegiatan dengan seluruh filter dari request (dipakai index dan export).
     *
     * @return Builder<Kegiatan>
     */
    private function filteredQuery(Request $request): Builder
    {
        $query = Kegiatan::query();

        // Filter pencarian judul atau lokasi kegiatan
        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('judul_kegiatan', 'like', "%{$search}%")
                    ->orWhere('lokasi_kegiatan', 'like', "%{$search}%");
            });
        }

        // Filter berdasarkan nama jenis kegiatan (penelitian / pkm), tanpa perlu mengetahui ID-nya
        if ($request->filled('jenis')) {
            $jenis = mb_strtolower((string) $request->query('jenis'));
            $query->whereHas('jenisKegiatan', function ($q) use ($jenis) {
                $q->whereRaw('LOWER(nama_jenis_kegiatan) = ?', [$jenis]);
            });
        }

        // Filter kegiatan yang diikuti dosen tertentu
        if ($request->filled('id_dosen')) {
            $idDosen = $request->query('id_dosen');
            $query->whereHas('anggota', fn ($q) => $q->where('id_dosen', $idDosen));
        }

        // Filter program studi melalui dosen anggota (kontrak API Akreditasi)
        $this->applyProdiFilter($query, $request, 'anggota.dosen');

        // Filter tahun tunggal yang mencakup tahun usulan/kegiatan/pelaksanaan
        if ($request->filled('tahun')) {
            $tahun = (int) $request->query('tahun');
            $query->where(function ($q) use ($tahun) {
                $q->where('tahun_usulan', $tahun)
                    ->orWhere('tahun_kegiatan', $tahun)
                    ->orWhere('tahun_pelaksanaan', $tahun);
            });
        }

        // Filter berdasarkan jenis kegiatan, tahun, dan status
        foreach (['id_jenis_kegiatan', 'tahun_usulan', 'tahun_kegiatan', 'tahun_pelaksanaan', 'status_kegiatan'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->query($filter));
            }
        }

        return $query;
    }

    /**
     * Normalisasi payload pendanaan agar field integrasi Akreditasi terisi.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function normalizePendanaan(array $items, Kegiatan $kegiatan): array
    {
        $namaJenisKegiatan = $kegiatan->jenisKegiatan?->nama_jenis_kegiatan;
        $tahunInduk = $kegiatan->tahun_kegiatan
            ?: $kegiatan->tahun_pelaksanaan
            ?: $kegiatan->tahun_usulan
            ?: now()->year;

        return array_map(function (array $item) use ($namaJenisKegiatan, $tahunInduk) {
            $tahun = $item['tahun'] ?? $item['tahun_pendanaan'] ?? $tahunInduk;
            $item['tahun'] = (int) $tahun;
            $item['tahun_pendanaan'] = (int) $tahun;

            $item['tingkat_dana'] = TridharmaData::normalizeTingkatDana(
                $item['tingkat_dana'] ?? $item['jenis_pendanaan'] ?? null,
            );

            $jenisLegacy = mb_strtolower(trim((string) ($item['jenis_pendanaan'] ?? '')));
            $item['jenis_kegiatan'] = $item['jenis_kegiatan'] ?? null;

            if (empty($item['jenis_kegiatan'])) {
                $item['jenis_kegiatan'] = in_array($jenisLegacy, ['penelitian', 'pkm', 'pengabdian'], true)
                    ? $item['jenis_pendanaan']
                    : $namaJenisKegiatan;
            }

            return $item;
        }, $items);
    }

    /**
     * Tambah data kegiatan baru beserta nested anggota dan pendanaan.
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($this->requestData($request), $this->rules());

        if ($validator->fails()) {
            return $this->respond(false, 422, 'Validasi gagal.', $validator->errors());
        }

        $validated = $validator->validated();

        try {
            $kegiatan = DB::transaction(function () use ($validated) {
                $kegiatan = Kegiatan::create(
                    collect($validated)->except(['anggota', 'pendanaan'])->toArray()
                );
                $kegiatan->load('jenisKegiatan');

                if (! empty($validated['anggota'])) {
                    // Normalisasi jenis_anggota ke lowercase
                    $anggotaData = array_map(function ($item) {
                        if (isset($item['jenis_anggota'])) {
                            $item['jenis_anggota'] = strtolower($item['jenis_anggota']);
                        }

                        return $item;
                    }, $validated['anggota']);

                    $kegiatan->anggotaKegiatan()->createMany($anggotaData);
                }

                if (! empty($validated['pendanaan'])) {
                    $kegiatan->pendanaanKegiatan()->createMany(
                        $this->normalizePendanaan($validated['pendanaan'], $kegiatan),
                    );
                }

                return $kegiatan;
            });
        } catch (\Throwable $e) {
            return $this->respond(false, 500, 'Gagal menyimpan data kegiatan: '.$e->getMessage());
        }

        return $this->respond(true, 201, 'Data kegiatan berhasil ditambahkan.', TridharmaData::presentKegiatan($kegiatan->load($this->relations)));
    }

    /**
     * Ambil detail satu kegiatan.
     */
    public function show(int $id): JsonResponse
    {
        $kegiatan = Kegiatan::with($this->relations)->find($id);

        if (! $kegiatan) {
            return $this->respond(false, 404, 'Data kegiatan tidak ditemukan.');
        }

        return $this->respond(true, 200, 'Detail kegiatan berhasil diambil.', TridharmaData::presentKegiatan($kegiatan));
    }

    /**
     * Update data kegiatan beserta anggota dan pendanaan.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $kegiatan = Kegiatan::find($id);

        if (! $kegiatan) {
            return $this->respond(false, 404, 'Data kegiatan tidak ditemukan.');
        }

        $validator = Validator::make($this->requestData($request), $this->rules(true));

        if ($validator->fails()) {
            return $this->respond(false, 422, 'Validasi gagal.', $validator->errors());
        }

        $validated = $validator->validated();

        try {
            DB::transaction(function () use ($kegiatan, $validated) {
                $kegiatan->update(
                    collect($validated)->except(['anggota', 'pendanaan'])->toArray()
                );
                $kegiatan->load('jenisKegiatan');

                if (array_key_exists('anggota', $validated)) {
                    $kegiatan->anggotaKegiatan()->delete();
                    $anggotaData = array_map(function ($item) {
                        if (isset($item['jenis_anggota'])) {
                            $item['jenis_anggota'] = strtolower($item['jenis_anggota']);
                        }

                        return $item;
                    }, $validated['anggota'] ?? []);

                    if (! empty($anggotaData)) {
                        $kegiatan->anggotaKegiatan()->createMany($anggotaData);
                    }
                }

                if (array_key_exists('pendanaan', $validated)) {
                    $kegiatan->pendanaanKegiatan()->delete();
                    if (! empty($validated['pendanaan'])) {
                        $kegiatan->pendanaanKegiatan()->createMany(
                            $this->normalizePendanaan($validated['pendanaan'], $kegiatan),
                        );
                    }
                }
            });
        } catch (\Throwable $e) {
            return $this->respond(false, 500, 'Gagal memperbarui data kegiatan: '.$e->getMessage());
        }

        return $this->respond(true, 200, 'Data kegiatan berhasil diperbarui.', TridharmaData::presentKegiatan($kegiatan->fresh($this->relations)));
    }

    /**
     * Mengubah parameter URL menjadi nama jenis kegiatan.
     */
    private function resolveJenisKegiatan(string $jenis): ?string
    {
        return match (strtolower($jenis)) {
            'penelitian' => 'Penelitian',
            'pkm' => 'PkM',
            default => null,
        };
    }

    /**
     * Import data Penelitian atau PkM dari Excel/CSV.
     */
    public function importExcel(
        Request $request,
        string $jenis
    ): JsonResponse {
        $namaJenis = $this->resolveJenisKegiatan($jenis);

        if (! $namaJenis) {
            return $this->respond(
                false,
                404,
                'Jenis kegiatan tidak valid.'
            );
        }

        $validator = Validator::make($request->all(), [
            'file' => [
                'required',
                'file',
                'mimes:xlsx,xls,csv,txt',
                'max:5120',
            ],
        ]);

        if ($validator->fails()) {
            return $this->respond(
                false,
                422,
                'Validasi file gagal.',
                $validator->errors()
            );
        }

        try {
            Excel::import(
                new KegiatanImport($namaJenis),
                $request->file('file')
            );

            return $this->respond(
                true,
                200,
                "Data {$namaJenis} berhasil diimpor."
            );
        } catch (ValidationException $e) {
            return $this->respond(
                false,
                422,
                'Validasi data Excel gagal.',
                $e->errors()
            );
        } catch (\Throwable $e) {
            report($e);

            return $this->respond(
                false,
                500,
                'Gagal mengimpor data: '.$e->getMessage()
            );
        }
    }

    /**
     * Export data Penelitian atau PkM ke Excel.
     */
    public function exportExcel(
        string $jenis
    ): BinaryFileResponse|JsonResponse {
        $namaJenis = $this->resolveJenisKegiatan($jenis);

        if (! $namaJenis) {
            return $this->respond(
                false,
                404,
                'Jenis kegiatan tidak valid.'
            );
        }

        $namaFile = strtolower($jenis).'_'.now()->format('Ymd_His').'.xlsx';

        return Excel::download(
            new KegiatanExport($namaJenis),
            $namaFile
        );
    }

    /**
     * Download template kosong untuk import Penelitian atau PkM.
     */
    public function templateExcel(
        string $jenis
    ): BinaryFileResponse|JsonResponse {
        $namaJenis = $this->resolveJenisKegiatan($jenis);

        if (! $namaJenis) {
            return $this->respond(
                false,
                404,
                'Jenis kegiatan tidak valid.'
            );
        }

        return Excel::download(
            new KegiatanExport($namaJenis, true),
            strtolower($jenis).'_template.xlsx'
        );
    }

    /**
     * Hapus data kegiatan (anggota dan pendanaan cascade).
     */
    public function destroy(int $id): JsonResponse
    {
        $kegiatan = Kegiatan::find($id);

        if (! $kegiatan) {
            return $this->respond(false, 404, 'Data kegiatan tidak ditemukan.');
        }

        try {
            $kegiatan->delete();
        } catch (\Throwable $e) {
            return $this->respond(false, 500, 'Gagal menghapus data kegiatan: '.$e->getMessage());
        }

        return $this->respond(true, 200, 'Data kegiatan berhasil dihapus.');
    }
}
