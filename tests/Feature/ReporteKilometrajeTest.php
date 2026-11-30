<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\InsertaFilas;
use Tests\TestCase;

class ReporteKilometrajeTest extends TestCase
{
    use InsertaFilas, RefreshDatabase;

    private string $empresaUuid;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15');

        $this->empresaUuid = $this->insertar('companies', [
            'business_name' => 'TRANSPORTES SIN BARRERAS S.A.S',
            'trade_name' => 'TSB S.A.S',
            'is_active' => true,
        ]);

        request()->attributes->set('current_company_uuid', $this->empresaUuid);

        Schema::disableForeignKeyConstraints();
        $this->user = User::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin Kilometraje',
            'email' => Str::random(8).'@test.local',
            'password' => Hash::make('secreto123'),
            'is_active' => true,
        ]);
        Schema::enableForeignKeyConstraints();

        setPermissionsTeamId(null);
        $role = Role::findOrCreate('SUPERADMIN', 'api');
        foreach (['reports.mileage.index', 'reports.mileage.export-excel', 'reports.mileage.export-pdf'] as $permName) {
            $perm = Permission::findOrCreate($permName, 'api');
            $role->givePermissionTo($perm);
            $this->user->givePermissionTo($perm);
        }
        $this->user->assignRole($role);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function vehiculo(string $placa, ?string $empresa = null): string
    {
        return $this->insertar('vehicles', [
            'company_uuid' => $empresa ?? $this->empresaUuid,
            'vehicle_license_plate' => $placa,
            'is_active' => true,
        ]);
    }

    private function conductor(string $nombre, string $apellido, ?string $empresa = null): string
    {
        return $this->insertar('third_parties', [
            'company_uuid' => $empresa ?? $this->empresaUuid,
            'person_type' => 'NATURAL',
            'first_name' => $nombre,
            'last_name' => $apellido,
            'is_driver' => true,
        ]);
    }

    private function proyecto(string $nombre, ?string $empresa = null): string
    {
        return $this->insertar('projects', [
            'company_uuid' => $empresa ?? $this->empresaUuid,
            'project_name' => $nombre,
        ]);
    }

    private function sembrarEscenarioCompleto(): array
    {
        $v1 = $this->vehiculo('KIL001');
        $v2 = $this->vehiculo('KIL002');
        $d1 = $this->conductor('Carlos', 'Perez');
        $d2 = $this->conductor('Maria', 'Lopez');
        $p1 = $this->proyecto('Proyecto Norte');
        $p2 = $this->proyecto('Proyecto Sur');

        $this->insertar('project_driver_vehicles', [
            'project_uuid' => $p1,
            'vehicle_uuid' => $v1,
            'third_party_uuid' => $d1,
            'is_active' => 1,
        ]);
        $this->insertar('project_driver_vehicles', [
            'project_uuid' => $p2,
            'vehicle_uuid' => $v2,
            'third_party_uuid' => $d2,
            'is_active' => 1,
        ]);

        // Planilla v1 en noviembre: 1000 -> 1150 (150 km)
        $h1 = $this->insertar('service_delivery_control_sheet', [
            'company_uuid' => $this->empresaUuid,
            'project_uuid' => $p1,
            'service_date' => '2026-11-05',
            'starting_kilometer' => '1000',
            'ending_kilometer' => '1150',
            'official_name_and_surname' => 'Carlos Perez',
            'type_of_control_sheet' => 'DIRECTO_CON_LA_EMPRESA',
        ]);
        $this->insertar('service_internal_controls', [
            'company_uuid' => $this->empresaUuid,
            'vehicle_uuid' => $v1,
            'third_party_uuid' => $d1,
            'service_delivery_control_sheet_uuid' => $h1,
        ]);

        // Planilla v1 en octubre: 800 -> 900 (100 km) — útil para probar desglose mensual
        $hOct = $this->insertar('service_delivery_control_sheet', [
            'company_uuid' => $this->empresaUuid,
            'project_uuid' => $p1,
            'service_date' => '2026-10-20',
            'starting_kilometer' => '800',
            'ending_kilometer' => '900',
            'official_name_and_surname' => 'Carlos Perez',
            'type_of_control_sheet' => 'DIRECTO_CON_LA_EMPRESA',
        ]);
        $this->insertar('service_internal_controls', [
            'company_uuid' => $this->empresaUuid,
            'vehicle_uuid' => $v1,
            'third_party_uuid' => $d1,
            'service_delivery_control_sheet_uuid' => $hOct,
        ]);

        // Combustible v1 en noviembre: 1000 -> 1200 (200 km)
        $this->insertar('fuel_logs', [
            'company_uuid' => $this->empresaUuid,
            'vehicle_uuid' => $v1,
            'driver_uuid' => $d1,
            'date' => '2026-11-06',
            'initial_odometer' => 1000,
            'final_odometer' => 1200,
            'total_spent' => 150000,
        ]);

        // Inspección v1 el MISMO día de la planilla (2026-11-05): 975 -> dif con inicio (1000) = 25 km
        $this->insertar('vehicle_inspections', [
            'company_uuid' => $this->empresaUuid,
            'vehicle_uuid' => $v1,
            'driver_uuid' => $d1,
            'inspection_date' => '2026-11-05',
            'mileage' => 975,
        ]);

        // Inspección v1 en otro día sin planilla (2026-11-07): lectura 1250
        $this->insertar('vehicle_inspections', [
            'company_uuid' => $this->empresaUuid,
            'vehicle_uuid' => $v1,
            'driver_uuid' => $d1,
            'inspection_date' => '2026-11-07',
            'mileage' => 1250,
        ]);

        // Mantenimiento v2 en noviembre: lecturas 5000 y 5300 (delta = 300)
        $this->insertar('maintenance', [
            'company_uuid' => $this->empresaUuid,
            'vehicle_uuid' => $v2,
            'maintenance_type' => 'PREVENTIVA',
            'mileage' => 5000,
            'service_description' => 'Cambio aceite',
            'maintenance_date' => '2026-11-02',
            'status' => 'Finalizado',
        ]);
        $this->insertar('maintenance', [
            'company_uuid' => $this->empresaUuid,
            'vehicle_uuid' => $v2,
            'maintenance_type' => 'PREVENTIVA',
            'mileage' => 5300,
            'service_description' => 'Frenos',
            'maintenance_date' => '2026-11-12',
            'status' => 'Finalizado',
        ]);

        return compact('v1', 'v2', 'd1', 'd2', 'p1', 'p2');
    }

    public function test_requiere_mes_o_rango_de_fechas(): void
    {
        Sanctum::actingAs($this->user);

        $this->withHeader('X-Company-UUID', $this->empresaUuid)
            ->getJson('/api/v1/reports/mileage')
            ->assertStatus(422);
    }

    public function test_resumen_por_mes_agrupado_por_vehiculo_evita_doble_conteo(): void
    {
        $this->sembrarEscenarioCompleto();
        Sanctum::actingAs($this->user);

        $res = $this->withHeader('X-Company-UUID', $this->empresaUuid)
            ->getJson('/api/v1/reports/mileage?modo_periodo=mes&mes=2026-11&agrupar_por=vehiculo')
            ->assertOk();

        $kpis = $res->json('data.kpis');
        // En noviembre: v1 tiene 1 planilla (cruzada con insp 975) + 1 inspección sin planilla (1250) = 2 registros, 1 vehículo.
        $this->assertEquals(2, (int) $kpis['total_registros']);
        $this->assertEquals(1, (int) $kpis['vehiculos_con_datos']);
        $this->assertEquals(1, (int) $kpis['registros_planillas']);
        $this->assertEquals(1, (int) $kpis['registros_inspecciones']);

        $resumen = collect($res->json('data.resumen'))->keyBy('group_label');
        $this->assertEquals(1250.0, (float) $resumen['KIL001']['km_inspeccion']);
        $this->assertEquals(1000.0, (float) $resumen['KIL001']['km_inicial_servicio']);
        $this->assertEquals(1150.0, (float) $resumen['KIL001']['km_final_servicio']);
        $this->assertEquals(2, (int) $resumen['KIL001']['total_registros']);
        $this->assertArrayNotHasKey('km_planillas', $resumen['KIL001']);
        $this->assertArrayNotHasKey('km_combustible', $resumen['KIL001']);
        $this->assertArrayNotHasKey('delta_odometro', $resumen['KIL001']);
    }

    public function test_agrupa_por_conductor_y_por_proyecto(): void
    {
        $datos = $this->sembrarEscenarioCompleto();
        Sanctum::actingAs($this->user);

        $porConductor = $this->withHeader('X-Company-UUID', $this->empresaUuid)
            ->getJson('/api/v1/reports/mileage?modo_periodo=mes&mes=2026-11&agrupar_por=conductor')
            ->assertOk();

        $gruposCond = collect($porConductor->json('data.resumen'))->keyBy('group_label');
        $this->assertTrue($gruposCond->has('Carlos Perez'));
        $this->assertEquals(1250.0, (float) $gruposCond['Carlos Perez']['km_inspeccion']);
        $this->assertEquals(1000.0, (float) $gruposCond['Carlos Perez']['km_inicial_servicio']);
        $this->assertEquals(1150.0, (float) $gruposCond['Carlos Perez']['km_final_servicio']);

        $porProyecto = $this->withHeader('X-Company-UUID', $this->empresaUuid)
            ->getJson('/api/v1/reports/mileage?modo_periodo=mes&mes=2026-11&agrupar_por=proyecto&project_uuid='.$datos['p1'])
            ->assertOk();

        $gruposProy = $porProyecto->json('data.resumen');
        $this->assertCount(1, $gruposProy);
        $this->assertSame('Proyecto Norte', $gruposProy[0]['group_label']);
        $this->assertEquals(1000.0, (float) $gruposProy[0]['km_inicial_servicio']);
    }

    public function test_rango_multimes_con_desglose_mensual_y_filtro_fuente(): void
    {
        $this->sembrarEscenarioCompleto();
        Sanctum::actingAs($this->user);

        $res = $this->withHeader('X-Company-UUID', $this->empresaUuid)
            ->getJson('/api/v1/reports/mileage?modo_periodo=rango&fecha_desde=2026-10-01&fecha_hasta=2026-11-30&agrupar_por=vehiculo&desglose_mensual=1&fuente=PLANILLA')
            ->assertOk();

        $resumen = $res->json('data.resumen');
        $this->assertCount(2, $resumen);
        $porMes = collect($resumen)->keyBy('period_month');
        $this->assertEquals(1000.0, (float) $porMes['2026-11']['km_inicial_servicio']);
        $this->assertEquals(1150.0, (float) $porMes['2026-11']['km_final_servicio']);
        $this->assertEquals(800.0, (float) $porMes['2026-10']['km_inicial_servicio']);
        $this->assertEquals(900.0, (float) $porMes['2026-10']['km_final_servicio']);
    }

    public function test_detalle_paginado_y_exportaciones_excel_pdf(): void
    {
        $this->sembrarEscenarioCompleto();
        Sanctum::actingAs($this->user);

        $detail = $this->withHeader('X-Company-UUID', $this->empresaUuid)
            ->getJson('/api/v1/reports/mileage/detail?modo_periodo=mes&mes=2026-11&per_page=10&page=1')
            ->assertOk();

        // En el detalle diario cruzado salen 2 filas en noviembre:
        // 1) 2026-11-07: inspección sola (1250, sin planilla)
        // 2) 2026-11-05: planilla cruzada con inspección del mismo día (975 -> 1000, dif=25, final=1150, rec=150)
        $this->assertEquals(2, (int) $detail->json('data.total'));
        $filas = collect($detail->json('data.data'))->keyBy(fn ($r) => substr((string) $r['event_date'], 0, 10));

        $filaPlanilla = $filas['2026-11-05'];
        $this->assertEquals(975.0, (float) $filaPlanilla['km_inspeccion']);
        $this->assertEquals(1000.0, (float) $filaPlanilla['km_inicial_servicio']);
        $this->assertEquals(1150.0, (float) $filaPlanilla['km_final_servicio']);
        $this->assertEquals(150.0, (float) $filaPlanilla['km_recorrido_servicio']);

        $filaSoloInsp = $filas['2026-11-07'];
        $this->assertEquals(1250.0, (float) $filaSoloInsp['km_inspeccion']);
        $this->assertNull($filaSoloInsp['km_inicial_servicio']);
        $this->assertNull($filaSoloInsp['km_final_servicio']);

        $this->withHeader('X-Company-UUID', $this->empresaUuid)
            ->get('/api/v1/reports/mileage/excel?modo_periodo=mes&mes=2026-11')
            ->assertOk();

        $pdf = $this->withHeader('X-Company-UUID', $this->empresaUuid)
            ->get('/api/v1/reports/mileage/pdf?modo_periodo=mes&mes=2026-11')
            ->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
    }

    public function test_sin_permiso_responde_403_y_aisla_otra_empresa(): void
    {
        $this->sembrarEscenarioCompleto();
        $otraEmpresa = $this->insertar('companies', ['business_name' => 'Otra SA', 'is_active' => true]);
        $vOtra = $this->vehiculo('OTR999', $otraEmpresa);
        $this->insertar('vehicle_inspections', [
            'company_uuid' => $otraEmpresa,
            'vehicle_uuid' => $vOtra,
            'inspection_date' => '2026-11-05',
            'mileage' => 99999,
        ]);

        // Usuario sin permiso -> 403
        Schema::disableForeignKeyConstraints();
        $sinPermiso = User::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Sin Permiso',
            'email' => Str::random(8).'@test.local',
            'password' => Hash::make('secreto123'),
            'is_active' => true,
        ]);
        Schema::enableForeignKeyConstraints();

        Sanctum::actingAs($sinPermiso);
        $this->withHeader('X-Company-UUID', $this->empresaUuid)
            ->getJson('/api/v1/reports/mileage?modo_periodo=mes&mes=2026-11')
            ->assertStatus(403);

        // Usuario autorizado solo ve registros de su empresa
        Sanctum::actingAs($this->user);
        $res = $this->withHeader('X-Company-UUID', $this->empresaUuid)
            ->getJson('/api/v1/reports/mileage?modo_periodo=mes&mes=2026-11&agrupar_por=vehiculo')
            ->assertOk();

        $placas = collect($res->json('data.resumen'))->pluck('group_label')->all();
        $this->assertNotContains('OTR999', $placas);
    }
}
