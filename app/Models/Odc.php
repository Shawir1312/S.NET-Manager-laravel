<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Database\Factories\OdcFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** ODC (Optical Distribution Cabinet) di antara server/cabang dan ODP. */
class Odc extends Model
{
    /** @use HasFactory<OdcFactory> */
    use HasFactory;

    use Syncable;

    /** @var list<string> */
    protected $fillable = ['router_id', 'splitter_id', 'path', 'name', 'latitude', 'longitude', 'capacity', 'notes'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float', 'capacity' => 'integer', 'path' => 'array'];
    }

    public function splitter(): BelongsTo
    {
        return $this->belongsTo(Splitter::class);
    }

    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

    public function odps(): HasMany
    {
        return $this->hasMany(Odp::class);
    }
}
