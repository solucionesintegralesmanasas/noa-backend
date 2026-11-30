<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Reporte de Kilometraje</title>
    <style>
        @page { size: letter landscape; margin: 8mm; }
        * { margin: 0; padding: 0; }
        body { font-family: Arial, Helvetica, sans-serif; font-size: 7.5pt; color: #000; background: #fff; }
        h1 { font-size: 13pt; margin-bottom: 2mm; }
        h2 { font-size: 9.5pt; margin: 4mm 0 2mm 0; color: #1f2937; }
        .meta { font-size: 8pt; color: #444; margin-bottom: 4mm; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 4mm; }
        th, td { border: 0.7pt solid #444; padding: 1.8mm 1.5mm; text-align: left; }
        th { background: #e9ecef; font-size: 7.5pt; }
        td { font-size: 7.5pt; }
        .num { text-align: right; }
        .kpi-table td { text-align: center; background: #f8f9fa; padding: 2.5mm; }
        .kpi-label { font-size: 7pt; color: #555; text-transform: uppercase; }
        .kpi-val { font-size: 11pt; font-weight: bold; color: #111; margin-top: 1mm; }
        tfoot td { font-weight: bold; background: #f1f3f5; }
    </style>
</head>
<body>
    @if (!empty($letterhead ?? null))
        <div style="text-align:center;margin-bottom:6px;">
            <img src="{{ $letterhead }}" alt="Membrete" style="max-width:100%;height:auto;" />
        </div>
    @endif
    @if (empty($ocultar_marca ?? false) && !empty($logo_fondo ?? null))
        <div style="position:fixed;top:22%;left:20%;width:60%;z-index:-1000;">
            <img src="data:image/png;base64,{{ $logo_fondo }}" style="width:100%;height:auto;opacity:0.15;" alt="" />
        </div>
    @endif

    @php
        $kpis = $resumenData['kpis'] ?? [];
        $resumen = $resumenData['resumen'] ?? [];
        $agruparPor = $filtros['agrupar_por'] ?? 'vehiculo';
        $conMes = !empty($filtros['desglose_mensual']);
        $vista = $filtros['vista'] ?? 'resumen';
        $etiquetaGrupo = match ($agruparPor) {
            'conductor' => 'Conductor',
            'proyecto' => 'Proyecto',
            default => 'Vehículo',
        };
        $fmt = fn ($v) => $v === null ? '—' : number_format((float) $v, 2, ',', '.');
    @endphp

    <h1>Reporte de Kilometraje</h1>
    <div class="meta">
        Período: {{ $filtros['fecha_desde'] ?? '-' }} al {{ $filtros['fecha_hasta'] ?? '-' }}
        @if (!empty($filtros['mes']))
            (Mes {{ $filtros['mes'] }})
        @endif
        | Agrupación: {{ $etiquetaGrupo }}{{ $conMes ? ' (Desglose mensual)' : '' }}
        | Generado: {{ now()->format('d/m/Y H:i') }}
    </div>

    <table class="kpi-table">
        <tr>
            <td>
                <div class="kpi-label">Registros Analizados</div>
                <div class="kpi-val">{{ (int) ($kpis['total_registros'] ?? 0) }}</div>
            </td>
            <td>
                <div class="kpi-label">Vehículos</div>
                <div class="kpi-val">{{ (int) ($kpis['vehiculos_con_datos'] ?? 0) }}</div>
            </td>
            <td>
                <div class="kpi-label">Planillas de Servicio</div>
                <div class="kpi-val">{{ (int) ($kpis['registros_planillas'] ?? 0) }}</div>
            </td>
            <td>
                <div class="kpi-label">Inspecciones sin Planilla</div>
                <div class="kpi-val">{{ (int) ($kpis['registros_inspecciones'] ?? 0) }}</div>
            </td>
        </tr>
    </table>

    @if ($vista === 'detalle')
        <h2>Detalle Diario: Inspección Vehicular vs Control Operativo ({{ $detalle->count() }})</h2>
        <table>
            <thead>
                <tr>
                    <th>Fecha</th>
                    <th>Vehículo</th>
                    <th>Conductor</th>
                    <th>Proyecto</th>
                    <th class="num">Km Inspección</th>
                    <th class="num">Km Inicial Servicio</th>
                    <th class="num">Km Final Servicio</th>
                    <th class="num">Km Recorrido</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($detalle as $f)
                    <tr>
                        <td>{{ \Illuminate\Support\Str::of((string) $f->event_date)->before(' ') }}</td>
                        <td><strong>{{ $f->vehicle_license_plate ?? '-' }}</strong></td>
                        <td>{{ $f->driver_name ?? '—' }}</td>
                        <td>{{ $f->project_name ?? 'Sin proyecto' }}</td>
                        <td class="num">{{ $fmt($f->km_inspeccion) }}</td>
                        <td class="num">{{ $fmt($f->km_inicial_servicio) }}</td>
                        <td class="num">{{ $fmt($f->km_final_servicio) }}</td>
                        <td class="num">{{ $fmt($f->km_recorrido_servicio) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8">Sin registros para los filtros indicados.</td></tr>
                @endforelse
            </tbody>
        </table>
    @else
        <h2>Resumen Agrupado por {{ $etiquetaGrupo }}</h2>
        <table>
            <thead>
                <tr>
                    <th>{{ $etiquetaGrupo }}</th>
                    @if ($conMes)
                        <th>Mes</th>
                    @endif
                    <th class="num">Km Inspección</th>
                    <th class="num">Km Inicial Servicio</th>
                    <th class="num">Km Final Servicio</th>
                    <th class="num">Registros</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($resumen as $r)
                    <tr>
                        <td><strong>{{ $r['group_label'] }}</strong></td>
                        @if ($conMes)
                            <td>{{ $r['period_month'] ?? '-' }}</td>
                        @endif
                        <td class="num">{{ $fmt($r['km_inspeccion'] ?? null) }}</td>
                        <td class="num">{{ $fmt($r['km_inicial_servicio'] ?? null) }}</td>
                        <td class="num">{{ $fmt($r['km_final_servicio'] ?? null) }}</td>
                        <td class="num">{{ $r['total_registros'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $conMes ? 6 : 5 }}">Sin registros para los filtros indicados.</td></tr>
                @endforelse
            </tbody>
            @if (count($resumen) > 0)
                <tfoot>
                    <tr>
                        <td colspan="{{ $conMes ? 2 : 1 }}">TOTALES</td>
                        <td class="num">—</td>
                        <td class="num">—</td>
                        <td class="num">—</td>
                        <td class="num">{{ (int) ($kpis['total_registros'] ?? 0) }}</td>
                    </tr>
                </tfoot>
            @endif
        </table>
    @endif
</body>
</html>
