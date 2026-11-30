<?php

declare(strict_types=1);

namespace App\Exports;

use App\Services\Reports\MileageReportService;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Exportación Excel multi-hoja del reporte de kilometraje (Resumen + Detalle).
 */
class MileageReportExport implements WithMultipleSheets
{
    public function __construct(
        private readonly array $filtros,
        private readonly ?MileageReportService $reportService = null
    ) {}

    public function sheets(): array
    {
        $service = $this->reportService ?? app(MileageReportService::class);

        return [
            new MileageSummarySheet($this->filtros, $service),
            new MileageDetailSheet($this->filtros, $service),
        ];
    }
}

/**
 * Hoja 1: Resumen agrupado de kilometraje.
 */
final class MileageSummarySheet implements FromCollection, ShouldAutoSize, WithHeadings, WithTitle
{
    public function __construct(
        private readonly array $filtros,
        private readonly MileageReportService $reportService
    ) {}

    public function title(): string
    {
        return 'Resumen';
    }

    public function headings(): array
    {
        $etiquetaGrupo = match ($this->filtros['agrupar_por'] ?? 'vehiculo') {
            'conductor' => 'Conductor',
            'proyecto' => 'Proyecto',
            default => 'Vehículo',
        };

        $cols = [$etiquetaGrupo];
        if (! empty($this->filtros['desglose_mensual'])) {
            $cols[] = 'Mes';
        }

        return array_merge($cols, [
            'Km Inspección',
            'Km Inicial Servicio',
            'Km Final Servicio',
            'Registros',
        ]);
    }

    public function collection(): Collection
    {
        $data = $this->reportService->summaryReport($this->filtros);
        $conMes = ! empty($this->filtros['desglose_mensual']);

        return collect($data['resumen'])->map(function (array $fila) use ($conMes) {
            $row = [$fila['group_label']];
            if ($conMes) {
                $row[] = $fila['period_month'] ?? '';
            }

            return array_merge($row, [
                $fila['km_inspeccion'],
                $fila['km_inicial_servicio'],
                $fila['km_final_servicio'],
                $fila['total_registros'],
            ]);
        });
    }
}

/**
 * Hoja 2: Detalle diario cruzado Inspección ↔ Control Operativo de Servicio (tope 2000 filas).
 */
final class MileageDetailSheet implements FromCollection, ShouldAutoSize, WithHeadings, WithTitle
{
    public function __construct(
        private readonly array $filtros,
        private readonly MileageReportService $reportService
    ) {}

    public function title(): string
    {
        return 'Detalle';
    }

    public function headings(): array
    {
        return [
            'Fecha',
            'Mes',
            'Vehículo',
            'Conductor',
            'Proyecto',
            'Km Inspección',
            'Km Inicial Control Operativo',
            'Km Final Control Operativo',
            'Km Recorrido Servicio',
        ];
    }

    public function collection(): Collection
    {
        return $this->reportService->allDetailForExport($this->filtros)->map(fn ($fila) => [
            $fila->event_date,
            $fila->period_month,
            $fila->vehicle_license_plate,
            $fila->driver_name ?? 'Sin conductor',
            $fila->project_name ?? 'Sin proyecto',
            $fila->km_inspeccion !== null ? (float) $fila->km_inspeccion : null,
            $fila->km_inicial_servicio !== null ? (float) $fila->km_inicial_servicio : null,
            $fila->km_final_servicio !== null ? (float) $fila->km_final_servicio : null,
            $fila->km_recorrido_servicio !== null ? (float) $fila->km_recorrido_servicio : null,
        ]);
    }
}
