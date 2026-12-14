<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Database\Factories\OdpFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** ODP (Optical Distribution Point) di antara server/cabang dan pelanggan. */
class Odp extends Model
{
    /** @use HasFactory<OdpFactory> */
    use HasFactory;

    use Syncable;

    /** @var list<string> */
    protected $fillable = ['router_id', 'splitter_id', 'path', 'odc_id', 'name', 'latitude', 'longitude', 'capacity', 'notes'];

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

    public function odc(): BelongsTo
    {
        return $this->belongsTo(Odc::class);
    }

    public function customers(): HasMany
    {
        return $this->hasMany(PppoeCustomer::class);
    }
}
