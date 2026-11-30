<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exports\MileageReportExport;
use App\Services\Pdf\PdfService;
use App\Services\Reports\MileageReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\InsertaFilas;
use Tests\Support\PresupuestoConsultas;
use Tests\TestCase;

/**
 * SPEC-004 / SPEC-010..016: presupuesto constante de consultas y límites de memoria
 * para el reporte de kilometraje (resumen, detalle, Excel y PDF).
 */
#[Group('perf')]
class ReporteKilometrajeConsultasTest extends TestCase
{
    use InsertaFilas, PresupuestoConsultas, RefreshDatabase;

    private string $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15');
        $this->empresa = $this->insertar('companies', ['business_name' => 'Empresa Km Perf', 'is_active' => true]);
        request()->attributes->set('current_company_uuid', $this->empresa);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sembrarKilometraje(int $n, string $prefijo, int $desde = 1): void
    {
        for ($i = $desde; $i < $desde + $n; $i++) {
            $placa = $prefijo.str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            $v = $this->insertar('vehicles', ['company_uuid' => $this->empresa, 'vehicle_license_plate' => $placa, 'is_active' => true]);
            $t = $this->insertar('third_parties', ['company_uuid' => $this->empresa, 'person_type' => 'NATURAL', 'first_name' => 'Cond', 'last_name' => $placa, 'is_driver' => true]);
            $p = $this->insertar('projects', ['company_uuid' => $this->empresa, 'project_name' => 'Proy '.$placa]);

            $this->insertar('project_driver_vehicles', [
                'project_uuid' => $p,
                'vehicle_uuid' => $v,
                'third_party_uuid' => $t,
                'is_active' => 1,
            ]);

            $hoja = $this->insertar('service_delivery_control_sheet', [
                'company_uuid' => $this->empresa,
                'service_date' => '2026-11-05',
                'project_uuid' => $p,
                'starting_kilometer' => (string) (10000 + ($i * 100)),
                'ending_kilometer' => (string) (10120 + ($i * 100)),
                'official_name_and_surname' => 'Cond '.$placa,
                'type_of_control_sheet' => 'DIRECTO_CON_LA_EMPRESA',
            ]);
            $this->insertar('service_internal_controls', [
                'company_uuid' => $this->empresa,
                'vehicle_uuid' => $v,
                'third_party_uuid' => $t,
                'service_delivery_control_sheet_uuid' => $hoja,
            ]);

            $this->insertar('fuel_logs', [
                'company_uuid' => $this->empresa,
                'vehicle_uuid' => $v,
                'driver_uuid' => $t,
                'date' => '2026-11-06',
                'initial_odometer' => 10000 + ($i * 100),
                'final_odometer' => 10200 + ($i * 100),
                'total_spent' => 180000,
            ]);

            $this->insertar('vehicle_inspections', [
                'company_uuid' => $this->empresa,
                'vehicle_uuid' => $v,
                'driver_uuid' => $t,
                'inspection_date' => '2026-11-07',
                'mileage' => 10250 + ($i * 100),
            ]);

            $this->insertar('maintenance', [
                'company_uuid' => $this->empresa,
                'vehicle_uuid' => $v,
                'maintenance_type' => 'PREVENTIVA',
                'mileage' => 10300 + ($i * 100),
                'service_description' => 'Preventivo '.$placa,
                'maintenance_date' => '2026-11-08',
                'status' => 'Finalizado',
            ]);
        }
    }

    public function test_resumen_y_detalle_tienen_conteo_constante_de_consultas(): void
    {
        $this->sembrarKilometraje(2, 'KMP');
        $filtros = [
            'company_uuid' => $this->empresa,
            'modo_periodo' => 'mes',
            'mes' => '2026-11',
            'fecha_desde' => '2026-11-01',
            'fecha_hasta' => '2026-11-30',
            'agrupar_por' => 'vehiculo',
            'desglose_mensual' => false,
        ];

        $medirResumen = fn () => app(MileageReportService::class)->summaryReport($filtros);
        $medirDetalle = fn () => app(MileageReportService::class)->paginateDetail($filtros, 15, 1);
        $ampliar = fn () => $this->sembrarKilometraje(8, 'KMP', 3);

        $this->assertMedicionConDatos(count($medirResumen()['resumen']), 'Resumen kilometraje');
        $this->assertConteoConstante($medirResumen, $ampliar, 'Resumen kilometraje');
        // Presupuesto resumen: 2 consultas fijas (KPIs + Resumen agrupado).
        $this->assertPresupuesto(2, $medirResumen, 'Resumen kilometraje');

        $this->assertMedicionConDatos($medirDetalle()->total(), 'Detalle kilometraje');
        // Presupuesto detalle: 2 consultas fijas (COUNT + SELECT paginado).
        $this->assertPresupuesto(2, $medirDetalle, 'Detalle kilometraje');
    }

    public function test_exportacion_excel_y_pdf_cumplen_presupuesto_y_memoria(): void
    {
        $this->sembrarKilometraje(8, 'KME');
        $filtros = [
            'company_uuid' => $this->empresa,
            'modo_periodo' => 'rango',
            'fecha_desde' => '2026-11-01',
            'fecha_hasta' => '2026-11-30',
            'agrupar_por' => 'vehiculo',
            'desglose_mensual' => false,
            'vista' => 'resumen',
        ];

        $resumenData = app(MileageReportService::class)->summaryReport($filtros);

        // Render PDF: 0 consultas adicionales y <= 24 MB
        memory_reset_peak_usage();
        $basePdf = memory_get_usage();
        $pdf = null;
        $consultasPdf = $this->contarConsultas(function () use ($resumenData, $filtros, &$pdf) {
            $res = app(PdfService::class)->generateMileageReportPdf($resumenData, collect(), $filtros);
            $pdf = $res['pdf']->output();
        });
        $consumoPdf = memory_get_peak_usage() - $basePdf;

        $this->assertLessThanOrEqual(0, $consultasPdf, "Render PDF hizo {$consultasPdf} consultas");
        $this->assertStringStartsWith('%PDF', (string) $pdf);
        $this->assertLessThanOrEqual(25165824, $consumoPdf, 'Render PDF superó 24 MB');

        // Render Excel multi-hoja: <= 3 consultas (2 resumen + 1 detalle) y <= 26 MB
        memory_reset_peak_usage();
        $baseXls = memory_get_usage();
        $bytes = null;
        $consultasXls = $this->contarConsultas(function () use ($filtros, &$bytes) {
            $bytes = Excel::raw(
                new MileageReportExport($filtros, app(MileageReportService::class)),
                \Maatwebsite\Excel\Excel::XLSX
            );
        });
        $consumoXls = memory_get_peak_usage() - $baseXls;

        $this->assertNotEmpty($bytes);
        $this->assertLessThanOrEqual(3, $consultasXls, "Render Excel hizo {$consultasXls} consultas");
        $this->assertLessThanOrEqual(27262976, $consumoXls, 'Render Excel superó 26 MB');
    }
}
