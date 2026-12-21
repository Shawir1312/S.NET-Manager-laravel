<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Database\Factories\OdcFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** ODC (Optical Distribution Cabinet) di antara server/cabang dan ODP. Induknya splitter atau ODC sebelumnya (berantai). */
class Odc extends Model
{
    /** @use HasFactory<OdcFactory> */
    use HasFactory;

    use Syncable;

    /** @var list<string> */
    protected $fillable = ['router_id', 'splitter_id', 'parent_odc_id', 'path', 'name', 'latitude', 'longitude', 'capacity', 'notes'];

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

    /** ODC ini dan semua ODC di bawahnya (aman bila data melingkar). @return list<int> */
    public function chainIds(): array
    {
        $ids = $level = [$this->id];
        while ($level !== []) {
            $level = self::whereIn('parent_odc_id', $level)->whereNotIn('id', $ids)->pluck('id')->all();
            $ids = [...$ids, ...$level];
        }

        return $ids;
    }

    public function odps(): HasMany
    {
        return $this->hasMany(Odp::class);
    }
}
