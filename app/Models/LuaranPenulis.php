<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LuaranPenulis extends Model
{
    protected $table = 'luaran_penulis';

    protected $primaryKey = 'id_luaran_penulis';

    protected $fillable = [
        'id_luaran',
        'id_dosen',
        'id_penulis_pda',
        'id_sdm',
        'nama',
        'urutan',
        'afiliasi',
        'peran',
        'jenis',
        'corresponding_author',
        'is_local_dosen',
        'slug',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'urutan' => 'integer',
            'corresponding_author' => 'boolean',
            'is_local_dosen' => 'boolean',
        ];
    }

    public function luaran(): BelongsTo
    {
        return $this->belongsTo(Luaran::class, 'id_luaran', 'id_luaran');
    }

    public function dosen(): BelongsTo
    {
        return $this->belongsTo(Dosen::class, 'id_dosen', 'id_dosen');
    }
}
