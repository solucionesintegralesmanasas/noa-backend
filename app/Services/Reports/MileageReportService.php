<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Models\ProjectDriverVehicle;
use App\Models\ThirdParty;
use App\Models\Vehicle;
use App\Services\ActorScope\AlcanceDelActor;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Servicio del reporte de kilometraje basado en el cruce diario entre
 * Inspecciones Preoperacionales y Control Operativo de Servicio (planillas).
 *
 * No hereda BaseService: es agregación de solo lectura sobre DB::table.
 * Integra AlcanceDelActor (SPEC-013) para aislar por empresa, sede, afiliado y conductor.
 */
final class MileageReportService
{
    public const FUENTES = ['PLANILLA', 'INSPECCION'];

    /**
     * Exclusión de la hoja padre multía cuando tiene hijas: cada día
     * aparece una sola vez (las hijas llevan su propio service_date).
     */
    private const EXCLUIR_PADRE_MULTIDIA = '(s.parent_uuid is not null or not exists '
        .'(select 1 from service_delivery_control_sheet c where c.parent_uuid = s.uuid))';

    public function __construct(
        private readonly AlcanceDelActor $alcance
    ) {}

    /**
     * Devuelve KPIs globales + tabla resumen agrupada por vehículo, conductor o proyecto
     * (y opcionalmente desglosada mes a mes).
     *
     * @return array{kpis: array<string, mixed>, resumen: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function summaryReport(array $filtros): array
    {
        $agruparPor = $filtros['agrupar_por'] ?? 'vehiculo';
        $desgloseMensual = (bool) ($filtros['desglose_mensual'] ?? false);

        if (! $this->tieneAccesoValido($filtros)) {
            return [
                'kpis' => $this->kpisVacios(),
                'resumen' => [],
                'meta' => $this->metaRespuesta($filtros, $agruparPor, $desgloseMensual),
            ];
        }

        // 1. Consulta de KPIs globales.
        $kpiRow = DB::query()
            ->fromSub($this->consultaBase($filtros), 'km_src')
            ->selectRaw(
                "count(*) as total_registros,
                 count(distinct coalesce(km_src.vehicle_uuid, concat('PLACA:', coalesce(km_src.vehicle_license_plate, 'SIN_PLACA')))) as vehiculos_con_datos,
                 sum(case when km_src.source = 'PLANILLA' then 1 else 0 end) as registros_planillas,
                 sum(case when km_src.source = 'INSPECCION' then 1 else 0 end) as registros_inspecciones"
            )
            ->first();

        // 2. Consulta de Resumen agrupado (vehículo | conductor | proyecto [+ mes]).
        [$keyExpr, $labelExpr] = $this->expresionesGrupo($agruparPor);
        $monthExpr = $desgloseMensual ? 'km_src.period_month' : "''";

        $resumenQuery = DB::query()
            ->fromSub($this->consultaBase($filtros), 'km_src')
            ->selectRaw(
                "{$keyExpr} as group_key,
                 {$labelExpr} as group_label,
                 {$monthExpr} as period_month,
                 round(max(km_src.km_inspeccion), 2) as km_inspeccion,
                 round(min(km_src.km_inicial_servicio), 2) as km_inicial_servicio,
                 round(max(km_src.km_final_servicio), 2) as km_final_servicio,
                 count(*) as total_registros,
                 sum(case when km_src.source = 'PLANILLA' then 1 else 0 end) as registros_planillas,
                 sum(case when km_src.source = 'INSPECCION' then 1 else 0 end) as registros_inspecciones"
            )
            ->groupByRaw("{$keyExpr}, {$labelExpr}, {$monthExpr}");

        if ($desgloseMensual) {
            $resumenQuery->orderByDesc('period_month')->orderBy('group_label');
        } else {
            $resumenQuery->orderByDesc('total_registros')->orderBy('group_label');
        }

        $resumenRows = $resumenQuery->get()->map(fn ($r) => [
            'group_key' => $r->group_key,
            'group_label' => $r->group_label,
            'period_month' => $desgloseMensual ? $r->period_month : null,
            'km_inspeccion' => $r->km_inspeccion !== null ? (float) $r->km_inspeccion : null,
            'km_inicial_servicio' => $r->km_inicial_servicio !== null ? (float) $r->km_inicial_servicio : null,
            'km_final_servicio' => $r->km_final_servicio !== null ? (float) $r->km_final_servicio : null,
            'total_registros' => (int) $r->total_registros,
            'registros_planillas' => (int) $r->registros_planillas,
            'registros_inspecciones' => (int) $r->registros_inspecciones,
        ])->values()->all();

        $kpis = [
            'total_registros' => (int) ($kpiRow->total_registros ?? 0),
            'vehiculos_con_datos' => (int) ($kpiRow->vehiculos_con_datos ?? 0),
            'registros_planillas' => (int) ($kpiRow->registros_planillas ?? 0),
            'registros_inspecciones' => (int) ($kpiRow->registros_inspecciones ?? 0),
            'grupos_con_datos' => count($resumenRows),
        ];

        return [
            'kpis' => $kpis,
            'resumen' => $resumenRows,
            'meta' => $this->metaRespuesta($filtros, $agruparPor, $desgloseMensual),
        ];
    }

    /**
     * Página de detalle diario cruzado (Inspección Vehicular ↔ Control Operativo de Servicio).
     */
    public function paginateDetail(array $filtros, int $perPage = 15, int $page = 1): LengthAwarePaginator
    {
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);

        if (! $this->tieneAccesoValido($filtros)) {
            return new \Illuminate\Pagination\LengthAwarePaginator([], 0, $perPage, $page);
        }

        return $this->consultaBase($filtros)
            ->orderByDesc('km.event_date')
            ->orderBy('km.event_uuid')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Filas de detalle diario cruzado para exportación Excel/PDF (tope 2000 por defecto).
     */
    public function allDetailForExport(array $filtros, int $limit = 2000): Collection
    {
        if (! $this->tieneAccesoValido($filtros)) {
            return collect();
        }

        return $this->consultaBase($filtros)
            ->orderByDesc('km.event_date')
            ->orderBy('km.event_uuid')
            ->limit($limit)
            ->get();
    }

    /**
     * Catálogo de conductores visibles por el actor para el filtro del reporte.
     */
    public function distinctDrivers(?string $companyUuid): Collection
    {
        $companyUuid = $companyUuid ?: $this->alcance->companyUuid();
        if (! $companyUuid && ! $this->alcance->esSuperadmin()) {
            return collect();
        }

        $vehiculosQuery = Vehicle::query()->where('vehicles.is_active', true);
        if ($companyUuid) {
            $vehiculosQuery->where('vehicles.company_uuid', $companyUuid);
        }

        if ($this->alcance->esSucursalRestringida() || $this->alcance->esAfiliado() || $this->alcance->esConductor()) {
            $this->alcance->aplicarAVehiculos($vehiculosQuery, $companyUuid);
        }

        $vehiculosSub = $vehiculosQuery->select('vehicles.uuid')->toBase();

        $uuids = ProjectDriverVehicle::query()
            ->whereIn('vehicle_uuid', $vehiculosSub)
            ->distinct()
            ->pluck('third_party_uuid');

        return ThirdParty::query()
            ->where('person_type', 'NATURAL')
            ->when($companyUuid, fn ($q) => $q->where('company_uuid', $companyUuid))
            ->where(function ($q) use ($uuids) {
                $q->where('is_driver', true);
                if ($uuids->isNotEmpty()) {
                    $q->orWhereIn('uuid', $uuids);
                }
            })
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->limit(500)
            ->get(['uuid', 'first_name', 'last_name', 'document_number']);
    }

    /**
     * Verifica acceso fail-closed para la empresa solicitada.
     */
    private function tieneAccesoValido(array $filtros): bool
    {
        $contextCompany = $this->alcance->companyUuid() ?: request()?->attributes->get('current_company_uuid');
        $companyUuid = $filtros['company_uuid'] ?? $contextCompany;

        if (! $companyUuid && ! $this->alcance->esSuperadmin()) {
            return false;
        }

        if (! empty($filtros['company_uuid']) && ! $this->alcance->esSuperadmin() && $contextCompany && $filtros['company_uuid'] !== $contextCompany) {
            return false;
        }

        return true;
    }

    /**
     * Expresiones SQL de clave y etiqueta según el criterio de agrupación.
     *
     * @return array{0: string, 1: string}
     */
    private function expresionesGrupo(string $agruparPor): array
    {
        return match ($agruparPor) {
            'conductor' => [
                "coalesce(km_src.driver_uuid, concat('NOMBRE:', coalesce(nullif(km_src.driver_name, ''), 'SIN_CONDUCTOR')))",
                "coalesce(nullif(km_src.driver_name, ''), 'Sin conductor registrado')",
            ],
            'proyecto' => [
                "coalesce(km_src.project_uuid, 'SIN_PROYECTO')",
                "coalesce(nullif(km_src.project_name, ''), 'Sin proyecto asignado')",
            ],
            default => [
                "coalesce(km_src.vehicle_uuid, concat('PLACA:', coalesce(km_src.vehicle_license_plate, 'SIN_PLACA')))",
                "coalesce(nullif(km_src.vehicle_license_plate, ''), 'Sin placa')",
            ],
        };
    }

    /**
     * Subconsulta unificada del cruce diario Inspección ↔ Control Operativo de Servicio.
     */
    private function consultaBase(array $filtros): Builder
    {
        if (! $this->tieneAccesoValido($filtros)) {
            return DB::query()->fromRaw('(select 1 where 1 = 0) as km');
        }

        $companyUuid = $filtros['company_uuid'] ?? $this->alcance->companyUuid() ?: request()?->attributes->get('current_company_uuid');
        $filtros['company_uuid'] = $companyUuid;
        $fuente = $filtros['fuente'] ?? null;

        $brazos = [];
        if (! $fuente || $fuente === 'PLANILLA') {
            $brazos[] = $this->brazoPlanillaInterna($filtros);
            $brazos[] = $this->brazoPlanillaSubcontratada($filtros);
        }
        if (! $fuente || $fuente === 'INSPECCION') {
            $brazos[] = $this->brazoInspeccionSinPlanilla($filtros);
        }

        if (empty($brazos)) {
            return DB::query()->fromRaw('(select 1 where 1 = 0) as km');
        }

        $union = array_shift($brazos);
        foreach ($brazos as $brazo) {
            $union->unionAll($brazo);
        }

        $query = DB::query()
            ->fromSub($union, 'km')
            ->leftJoin('projects as p', 'p.uuid', '=', 'km.project_uuid')
            ->select(
                'km.event_date',
                'km.period_month',
                'km.event_uuid',
                'km.source',
                'km.vehicle_uuid',
                'km.vehicle_license_plate',
                'km.driver_uuid',
                'km.driver_name',
                'km.project_uuid',
                'p.project_name',
                'km.km_inspeccion',
                'km.km_inicial_servicio',
                'km.km_final_servicio',
                'km.km_recorrido_servicio'
            );

        // Aislamiento del actor (SPEC-013)
        if ($this->alcance->esSucursalRestringida() || $this->alcance->esAfiliado() || $this->alcance->esConductor()) {
            $vehiculosPermitidosSub = $this->alcance->aplicarAVehiculos(
                Vehicle::query()->select('vehicles.uuid'),
                $companyUuid
            )->toBase();

            $query->whereIn('km.vehicle_uuid', $vehiculosPermitidosSub);
        }

        if (! empty($filtros['vehicle_uuid'])) {
            $query->where('km.vehicle_uuid', $filtros['vehicle_uuid']);
        }

        if (! empty($filtros['driver_uuid'])) {
            $query->where('km.driver_uuid', $filtros['driver_uuid']);
        }

        if (! empty($filtros['project_uuid'])) {
            $query->where('km.project_uuid', $filtros['project_uuid']);
        }

        return $query;
    }

    /**
     * Proyecto activo más reciente del vehículo (pivote) como subconsulta escalar 1:1.
     */
    private function proyectoDe(string $columnaVehiculo): string
    {
        return '(select pdv.project_uuid from project_driver_vehicles pdv'
            .' where pdv.vehicle_uuid = '.$columnaVehiculo
            .' and pdv.is_active = 1 order by pdv.id limit 1)';
    }

    /**
     * Subconsulta escalar del odómetro de inspección vehicular del mismo vehículo y fecha.
     */
    private function sqlKmInspeccionDelDia(string $columnaVehiculo): string
    {
        return '(select min(cast(vi.mileage as decimal(12,2))) from vehicle_inspections vi'
            .' where vi.company_uuid = s.company_uuid'
            .' and vi.vehicle_uuid = '.$columnaVehiculo
            .' and vi.inspection_date = s.service_date'
            .' and vi.mileage is not null)';
    }

    /**
     * Parseo seguro de VARCHAR(10) a DECIMAL(12,2) en planillas de control.
     */
    private function sqlParseKm(string $columna): string
    {
        return "case when {$columna} is not null and trim({$columna}) regexp '^[0-9]+([.,][0-9]+)?$' "
            ."then cast(replace(trim({$columna}), ',', '.') as decimal(12,2)) else null end";
    }

    /**
     * Km final de planilla: columna propia o, si está vacía, máximo de sus rutas activas.
     */
    private function sqlKmFinalPlanilla(): string
    {
        $propio = $this->sqlParseKm('s.ending_kilometer');
        $deRutas = '(select max(r.ending_kilometer) from service_delivery_control_sheet_routes r '
            .'where r.service_delivery_control_sheet_uuid = s.uuid and r.is_active = 1 and r.ending_kilometer is not null)';

        return "coalesce({$propio}, {$deRutas})";
    }

    private function brazoPlanillaInterna(array $f): Builder
    {
        $kmInsp = $this->sqlKmInspeccionDelDia('ic.vehicle_uuid');
        $kmIni = $this->sqlParseKm('s.starting_kilometer');
        $kmFin = $this->sqlKmFinalPlanilla();

        return DB::table('service_delivery_control_sheet as s')
            ->join('service_internal_controls as ic', 'ic.service_delivery_control_sheet_uuid', '=', 's.uuid')
            ->join('vehicles as v', 'v.uuid', '=', 'ic.vehicle_uuid')
            ->leftJoin('third_parties as tp', 'tp.uuid', '=', 'ic.third_party_uuid')
            ->where('s.company_uuid', $f['company_uuid'])
            ->whereBetween('s.service_date', [$f['fecha_desde'], $f['fecha_hasta']])
            ->whereRaw(self::EXCLUIR_PADRE_MULTIDIA)
            ->whereRaw('not exists (select 1 from service_internal_controls_subcontracted sc where sc.service_delivery_control_sheet_uuid = s.uuid)')
            ->whereRaw("({$kmInsp} is not null or {$kmIni} is not null or {$kmFin} is not null)")
            ->selectRaw(
                "s.service_date as event_date,
                 date_format(s.service_date, '%Y-%m') as period_month,
                 s.uuid as event_uuid,
                 'PLANILLA' as source,
                 ic.vehicle_uuid as vehicle_uuid,
                 v.vehicle_license_plate as vehicle_license_plate,
                 ic.third_party_uuid as driver_uuid,
                 coalesce(nullif(trim(concat(coalesce(tp.first_name, ''), ' ', coalesce(tp.last_name, ''))), ''), s.official_name_and_surname) as driver_name,
                 s.project_uuid as project_uuid,
                 {$kmInsp} as km_inspeccion,
                 {$kmIni} as km_inicial_servicio,
                 {$kmFin} as km_final_servicio,
                 case when {$kmIni} is not null and {$kmFin} is not null and {$kmFin} >= {$kmIni} then round({$kmFin} - {$kmIni}, 2) else null end as km_recorrido_servicio"
            );
    }

    private function brazoPlanillaSubcontratada(array $f): Builder
    {
        $kmInsp = $this->sqlKmInspeccionDelDia('v.uuid');
        $kmIni = $this->sqlParseKm('s.starting_kilometer');
        $kmFin = $this->sqlKmFinalPlanilla();

        return DB::table('service_delivery_control_sheet as s')
            ->join('service_internal_controls_subcontracted as sc', 'sc.service_delivery_control_sheet_uuid', '=', 's.uuid')
            ->leftJoin('vehicles as v', function ($join) {
                $join->on('v.vehicle_license_plate', '=', 'sc.vehicle_license_plate')
                    ->whereColumn('v.company_uuid', '=', 's.company_uuid');
            })
            ->where('s.company_uuid', $f['company_uuid'])
            ->whereBetween('s.service_date', [$f['fecha_desde'], $f['fecha_hasta']])
            ->whereRaw(self::EXCLUIR_PADRE_MULTIDIA)
            ->whereRaw('not exists (select 1 from service_internal_controls ic where ic.service_delivery_control_sheet_uuid = s.uuid)')
            ->whereRaw("({$kmInsp} is not null or {$kmIni} is not null or {$kmFin} is not null)")
            ->selectRaw(
                "s.service_date as event_date,
                 date_format(s.service_date, '%Y-%m') as period_month,
                 s.uuid as event_uuid,
                 'PLANILLA' as source,
                 v.uuid as vehicle_uuid,
                 coalesce(v.vehicle_license_plate, sc.vehicle_license_plate) as vehicle_license_plate,
                 null as driver_uuid,
                 sc.driver_name_and_surname as driver_name,
                 s.project_uuid as project_uuid,
                 {$kmInsp} as km_inspeccion,
                 {$kmIni} as km_inicial_servicio,
                 {$kmFin} as km_final_servicio,
                 case when {$kmIni} is not null and {$kmFin} is not null and {$kmFin} >= {$kmIni} then round({$kmFin} - {$kmIni}, 2) else null end as km_recorrido_servicio"
            );
    }

    /**
     * Inspecciones vehiculares de días donde el vehículo NO tiene Control Operativo de Servicio.
     */
    private function brazoInspeccionSinPlanilla(array $f): Builder
    {
        return DB::table('vehicle_inspections as vi')
            ->join('vehicles as v', 'v.uuid', '=', 'vi.vehicle_uuid')
            ->leftJoin('third_parties as tp', 'tp.uuid', '=', 'vi.driver_uuid')
            ->where('vi.company_uuid', $f['company_uuid'])
            ->whereBetween('vi.inspection_date', [$f['fecha_desde'], $f['fecha_hasta']])
            ->whereNotNull('vi.mileage')
            ->whereRaw(
                'not exists (select 1 from service_delivery_control_sheet s '
                .'join service_internal_controls ic on ic.service_delivery_control_sheet_uuid = s.uuid '
                .'where s.company_uuid = vi.company_uuid and s.service_date = vi.inspection_date '
                .'and ic.vehicle_uuid = vi.vehicle_uuid and '.self::EXCLUIR_PADRE_MULTIDIA.')'
            )
            ->selectRaw(
                "vi.inspection_date as event_date,
                 date_format(vi.inspection_date, '%Y-%m') as period_month,
                 vi.uuid as event_uuid,
                 'INSPECCION' as source,
                 vi.vehicle_uuid as vehicle_uuid,
                 v.vehicle_license_plate as vehicle_license_plate,
                 vi.driver_uuid as driver_uuid,
                 nullif(trim(concat(coalesce(tp.first_name, ''), ' ', coalesce(tp.last_name, ''))), '') as driver_name,
                 {$this->proyectoDe('vi.vehicle_uuid')} as project_uuid,
                 cast(vi.mileage as decimal(12,2)) as km_inspeccion,
                 null as km_inicial_servicio,
                 null as km_final_servicio,
                 null as km_recorrido_servicio"
            );
    }

    private function kpisVacios(): array
    {
        return [
            'total_registros' => 0,
            'vehiculos_con_datos' => 0,
            'registros_planillas' => 0,
            'registros_inspecciones' => 0,
            'grupos_con_datos' => 0,
        ];
    }

    private function metaRespuesta(array $filtros, string $agruparPor, bool $desgloseMensual): array
    {
        return [
            'modo_periodo' => $filtros['modo_periodo'] ?? 'rango',
            'mes' => $filtros['mes'] ?? null,
            'fecha_desde' => $filtros['fecha_desde'] ?? null,
            'fecha_hasta' => $filtros['fecha_hasta'] ?? null,
            'agrupar_por' => $agruparPor,
            'desglose_mensual' => $desgloseMensual,
            'fuente' => $filtros['fuente'] ?? null,
        ];
    }
}
