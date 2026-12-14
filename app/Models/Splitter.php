<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Database\Factories\SplitterFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Splitter optik dari port PON OLT (rasio 1:2 default), keluarannya ke ODC atau ODP. */
class Splitter extends Model
{
    /** @use HasFactory<SplitterFactory> */
    use HasFactory;

    use Syncable;

    public const RATIOS = [2, 4, 8, 16];

    /** @var list<string> */
    protected $fillable = ['router_id', 'pon_port', 'name', 'ratio', 'latitude', 'longitude', 'path', 'notes'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float', 'ratio' => 'integer', 'pon_port' => 'integer', 'path' => 'array'];
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }
}
