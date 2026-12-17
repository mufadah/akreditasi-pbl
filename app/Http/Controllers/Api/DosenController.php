<?php

namespace App\Http\Controllers\Api;

use App\Exports\DosenExport;
use App\Http\Controllers\Controller;
use App\Imports\DosenImport;
use App\Models\BidangKeahlian;
use App\Models\Dosen;
use App\Models\JabatanAkademik;
use App\Models\Pendidikan;
use App\Services\PdaDosenMasterSyncService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Validators\ValidationException;
use OpenApi\Attributes as OA;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

#[OA\OpenApi(
    info: new OA\Info(title: 'API Tridharma & Akreditasi PBL', version: '1.0.0'),
    components: new OA\Components(
        securitySchemes: [
            new OA\SecurityScheme(securityScheme: 'bearerAuth', type: 'http', scheme: 'bearer', bearerFormat: 'JWT'),
        ],
    ),
)]
class DosenController extends Controller
{
    // Ambil daftar dosen dengan filter pencarian dan status
    #[OA\Get(
        path: '/api/dosen',
        tags: ['Dosen'],
        summary: 'Semua Data Dosen',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'search', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'status_dosen', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['DTPS', 'DTT', 'NONAKTIF'])),
            new OA\Parameter(name: 'status_keaktifan', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['Aktif', 'Cuti', 'Non-Aktif'])),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Daftar dosen berhasil diambil.',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(
                            property: 'data',
                            type: 'object',
                            properties: [
                                new OA\Property(
                                    property: 'data',
                                    type: 'array',
                                    items: new OA\Items(
                                        type: 'object',
                                        properties: [
                                            new OA\Property(property: 'id_dosen', type: 'integer', example: 1),
                                            new OA\Property(property: 'nidn', type: 'string', example: '0015088501'),
                                            new OA\Property(property: 'nama_dosen', type: 'string', example: 'Dr. Ahmad Dahlan'),
                                            new OA\Property(property: 'jurusan', type: 'string', nullable: true, example: 'Teknik Elektro'),
                                            new OA\Property(property: 'prodi', type: 'string', nullable: true, example: 'D4 - Teknologi Rekayasa Komputer'),
                                            new OA\Property(property: 'status_dosen', type: 'string', enum: ['DTPS', 'DTT', 'NONAKTIF'], example: 'DTPS'),
                                            new OA\Property(property: 'status_keaktifan', type: 'string', enum: ['Aktif', 'Cuti', 'Non-Aktif'], example: 'Aktif'),
                                            new OA\Property(property: 'pendidikan_terakhir', type: 'string', nullable: true, example: 'S3'),
                                            new OA\Property(
                                                property: 'jabatan_akademik',
                                                type: 'object',
                                                nullable: true,
                                                properties: [
                                                    new OA\Property(property: 'id_jabatan', type: 'integer', example: 3),
                                                    new OA\Property(property: 'nama_jabatan', type: 'string', example: 'Lektor Kepala'),
                                                ],
                                            ),
                                            new OA\Property(property: 'sertifikasi_dosen', type: 'string', nullable: true, example: 'Tersertifikasi'),
                                        ],
                                    ),
                                ),
                                new OA\Property(property: 'current_page', type: 'integer', example: 1),
                                new OA\Property(property: 'total', type: 'integer', example: 25),
                            ],
                        ),
                    ],
                ),
            ),
        ],
    )]
    public function index(Request $request): JsonResponse
    {
        // Query dengan relasi jabatan, pendidikan, dan bidang keahlian
        $query = Dosen::with(['jabatanAkademik', 'pendidikan', 'bidangKeahlian']);

        // Filter pencarian nama, NIDN, atau NUPTK
        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('nama_dosen', 'like', "%{$search}%")
                    ->orWhere('nidn', 'like', "%{$search}%")
                    ->orWhere('nuptk', 'like', "%{$search}%");
            });
        }

        // Filter status dosen (DTPS, DTT, NONAKTIF)
        $statusDosen = $request->query('status_dosen', $request->query('status'));
        if ($statusDosen !== null && $statusDosen !== '') {
            $query->where('status_dosen', $statusDosen);
        }

        if ($statusKeaktifan = $request->query('status_keaktifan')) {
            $query->where('status_keaktifan', $statusKeaktifan);
        }

        // Sertakan data yang di-soft-delete jika parameter with_trashed ada
        if ($request->boolean('with_trashed')) {
            $query->withTrashed();
        }

        // Paginasi data 10 per halaman
        $dosen = $query->paginate($request->integer('per_page', 10));
        $dosen->getCollection()->each(fn (Dosen $lecturer) => $this->addAcademicSummaryAttributes($lecturer));

        return response()->json([
            'success' => true,
            'data' => $dosen,
        ]);
    }

    #[OA\Post(
        path: '/api/dosen/sync-pda',
        tags: ['Dosen'],
        summary: 'Sinkronisasi master dosen dan jabatan fungsional dari PDA',
        description: 'Menjalankan sinkronisasi master dosen PDA. Hanya dapat digunakan oleh administrator.',
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Sinkronisasi master dosen berhasil dijalankan.',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(property: 'message', type: 'string', example: 'Sinkronisasi master dosen PDA berhasil.'),
                        new OA\Property(
                            property: 'data',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'created', type: 'integer', example: 3),
                                new OA\Property(property: 'updated', type: 'integer', example: 5),
                                new OA\Property(property: 'skipped', type: 'integer', example: 0),
                                new OA\Property(property: 'semester', type: 'string', nullable: true, example: '2026/2027 Ganjil'),
                            ],
                        ),
                    ],
                ),
            ),
            new OA\Response(
                response: 502,
                description: 'PDA tidak dapat diakses atau memblokir pengambilan data.',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: false),
                        new OA\Property(property: 'message', type: 'string', example: 'Sinkronisasi master dosen dari PDA gagal.'),
                        new OA\Property(property: 'error', type: 'string', example: 'PDA mengembalikan HTTP 403 saat mengambil direktori dosen.'),
                    ],
                ),
            ),
        ],
    )]
    public function syncPda(PdaDosenMasterSyncService $syncService): JsonResponse
    {
        try {
            $result = $syncService->sync();
        } catch (ConnectionException|RuntimeException $exception) {
            return response()->json([
                'success' => false,
                'message' => 'Sinkronisasi master dosen dari PDA gagal.',
                'error' => $exception->getMessage(),
            ], 502);
        }

        return response()->json([
            'success' => true,
            'message' => 'Sinkronisasi master dosen PDA berhasil.',
            'data' => $result,
        ]);
    }

    #[OA\Get(
        path: '/api/dosen/export',
        tags: ['Dosen'],
        summary: 'Export seluruh data master dosen ke format Excel (.xlsx)',
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(
                response: 200,
                description: 'File Excel seluruh data master dosen.',
                content: new OA\MediaType(
                    mediaType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    schema: new OA\Schema(type: 'string', format: 'binary'),
                ),
            ),
        ],
    )]
    public function exportExcel(): BinaryFileResponse
    {
        return Excel::download(new DosenExport, 'dosen.xlsx');
    }

    // Tambah data dosen baru (Aksi 2: Input NIDN, NUPTK, Nama, Jabatan, Bidang Keahlian, Status DTPS atau DTT)
    #[OA\Post(
        path: '/api/dosen',
        tags: ['Dosen'],
        summary: 'Tambah Data Dosen',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                type: 'object',
                example: [
                    'nidn' => '0015088501',
                    'nama_dosen' => 'Dr. Ahmad Dahlan',
                    'pendidikan_terakhir' => 'S3 Ilmu Komputer',
                    'jabatan_akademik' => 'Lektor Kepala',
                    'sertifikasi_dosen' => 'Tersertifikasi',
                    'jurusan' => 'Teknik Elektro',
                    'prodi' => 'D4 - Teknologi Rekayasa Komputer',
                ],
                properties: [
                    new OA\Property(property: 'nidn', type: 'string', example: '0015088501'),
                    new OA\Property(property: 'nama_dosen', type: 'string', example: 'Dr. Ahmad Dahlan'),
                    new OA\Property(property: 'pendidikan_terakhir', type: 'string', nullable: true, example: 'S3 Ilmu Komputer'),
                    new OA\Property(property: 'jabatan_akademik', type: 'string', nullable: true, example: 'Lektor Kepala'),
                    new OA\Property(property: 'sertifikasi_dosen', type: 'string', nullable: true, example: 'Tersertifikasi'),
                    new OA\Property(property: 'jurusan', type: 'string', nullable: true, maxLength: 255, example: 'Teknik Elektro'),
                    new OA\Property(property: 'prodi', type: 'string', nullable: true, maxLength: 255, example: 'D4 - Teknologi Rekayasa Komputer'),
                ],
            ),
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Data dosen berhasil ditambahkan.',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(property: 'message', type: 'string', example: 'Data dosen berhasil ditambahkan.'),
                        new OA\Property(
                            property: 'data',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'id_dosen', type: 'integer', example: 1),
                                new OA\Property(property: 'nidn', type: 'string', example: '0015088501'),
                                new OA\Property(property: 'nuptk', type: 'string', nullable: true, example: '198501012010011001'),
                                new OA\Property(property: 'nama_dosen', type: 'string', example: 'Dr. Ahmad Dahlan'),
                                new OA\Property(property: 'email', type: 'string', format: 'email', example: 'ahmad.dahlan@polines.ac.id'),
                                new OA\Property(property: 'status_dosen', type: 'string', enum: ['DTPS', 'DTT', 'NONAKTIF'], example: 'DTPS'),
                                new OA\Property(property: 'status_keaktifan', type: 'string', enum: ['Aktif', 'Cuti', 'Non-Aktif'], example: 'Aktif'),
                                new OA\Property(
                                    property: 'jabatan_akademik',
                                    type: 'object',
                                    nullable: true,
                                    properties: [
                                        new OA\Property(property: 'id_jabatan', type: 'integer', example: 3),
                                        new OA\Property(property: 'nama_jabatan', type: 'string', example: 'Lektor Kepala'),
                                    ],
                                ),
                                new OA\Property(property: 'pendidikan_terakhir', type: 'string', nullable: true, example: 'S3'),
                                new OA\Property(property: 'sertifikasi_dosen', type: 'string', nullable: true, example: 'Tersertifikasi'),
                                new OA\Property(property: 'jurusan', type: 'string', nullable: true, example: 'Teknik Elektro'),
                                new OA\Property(property: 'prodi', type: 'string', nullable: true, example: 'D4 - Teknologi Rekayasa Komputer'),
                            ],
                        ),
                    ],
                ),
            ),
        ],
    )]
    public function store(Request $request): JsonResponse
    {
        $input = $this->mapAcademicAliases($request->all());

        // Mapping nama -> nama_dosen
        if ($request->filled('nama') && ! $request->filled('nama_dosen')) {
            $input['nama_dosen'] = $request->input('nama');
        }

        // Resolusi jabatan (ID atau string nama jabatan)
        if (! empty($input['jabatan']) && empty($input['id_jabatan'])) {
            $jabatanVal = $input['jabatan'];
            if (is_numeric($jabatanVal)) {
                $input['id_jabatan'] = (int) $jabatanVal;
            } else {
                $jabatan = JabatanAkademik::where('nama_jabatan', $jabatanVal)->first();
                $input['id_jabatan'] = $jabatan ? $jabatan->id_jabatan : 1;
            }
        } elseif (empty($input['id_jabatan'])) {
            $input['id_jabatan'] = 1;
        }

        // Resolusi pendidikan (ID atau string jenjang)
        if (! empty($input['pendidikan']) && empty($input['id_pendidikan'])) {
            $pendidikanVal = $input['pendidikan'];
            if (is_numeric($pendidikanVal)) {
                $input['id_pendidikan'] = (int) $pendidikanVal;
            } else {
                $pendidikan = Pendidikan::where('jenjang', $pendidikanVal)->first();
                $input['id_pendidikan'] = $pendidikan ? $pendidikan->id_pendidikan : 1;
            }
        } elseif (empty($input['id_pendidikan'])) {
            $input['id_pendidikan'] = 1;
        }

        // Email otomatis jika tidak disediakan
        if (! $request->filled('email') && $request->filled('nidn')) {
            $input['email'] = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) $request->input('nidn'))).'@polines.ac.id';
        }

        // Status DTPS atau DTT
        if ($request->filled('status_dosen')) {
            $statusUpper = strtoupper((string) $request->input('status_dosen'));
            $input['status_dosen'] = in_array($statusUpper, ['DTT', 'NONAKTIF']) ? $statusUpper : 'DTPS';
        } else {
            $input['status_dosen'] = 'DTPS';
        }

        // Resolusi bidang keahlian jika dikirim array nama bidang
        if ($request->filled('bidang_keahlian') && ! $request->filled('bidang_keahlian_ids')) {
            $bidangVal = $request->input('bidang_keahlian');
            $bidangIds = [];
            foreach ((array) $bidangVal as $b) {
                if (is_numeric($b)) {
                    $bidangIds[] = (int) $b;
                } else {
                    $item = BidangKeahlian::where('nama_bidang', $b)->first();
                    if ($item) {
                        $bidangIds[] = $item->id_bidang_keahlian;
                    }
                }
            }
            $input['bidang_keahlian_ids'] = $bidangIds;
        }

        // Validasi input data dosen
        $validator = Validator::make($input, [
            'id_jabatan' => 'required|exists:jabatan_akademik,id_jabatan',
            'id_pendidikan' => 'required|exists:pendidikan,id_pendidikan',
            'nidn' => 'required|string|unique:dosen,nidn|max:30',
            'nuptk' => 'nullable|string|max:50',
            'nama_dosen' => 'required|string|max:255',
            'email' => 'required|email|unique:dosen,email|max:255',
            'status_dosen' => 'nullable|string|in:DTPS,DTT,NONAKTIF',
            'sertifikasi' => 'nullable|string|max:255',
            'jurusan' => 'nullable|string|max:255',
            'prodi' => 'nullable|string|max:255',
            'bidang_keahlian_ids' => 'nullable|array',
            'bidang_keahlian_ids.*' => 'exists:bidang_keahlian,id_bidang_keahlian',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();

        $dosen = DB::transaction(function () use ($validated): Dosen {
            $dosenAttributes = $validated;
            unset($dosenAttributes['bidang_keahlian_ids']);

            $dosen = Dosen::create($dosenAttributes);
            $this->syncExpertise($dosen, $validated['bidang_keahlian_ids'] ?? []);
            $dosen->recordHistory('MANUAL');

            return $dosen;
        });

        // Tampilkan Pesan Berhasil
        return response()->json([
            'success' => true,
            'message' => 'Data dosen berhasil ditambahkan.',
            'data' => $this->addAcademicSummaryAttributes($dosen->load(['jabatanAkademik', 'pendidikan', 'bidangKeahlian'])),
        ], 201);
    }

    // Ambil detail satu dosen beserta riwayat Tridharma (Screen: Detail Dosen)
    #[OA\Get(
        path: '/api/dosen/{id}',
        tags: ['Dosen'],
        summary: 'Detail Dosen',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Detail dosen berhasil diambil.',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(
                            property: 'data',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'id_dosen', type: 'integer', example: 1),
                                new OA\Property(property: 'nidn', type: 'string', example: '0015088501'),
                                new OA\Property(property: 'nama_dosen', type: 'string', example: 'Dr. Ahmad Dahlan'),
                                new OA\Property(property: 'jurusan', type: 'string', nullable: true, example: 'Teknik Elektro'),
                                new OA\Property(property: 'prodi', type: 'string', nullable: true, example: 'D4 - Teknologi Rekayasa Komputer'),
                                new OA\Property(property: 'status_dosen', type: 'string', enum: ['DTPS', 'DTT', 'NONAKTIF'], example: 'DTPS'),
                                new OA\Property(property: 'status_keaktifan', type: 'string', enum: ['Aktif', 'Cuti', 'Non-Aktif'], example: 'Aktif'),
                                new OA\Property(property: 'pendidikan', type: 'object', nullable: true),
                                new OA\Property(property: 'pendidikan_terakhir', type: 'string', nullable: true, example: 'S3'),
                                new OA\Property(
                                    property: 'jabatan_akademik',
                                    type: 'object',
                                    nullable: true,
                                    properties: [
                                        new OA\Property(property: 'id_jabatan', type: 'integer', example: 3),
                                        new OA\Property(property: 'nama_jabatan', type: 'string', example: 'Lektor Kepala'),
                                    ],
                                ),
                                new OA\Property(property: 'bidang_keahlian', type: 'array', items: new OA\Items(type: 'object')),
                                new OA\Property(property: 'penelitian', type: 'array', items: new OA\Items(type: 'object')),
                                new OA\Property(property: 'pkm', type: 'array', items: new OA\Items(type: 'object')),
                                new OA\Property(property: 'luaran', type: 'array', items: new OA\Items(type: 'object')),
                                new OA\Property(property: 'buku', type: 'array', items: new OA\Items(type: 'object')),
                                new OA\Property(property: 'hki', type: 'array', items: new OA\Items(type: 'object')),
                                new OA\Property(property: 'sertifikasi', type: 'array', items: new OA\Items(type: 'object')),
                                new OA\Property(property: 'sertifikasi_dosen', type: 'string', nullable: true, example: 'Tersertifikasi'),
                            ],
                        ),
                    ],
                ),
            ),
        ],
    )]
    public function show(int $id): JsonResponse
    {
        $dosen = Dosen::with([
            'jabatanAkademik',
            'pendidikan',
            'bidangKeahlian',
            'penelitian.jenisKegiatan',
            'penelitian.luaran.jenisLuaran',
            'pkm.jenisKegiatan',
            'pkm.luaran.jenisLuaran',
            'luaran.jenisLuaran',
            'buku',
            'hki.jenisHki',
            'sertifikasi',
        ])->find($id);

        if (! $dosen) {
            return response()->json([
                'success' => false,
                'message' => 'Data dosen tidak ditemukan.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->addAcademicSummaryAttributes($dosen),
        ]);
    }

    #[OA\Patch(
        path: '/api/dosen/{id}/status',
        tags: ['Dosen'],
        summary: 'Ubah status keaktifan dosen',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                type: 'object',
                required: ['status_keaktifan'],
                properties: [
                    new OA\Property(property: 'status_keaktifan', type: 'string', enum: ['Aktif', 'Cuti', 'Non-Aktif'], example: 'Cuti'),
                    new OA\Property(property: 'status', type: 'string', enum: ['Aktif', 'Cuti', 'Non-Aktif'], nullable: true, description: 'Alias kompatibilitas untuk status_keaktifan.'),
                ],
            ),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Status keaktifan dosen berhasil diperbarui.',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(property: 'message', type: 'string'),
                        new OA\Property(
                            property: 'data',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'id_dosen', type: 'integer', example: 1),
                                new OA\Property(property: 'status_dosen', type: 'string', enum: ['DTPS', 'DTT', 'NONAKTIF'], example: 'DTPS'),
                                new OA\Property(property: 'status_keaktifan', type: 'string', enum: ['Aktif', 'Cuti', 'Non-Aktif'], example: 'Cuti'),
                            ],
                        ),
                    ],
                ),
            ),
            new OA\Response(response: 404, description: 'Data dosen tidak ditemukan.'),
            new OA\Response(response: 422, description: 'Status keaktifan tidak valid.'),
        ],
    )]
    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $dosen = Dosen::find($id);
        if (! $dosen) {
            return response()->json([
                'success' => false,
                'message' => 'Data dosen tidak ditemukan.',
            ], 404);
        }

        $input = $request->all();
        if (! array_key_exists('status_keaktifan', $input) && array_key_exists('status', $input)) {
            $input['status_keaktifan'] = $input['status'];
        }

        $validated = Validator::make($input, [
            'status_keaktifan' => 'required|string|in:Aktif,Cuti,Non-Aktif',
        ])->validate();

        $dosen->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Status keaktifan dosen berhasil diperbarui.',
            'data' => [
                'id_dosen' => $dosen->id_dosen,
                'status_dosen' => $dosen->status_dosen,
                'status_keaktifan' => $dosen->status_keaktifan,
            ],
        ]);
    }

    // Aksi 3: Impor data dosen dari file Excel atau CSV
    public function importExcel(Request $request): JsonResponse
    {
        // Validasi file upload (wajib file spreadsheet Excel atau CSV, maks 5MB)
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt|max:5120',
        ]);

        try {
            // Proses import file Excel atau CSV
            Excel::import(new DosenImport, $request->file('file'));

            // Tampilkan Pesan Berhasil
            return response()->json([
                'success' => true,
                'message' => 'Data dosen berhasil diimpor dari file Excel atau CSV.',
            ]);
        } catch (ValidationException $e) {
            // Tangkap error jika ada baris yang tidak valid
            $failures = $e->failures();
            $errors = [];

            foreach ($failures as $failure) {
                $errors[] = [
                    'row' => $failure->row(),
                    'attribute' => $failure->attribute(),
                    'errors' => $failure->errors(),
                    'values' => $failure->values(),
                ];
            }

            return response()->json([
                'success' => false,
                'message' => 'Terdapat kesalahan validasi pada data Excel atau CSV.',
                'errors' => $errors,
            ], 422);
        } catch (\Exception $e) {
            // Tangkap error umum lainnya
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengimpor file: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Map frontend-friendly names to the persisted lecturer attributes.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function mapAcademicAliases(array $input): array
    {
        foreach ([
            'jabatan_akademik' => 'jabatan',
            'pendidikan_terakhir' => 'pendidikan',
            'sertifikasi_dosen' => 'sertifikasi',
        ] as $alias => $attribute) {
            if (array_key_exists($alias, $input) && ! array_key_exists($attribute, $input)) {
                $input[$attribute] = $input[$alias];
            }
        }

        return $input;
    }

    /**
     * @param  array<int, int|string>  $ids
     */
    private function syncExpertise(Dosen $dosen, array $ids): void
    {
        $syncData = [];
        if ($ids !== []) {
            $bidangItems = BidangKeahlian::whereIn('id_bidang_keahlian', $ids)->get();
            foreach ($bidangItems as $item) {
                $syncData[$item->id_bidang_keahlian] = [
                    'nama_bidang_keahlian_dosen' => $item->nama_bidang,
                ];
            }
        }

        $dosen->bidangKeahlian()->sync($syncData);
    }

    private function addAcademicSummaryAttributes(Dosen $dosen): Dosen
    {
        return $dosen
            ->setAttribute('pendidikan_terakhir', $dosen->pendidikan?->jenjang)
            ->setAttribute('sertifikasi_dosen', $dosen->sertifikasi);
    }
}
