<?php

namespace App\Models;

use Database\Factories\AiMemoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Satu pelajaran/aturan yang diingat Asisten AI (disertakan ke setiap percakapan). */
class AiMemory extends Model
{
    /** @use HasFactory<AiMemoryFactory> */
    use HasFactory;

    /** Batas memori yang dikirim ke AI agar prompt tetap ringkas. */
    public const MAX = 100;

    protected $fillable = ['content', 'created_by', 'group_jid'];
}
