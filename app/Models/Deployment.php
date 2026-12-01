<?php

namespace App\Models;

use App\Enums\DeploymentStatus;
use App\Enums\TargetStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Desplegament: l'encàrrec d'aplicar una acció a uns alumnes (els seus equips) fins que tots
 * estiguin bé. Cada intent és un lot d'execucions normal amb la versió vigent de l'acció.
 */
class Deployment extends Model
{
    protected $table = 'desplegaments';

    protected $fillable = [
        'accio_id', 'modul_id', 'parametres', 'tipus_equip', 'cada_min', 'fins_a', 'estat', 'proper_intent_a',
        'intents', 'darrer_error', 'creat_per', 'aturat_per', 'acabat_a',
    ];

    protected function casts(): array
    {
        return [
            'parametres' => 'array',
            'tipus_equip' => 'array',
            'estat' => DeploymentStatus::class,
            'fins_a' => 'datetime',
            'proper_intent_a' => 'datetime',
            'acabat_a' => 'datetime',
        ];
    }

    public function action(): BelongsTo
    {
        return $this->belongsTo(Action::class, 'accio_id');
    }

    /** Mòdul de context d'una acció de la biblioteca (buit: el de l'acció). */
    public function contextModule(): BelongsTo
    {
        return $this->belongsTo(Module::class, 'modul_id');
    }

    public function targets(): HasMany
    {
        return $this->hasMany(DeploymentTarget::class, 'desplegament_id');
    }

    public function batches(): HasMany
    {
        return $this->hasMany(RunBatch::class, 'desplegament_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creat_per');
    }

    public function stoppedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aturat_per');
    }

    public function scopeRunning(Builder $query): void
    {
        $query->where('estat', DeploymentStatus::Running);
    }

    /** «12 / 15»: alumnes bé sobre els que compten (els exclosos no). */
    public function progressLabel(): string
    {
        $targets = $this->relationLoaded('targets') ? $this->targets : $this->targets()->get();
        $counted = $targets->where('estat', '!=', TargetStatus::Excluded);

        return $counted->where('estat', TargetStatus::Done)->count().' / '.$counted->count();
    }

    /** L'interval en text: «20 min», «1 h», «1 h 30 min». */
    public function intervalLabel(): string
    {
        $h = intdiv($this->cada_min, 60);
        $m = $this->cada_min % 60;

        return trim(($h ? "{$h} h " : '').($m ? "{$m} min" : ''));
    }
}
