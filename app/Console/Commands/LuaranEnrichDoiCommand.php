<?php

namespace App\Console\Commands;

use App\Models\Luaran;
use App\Services\DoiLookupService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('luaran:enrich-doi {--limit=0 : Batas jumlah luaran yang diproses (0 = semua)} {--after-id=0 : Hanya proses luaran dengan id di atas nilai ini} {--force : Periksa ulang luaran yang sudah punya DOI} {--dry-run : Hanya tampilkan hasil tanpa menyimpan} {--no-verify : Simpan DOI tanpa cek ke doi.org} {--trust-source : Simpan DOI yang tercetak di halaman/PDF sumber walau belum terdaftar di doi.org} {--verify-only : Hanya periksa DOI tersimpan, kosongkan yang tidak terdaftar} {--sleep=200 : Jeda antar permintaan dalam milidetik} {--ringkas : Tanpa rincian per luaran}')]
#[Description('Cari dan isi DOI luaran yang masih kosong lewat Crossref/OpenAlex')]
class LuaranEnrichDoiCommand extends Command
{
    public function handle(DoiLookupService $lookupService): int
    {
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');
        $sleep = max(0, (int) $this->option('sleep'));
        $limit = max(0, (int) $this->option('limit'));
        $afterId = max(0, (int) $this->option('after-id'));
        $quiet = (bool) $this->option('ringkas');
        $trustSource = (bool) $this->option('trust-source');

        if ($this->option('verify-only')) {
            return $this->verifyExisting($lookupService, $dryRun, $sleep, $quiet);
        }

        $verify = ! $this->option('no-verify');

        $query = Luaran::query()
            ->with('jenisLuaran')
            ->where(function ($query): void {
                foreach ([
                    'nama_jurnal',
                    'nama_prosiding',
                    'nama_seminar',
                    'judul_buku',
                    'judul_hak_cipta',
                    'nama_produk',
                    'judul_publikasi',
                    'tautan_jurnal',
                    'tautan_buku',
                    'tautan_seminar',
                    'tautan_hki',
                    'tautan_produk',
                ] as $field) {
                    $query->orWhere(function ($query) use ($field): void {
                        $query->whereNotNull($field)->where($field, '!=', '');
                    });
                }
            })
            ->orderBy('id_luaran');

        if (! $force) {
            $query->where(function ($query): void {
                $query->whereNull('doi')->orWhere('doi', '')
                    ->orWhereNull('doi_prosiding')->orWhere('doi_prosiding', '');
            });
        }

        if ($afterId > 0) {
            $query->where('id_luaran', '>', $afterId);
        }

        if ($limit > 0) {
            $query->limit($limit);
        }

        $candidates = $query->get();

        if ($candidates->isEmpty()) {
            $this->info('Tidak ada luaran yang perlu dicari DOI-nya.');

            return self::SUCCESS;
        }

        $found = 0;
        $notFound = 0;
        $unregistered = 0;
        $unregisteredSaved = 0;
        $skipped = 0;
        $perKategori = ['artikel' => 0, 'prosiding' => 0];
        $dilewatiKategori = ['buku' => 0, 'hki' => 0, 'produk' => 0];

        foreach ($candidates as $luaran) {
            $kategori = $this->categoryForDoi($luaran);
            $column = match ($kategori) {
                'prosiding' => 'doi_prosiding',
                'artikel' => 'doi',
                default => null,
            };

            if ($column === null) {
                $dilewatiKategori[$kategori]++;
                $skipped++;

                continue;
            }

            $title = $this->titleForDoi($luaran, $kategori);
            $storedTautanUrls = $this->storedTautanUrls($luaran, $kategori);

            if (! $force && filled($luaran->{$column})) {
                $skipped++;

                continue;
            }

            $perKategori[$kategori]++;

            if ($title === '' && $storedTautanUrls === []) {
                $skipped++;

                continue;
            }

            $doi = null;
            $trusted = false;

            foreach ($storedTautanUrls as $url) {
                $evidence = $lookupService->findDoiInUrlEvidence($url);

                if ($evidence !== null) {
                    $doi = $evidence['doi'];
                    $trusted = $evidence['trusted'];

                    break;
                }
            }

            if ($doi === null && $title !== '') {
                $doi = $lookupService->lookup($title, $luaran->tahun_terbit);
                $trusted = false;
            }

            $savedUnregistered = false;

            if ($doi !== null && $verify && ! $lookupService->isRegistered($doi)) {
                if (! ($trustSource && $trusted)) {
                    $unregistered++;

                    if (! $quiet) {
                        $this->line("   <fg=yellow>tidak terdaftar</> | {$luaran->tahun_terbit} | ".mb_substr($title, 0, 70));
                    }

                    if ($sleep > 0) {
                        usleep($sleep * 1000);
                    }

                    continue;
                }

                $savedUnregistered = true;
            }

            if ($doi === null) {
                $notFound++;

                if (! $quiet) {
                    $this->line("   <fg=gray>tidak ditemukan</> | {$luaran->tahun_terbit} | ".mb_substr($title, 0, 70));
                }

                if ($sleep > 0) {
                    usleep($sleep * 1000);
                }

                continue;
            }

            $found++;

            if ($savedUnregistered) {
                $unregisteredSaved++;
            }

            if (! $quiet) {
                $label = $savedUnregistered
                    ? "<fg=yellow>{$doi} (belum terdaftar, disimpan dari sumber)</>"
                    : "<fg=green;options=bold>{$doi}</>";

                $this->line("   {$label} | {$luaran->tahun_terbit} | ".mb_substr($title, 0, 70));
            }

            if (! $dryRun) {
                $luaran->forceFill([$column => $doi])->save();
            }

            if ($sleep > 0) {
                usleep($sleep * 1000);
            }
        }

        $this->newLine();

        if ($quiet) {
            $this->info("DOI terisi: {$found} dari ".($perKategori['artikel'] + $perKategori['prosiding']).' artikel/prosiding.');

            $dilewati = array_sum($dilewatiKategori);
            if ($dilewati > 0) {
                $this->info("Bukan target DOI: Buku {$dilewatiKategori['buku']}, HKI {$dilewatiKategori['hki']}, Produk {$dilewatiKategori['produk']}.");
            }

            return self::SUCCESS;
        }

        $this->info("Diproses: {$candidates->count()}");
        $this->info("DOI ditemukan: {$found}");
        $this->info("DOI tidak ditemukan: {$notFound}");
        $this->info("DOI tidak terdaftar: {$unregistered}");
        $this->info("Artikel: {$perKategori['artikel']}, Prosiding: {$perKategori['prosiding']}");

        $dilewati = array_sum($dilewatiKategori);
        if ($dilewati > 0) {
            $this->info("Bukan target DOI: Buku {$dilewatiKategori['buku']}, HKI {$dilewatiKategori['hki']}, Produk {$dilewatiKategori['produk']}.");
        }

        if ($unregisteredSaved > 0) {
            $this->info("DOI belum terdaftar (disimpan dari sumber): {$unregisteredSaved}");
        }

        $this->info("Dilewati: {$skipped}".($dryRun ? ' (dry-run, tidak disimpan)' : ''));

        return self::SUCCESS;
    }

    private function categoryForDoi(Luaran $luaran): string
    {
        $jenis = mb_strtolower((string) ($luaran->jenisLuaran?->nama_jenis_luaran ?? ''));

        if (str_contains($jenis, 'prosiding') || str_contains($jenis, 'seminar')) {
            return 'prosiding';
        }

        if (str_contains($jenis, 'buku') || str_contains($jenis, 'monograf')) {
            return 'buku';
        }

        if (str_contains($jenis, 'hki') || str_contains($jenis, 'hak cipta') || str_contains($jenis, 'paten') || str_contains($jenis, 'desain industri')) {
            return 'hki';
        }

        if (str_contains($jenis, 'produk') || str_contains($jenis, 'prototipe')) {
            return 'produk';
        }

        if (filled($luaran->nama_prosiding) || filled($luaran->nama_seminar)) {
            return 'prosiding';
        }

        if (filled($luaran->judul_buku) || filled($luaran->isbn)) {
            return 'buku';
        }

        if (filled($luaran->judul_hak_cipta)) {
            return 'hki';
        }

        if (filled($luaran->nama_produk)) {
            return 'produk';
        }

        return 'artikel';
    }

    private function titleForDoi(Luaran $luaran, string $kategori): string
    {
        $fields = $kategori === 'prosiding'
            ? ['nama_prosiding', 'nama_seminar']
            : ['nama_jurnal', 'judul_publikasi'];

        foreach ($fields as $field) {
            $value = $luaran->{$field} ?? null;

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return '';
    }

    /**
     * @return array<int, string>
     */
    private function storedTautanUrls(Luaran $luaran, string $kategori): array
    {
        $urls = [];

        $fields = $kategori === 'prosiding'
            ? ['tautan_seminar', 'tautan_prosiding', 'tautan', 'url', 'link']
            : ['tautan_jurnal', 'tautan', 'url', 'link'];

        foreach ($fields as $field) {
            $value = trim((string) ($luaran->{$field} ?? ''));

            if ($value !== '') {
                $urls[] = $value;
            }
        }

        return array_values(array_unique($urls));
    }

    private function verifyExisting(DoiLookupService $lookupService, bool $dryRun, int $sleep, bool $quiet): int
    {
        $candidates = Luaran::query()
            ->where(function ($query): void {
                $query->whereNotNull('doi')->where('doi', '!=', '');
            })
            ->orWhere(function ($query): void {
                $query->whereNotNull('doi_prosiding')->where('doi_prosiding', '!=', '');
            })
            ->orderBy('id_luaran')
            ->get();

        $valid = 0;
        $invalid = 0;

        foreach ($candidates as $luaran) {
            foreach (['doi', 'doi_prosiding'] as $column) {
                $doi = trim((string) $luaran->{$column});

                if ($doi === '') {
                    continue;
                }

                if ($lookupService->isRegistered($doi)) {
                    $valid++;

                    continue;
                }

                $invalid++;
                $title = mb_substr((string) ($luaran->nama_jurnal ?? $luaran->nama_prosiding), 0, 60);

                if (! $quiet) {
                    $this->line("   <fg=red>tidak terdaftar</> | {$doi} | {$title}");
                }

                if (! $dryRun) {
                    $luaran->forceFill([$column => null])->save();
                }

                if ($sleep > 0) {
                    usleep($sleep * 1000);
                }
            }
        }

        $this->newLine();
        $this->info("DOI valid: {$valid}");
        $this->info("DOI tidak terdaftar: {$invalid}".($dryRun ? ' (dry-run, tidak dikosongkan)' : ''));

        return self::SUCCESS;
    }
}
