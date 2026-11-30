<?php

namespace App\Http\Concerns;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait HasTridharmaResponse
{
    /**
     * Flag data simulasi: dari request atau konfigurasi deployment.
     */
    protected function isSimulation(Request $request): bool
    {
        return $request->boolean('is_simulation')
            || filter_var(config('tridharma.is_simulation', false), FILTER_VALIDATE_BOOL);
    }

    /**
     * Meta pagination yang konsisten untuk semua endpoint daftar.
     *
     * @return array<string, mixed>
     */
    protected function paginationMeta(LengthAwarePaginator $paginator, Request $request): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
            'has_more' => $paginator->hasMorePages(),
            'is_simulation' => $this->isSimulation($request),
            'links' => $paginator->onEachSide(2)->linkCollection()
                ->map(fn ($link) => [
                    'url' => $link['url'],
                    'label' => $link['label'],
                    'active' => (bool) $link['active'],
                ])
                ->all(),
        ];
    }

    /**
     * Respons daftar dengan format lama tetap utuh pada `data`, ditambah `meta`.
     */
    protected function respondPaginated(
        Request $request,
        LengthAwarePaginator $paginator,
        string $message,
        int $code = 200,
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'code' => $code,
            'message' => $message,
            'data' => $paginator,
            'meta' => $this->paginationMeta($paginator, $request),
        ], $code);
    }

    /**
     * Respons non-paginasi dengan meta filter yang seragam.
     *
     * @param array<string, mixed> $meta
     * @param mixed $data
     */
    protected function respondWithMeta(
        Request $request,
        array $meta,
        string $message,
        mixed $data = null,
        int $code = 200,
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'code' => $code,
            'message' => $message,
            'data' => $data,
            'meta' => array_merge([
                'is_simulation' => $this->isSimulation($request),
            ], $meta),
        ], $code);
    }
}
