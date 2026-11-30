<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Reports;

use App\Exports\MileageReportExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\MileageReportRequest;
use App\Models\Company;
use App\Services\Pdf\PdfService;
use App\Services\Reports\MileageReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use OpenApi\Attributes as OA;

/**
 * Controlador del módulo de reportes: reporte de kilometraje por odómetro.
 */
class MileageReportController extends Controller
{
    public function __construct(
        private readonly MileageReportService $reportService
    ) {}

    #[OA\Get(
        path: '/api/v1/reports/mileage',
        summary: 'Resumen agrupado y KPIs de kilometraje por vehículo, conductor o proyecto',
        operationId: 'reportMileageSummary',
        tags: ['Reportes'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'modo_periodo', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['mes', 'rango'])),
            new OA\Parameter(name: 'mes', in: 'query', required: false, schema: new OA\Schema(type: 'string', example: '2026-11')),
            new OA\Parameter(name: 'fecha_desde', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'fecha_hasta', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'agrupar_por', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['vehiculo', 'conductor', 'proyecto'])),
            new OA\Parameter(name: 'desglose_mensual', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'fuente', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['PLANILLA', 'COMBUSTIBLE', 'INSPECCION', 'MANTENIMIENTO'])),
            new OA\Parameter(name: 'vehicle_uuid', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'driver_uuid', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'project_uuid', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Resumen de kilometraje generado con éxito.'),
            new OA\Response(response: 422, description: 'Filtros inválidos.'),
        ]
    )]
    public function index(MileageReportRequest $request): JsonResponse
    {
        try {
            $filtros = $request->reportFilters($request->attributes->get('current_company_uuid'));
            $data = $this->reportService->summaryReport($filtros);

            return $this->successResponse($data, 'Reporte de kilometraje recuperado con éxito.');
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }
    }

    #[OA\Get(
        path: '/api/v1/reports/mileage/detail',
        summary: 'Detalle paginado de registros de kilometraje por odómetro',
        operationId: 'reportMileageDetail',
        tags: ['Reportes'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Detalle de kilometraje recuperado con éxito.'),
            new OA\Response(response: 422, description: 'Filtros inválidos.'),
        ]
    )]
    public function detail(MileageReportRequest $request): JsonResponse
    {
        try {
            $filtros = $request->reportFilters($request->attributes->get('current_company_uuid'));
            $perPage = (int) $request->query('per_page', 15);
            $page = (int) $request->query('page', 1);
            $data = $this->reportService->paginateDetail($filtros, $perPage, $page);

            return $this->successResponse($data, 'Detalle de kilometraje recuperado con éxito.');
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }
    }

    #[OA\Get(
        path: '/api/v1/reports/mileage/catalogs/drivers',
        summary: 'Catálogo de conductores visibles para el filtro del reporte de kilometraje',
        operationId: 'reportMileageDrivers',
        tags: ['Reportes'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Conductores recuperados con éxito.'),
        ]
    )]
    public function drivers(Request $request): JsonResponse
    {
        try {
            $conductores = $this->reportService->distinctDrivers($request->attributes->get('current_company_uuid'));
            $data = $conductores->map(fn ($t) => [
                'uuid' => $t->uuid,
                'label' => trim(($t->first_name ?? '').' '.($t->last_name ?? '')) ?: ($t->document_number ?? 'Sin nombre'),
                'document_number' => $t->document_number,
            ])->values();

            return $this->successResponse($data, 'Conductores recuperados con éxito.');
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }
    }

    #[OA\Get(
        path: '/api/v1/reports/mileage/excel',
        summary: 'Exportar reporte de kilometraje a Excel multi-hoja (Resumen + Detalle)',
        operationId: 'reportMileageExcel',
        tags: ['Reportes'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Archivo Excel generado.'),
            new OA\Response(response: 422, description: 'Filtros inválidos.'),
        ]
    )]
    public function excel(MileageReportRequest $request)
    {
        try {
            $filtros = $request->reportFilters($request->attributes->get('current_company_uuid'));

            return Excel::download(
                new MileageReportExport($filtros, $this->reportService),
                'Reporte_Kilometraje_'.now()->format('Ymd_His').'.xlsx'
            );
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }
    }

    #[OA\Get(
        path: '/api/v1/reports/mileage/pdf',
        summary: 'Exportar reporte de kilometraje a PDF',
        operationId: 'reportMileagePdf',
        tags: ['Reportes'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Archivo PDF generado.'),
            new OA\Response(response: 422, description: 'Filtros inválidos.'),
        ]
    )]
    public function pdf(MileageReportRequest $request, PdfService $pdfService)
    {
        try {
            $filtros = $request->reportFilters($request->attributes->get('current_company_uuid'));
            $resumenData = $this->reportService->summaryReport($filtros);
            $detalle = ($filtros['vista'] ?? 'resumen') === 'detalle'
                ? $this->reportService->allDetailForExport($filtros)
                : collect();

            if (! empty($filtros['company_uuid'])) {
                $filtros['company'] = Company::with(['media', 'systemConfiguration.media'])
                    ->where('uuid', $filtros['company_uuid'])
                    ->first();
            }

            $result = $pdfService->generateMileageReportPdf($resumenData, $detalle, $filtros);

            return $result['pdf']->download($result['file_name']);
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }
    }
}
