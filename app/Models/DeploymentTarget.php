<?php

namespace App\Models;

use App\Enums\TargetStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un alumne (els seus equips) dins un desplegament, amb el seu estat i els intents. */
class DeploymentTarget extends Model
{
    protected $table = 'desplegament_objectius';

    protected $fillable = [
        'desplegament_id', 'alumne_id', 'estat', 'intents', 'darrer_lot_id', 'versio_ok_id', 'be_des_de', 'missatge',
    ];

    protected function casts(): array
    {
        return [
            'estat' => TargetStatus::class,
            'be_des_de' => 'datetime',
        ];
    }

    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class, 'desplegament_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'alumne_id');
    }

    public function lastBatch(): BelongsTo
    {
        return $this->belongsTo(RunBatch::class, 'darrer_lot_id');
    }

    public function okVersion(): BelongsTo
    {
        return $this->belongsTo(ActionVersion::class, 'versio_ok_id');
    }
}
