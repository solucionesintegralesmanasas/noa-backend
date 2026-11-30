<?php

declare(strict_types=1);

namespace App\Services\Projects;

use App\Models\Project;
use App\Models\ProjectDriverChange;
use App\Models\ProjectDriverVehicle;
use App\Models\ServiceDeliveryControlSheet;
use App\Models\ThirdParty;
use App\Services\BaseService;
use App\Services\ServiceDeliveryControlSheet\ServiceDeliveryControlSheetService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Servicio de negocio para la gestión de proyectos.
 *
 * Un proyecto es una entidad maestra que agrupa a varios conductores (terceros)
 * y a varios vehículos mediante tablas pivote.
 *
 * @author   Darwin Montes
 *
 * @version  1.0.0
 *
 * @since    1.0.0
 *
 * @created  2026-09-01
 */
class ProjectService extends BaseService
{
    /**
     * @var array<string>
     */
    protected array $searchableFields = ['project_name', 'purchase_order'];

    /**
     * Obtiene una instancia del modelo asociado al servicio.
     */
    protected function getModelInstance(): Model
    {
        return new Project;
    }

    /**
     * Obtiene el catálogo de proyectos de la empresa con conteo de asignaciones.
     *
     * @return Collection<int, Project>
     */
    public function getAllProjects(?string $companyUuid = null, ?string $thirdPartyUuid = null): Collection
    {
        $query = $this->query()
            ->withCount(['driverVehicleAssignments as assignments_count' => fn ($q) => $q->active()])
            ->orderBy('project_name');

        if (! $companyUuid) {
            $companyUuid = request()->attributes->get('current_company_uuid')
                ?? Auth::user()?->companies()->first()?->uuid;
        }

        if ($companyUuid) {
            $this->applyCompanyFilter($query, $companyUuid);
        }

        if ($thirdPartyUuid) {
            $query->forThirdParty($thirdPartyUuid);
        }

        return $query->get([
            'uuid',
            'company_uuid',
            'project_name',
            'start_date',
            'completion_date',
            'project_value',
            'purchase_order',
        ]);
    }

    /**
     * Obtiene los proyectos paginados de la empresa, opcionalmente filtrados
     * por un conductor (tercero), con conteo de conductores y vehículos.
     */
    public function getProjectsWithPagination(
        int $perPage = 15,
        int $page = 1,
        string $search = '',
        ?string $companyUuid = null,
        ?string $thirdPartyUuid = null
    ): LengthAwarePaginator {
        if (! $companyUuid) {
            $companyUuid = request()->attributes->get('current_company_uuid')
                ?? Auth::user()?->companies()->first()?->uuid;
        }

        $query = $this->query()
            ->withCount([
                'driverVehicleAssignments as assignments_count' => fn ($q) => $q->active(),
                'media as purchase_order_count' => fn ($q) => $q->where('collection_name', 'ORDEN_COMPRA'),
            ]);

        if ($companyUuid) {
            $this->applyCompanyFilter($query, $companyUuid);
        }

        if ($thirdPartyUuid) {
            $query->forThirdParty($thirdPartyUuid);
        }

        if (! empty($search) && ! empty($this->searchableFields)) {
            $query->where(function ($q) use ($search) {
                foreach ($this->searchableFields as $index => $field) {
                    if ($index === 0) {
                        $q->where($field, 'like', "%{$search}%");
                    } else {
                        $q->orWhere($field, 'like', "%{$search}%");
                    }
                }
            });
        }

        $paginator = $query->paginate($perPage, [
            'uuid',
            'company_uuid',
            'project_name',
            'start_date',
            'completion_date',
            'project_value',
            'purchase_order',
        ], 'page', $page);

        $paginator->getCollection()->transform(fn (Project $project) => [
            'uuid' => $project->uuid,
            'company_uuid' => $project->company_uuid,
            'project_name' => $project->project_name,
            'start_date' => $project->start_date?->toDateString(),
            'completion_date' => $project->completion_date?->toDateString(),
            'project_value' => (float) $project->project_value,
            'purchase_order' => $project->purchase_order,
            'has_purchase_order' => (int) ($project->purchase_order_count ?? 0) > 0,
            'assignments_count' => (int) $project->assignments_count,
            'created_at' => $project->created_at?->toDateTimeString(),
        ]);

        return $paginator;
    }

    /**
     * Obtiene un proyecto por su UUID con sus asignaciones
     * conductor → vehículo (relación 1:1) para el detalle.
     *
     * Ordena por ingreso: la última asignación creada queda al final para que
     * el detalle muestre qué vehículo entró de último al proyecto.
     */
    public function getProjectByUuid(string $uuid): ?Model
    {
        $record = $this->findByUuid($uuid);

        if (! $record) {
            return null;
        }

        $assignments = $record->driverVehicleAssignments()
            ->with([
                'thirdParty' => fn ($q) => $q->select(
                    'uuid',
                    'first_name',
                    'last_name',
                    'company_name',
                    'document_number',
                    'is_driver',
                    'is_active'
                ),
                'vehicle' => fn ($q) => $q->select(
                    'uuid',
                    'vehicle_license_plate',
                    'internal_number',
                    'model',
                    'is_active'
                ),
            ])
            ->orderBy('id')
            ->get();

        $assignedValuer = fn (ProjectDriverVehicle $assignment) => [
            'uuid' => $assignment->uuid,
            'third_party_uuid' => $assignment->third_party_uuid,
            'vehicle_uuid' => $assignment->vehicle_uuid,
            'is_active' => (bool) $assignment->is_active,
            'conductor' => [
                'uuid' => $assignment->thirdParty?->uuid,
                'first_name' => $assignment->thirdParty?->first_name,
                'last_name' => $assignment->thirdParty?->last_name,
                'company_name' => $assignment->thirdParty?->company_name,
                'document_number' => $assignment->thirdParty?->document_number,
                'is_driver' => $assignment->thirdParty?->is_driver,
                'is_active' => $assignment->thirdParty?->is_active,
            ],
            'vehicle' => [
                'uuid' => $assignment->vehicle?->uuid,
                'vehicle_license_plate' => $assignment->vehicle?->vehicle_license_plate,
                'internal_number' => $assignment->vehicle?->internal_number,
                'model' => $assignment->vehicle?->model,
                'is_active' => $assignment->vehicle?->is_active,
            ],
        ];

        // Planilla abierta de hoy por vehículo (una consulta, sin N+1): alimenta
        // la acción de relevo y el resumen del detalle del proyecto.
        $relevoPorVehiculo = [];
        $vehicleUuids = $assignments->pluck('vehicle_uuid')->filter()->unique()->values();
        if ($vehicleUuids->isNotEmpty()) {
            $turnosAbiertos = ServiceDeliveryControlSheet::query()
                ->where('company_uuid', $record->company_uuid)
                ->where('project_uuid', $record->uuid)
                ->whereDate('service_date', Carbon::today()->toDateString())
                ->where('is_active', true)
                ->whereDoesntHave('children')
                ->whereHas('internalControl', fn ($q) => $q->whereIn('vehicle_uuid', $vehicleUuids))
                ->with(['internalControl.thirdParty:id,uuid,first_name,last_name'])
                ->get();

            foreach ($turnosAbiertos as $hoja) {
                $vehicleUuid = $hoja->internalControl?->vehicle_uuid;
                if ($vehicleUuid) {
                    $relevoPorVehiculo[$vehicleUuid] = [
                        'planilla_uuid' => $hoja->uuid,
                        'service_date' => $hoja->service_date?->toDateString(),
                        'turno' => $hoja->turno ?? 1,
                        'start_time' => $hoja->start_time?->format('H:i:s'),
                        'starting_kilometer' => $hoja->starting_kilometer,
                        'driver_name' => $hoja->driver_name,
                    ];
                }
            }
        }

        // Último cambio de conductor no revertido por asignación activa (una consulta, sin N+1):
        // habilita el botón "Revertir cambio" y marca al conductor saliente como "Cambio" (no "Relevo").
        $cambioPorClave = [];
        $salientesPorCambio = [];
        $cambiosActivos = ProjectDriverChange::query()
            ->where('project_uuid', $record->uuid)
            ->whereNull('reverted_at')
            ->with([
                'outgoingThirdParty:id,uuid,first_name,last_name,company_name',
                'incomingThirdParty:id,uuid,first_name,last_name,company_name',
                'vehicle:id,uuid,vehicle_license_plate',
                'swappedVehicle:id,uuid,vehicle_license_plate',
            ])
            ->orderByDesc('id')
            ->get();

        $nombreCorto = static function (?ThirdParty $tp): string {
            if (! $tp) {
                return 'Conductor';
            }
            $full = trim(($tp->first_name ?? '').' '.($tp->last_name ?? ''));

            return $full !== '' ? $full : (string) ($tp->company_name ?? 'Conductor');
        };

        foreach ($cambiosActivos as $cambio) {
            $resumenCambio = [
                'uuid' => $cambio->uuid,
                'is_swap' => (bool) $cambio->is_swap,
                'effective_from' => $cambio->effective_from?->toDateString(),
                'created_at' => $cambio->created_at?->toDateTimeString(),
                'outgoing_driver_name' => $nombreCorto($cambio->outgoingThirdParty),
                'incoming_driver_name' => $nombreCorto($cambio->incomingThirdParty),
                'vehicle_plate' => $cambio->vehicle?->vehicle_license_plate,
                'swapped_vehicle_plate' => $cambio->swappedVehicle?->vehicle_license_plate,
            ];

            $clavePrincipal = $cambio->vehicle_uuid.'|'.$cambio->incoming_third_party_uuid;
            if (! isset($cambioPorClave[$clavePrincipal])) {
                $cambioPorClave[$clavePrincipal] = $resumenCambio;
            }
            $salientesPorCambio[$cambio->vehicle_uuid.'|'.$cambio->outgoing_third_party_uuid] = true;

            if ($cambio->is_swap && $cambio->swapped_vehicle_uuid) {
                $claveSwap = $cambio->swapped_vehicle_uuid.'|'.$cambio->outgoing_third_party_uuid;
                if (! isset($cambioPorClave[$claveSwap])) {
                    $cambioPorClave[$claveSwap] = $resumenCambio;
                }
                $salientesPorCambio[$cambio->swapped_vehicle_uuid.'|'.$cambio->incoming_third_party_uuid] = true;
            }
        }

        $record->setAttribute('assignments', $assignments->map(fn (ProjectDriverVehicle $assignment) => $assignedValuer($assignment) + [
            'relevo' => $relevoPorVehiculo[$assignment->vehicle_uuid] ?? null,
            'ultimo_cambio_conductor' => $assignment->is_active
                ? ($cambioPorClave[$assignment->vehicle_uuid.'|'.$assignment->third_party_uuid] ?? null)
                : null,
            'fue_cambio_conductor' => ! $assignment->is_active
                && isset($salientesPorCambio[$assignment->vehicle_uuid.'|'.$assignment->third_party_uuid]),
        ])->values());
        $record->setAttribute('assignments_count', $assignments->where('is_active', true)->count());

        return $record;
    }

    /**
     * Crea un nuevo proyecto y sus asignaciones de conductores y vehículos.
     */
    public function createProject(array $data): Model
    {
        return $this->transaction(function () use ($data) {
            $project = Project::create([
                'company_uuid' => $data['company_uuid'],
                'project_name' => $data['project_name'],
                'start_date' => $data['start_date'],
                'completion_date' => $data['completion_date'],
                'project_value' => $data['project_value'] ?? 0,
                'purchase_order' => $data['purchase_order'] ?? null,
            ]);

            $this->syncProjectAssignments($project, $data);

            $this->handlePurchaseOrderFile($project, $data);

            return $this->getProjectByUuid($project->uuid);
        });
    }

    /**
     * Actualiza un proyecto, sincroniza sus asignaciones conductor-vehículo y,
     * si cambiaron sus fechas de vigencia, propaga automáticamente las nuevas
     * fechas a todas sus hojas de control abiertas (creando los días nuevos).
     */
    public function updateProject(string $uuid, array $data): Model
    {
        return $this->transaction(function () use ($uuid, $data) {
            $record = $this->findByUuid($uuid);

            if (! $record) {
                throw new \RuntimeException('Project not found.');
            }

            $oldStart = $record->start_date?->toDateString();
            $oldEnd = $record->completion_date?->toDateString();

            $record->update([
                'company_uuid' => $data['company_uuid'] ?? $record->company_uuid,
                'project_name' => $data['project_name'] ?? $record->project_name,
                'start_date' => $data['start_date'] ?? $record->start_date,
                'completion_date' => $data['completion_date'] ?? $record->completion_date,
                'project_value' => $data['project_value'] ?? $record->project_value,
                'purchase_order' => $data['purchase_order'] ?? $record->purchase_order,
            ]);

            $this->syncProjectAssignments($record, $data);

            $newStart = $record->start_date?->toDateString();
            $newEnd = $record->completion_date?->toDateString();
            $cambioInicio = array_key_exists('start_date', $data) && $newStart !== null && $newStart !== $oldStart;
            $cambioFin = array_key_exists('completion_date', $data) && $newEnd !== null && $newEnd !== $oldEnd;

            if ($cambioInicio || $cambioFin) {
                try {
                    app(ServiceDeliveryControlSheetService::class)->syncProjectControlSheetsDates(
                        $record,
                        $cambioInicio ? $newStart : null,
                        $cambioFin ? $newEnd : null
                    );
                } catch (ValidationException $e) {
                    $errores = $e->errors();
                    if (isset($errores['end_date']) && ! isset($errores['completion_date'])) {
                        $errores['completion_date'] = $errores['end_date'];
                    }
                    throw ValidationException::withMessages($errores);
                }
            }

            $this->handlePurchaseOrderFile($record, $data);

            return $this->getProjectByUuid($record->uuid);
        });
    }

    /**
     * Gestiona el PDF de la orden de compra del proyecto.
     *
     * - Si llega un archivo nuevo, se guarda (la colección es singleFile,
     *   por lo que Spatie reemplaza automáticamente el anterior).
     * - Si llega la bandera remove_purchase_order y no hay archivo nuevo,
     *   se elimina el PDF existente.
     *
     * @param  array<string, mixed>  $data
     */
    private function handlePurchaseOrderFile(Project $project, array $data): void
    {
        $file = $data['purchase_order_file'] ?? null;
        $remove = filter_var($data['remove_purchase_order'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($file) {
            $project->addFile($file, 'ORDEN_COMPRA');
        } elseif ($remove) {
            $project->clearFilesByType('ORDEN_COMPRA');
        }
    }

    /**
     * Sincroniza las asignaciones conductor → vehículo del proyecto
     * (relación 1:1) según el payload recibido.
     *
     * Cada fila de asignación es [third_party_uuid => vehicle_uuid, is_active?].
     * - Las filas que ya no llegan en el payload se ELIMINAN (fueron quitadas
     *   del formulario).
     * - Las que llegan se actualizan/crean; si is_active es false se marcan como
     *   retiradas, conservando el historial sin borrarlas.
     */
    private function syncProjectAssignments(Project $project, array $data): void
    {
        if (! array_key_exists('assignments', $data)) {
            return;
        }

        $clean = [];

        foreach (($data['assignments'] ?? []) as $assignment) {
            $driver = (string) ($assignment['third_party_uuid'] ?? '');
            $vehicle = (string) ($assignment['vehicle_uuid'] ?? '');

            if ($driver !== '' && $vehicle !== '') {
                $clean[$driver] = [
                    'vehicle_uuid' => $vehicle,
                    'is_active' => (bool) filter_var($assignment['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN),
                ];
            }
        }

        // En lugar de borrar asignaciones que se retiran del formulario,
        // marcarlas como inactivas (is_active = false) para conservar el historial del conductor y vehículo
        ProjectDriverVehicle::where('project_uuid', $project->uuid)
            ->whereNotIn('third_party_uuid', array_keys($clean))
            ->update(['is_active' => false]);

        $existing = ProjectDriverVehicle::where('project_uuid', $project->uuid)
            ->get();

        foreach ($clean as $driverUuid => $config) {
            // Verificar si ya existe exactamente esta asignación de conductor y vehículo
            $exact = $existing->first(fn ($r) => $r->third_party_uuid === $driverUuid && $r->vehicle_uuid === $config['vehicle_uuid']);

            if ($exact) {
                if ((bool) $exact->is_active !== $config['is_active']) {
                    $exact->update(['is_active' => $config['is_active']]);
                }
            } else {
                // Si el conductor tenía asignado otro vehículo activo en este proyecto,
                // marcar la asignación anterior como inactiva para conservar el historial
                $previousAssignments = $existing->where('third_party_uuid', $driverUuid)->where('is_active', true);
                foreach ($previousAssignments as $prev) {
                    $prev->update(['is_active' => false]);
                }

                // Crear la nueva asignación
                ProjectDriverVehicle::create([
                    'project_uuid' => $project->uuid,
                    'third_party_uuid' => $driverUuid,
                    'vehicle_uuid' => $config['vehicle_uuid'],
                    'is_active' => $config['is_active'],
                ]);
            }
        }

        $this->sincronizarHojasRetiradas($project);
    }

    /**
     * SPEC-009 — Retiro del coche del proyecto.
     *
     * Terminada la sincronización se calcula el estado final del proyecto:
     * coches con asignación activa y coches retirados (los distintos de los
     * activos; un vehículo puede acumular varias asignaciones inactivas
     * históricas). Las hojas ya creadas del par proyecto+coche retirado —
     * padres e hijos diarios, identificados por su control interno — se marcan
     * con `retirada_de_proyecto` para salir del listado sin borrarse; los
     * coches reactivados deshacen la marca y sus hojas reaparecen respetando
     * su `is_active` de cierre. Es idempotente: se marca por estado final del
     * pivote, no por el diff del payload, así que cubre el coche quitado del
     * formulario, el marcado inactivo y la reasignación del conductor.
     */
    public function sincronizarHojasRetiradas(Project $project): void
    {
        $asignaciones = ProjectDriverVehicle::query()
            ->where('project_uuid', $project->uuid)
            ->get(['vehicle_uuid', 'third_party_uuid', 'is_active']);

        // Un vehículo se considera "retirado del proyecto" para efectos
        // de hojas SI Y SOLO SI ninguna asignación activa lo referencia,
        // y además el conductor que lo usaba ya no tiene otra asignación
        // activa en este proyecto con un vehículo diferente. Esto evita
        // que una hoja quede marcada como retirada cuando el conductor
        // simplemente cambió de coche dentro del mismo proyecto.
        $activos = $asignaciones->where('is_active', true);

        $conductoresActivos = $activos
            ->pluck('third_party_uuid')
            ->unique()
            ->values();

        $activosVehiculos = $activos
            ->pluck('vehicle_uuid')
            ->unique()
            ->values();

        // Vehículos retirados = los que están inactivos y NINGUNO de los
        // conductores que los usaron sigue activo en el proyecto (el conductor
        // que cambió de coche NO retira la hoja del coche anterior).
        $retirados = $asignaciones
            ->where('is_active', false)
            ->filter(fn (ProjectDriverVehicle $a) => ! $activosVehiculos->contains($a->vehicle_uuid))
            ->groupBy('vehicle_uuid')
            ->filter(fn ($filas) => $filas->pluck('third_party_uuid')->intersect($conductoresActivos)->isEmpty())
            ->keys()
            ->values();

        if ($retirados->isNotEmpty()) {
            $this->hojasDeVehiculos($project->uuid, $retirados)
                ->where('retirada_de_proyecto', false)
                ->update(['retirada_de_proyecto' => true]);
        }

        if ($activosVehiculos->isNotEmpty()) {
            $this->hojasDeVehiculos($project->uuid, $activosVehiculos)
                ->where('retirada_de_proyecto', true)
                ->update(['retirada_de_proyecto' => false]);
        }
    }

    /**
     * Hojas (padres e hijos) cuyo control interno pertenece a los coches dados.
     *
     * @return Builder<ServiceDeliveryControlSheet>
     */
    private function hojasDeVehiculos(string $projectUuid, SupportCollection $vehicleUuids)
    {
        return ServiceDeliveryControlSheet::query()
            ->where('project_uuid', $projectUuid)
            ->whereHas('internalControl', fn ($q) => $q->whereIn('vehicle_uuid', $vehicleUuids));
    }

    /**
     * Cambia el conductor asignado a un vehículo del proyecto.
     *
     * Exige que el conductor saliente no tenga planillas anteriores abiertas ni
     * una planilla de hoy en curso. Conserva todas las planillas anteriores bajo
     * el conductor saliente (su historial sigue intacto) y transfiere únicamente
     * las planillas abiertas a partir de hoy al conductor entrante.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function changeDriver(string $uuid, array $data): array
    {
        return $this->transaction(function () use ($uuid, $data) {
            $project = $this->findByUuid($uuid);
            if (! $project) {
                throw new \RuntimeException('Project not found.');
            }

            $companyUuid = (string) ($data['company_uuid'] ?? $project->company_uuid);
            $vehicleUuid = (string) $data['vehicle_uuid'];
            $outgoingUuid = (string) $data['outgoing_third_party_uuid'];
            $incomingUuid = (string) $data['incoming_third_party_uuid'];

            if ($outgoingUuid === $incomingUuid) {
                throw ValidationException::withMessages([
                    'incoming_third_party_uuid' => 'El nuevo conductor debe ser diferente al conductor actual.',
                ]);
            }

            $asignacionSaliente = ProjectDriverVehicle::query()
                ->where('project_uuid', $project->uuid)
                ->where('vehicle_uuid', $vehicleUuid)
                ->where('third_party_uuid', $outgoingUuid)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if (! $asignacionSaliente) {
                throw ValidationException::withMessages([
                    'outgoing_third_party_uuid' => 'El conductor actual no tiene una asignación activa con este vehículo en el proyecto.',
                ]);
            }

            $conductorEntrante = ThirdParty::query()
                ->where('company_uuid', $companyUuid)
                ->where('uuid', $incomingUuid)
                ->where('is_active', true)
                ->first(['uuid']);

            if (! $conductorEntrante) {
                throw ValidationException::withMessages([
                    'incoming_third_party_uuid' => 'El nuevo conductor debe estar activo en la empresa.',
                ]);
            }

            // Si el conductor entrante ya está activo en OTRO vehículo del mismo proyecto,
            // se ejecuta un intercambio (swap) entre ambos vehículos, validando que
            // ambos conductores tengan sus planillas anteriores/en curso cerradas.
            $otraAsignacion = ProjectDriverVehicle::query()
                ->where('project_uuid', $project->uuid)
                ->where('third_party_uuid', $incomingUuid)
                ->where('is_active', true)
                ->lockForUpdate()
                ->with('vehicle:id,uuid,vehicle_license_plate')
                ->first();

            if ($otraAsignacion && $otraAsignacion->vehicle_uuid === $vehicleUuid) {
                throw ValidationException::withMessages([
                    'incoming_third_party_uuid' => 'El conductor seleccionado ya está activo en este vehículo.',
                ]);
            }

            $esIntercambio = $otraAsignacion !== null;
            $sheetService = app(ServiceDeliveryControlSheetService::class);

            // Valida cierre previo y transfiere planillas abiertas >= hoy en el vehículo principal.
            $resultadoPlanillas = $sheetService->transferOpenSheetsForDriverChange(
                $companyUuid,
                $project->uuid,
                $vehicleUuid,
                $outgoingUuid,
                $incomingUuid
            );

            $transferidas = $resultadoPlanillas['sheets_transferred'];
            $effectiveFrom = $resultadoPlanillas['effective_from'];
            $operacionesSnapshot = $resultadoPlanillas['operations'] ?? [];
            $swappedVehicleUuid = null;
            $swappedVehiclePlate = null;

            if ($esIntercambio) {
                $swappedVehicleUuid = (string) $otraAsignacion->vehicle_uuid;
                $swappedVehiclePlate = $otraAsignacion->vehicle?->vehicle_license_plate;

                // Valida cierre previo y transfiere planillas abiertas >= hoy en el segundo vehículo.
                // Si falla, la transacción revierte también el primer vehículo.
                $resultadoSwap = $sheetService->transferOpenSheetsForDriverChange(
                    $companyUuid,
                    $project->uuid,
                    $swappedVehicleUuid,
                    $incomingUuid,
                    $outgoingUuid
                );

                $transferidas += $resultadoSwap['sheets_transferred'];
                $operacionesSnapshot = array_merge($operacionesSnapshot, $resultadoSwap['operations'] ?? []);
                if ($resultadoSwap['effective_from'] !== null && ($effectiveFrom === null || $resultadoSwap['effective_from'] < $effectiveFrom)) {
                    $effectiveFrom = $resultadoSwap['effective_from'];
                }
            }

            // Retira las asignaciones anteriores conservando su registro histórico.
            $asignacionSaliente->update(['is_active' => false]);
            if ($esIntercambio) {
                $otraAsignacion->update(['is_active' => false]);
            }

            // Activa o crea las nuevas asignaciones.
            $this->activarAsignacionProyecto($project->uuid, $incomingUuid, $vehicleUuid);
            if ($esIntercambio && $swappedVehicleUuid !== null) {
                $this->activarAsignacionProyecto($project->uuid, $outgoingUuid, $swappedVehicleUuid);
            }

            $this->sincronizarHojasRetiradas($project);

            // Persiste el registro del cambio con el snapshot para permitir revertirlo.
            $registroCambio = ProjectDriverChange::create([
                'company_uuid' => $companyUuid,
                'project_uuid' => $project->uuid,
                'vehicle_uuid' => $vehicleUuid,
                'outgoing_third_party_uuid' => $outgoingUuid,
                'incoming_third_party_uuid' => $incomingUuid,
                'is_swap' => $esIntercambio,
                'swapped_vehicle_uuid' => $swappedVehicleUuid,
                'effective_from' => $effectiveFrom,
                'snapshot' => $operacionesSnapshot,
                'created_by' => Auth::user()?->uuid,
            ]);

            if (function_exists('activity')) {
                try {
                    activity('projects')
                        ->causedBy(Auth::user())
                        ->performedOn($project)
                        ->withProperties([
                            'change_uuid' => $registroCambio->uuid,
                            'project_uuid' => $project->uuid,
                            'vehicle_uuid' => $vehicleUuid,
                            'outgoing_third_party_uuid' => $outgoingUuid,
                            'incoming_third_party_uuid' => $incomingUuid,
                            'is_swap' => $esIntercambio,
                            'swapped_vehicle_uuid' => $swappedVehicleUuid,
                            'swapped_vehicle_plate' => $swappedVehiclePlate,
                            'sheets_transferred' => $transferidas,
                            'effective_from' => $effectiveFrom,
                        ])
                        ->log($esIntercambio ? 'Intercambio de conductores en proyecto' : 'Cambio de conductor en proyecto');
                } catch (\Throwable) {
                    // Driver de auditoría no configurado en testing.
                }
            }

            return [
                'change_uuid' => $registroCambio->uuid,
                'project_uuid' => $project->uuid,
                'vehicle_uuid' => $vehicleUuid,
                'outgoing_third_party_uuid' => $outgoingUuid,
                'incoming_third_party_uuid' => $incomingUuid,
                'is_swap' => $esIntercambio,
                'swapped_vehicle_uuid' => $swappedVehicleUuid,
                'swapped_vehicle_plate' => $swappedVehiclePlate,
                'sheets_transferred' => $transferidas,
                'effective_from' => $effectiveFrom,
                'project' => $this->getProjectByUuid($project->uuid),
            ];
        });
    }

    /**
     * Revierte un cambio o intercambio de conductor previamente aplicado sobre un proyecto,
     * siempre que siga vigente y que ninguna planilla transferida haya iniciado operación o cierre.
     *
     * @return array<string, mixed>
     */
    public function revertDriverChange(string $projectUuid, string $changeUuid): array
    {
        return $this->transaction(function () use ($projectUuid, $changeUuid) {
            $project = $this->findByUuid($projectUuid);
            if (! $project) {
                throw new \RuntimeException('Project not found.');
            }

            $cambio = ProjectDriverChange::query()
                ->where('project_uuid', $project->uuid)
                ->where('uuid', $changeUuid)
                ->lockForUpdate()
                ->first();

            if (! $cambio) {
                throw ValidationException::withMessages([
                    'change_uuid' => 'El cambio de conductor especificado no existe en este proyecto.',
                ]);
            }

            if ($cambio->reverted_at !== null) {
                throw ValidationException::withMessages([
                    'change_uuid' => 'Este cambio de conductor ya fue revertido anteriormente.',
                ]);
            }

            $asignacionActualA = ProjectDriverVehicle::query()
                ->where('project_uuid', $project->uuid)
                ->where('vehicle_uuid', $cambio->vehicle_uuid)
                ->where('third_party_uuid', $cambio->incoming_third_party_uuid)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if (! $asignacionActualA) {
                throw ValidationException::withMessages([
                    'revert' => 'No se puede revertir este cambio porque la asignación del vehículo ya fue modificada posteriormente.',
                ]);
            }

            $asignacionActualB = null;
            if ($cambio->is_swap && $cambio->swapped_vehicle_uuid) {
                $asignacionActualB = ProjectDriverVehicle::query()
                    ->where('project_uuid', $project->uuid)
                    ->where('vehicle_uuid', $cambio->swapped_vehicle_uuid)
                    ->where('third_party_uuid', $cambio->outgoing_third_party_uuid)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first();

                if (! $asignacionActualB) {
                    throw ValidationException::withMessages([
                        'revert' => 'No se puede revertir este intercambio porque la asignación del segundo vehículo ya fue modificada.',
                    ]);
                }
            } else {
                // En cambio simple, el conductor original no debe estar activo en otro vehículo del proyecto.
                $conflictoOriginal = ProjectDriverVehicle::query()
                    ->where('project_uuid', $project->uuid)
                    ->where('third_party_uuid', $cambio->outgoing_third_party_uuid)
                    ->where('vehicle_uuid', '!=', $cambio->vehicle_uuid)
                    ->where('is_active', true)
                    ->first();

                if ($conflictoOriginal) {
                    throw ValidationException::withMessages([
                        'revert' => 'No se puede revertir porque el conductor original ya está activo en otro vehículo del proyecto.',
                    ]);
                }
            }

            // Revierte planillas solo si ninguna de las transferidas fue iniciada o cerrada.
            $operaciones = is_array($cambio->snapshot) ? $cambio->snapshot : [];
            $revertidas = app(ServiceDeliveryControlSheetService::class)
                ->revertDriverChangeSheets($cambio->company_uuid, $project->uuid, $operaciones);

            // Restaura asignaciones en project_driver_vehicles.
            $asignacionActualA->update(['is_active' => false]);
            if ($asignacionActualB) {
                $asignacionActualB->update(['is_active' => false]);
            }

            $this->activarAsignacionProyecto($project->uuid, $cambio->outgoing_third_party_uuid, $cambio->vehicle_uuid);
            if ($cambio->is_swap && $cambio->swapped_vehicle_uuid) {
                $this->activarAsignacionProyecto($project->uuid, $cambio->incoming_third_party_uuid, $cambio->swapped_vehicle_uuid);
            }

            $this->sincronizarHojasRetiradas($project);

            $cambio->update([
                'reverted_at' => now(),
                'reverted_by' => Auth::user()?->uuid,
            ]);

            if (function_exists('activity')) {
                try {
                    activity('projects')
                        ->causedBy(Auth::user())
                        ->performedOn($project)
                        ->withProperties([
                            'change_uuid' => $cambio->uuid,
                            'project_uuid' => $project->uuid,
                            'vehicle_uuid' => $cambio->vehicle_uuid,
                            'is_swap' => (bool) $cambio->is_swap,
                            'sheets_reverted' => $revertidas,
                        ])
                        ->log('Reversión de cambio de conductor en proyecto');
                } catch (\Throwable) {
                    // Driver de auditoría no configurado en testing.
                }
            }

            return [
                'change_uuid' => $cambio->uuid,
                'project_uuid' => $project->uuid,
                'is_swap' => (bool) $cambio->is_swap,
                'sheets_reverted' => $revertidas,
                'project' => $this->getProjectByUuid($project->uuid),
            ];
        });
    }

    /**
     * Reactiva una asignación previa o crea una nueva para el par conductor-vehículo.
     */
    private function activarAsignacionProyecto(string $projectUuid, string $thirdPartyUuid, string $vehicleUuid): void
    {
        $fila = ProjectDriverVehicle::query()
            ->where('project_uuid', $projectUuid)
            ->where('third_party_uuid', $thirdPartyUuid)
            ->where('vehicle_uuid', $vehicleUuid)
            ->first();

        if ($fila) {
            $fila->update(['is_active' => true]);
        } else {
            ProjectDriverVehicle::create([
                'project_uuid' => $projectUuid,
                'third_party_uuid' => $thirdPartyUuid,
                'vehicle_uuid' => $vehicleUuid,
                'is_active' => true,
            ]);
        }
    }

    /**
     * Elimina un proyecto (sus asignaciones pivote se eliminan en cascada).
     */
    public function deleteProject(string $uuid): void
    {
        if (! $this->delete($uuid)) {
            throw new \RuntimeException('Failed to delete Project.');
        }
    }
}
