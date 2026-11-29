<?php

namespace App\Http\Controllers\Api;

use App\Http\Concerns\HandlesTridharmaQueries;
use App\Http\Concerns\HasTridharmaResponse;
use App\Http\Controllers\Controller;
use App\Models\AktivitasKerjaSama;
use App\Models\KerjaSama;
use App\Support\TridharmaData;
use App\Services\AuditLogService;
use App\Services\NotifikasiService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class KerjaSamaController extends Controller
{
    use HandlesTridharmaQueries;
    use HasTridharmaResponse;

    // Relasi yang selalu dimuat untuk mencegah N+1 query
    private array $relations = [
        'mitra',
        'jenisKerjaSama',
        'dosen',
    ];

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

    // Ambil daftar aktivitas implementasi dari satu kerja sama
    public function getAktivitas(int $id): JsonResponse
    {
        $kerjaSama = KerjaSama::find($id);

        if (! $kerjaSama) {
            return $this->respond(false, 404, 'Data kerja sama tidak ditemukan.');
        }

        $aktivitas = $kerjaSama->aktivitas()->latest('tanggal_pelaksanaan')->get();

        return $this->respond(true, 200, 'Daftar aktivitas implementasi berhasil diambil.', $aktivitas);
    }

    // Catat aktivitas implementasi baru untuk kerja sama
    public function storeAktivitas(Request $request, int $id): JsonResponse
    {
        $kerjaSama = KerjaSama::find($id);

        if (! $kerjaSama) {
            return $this->respond(false, 404, 'Data kerja sama tidak ditemukan.');
        }

        $validator = Validator::make($request->all(), [
            'judul_aktivitas' => 'required|string|max:255',
            'tanggal_pelaksanaan' => 'required|date',
            'deskripsi' => 'nullable|string',
            'bukti_dokumen' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return $this->respond(false, 422, 'Validasi gagal.', $validator->errors());
        }

        $validated = $validator->validated();
        $validated['id_kerja_sama'] = $id;

        $aktivitas = AktivitasKerjaSama::create($validated);

        // Catat ke audit log jika service tersedia
        if (class_exists(AuditLogService::class)) {
            AuditLogService::log('CREATE', 'AktivitasKerjaSama', $aktivitas->id_aktivitas, null, $aktivitas->toArray());
        }

        return $this->respond(true, 201, 'Aktivitas implementasi kerja sama berhasil dicatat.', $aktivitas);
    }

    // Perpanjang masa berlaku kerja sama
    public function perpanjang(Request $request, int $id): JsonResponse
    {
        $kerjaSama = KerjaSama::find($id);

        if (! $kerjaSama) {
            return $this->respond(false, 404, 'Data kerja sama tidak ditemukan.');
        }

        $validator = Validator::make($request->all(), [
            'tanggal_selesai_baru' => 'required|date|after:'.$kerjaSama->tanggal_selesai,
            'keterangan' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return $this->respond(false, 422, 'Tanggal selesai baru harus setelah tanggal selesai sebelumnya.', $validator->errors());
        }

        $oldDate = $kerjaSama->tanggal_selesai;
        $kerjaSama->update([
            'tanggal_selesai' => $request->input('tanggal_selesai_baru'),
        ]);

        // Catat aktivitas perpanjangan otomatis
        AktivitasKerjaSama::create([
            'id_kerja_sama' => $id,
            'judul_aktivitas' => 'Perpanjangan Masa Berlaku Kerja Sama',
            'tanggal_pelaksanaan' => now()->toDateString(),
            'deskripsi' => 'Diperpanjang dari '.$oldDate.' sampai '.$request->input('tanggal_selesai_baru').'. '.($request->input('keterangan') ?? ''),
        ]);

        if (class_exists(AuditLogService::class)) {
            AuditLogService::log('UPDATE', 'KerjaSama', $id, ['tanggal_selesai' => $oldDate], ['tanggal_selesai' => $kerjaSama->tanggal_selesai]);
        }

        return $this->respond(true, 200, 'Masa berlaku kerja sama berhasil diperpanjang.', $kerjaSama->fresh($this->relations));
    }

    /**
     * Terima alias field baru/lama kerja sama dan normalisasi nilainya.
     *
     * @return array<string, mixed>
     */
    private function requestData(Request $request): array
    {
        $input = $request->all();

        foreach (['tingkat', 'status', 'kategori_kerjasama', 'kategori_kerja_sama'] as $field) {
            if (isset($input[$field]) && is_string($input[$field])) {
                $input[$field] = mb_strtolower($input[$field]);
            }
        }

        if (! isset($input['kategori_kerjasama']) && isset($input['kategori_kerja_sama'])) {
            $input['kategori_kerjasama'] = $input['kategori_kerja_sama'];
        }

        return $input;
    }

    // Aturan validasi data kerja sama
    private function rules(bool $isUpdate = false): array
    {
        $req = $isUpdate ? ['sometimes', 'required'] : ['required'];

        return [
            // Validasi mitra, judul, tingkat, bentuk kegiatan, dan tanggal
            'id_mitra' => [...$req, 'integer', Rule::exists('mitra', 'id_mitra')],
            'id_jenis_kerjasama' => ['nullable', 'integer', Rule::exists('jenis_kerja_sama', 'id_jenis_kerjasama')],
            'id_dosen' => ['nullable', 'integer', Rule::exists('dosen', 'id_dosen')->whereNull('deleted_at')],
            'judul_kerja_sama' => [...$req, 'string', 'max:255'],
            'tingkat' => [...$req, 'string', 'max:100', function ($attribute, $value, $fail) {
                if (! in_array(mb_strtolower((string) $value), config('tridharma.kerjasama.tingkat', []), true)) {
                    $fail(' tingkat harus lokal, nasional, atau internasional.');
                }
            }],
            'kategori_kerjasama' => ['nullable', 'string', 'max:50', function ($attribute, $value, $fail) {
                if (! in_array(mb_strtolower((string) $value), config('tridharma.kerjasama.kategori', []), true)) {
                    $fail(' kategori_kerjasama harus pendidikan, penelitian, atau pkm.');
                }
            }],
            'bentuk_kegiatan' => [...$req, 'string', 'max:255'],
            'tanggal_mulai' => [...$req, 'date'],
            'tanggal_selesai' => [...$req, 'date', 'after_or_equal:tanggal_mulai'],
            'tahun' => ['nullable', 'integer', 'digits:4'],
            'id_prodi' => ['nullable', 'integer', 'min:1'],
            'bukti_dokumen' => ['nullable', 'string', 'max:2048'],
            'nomor_dokumen' => ['nullable', 'string', 'max:255'],
            'jenis_dokumen' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:50', function ($attribute, $value, $fail) {
                if (! in_array(mb_strtolower((string) $value), config('tridharma.kerjasama.status', []), true)) {
                    $fail(' status harus aktif, nonaktif, selesai, atau kedaluwarsa.');
                }
            }],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'is_simulation' => ['nullable', function ($attribute, $value, $fail) {
                if (! in_array(mb_strtolower((string) $value), ['true', 'false', '1', '0'], true)) {
                    $fail(' is_simulation harus true atau false.');
                }
            }],
        ];
    }

    // Ambil daftar kerja sama dengan filter pencarian
    public function index(Request $request): JsonResponse
    {
        // Query dengan relasi mitra, jenis kerja sama, dan dosen
        $query = KerjaSama::with($this->relations);

        // Filter pencarian judul atau nomor dokumen kerja sama
        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('judul_kerja_sama', 'like', "%{$search}%")
                    ->orWhere('nomor_dokumen', 'like', "%{$search}%");
            });
        }

        // Filter berdasarkan mitra, jenis kerja sama, dosen, dan status
        foreach (['id_mitra', 'id_jenis_kerjasama', 'id_dosen', 'status', 'kategori_kerjasama'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->query($filter));
            }
        }

        if ($request->filled('tingkat')) {
            $tingkat = TridharmaData::normalizeTingkatKerjaSama((string) $request->query('tingkat'));
            $query->whereRaw('LOWER(tingkat) = ?', [$tingkat]);
        }

        // Filter tahun yang mencakup kolom kanonik dan masa berlaku kerja sama
        if ($request->filled('tahun')) {
            $tahun = (int) $request->query('tahun');
            $query->where(function ($q) use ($tahun) {
                $q->where('tahun', $tahun)
                    ->orWhereYear('tanggal_mulai', $tahun)
                    ->orWhereYear('tanggal_selesai', $tahun);
            });
        }

        if ($request->boolean('status_aktif')) {
            $query->whereRaw('LOWER(status) = ?', ['aktif'])
                ->where(function ($q) {
                    $q->whereNull('tanggal_selesai')
                        ->orWhere('tanggal_selesai', '>=', now()->toDateString());
                });
        }

        // Filter program studi melalui kolom kanonik atau dosen penanggung jawab
        if ($request->filled('id_prodi')) {
            $query->where(function ($q) use ($request) {
                $q->where('id_prodi', $request->query('id_prodi'))
                    ->orWhereHas('dosen', fn ($d) => $this->matchProdi($d, $request));
            });
        }

        $kerjaSama = $this->transformPaginator(
            $this->paginateForApi($query->latest(), $request),
            fn (KerjaSama $item) => TridharmaData::presentKerjaSama($item),
        );

        return $this->respond(
            true,
            200,
            'Data kerja sama berhasil diambil.',
            $kerjaSama,
            $this->metaForPagination($kerjaSama, $request),
        );
    }

    // Tambah data kerja sama baru
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($this->requestData($request), $this->rules());

        if ($validator->fails()) {
            return $this->respond(false, 422, 'Validasi gagal.', $validator->errors());
        }

        $validated = $validator->validated();

        if (! empty($validated['tingkat'])) {
            $validated['tingkat'] = TridharmaData::normalizeTingkatKerjaSama($validated['tingkat']);
        }

        // Default status aktif (Fitur 10 Flowchart: "Simpan ke Database dengan status aktif")
        if (empty($validated['status'])) {
            $validated['status'] = 'Aktif';
        }

        try {
            $kerjaSama = DB::transaction(function () use ($validated) {
                return KerjaSama::create($validated);
            });
            if (class_exists(AuditLogService::class)) {
                AuditLogService::log('CREATE', 'KerjaSama', $kerjaSama->getKey(), null, $kerjaSama->toArray());
            }
        } catch (\Throwable $e) {
            return $this->respond(false, 500, 'Gagal menyimpan data kerja sama: '.$e->getMessage());
        }

        return $this->respond(true, 201, 'Data kerja sama berhasil ditambahkan.', TridharmaData::presentKerjaSama($kerjaSama->load($this->relations)));
    }

    // Ambil detail satu kerja sama beserta profil mitra, jenis, dan dosen
    public function show(int $id): JsonResponse
    {
        $kerjaSama = KerjaSama::with($this->relations)->find($id);

        if (! $kerjaSama) {
            return $this->respond(false, 404, 'Data kerja sama tidak ditemukan.');
        }

        return $this->respond(true, 200, 'Detail kerja sama berhasil diambil.', TridharmaData::presentKerjaSama($kerjaSama));
    }

    // Update data kerja sama
    public function update(Request $request, int $id): JsonResponse
    {
        $kerjaSama = KerjaSama::find($id);

        if (! $kerjaSama) {
            return $this->respond(false, 404, 'Data kerja sama tidak ditemukan.');
        }

        $validator = Validator::make($this->requestData($request), $this->rules(true));

        if ($validator->fails()) {
            return $this->respond(false, 422, 'Validasi gagal.', $validator->errors());
        }

        $validated = $validator->validated();

        if (! empty($validated['tingkat'])) {
            $validated['tingkat'] = TridharmaData::normalizeTingkatKerjaSama($validated['tingkat']);
        }

        $oldValues = $kerjaSama->toArray();

        try {
            DB::transaction(function () use ($kerjaSama, $validated) {
                $kerjaSama->update($validated);
            });
            if (class_exists(AuditLogService::class)) {
                AuditLogService::log('UPDATE', 'KerjaSama', $id, $oldValues, $kerjaSama->fresh()->toArray());
            }
        } catch (\Throwable $e) {
            return $this->respond(false, 500, 'Gagal memperbarui data kerja sama: '.$e->getMessage());
        }

        return $this->respond(true, 200, 'Data kerja sama berhasil diperbarui.', TridharmaData::presentKerjaSama($kerjaSama->fresh($this->relations)));
    }

    // Hapus data kerja sama
    public function destroy(int $id): JsonResponse
    {
        $kerjaSama = KerjaSama::find($id);

        if (! $kerjaSama) {
            return $this->respond(false, 404, 'Data kerja sama tidak ditemukan.');
        }

        // Cek keterkaitan ke evidence (Fitur 10 Flowchart)
        if ($kerjaSama->evidence()->exists()) {
            return $this->respond(false, 422, 'Kerja sama Masih Dipakai: Data kerja sama tidak dapat dihapus karena masih terkait dengan dokumen evidence.');
        }

        try {
            if (class_exists(AuditLogService::class)) {
                AuditLogService::log('DELETE', 'KerjaSama', $id, $kerjaSama->toArray(), null);
            }
            $kerjaSama->delete();
        } catch (\Throwable $e) {
            return $this->respond(false, 500, 'Gagal menghapus data kerja sama: '.$e->getMessage());
        }

        return $this->respond(true, 200, 'Data kerja sama berhasil dihapus.');
    }

    /**
     * Ambil daftar kerja sama yang akan atau sudah kedaluwarsa (Checklist 12).
     */
    public function reminderKedaluwarsa(Request $request): JsonResponse
    {
        $today = now()->toDateString();
        $targetDate = now()->addDays(30)->toDateString();

        $kedaluwarsa = KerjaSama::with(['mitra', 'jenisKerjaSama', 'dosen'])
            ->whereNotNull('tanggal_selesai')
            ->where('tanggal_selesai', '<', $today)
            ->get();

        $segeraBerakhir = KerjaSama::with(['mitra', 'jenisKerjaSama', 'dosen'])
            ->where('status', 'Aktif')
            ->whereNotNull('tanggal_selesai')
            ->whereBetween('tanggal_selesai', [$today, $targetDate])
            ->get();

        return $this->respond(true, 200, 'Data reminder masa berlaku kerja sama berhasil diambil.', [
            'tanggal_hari_ini' => $today,
            'total_kedaluwarsa' => $kedaluwarsa->count(),
            'total_segera_berakhir_30_hari' => $segeraBerakhir->count(),
            'daftar_kedaluwarsa' => $kedaluwarsa,
            'daftar_segera_berakhir' => $segeraBerakhir,
        ]);
    }

    /**
     * Eksekusi sinkronisasi status kedaluwarsa & kirim notifikasi in-app otomatis.
     */
    public function checkKedaluwarsa(): JsonResponse
    {
        $today = now()->toDateString();
        $targetDate = now()->addDays(30)->toDateString();

        // 1. Update status kerja sama yang sudah lewat tanggal selesai
        $expiredList = KerjaSama::where('status', 'Aktif')
            ->whereNotNull('tanggal_selesai')
            ->where('tanggal_selesai', '<', $today)
            ->get();

        $updatedCount = 0;
        foreach ($expiredList as $item) {
            $item->update(['status' => 'Kedaluwarsa']);
            $updatedCount++;

            NotifikasiService::kirimKeRole(
                ['ADMINISTRATOR', 'KAPRODI'],
                'KERJASAMA_KEDALUWARSA',
                'Dokumen Kerja Sama Telah Kedaluwarsa',
                "Dokumen '{$item->judul_kerja_sama}' telah kedaluwarsa pada tanggal {$item->tanggal_selesai}.",
                "/kerja-sama/{$item->getKey()}"
            );
        }

        // 2. Kirim reminder untuk kerja sama yang akan berakhir dalam 30 hari
        $expiringSoon = KerjaSama::where('status', 'Aktif')
            ->whereNotNull('tanggal_selesai')
            ->whereBetween('tanggal_selesai', [$today, $targetDate])
            ->get();

        foreach ($expiringSoon as $item) {
            $sisaHari = now()->diffInDays(Carbon::parse($item->tanggal_selesai));
            NotifikasiService::kirimKeRole(
                ['ADMINISTRATOR', 'KAPRODI'],
                'KERJASAMA_REMINDER',
                'Peringatan Masa Berlaku Kerja Sama',
                "Dokumen '{$item->judul_kerja_sama}' akan berakhir dalam {$sisaHari} hari ({$item->tanggal_selesai}).",
                "/kerja-sama/{$item->getKey()}"
            );
        }

        return $this->respond(true, 200, 'Pemeriksaan status kedaluwarsa dan pengiriman reminder berhasil.', [
            'total_status_diubah_ke_kedaluwarsa' => $updatedCount,
            'total_notifikasi_reminder_dikirim' => $expiringSoon->count(),
        ]);
    }
}
