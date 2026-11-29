<?php

namespace App\Http\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Filter, paginasi, dan meta konsisten untuk endpoint konsumsi API Akreditasi.
 */
trait HandlesTridharmaQueries
{
    /**
     * Cocokkan id_prodi pada baris dosen. Kolom kanonik id_prodi dipakai bila
     * sudah terisi; fallback ke teks prodi untuk data lama yang belum di-backfill.
     */
    protected function matchProdi(Builder $query, Request $request): void
    {
        if (! $request->filled('id_prodi')) {
            return;
        }

        $prodi = trim((string) $request->query('id_prodi'));

        $query->where(function ($q) use ($prodi) {
            $q->where('id_prodi', $prodi)
                ->orWhere('prodi', 'like', '%'.$prodi.'%');
        });
    }

    /**
     * Filter id_prodi diterapkan pada relasi dosen.
     */
    protected function applyProdiFilter(Builder $query, Request $request, string $dosenRelation): void
    {
        if (! $request->filled('id_prodi')) {
            return;
        }

        $query->whereHas($dosenRelation, fn ($q) => $this->matchProdi($q, $request));
    }

    /**
     * Paginate dengan dukungan page/per_page serta all=true untuk mengambil
     * seluruh halaman data.
     */
    protected function paginateForApi(Builder $query, Request $request): LengthAwarePaginator
    {
        $perPage = $request->integer('per_page', 10);
        $takeAll = $request->boolean('all') || $perPage <= 0;

        if ($takeAll) {
            $perPage = max(1, min(10000, (int) $query->count()));
        } else {
            $perPage = min(max(1, $perPage), 10000);
        }

        return $query->paginate($perPage);
    }

    /**
     * @template T
     *
     * @param  callable(T): T  $transformer
     */
    protected function transformPaginator(LengthAwarePaginator $paginator, callable $transformer): LengthAwarePaginator
    {
        $paginator->setCollection($paginator->getCollection()->map($transformer));

        return $paginator;
    }

    /**
     * @return array<string, mixed>
     */
    protected function metaForPagination(LengthAwarePaginator $paginator, Request $request): array
    {
        $pagination = [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
            'has_more' => $paginator->hasMorePages(),
        ];

        // Field pagination juga tersedia di root meta untuk kompatibilitas
        // dengan klien lama yang belum membaca meta.pagination.*.
        return array_merge($pagination, [
            'pagination' => $pagination,
            'filters' => $this->requestedFilters($request),
            'is_simulation' => $this->isSimulation($request),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function metaForSummary(Request $request): array
    {
        return [
            'pagination' => null,
            'filters' => $this->requestedFilters($request),
            'is_simulation' => $this->isSimulation($request),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function requestedFilters(Request $request): array
    {
        $filters = $request->only([
            'id_prodi',
            'tahun',
            'page',
            'per_page',
            'all',
            'search',
            'jenis',
            'kategori',
            'kategori_publikasi',
            'kategori_hki',
            'kategori_kerja_sama',
            'status',
            'status_aktif',
            'tingkat',
            'id_dosen',
            'id_jenis_kegiatan',
            'id_jenis_luaran',
            'id_kegiatan',
        ]);

        return array_filter($filters, fn ($value) => $value !== null && $value !== '');
    }
}
