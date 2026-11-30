<?php

namespace App\Http\Controllers\Api;

use App\Http\Concerns\HasTridharmaResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Fondasi POST transaksional yang membuat data Tridharma sekaligus evidence.
 *
 * Endpoint ini hanya membungkus controller store yang sudah ada, sehingga
 * aturan validasi dan perilaku endpoint lama tidak diubah.
 */
class TridharmaEvidenceController extends Controller
{
    use HasTridharmaResponse;

    /**
     * @var array<string, array<string, string>>
     */
    private const ENTITIES = [
        'kegiatan' => [
            'controller' => KegiatanController::class,
            'path' => '/api/kegiatan',
            'id_field' => 'id_kegiatan',
            'label' => 'kegiatan',
        ],
        'luaran' => [
            'controller' => LuaranController::class,
            'path' => '/api/luaran',
            'id_field' => 'id_luaran',
            'label' => 'luaran',
        ],
        'kerja_sama' => [
            'controller' => KerjaSamaController::class,
            'path' => '/api/kerja-sama',
            'id_field' => 'id_kerja_sama',
            'evidence_field' => 'id_kerjasama',
            'label' => 'kerja sama',
        ],
    ];

    /**
     * Buat data induk dan evidence dalam satu transaksi.
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'jenis' => ['required', 'string', Rule::in(array_keys(self::ENTITIES))],
            'data' => ['required', 'array'],
            'evidence' => ['required', 'array'],
            'konfirmasi_lanjut' => ['nullable', 'boolean'],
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
                'meta' => ['is_simulation' => $this->isSimulation($request), 'rolled_back' => true],
            ], 422);
        }

        $jenis = (string) $request->input('jenis');
        $entity = self::ENTITIES[$jenis];
        $payload = (array) $request->input('data');
        $evidencePayload = (array) $request->input('evidence');

        // Konfirmasi duplikasi URL berada di root wrapper dan diteruskan ke EvidenceController.
        if ($request->boolean('konfirmasi_lanjut')) {
            $evidencePayload['konfirmasi_lanjut'] = true;
        }

        DB::beginTransaction();

        try {
            $parentResponse = $this->invokeStore(
                $entity['controller'],
                $entity['path'],
                $payload,
                $request
            );

            if ($parentResponse->getStatusCode() !== 201) {
                DB::rollBack();

                return $this->withRollbackMeta($parentResponse, $request);
            }

            $parent = $parentResponse->getData(true)['data'] ?? null;
            $parentId = is_array($parent) ? ($parent[$entity['id_field']] ?? null) : null;

            if (! $parentId) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'code' => 500,
                    'message' => 'Data induk berhasil dibuat tetapi ID tidak ditemukan pada respons.',
                    'meta' => ['is_simulation' => $this->isSimulation($request), 'rolled_back' => true],
                ], 500);
            }

            $evidenceField = $entity['evidence_field'] ?? $entity['id_field'];
            $evidencePayload[$evidenceField] = $parentId;
            if ($jenis === 'kerja_sama') {
                $evidencePayload['id_kerja_sama'] = $parentId;
            }

            $evidenceResponse = $this->invokeStore(
                EvidenceController::class,
                '/api/evidence',
                $evidencePayload,
                $request
            );

            if ($evidenceResponse->getStatusCode() !== 201) {
                DB::rollBack();

                return $this->withRollbackMeta($evidenceResponse, $request);
            }

            $evidence = $evidenceResponse->getData(true)['data'] ?? [];
            DB::commit();
        } catch (RuntimeException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'code' => 422,
                'message' => $e->getMessage(),
                'meta' => ['is_simulation' => $this->isSimulation($request), 'rolled_back' => true],
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'code' => 500,
                'message' => 'Gagal menyimpan data Tridharma beserta evidence: '.$e->getMessage(),
                'meta' => ['is_simulation' => $this->isSimulation($request), 'rolled_back' => true],
            ], 500);
        }

        return response()->json([
            'success' => true,
            'code' => 201,
            'message' => 'Data '.$entity['label'].' beserta evidence berhasil disimpan.',
            'data' => [
                'jenis' => $jenis,
                $entity['id_field'] => $parentId,
                $jenis => $parent,
                'evidence' => $evidence,
                'evidence_url' => $evidence['url_drive'] ?? $evidence['url_evidence'] ?? null,
            ],
            'meta' => [
                'is_simulation' => $this->isSimulation($request),
                'entity' => $jenis,
            ],
        ], 201);
    }

    /**
     * Panggil controller store existing tanpa mengubah kontrak atau validasinya.
     *
     * @param  class-string  $controllerClass
     * @param  array<string, mixed>  $payload
     */
    private function invokeStore(
        string $controllerClass,
        string $path,
        array $payload,
        Request $source
    ): JsonResponse {
        $internal = Request::create(
            $path,
            'POST',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => $source->header('Authorization', ''),
            ],
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );

        foreach (['auth_user', 'jwt_role', 'jwt_permissions', 'jwt_payload', 'current_dosen_id'] as $key) {
            if ($source->attributes->has($key)) {
                $internal->attributes->set($key, $source->attributes->get($key));
            }
        }

        if ($source->input('auth_user') !== null) {
            $internal->merge(['auth_user' => $source->input('auth_user')]);
        }

        $response = app($controllerClass)->store($internal);

        if (! $response instanceof JsonResponse) {
            throw new RuntimeException('Controller tujuan tidak mengembalikan respons JSON.');
        }

        return $response;
    }

    /**
     * Beri tahu klien bahwa transaksi wrapper dibatalkan, tanpa mengubah pesan
     * asli yang diberikan controller existing.
     */
    private function withRollbackMeta(JsonResponse $response, Request $request): JsonResponse
    {
        $payload = $response->getData(true);
        $payload['meta'] = array_merge($payload['meta'] ?? [], [
            'is_simulation' => $this->isSimulation($request),
            'rolled_back' => true,
        ]);

        return response()->json($payload, $response->getStatusCode());
    }
}
