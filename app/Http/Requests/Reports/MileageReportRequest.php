<?php

declare(strict_types=1);

namespace App\Http\Requests\Reports;

use App\Traits\HandlesApiResponse;
use Carbon\Carbon;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Filtros del reporte de kilometraje (por mes o por rango de fechas).
 */
class MileageReportRequest extends FormRequest
{
    use HandlesApiResponse;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $modo = $this->input('modo_periodo');

        if (! $modo) {
            if ($this->filled('mes')) {
                $modo = 'mes';
            } elseif ($this->filled('fecha_desde') || $this->filled('fecha_hasta')) {
                $modo = 'rango';
            }
        }

        if ($modo) {
            $this->merge(['modo_periodo' => $modo]);
        }

        if ($this->has('desglose_mensual')) {
            $valor = filter_var($this->input('desglose_mensual'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($valor !== null) {
                $this->merge(['desglose_mensual' => $valor]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'modo_periodo' => 'required|in:mes,rango',
            'mes' => ['required_if:modo_periodo,mes', 'nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'fecha_desde' => 'required_if:modo_periodo,rango|nullable|date',
            'fecha_hasta' => 'required_if:modo_periodo,rango|nullable|date|after_or_equal:fecha_desde',
            'agrupar_por' => 'nullable|in:vehiculo,conductor,proyecto',
            'desglose_mensual' => 'nullable|boolean',
            'fuente' => 'nullable|in:PLANILLA,INSPECCION',
            'vehicle_uuid' => 'nullable|uuid',
            'driver_uuid' => 'nullable|uuid',
            'project_uuid' => 'nullable|uuid',
            'vista' => 'nullable|in:resumen,detalle',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ];
    }

    public function messages(): array
    {
        return [
            'modo_periodo.required' => 'Debe indicar un mes o un rango de fechas para generar el reporte.',
            'mes.required_if' => 'Debe seleccionar un mes (formato AAAA-MM).',
            'mes.regex' => 'El mes debe tener el formato AAAA-MM.',
            'fecha_desde.required_if' => 'La fecha desde es obligatoria en modo rango.',
            'fecha_hasta.required_if' => 'La fecha hasta es obligatoria en modo rango.',
        ];
    }

    public function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(
            $this->validationErrorResponse($validator->errors()->toArray())
        );
    }

    public function attributes(): array
    {
        return [
            'modo_periodo' => 'Modo de período',
            'mes' => 'Mes',
            'fecha_desde' => 'Fecha desde',
            'fecha_hasta' => 'Fecha hasta',
            'agrupar_por' => 'Agrupar por',
            'desglose_mensual' => 'Desglose mensual',
            'fuente' => 'Fuente de odómetro',
            'vehicle_uuid' => 'Vehículo',
            'driver_uuid' => 'Conductor',
            'project_uuid' => 'Proyecto',
            'vista' => 'Vista',
            'per_page' => 'Registros por página',
            'page' => 'Página',
        ];
    }

    /**
     * Normaliza los filtros del reporte, resolviendo siempre fecha_desde y fecha_hasta.
     */
    public function reportFilters(?string $companyUuid = null): array
    {
        $validados = $this->validated();
        $modo = $validados['modo_periodo'];

        if ($modo === 'mes') {
            $inicio = Carbon::createFromFormat('Y-m', $validados['mes'])->startOfMonth();
            $fechaDesde = $inicio->toDateString();
            $fechaHasta = $inicio->copy()->endOfMonth()->toDateString();
        } else {
            $fechaDesde = Carbon::parse($validados['fecha_desde'])->toDateString();
            $fechaHasta = Carbon::parse($validados['fecha_hasta'])->toDateString();
        }

        return array_merge($validados, [
            'company_uuid' => $companyUuid,
            'modo_periodo' => $modo,
            'fecha_desde' => $fechaDesde,
            'fecha_hasta' => $fechaHasta,
            'agrupar_por' => $validados['agrupar_por'] ?? 'vehiculo',
            'desglose_mensual' => (bool) ($validados['desglose_mensual'] ?? false),
            'vista' => $validados['vista'] ?? 'resumen',
        ]);
    }
}
