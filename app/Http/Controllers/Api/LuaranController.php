<?php

namespace App\Http\Controllers\Api;

use App\Exports\LuaranExport;
use App\Http\Concerns\HandlesTridharmaQueries;
use App\Http\Concerns\HasTridharmaResponse;
use App\Http\Controllers\Controller;
use App\Imports\LuaranImport;
use App\Models\JenisLuaran;
use App\Models\Luaran;
use App\Support\TridharmaData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class LuaranController extends Controller
{
    use HandlesTridharmaQueries;
    use HasTridharmaResponse;

    /**
     * Pemetaan kategori ala SINTA ke kata kunci nama jenis luaran.
     *
     * @var array<string, array<int, string>>
     */
    private const KATEGORI = [
        'artikel' => ['jurnal'],
        'buku' => ['buku'],
        'hki' => ['hki'],
        'seminar' => ['prosiding', 'seminar'],
        'produk' => ['produk'],
    ];

    /**
     * Relasi yang selalu dimuat untuk mencegah N+1 query.
     */
    private array $relations = ['kegiatan.jenisKegiatan', 'dosen', 'jenisLuaran', 'evidence'];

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
     * Normalisasi nilai enum kanonik sebelum validasi.
     *
     * @return array<string, mixed>
     */
    private function requestData(Request $request): array
    {
        $input = $request->all();

        foreach (['kategori_publikasi', 'kategori_hki', 'status_hki'] as $field) {
            if (isset($input[$field]) && is_string($input[$field])) {
                $input[$field] = mb_strtolower($input[$field]);
            }
        }

        return $input;
    }

    /**
     * Membentuk aturan validasi kondisional berdasarkan jenis luaran.
     */
    private function rules(Request $request, bool $isUpdate = false, ?Luaran $existing = null): array
    {
        $req = $isUpdate ? ['sometimes', 'required'] : ['required'];

        $baseRules = [
            'id_kegiatan' => ['nullable', 'integer', Rule::exists('kegiatan', 'id_kegiatan')],
            'id_dosen' => [...$req, 'integer', Rule::exists('dosen', 'id_dosen')->whereNull('deleted_at')],
            'id_jenis_luaran' => [...$req, 'integer', Rule::exists('jenis_luaran', 'id_jenis_luaran')],
            'id_prodi' => ['nullable', 'integer', 'min:1'],
            'tahun' => ['nullable', 'integer', 'digits:4'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'is_simulation' => ['nullable', function ($attribute, $value, $fail) {
                if (! in_array(mb_strtolower((string) $value), ['true', 'false', '1', '0'], true)) {
                    $fail(' is_simulation harus true atau false.');
                }
            }],
        ];

        // Cari jenis luaran terpilih
        $idJenisLuaran = $request->input('id_jenis_luaran', $existing?->id_jenis_luaran);
        $jenisLuaran = $idJenisLuaran ? JenisLuaran::find($idJenisLuaran) : null;
        $namaJenis = strtolower($jenisLuaran?->nama_jenis_luaran ?? '');

        $conditionalRules = [];

        if (str_contains($namaJenis, 'buku')) {
            $conditionalRules = [
                'judul_buku' => [...$req, 'string', 'max:255'],
                'isbn' => ['nullable', 'string', 'max:100'],
                'penerbit_buku' => ['nullable', 'string', 'max:255'],
                'tahun_terbit' => [...$req, 'integer', 'digits:4'],
                'jenis_buku' => ['nullable', 'string', 'max:100'],
                'bidang_ilmu' => ['nullable', 'string', 'max:100'],
                'halaman_buku' => ['nullable', 'string', 'min:1'],
                'tanggal_terbit' => ['nullable', 'date'],
                'tautan_buku' => ['nullable', 'url', 'max:2048'],
            ];
        } elseif (str_contains($namaJenis, 'jurnal')) {
            $conditionalRules = [
                'nama_jurnal' => [...$req, 'string', 'max:255'],
                'issn' => ['nullable', 'string', 'max:100'],
                'volume' => ['nullable', 'string', 'max:50'],
                'tanggal_terbit' => ['nullable', 'date'],
                'doi' => ['nullable', 'string', 'max:255'],
                'nomor_edisi' => ['nullable', 'string', 'max:50'],
                'halaman_jurnal' => ['nullable', 'string', 'min:1'],
                'indeksasi' => ['nullable', 'string', 'max:100'],
                'kategori_publikasi' => ['nullable', Rule::in(config('tridharma.publikasi.kategori', []))],
                'tautan_jurnal' => ['nullable', 'url', 'max:2048'],
            ];
        } elseif (str_contains($namaJenis, 'prosiding')) {
            $conditionalRules = [
                'nama_seminar' => [...$req, 'string', 'max:255'],
                'nama_prosiding' => ['nullable', 'string', 'max:255'],
                'isbn_prosiding' => ['nullable', 'string', 'max:100'],
                'penyelenggara' => ['nullable', 'string', 'max:255'],
                'tanggal_seminar' => ['nullable', 'date'],
                'lokasi_seminar' => ['nullable', 'string', 'max:255'],
                'halaman_prosiding' => ['nullable', 'string', 'min:1'],
                'doi_prosiding' => ['nullable', 'string', 'max:255'],
                'tautan_seminar' => ['nullable', 'url', 'max:2048'],
            ];
        } elseif (str_contains($namaJenis, 'hki')
            || str_contains($namaJenis, 'hak cipta')
            || str_contains($namaJenis, 'paten')
            || str_contains($namaJenis, 'desain industri')
            || str_contains($namaJenis, 'produk teknologi')) {
            $conditionalRules = [
                'judul_hak_cipta' => [...$req, 'string', 'max:255'],
                'jenis_hki' => ['nullable', 'string', 'max:100'],
                'nomor_pendaftaran_hki' => ['nullable', 'string', 'max:100'],
                'nomor_sertifikat_hki' => ['nullable', 'string', 'max:100'],
                'tanggal_pendaftaran_hki' => ['nullable', 'date'],
                'tanggal_terbit_sertifikat_hki' => ['nullable', 'date'],
                'pemegang_hki' => ['nullable', 'string', 'max:255'],
                'kategori_hki' => ['nullable', Rule::in(config('tridharma.hki.kategori', []))],
                'status_hki' => ['nullable', Rule::in(config('tridharma.hki.status', []))],
                'tautan_hki' => ['nullable', 'url', 'max:2048'],
            ];
        } elseif (str_contains($namaJenis, 'produk')) {
            $conditionalRules = [
                'nama_produk' => [...$req, 'string', 'max:255'],
                'jenis_produk' => ['nullable', 'string', 'max:100'],
                'status_pengembangan' => ['nullable', 'string', 'max:100'],
                'tingkat_kesiapanterapan' => ['nullable', 'string', 'max:100'],
                'tanggal_pembuatan' => ['nullable', 'date'],
                'deskripsi_produk' => ['nullable', 'string'],
                'tautan_produk' => ['nullable', 'url', 'max:2048'],
            ];
        } else {
            // Default rules jika jenis belum terspesifikasi spesifik
            $conditionalRules = [
                'judul_buku' => ['nullable', 'string', 'max:255'],
                'nama_jurnal' => ['nullable', 'string', 'max:255'],
                'nama_seminar' => ['nullable', 'string', 'max:255'],
                'judul_hak_cipta' => ['nullable', 'string', 'max:255'],
                'nama_produk' => ['nullable', 'string', 'max:255'],
            ];
        }

        return array_merge($baseRules, $conditionalRules);
    }

    /**
     * Ambil daftar luaran dengan filter pencarian dan paginasi.
     */
    public function index(Request $request): JsonResponse
    {
        if ($error = $this->kategoriError($request)) {
            return $error;
        }

        $query = $this->filteredQuery($request)->with($this->relations)->latest();
        $luaran = $this->transformPaginator(
            $this->paginateForApi($query, $request),
            fn (Luaran $item) => TridharmaData::presentLuaran($item),
        );

        return $this->respond(
            true,
            200,
            'Data luaran berhasil diambil.',
            $luaran,
            $this->metaForPagination($luaran, $request),
        );
    }

    /**
     * Unduh daftar luaran (sesuai filter yang sama dengan index) sebagai file Excel.
     */
    public function export(Request $request): BinaryFileResponse|JsonResponse
    {
        if ($error = $this->kategoriError($request)) {
            return $error;
        }

        $kategori = $request->filled('kategori') ? mb_strtolower((string) $request->query('kategori')) : null;

        $filename = $kategori !== null
            ? 'luaran-'.$kategori.'_'.now()->format('Ymd_His').'.xlsx'
            : 'data-luaran.xlsx';

        return Excel::download(
            new LuaranExport($this->filteredQuery($request), $kategori),
            $filename,
        );
    }

    /**
     * Kompatibilitas dengan nama method export sebelumnya.
     */
    public function exportExcel(Request $request): BinaryFileResponse|JsonResponse
    {
        return $this->export($request);
    }

    /**
     * Import data luaran dari Excel dengan lima sheet.
     *
     * @OA\Post(
     *     path="/api/luaran/import",
     *     tags={"Luaran"},
     *     summary="Import data luaran dari Excel",
     *     security={{"bearerAuth":{}}},
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\MediaType(
     *             mediaType="multipart/form-data",
     *
     *             @OA\Schema(
     *
     *                 @OA\Property(
     *                     property="file",
     *                     type="string",
     *                     format="binary"
     *                 )
     *             )
     *         )
     *     ),
     *
     *     @OA\Response(response=200, description="Import berhasil."),
     *     @OA\Response(response=422, description="Validasi gagal.")
     * )
     */
    public function importExcel(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'file' => [
                'required',
                'file',
                'mimes:xlsx,xls,csv',
                'max:10240',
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
            DB::transaction(function () use ($request): void {
                Excel::import(
                    new LuaranImport,
                    $request->file('file')
                );
            });

            return $this->respond(
                true,
                200,
                'Data luaran berhasil diimport.'
            );
        } catch (ValidationException $e) {
            return $this->respond(
                false,
                422,
                'Import gagal. Periksa kembali data Excel.',
                $e->errors()
            );
        } catch (\Throwable $e) {
            report($e);

            return $this->respond(
                false,
                500,
                'Terjadi kesalahan saat mengimport data luaran.'
            );
        }
    }

    /**
     * Respons 422 bila parameter kategori tidak dikenal, null bila valid atau tidak diisi.
     */
    private function kategoriError(Request $request): ?JsonResponse
    {
        if (! $request->filled('kategori') || isset(self::KATEGORI[mb_strtolower((string) $request->query('kategori'))])) {
            return null;
        }

        return $this->respond(false, 422, 'Kategori tidak dikenal. Gunakan: '.implode(', ', array_keys(self::KATEGORI)).'.');
    }

    /**
     * Query luaran dengan seluruh filter dari request (dipakai index dan export).
     * Kategori yang tidak dikenal harus sudah ditolak lewat kategoriError().
     *
     * @return Builder<Luaran>
     */
    private function filteredQuery(Request $request): Builder
    {
        $query = Luaran::query();

        // Filter pencarian berdasarkan judul dari berbagai varian luaran
        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('judul_buku', 'like', "%{$search}%")
                    ->orWhere('nama_jurnal', 'like', "%{$search}%")
                    ->orWhere('nama_prosiding', 'like', "%{$search}%")
                    ->orWhere('nama_seminar', 'like', "%{$search}%")
                    ->orWhere('judul_hak_cipta', 'like', "%{$search}%")
                    ->orWhere('nama_produk', 'like', "%{$search}%");
            });
        }

        // Filter kategori ala SINTA: artikel, buku, hki, seminar, produk
        if ($request->filled('kategori')) {
            $keywords = self::KATEGORI[mb_strtolower((string) $request->query('kategori'))];

            $query->whereHas('jenisLuaran', function ($q) use ($keywords) {
                $q->where(function ($w) use ($keywords) {
                    foreach ($keywords as $keyword) {
                        $w->orWhereRaw('LOWER(nama_jenis_luaran) LIKE ?', ['%'.$keyword.'%']);
                    }
                });
            });
        }

        // Filter tahun: cocok bila tahun terbit atau salah satu tanggal luaran jatuh di tahun tersebut
        if ($request->filled('tahun')) {
            $tahun = (int) $request->query('tahun');
            $query->where(function ($q) use ($tahun) {
                $q->where('tahun_terbit', $tahun)
                    ->orWhereYear('tanggal_terbit', $tahun)
                    ->orWhereYear('tanggal_seminar', $tahun)
                    ->orWhereYear('tanggal_pendaftaran_hki', $tahun)
                    ->orWhereYear('tanggal_terbit_sertifikat_hki', $tahun)
                    ->orWhereYear('tanggal_pembuatan', $tahun);
            });
        }

        // Filter spesifik berdasarkan relasi dan tahun
        foreach (['id_jenis_luaran', 'id_kegiatan', 'id_dosen', 'tahun_terbit'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->query($filter));
            }
        }

        // Filter program studi melalui dosen pemilik luaran
        $this->applyProdiFilter($query, $request, 'dosen');

        // Batasi luaran ke kegiatan Penelitian atau PKM saat diminta client.
        if ($request->filled('jenis')) {
            $jenis = mb_strtolower((string) $request->query('jenis'));
            $query->whereHas('kegiatan.jenisKegiatan', function ($q) use ($jenis) {
                $q->whereRaw('LOWER(nama_jenis_kegiatan) = ?', [$jenis]);
            });
        }

        return $query;
    }

    /**
     * Tambah data luaran baru dengan validasi kondisional.
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($this->requestData($request), $this->rules($request));

        if ($validator->fails()) {
            return $this->respond(false, 422, 'Validasi gagal.', $validator->errors());
        }

        $validated = $validator->validated();

        // Cek duplikasi DOI, Nomor Sertifikat, atau ISBN (Flowchart Fitur 8)
        $doi = $request->input('doi') ?? $request->input('doi_prosiding');
        $isbn = $request->input('isbn') ?? $request->input('isbn_prosiding');
        $nomorSertifikat = $request->input('nomor_sertifikat_hki');

        $isDuplicate = false;
        if (! empty($doi)) {
            $isDuplicate = Luaran::where('doi', $doi)->orWhere('doi_prosiding', $doi)->exists();
        }
        if (! $isDuplicate && ! empty($isbn)) {
            $isDuplicate = Luaran::where('isbn', $isbn)->orWhere('isbn_prosiding', $isbn)->exists();
        }
        if (! $isDuplicate && ! empty($nomorSertifikat)) {
            $isDuplicate = Luaran::where('nomor_sertifikat_hki', $nomorSertifikat)->exists();
        }

        if ($isDuplicate) {
            return $this->respond(false, 422, 'Data Duplikat: DOI, Nomor Sertifikat, atau ISBN sudah terdaftar dalam sistem.');
        }

        try {
            $luaran = DB::transaction(function () use ($validated) {
                return Luaran::create($validated);
            });
        } catch (\Throwable $e) {
            return $this->respond(false, 500, 'Gagal menyimpan data luaran: '.$e->getMessage());
        }

        return $this->respond(true, 201, 'Data luaran berhasil ditambahkan.', TridharmaData::presentLuaran($luaran->load($this->relations)));
    }

    /**
     * Ambil detail satu luaran.
     */
    public function show(int $id): JsonResponse
    {
        $luaran = Luaran::with($this->relations)->find($id);

        if (! $luaran) {
            return $this->respond(false, 404, 'Data luaran tidak ditemukan.');
        }

        return $this->respond(true, 200, 'Detail luaran berhasil diambil.', TridharmaData::presentLuaran($luaran));
    }

    /**
     * Update data luaran.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $luaran = Luaran::find($id);

        if (! $luaran) {
            return $this->respond(false, 404, 'Data luaran tidak ditemukan.');
        }

        $validator = Validator::make($this->requestData($request), $this->rules($request, true, $luaran));

        if ($validator->fails()) {
            return $this->respond(false, 422, 'Validasi gagal.', $validator->errors());
        }

        $validated = $validator->validated();

        try {
            DB::transaction(function () use ($luaran, $validated) {
                $luaran->update($validated);
            });
        } catch (\Throwable $e) {
            return $this->respond(false, 500, 'Gagal memperbarui data luaran: '.$e->getMessage());
        }

        return $this->respond(true, 200, 'Data luaran berhasil diperbarui.', TridharmaData::presentLuaran($luaran->fresh($this->relations)));
    }

    /**
     * Hapus data luaran.
     */
    public function destroy(int $id): JsonResponse
    {
        $luaran = Luaran::find($id);

        if (! $luaran) {
            return $this->respond(false, 404, 'Data luaran tidak ditemukan.');
        }

        // Cek keterkaitan ke Evidence (Flowchart Fitur 8)
        if ($luaran->evidence()->exists()) {
            return $this->respond(false, 422, 'Luaran Masih Dipakai: Data luaran tidak dapat dihapus karena masih terkait dengan data evidence.');
        }

        try {
            $luaran->delete();
        } catch (\Throwable $e) {
            return $this->respond(false, 500, 'Gagal menghapus data luaran: '.$e->getMessage());
        }

        return $this->respond(true, 200, 'Data luaran berhasil dihapus.');
    }
}
