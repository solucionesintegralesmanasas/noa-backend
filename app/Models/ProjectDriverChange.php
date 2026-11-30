<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToCompany;
use App\Traits\FormatsDates;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Registro de un cambio o intercambio de conductor en un proyecto.
 *
 * Guarda el snapshot exacto de las planillas transferidas para permitir
 * revertir la operación de forma atómica si aún no registran operación.
 */
class ProjectDriverChange extends Model
{
    use BelongsToCompany, FormatsDates, HasUuid;

    protected $table = 'project_driver_changes';

    protected $fillable = [
        'uuid',
        'company_uuid',
        'project_uuid',
        'vehicle_uuid',
        'outgoing_third_party_uuid',
        'incoming_third_party_uuid',
        'is_swap',
        'swapped_vehicle_uuid',
        'effective_from',
        'snapshot',
        'created_by',
        'reverted_at',
        'reverted_by',
    ];

    protected $hidden = [
        'id',
    ];

    protected $casts = [
        'is_swap' => 'boolean',
        'effective_from' => 'date:Y-m-d',
        'snapshot' => 'array',
        'reverted_at' => 'datetime',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_uuid', 'uuid');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_uuid', 'uuid');
    }

    public function swappedVehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'swapped_vehicle_uuid', 'uuid');
    }

    public function outgoingThirdParty(): BelongsTo
    {
        return $this->belongsTo(ThirdParty::class, 'outgoing_third_party_uuid', 'uuid');
    }

    public function incomingThirdParty(): BelongsTo
    {
        return $this->belongsTo(ThirdParty::class, 'incoming_third_party_uuid', 'uuid');
    }
}
