<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ServiceDeliveryControlSheet;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\InsertaFilas;
use Tests\TestCase;

/**
 * Cambio de conductor en el detalle del proyecto:
 * - Exige que todas las planillas anteriores o de hoy en curso estén cerradas.
 * - Conserva intactas las planillas anteriores bajo el conductor saliente
 *   (no pierde su historial en listado ni en resumen de proyectos).
 * - Transfiere únicamente las planillas abiertas a partir de hoy al entrante.
 */
class CambioConductorProyectoTest extends TestCase
{
    use InsertaFilas, RefreshDatabase;

    private string $empresa;

    private string $proyecto;

    private string $vehiculo;

    private string $vehiculoB;

    private string $saliente;

    private string $entrante;

    private User $admin;

    private User $sinPermiso;

    private User $userSaliente;

    private User $userEntrante;

    protected function setUp(): void
    {
        parent::setUp();
        setPermissionsTeamId(null);

        $this->empresa = $this->crearEmpresa('A');
        $this->saliente = $this->crearTercero($this->empresa, '93000001', 'Saliente');
        $this->entrante = $this->crearTercero($this->empresa, '93000002', 'Entrante');
        $this->vehiculo = $this->crearVehiculo($this->empresa, 'CHG001');
        $this->vehiculoB = $this->crearVehiculo($this->empresa, 'CHG002');
        $this->proyecto = $this->crearProyecto($this->empresa, 'Proyecto Cambio');

        $this->admin = $this->crearUsuario($this->empresa, 'admin.cambio@test.local', [
            'projects.update',
            'service_delivery_control_sheets.update',
        ]);
        $this->sinPermiso = $this->crearUsuario($this->empresa, 'sin.cambio@test.local', [
            'projects.update',
        ]);

        $this->userSaliente = $this->crearUsuarioConductor($this->empresa, 'saliente@test.local', $this->saliente);
        $this->userEntrante = $this->crearUsuarioConductor($this->empresa, 'entrante@test.local', $this->entrante);
    }

    private function crearEmpresa(string $sufijo): string
    {
        $uuid = (string) Str::uuid();
        $relleno = (string) Str::uuid();
        Schema::disableForeignKeyConstraints();
        DB::table('companies')->insert([
            'uuid' => $uuid, 'person_type' => 'PERSONA JURIDICA', 'type_of_company' => 'PRIVADO',
            'document_type_uuid' => $relleno, 'document_number' => (string) random_int(100000000, 999999999),
            'business_name' => 'Empresa '.$sufijo.' '.Str::random(4), 'municipality_uuid' => $relleno,
            'address' => 'Calle 1', 'email' => Str::random(6).'@empresa.test', 'tax_regime_uuid' => $relleno,
            'web_page' => 'https://e.test', 'legal_representative_name' => 'Rep', 'legal_representative_last_name' => 'Legal',
            'legal_representative_document_type' => 'CC', 'legal_representative_document_number' => '1',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        Schema::enableForeignKeyConstraints();

        return $uuid;
    }

    private function crearTercero(string $empresa, string $documento, string $apellido): string
    {
        return $this->insertar('third_parties', [
            'company_uuid' => $empresa,
            'person_type' => 'NATURAL',
            'document_number' => $documento,
            'first_name' => 'CONDUCTOR',
            'last_name' => $apellido,
            'email' => 'tp.'.Str::lower($apellido).Str::random(3).'@test.local',
            'is_driver' => 1,
            'is_active' => 1,
        ]);
    }

    private function crearVehiculo(string $empresa, string $placa): string
    {
        return $this->insertar('vehicles', [
            'company_uuid' => $empresa,
            'vehicle_license_plate' => $placa,
            'is_active' => 1,
        ]);
    }

    private function crearProyecto(string $empresa, string $nombre): string
    {
        return $this->insertar('projects', [
            'company_uuid' => $empresa,
            'project_name' => $nombre,
            'start_date' => Carbon::today()->subDays(5)->toDateString(),
            'completion_date' => Carbon::today()->addDays(5)->toDateString(),
            'project_value' => 1000000,
        ]);
    }

    /** @param  array<int, string>  $permisos */
    private function crearUsuario(string $empresa, string $email, array $permisos): User
    {
        $user = User::create([
            'uuid' => (string) Str::uuid(),
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);

        DB::table('company_user')->insert([
            'user_id' => $user->id,
            'company_uuid' => $empresa,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($permisos as $permiso) {
            Permission::findOrCreate($permiso, 'api');
            $user->givePermissionTo($permiso);
        }

        return $user;
    }

    private function crearUsuarioConductor(string $empresa, string $email, string $thirdPartyUuid): User
    {
        $user = User::create([
            'uuid' => (string) Str::uuid(),
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
        ]);

        DB::table('company_user')->insert([
            'user_id' => $user->id,
            'company_uuid' => $empresa,
            'third_party_uuid' => $thirdPartyUuid,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $rol = Role::findOrCreate('CONDUCTOR', 'api');
        $permiso = Permission::findOrCreate('service_delivery_control_sheets.index', 'api');
        $rol->givePermissionTo($permiso);
        $user->assignRole($rol);

        return $user;
    }

    private function asignar(string $proyecto, string $conductor, string $vehiculo, bool $activo = true): void
    {
        $this->insertar('project_driver_vehicles', [
            'project_uuid' => $proyecto,
            'third_party_uuid' => $conductor,
            'vehicle_uuid' => $vehiculo,
            'is_active' => $activo ? 1 : 0,
        ]);
    }

    /**
     * Crea una hoja padre con hijas diarias y sus controles internos.
     *
     * @param  array<int, array{fecha: string, is_active: bool, start_time?: ?string, starting_kilometer?: ?string}>  $dias
     * @return array{padre: string, hijas: array<string, string>}
     */
    private function crearHojaMultidia(string $conductor, string $vehiculo, array $dias): array
    {
        $fechas = array_column($dias, 'fecha');
        sort($fechas);
        $inicio = $fechas[0];
        $fin = $fechas[count($fechas) - 1];

        $padreUuid = $this->insertar('service_delivery_control_sheet', [
            'company_uuid' => $this->empresa,
            'project_uuid' => $this->proyecto,
            'official_name_and_surname' => 'CONDUCTOR Saliente',
            'service_date' => $inicio,
            'start_date' => $inicio,
            'end_date' => $fin,
            'parent_uuid' => null,
            'daily_route' => 'Base - Obra',
            'type_of_control_sheet' => 'DIRECTO_CON_LA_EMPRESA',
            'is_active' => 1,
            'retirada_de_proyecto' => 0,
        ]);

        $this->insertar('service_internal_controls', [
            'company_uuid' => $this->empresa,
            'vehicle_uuid' => $vehiculo,
            'third_party_uuid' => $conductor,
            'service_delivery_control_sheet_uuid' => $padreUuid,
            'is_active' => 1,
        ]);

        $this->insertar('service_delivery_control_sheet_routes', [
            'service_delivery_control_sheet_uuid' => $padreUuid,
            'order_index' => 1,
            'origin' => 'Base',
            'destination' => 'Obra',
            'is_active' => 1,
        ]);

        $hijas = [];
        foreach ($dias as $d) {
            $hijaUuid = $this->insertar('service_delivery_control_sheet', [
                'company_uuid' => $this->empresa,
                'project_uuid' => $this->proyecto,
                'official_name_and_surname' => 'CONDUCTOR Saliente',
                'service_date' => $d['fecha'],
                'start_date' => $inicio,
                'end_date' => $fin,
                'parent_uuid' => $padreUuid,
                'daily_route' => 'Base - Obra',
                'start_time' => $d['start_time'] ?? null,
                'starting_kilometer' => $d['starting_kilometer'] ?? null,
                'type_of_control_sheet' => 'DIRECTO_CON_LA_EMPRESA',
                'is_active' => $d['is_active'] ? 1 : 0,
                'retirada_de_proyecto' => 0,
            ]);

            $this->insertar('service_internal_controls', [
                'company_uuid' => $this->empresa,
                'vehicle_uuid' => $vehiculo,
                'third_party_uuid' => $conductor,
                'service_delivery_control_sheet_uuid' => $hijaUuid,
                'is_active' => 0,
            ]);

            $this->insertar('service_delivery_control_sheet_routes', [
                'service_delivery_control_sheet_uuid' => $hijaUuid,
                'order_index' => 1,
                'origin' => 'Base',
                'destination' => 'Obra',
                'is_active' => 1,
            ]);

            $hijas[$d['fecha']] = $hijaUuid;
        }

        return ['padre' => $padreUuid, 'hijas' => $hijas];
    }

    public function test_permite_cambio_con_planillas_anteriores_sin_llenar_y_las_conserva_en_el_saliente(): void
    {
        $ayer = Carbon::yesterday()->toDateString();
        $hoy = Carbon::today()->toDateString();

        $this->asignar($this->proyecto, $this->saliente, $this->vehiculo, true);
        $hoja = $this->crearHojaMultidia($this->saliente, $this->vehiculo, [
            ['fecha' => $ayer, 'is_active' => true],
            ['fecha' => $hoy, 'is_active' => true],
        ]);

        Sanctum::actingAs($this->admin);
        $res = $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->postJson("/api/v1/projects/{$this->proyecto}/change-driver", [
                'vehicle_uuid' => $this->vehiculo,
                'outgoing_third_party_uuid' => $this->saliente,
                'incoming_third_party_uuid' => $this->entrante,
            ]);

        $res->assertOk()
            ->assertJsonPath('data.sheets_transferred', 1)
            ->assertJsonPath('data.effective_from', $hoy);

        $this->assertDatabaseHas('service_internal_controls', [
            'service_delivery_control_sheet_uuid' => $hoja['hijas'][$ayer],
            'third_party_uuid' => $this->saliente,
        ]);
        $this->assertDatabaseHas('service_internal_controls', [
            'service_delivery_control_sheet_uuid' => $hoja['hijas'][$hoy],
            'third_party_uuid' => $this->entrante,
        ]);
    }

    public function test_bloquea_cambio_si_planilla_de_hoy_esta_en_curso(): void
    {
        $ayer = Carbon::yesterday()->toDateString();
        $hoy = Carbon::today()->toDateString();

        $this->asignar($this->proyecto, $this->saliente, $this->vehiculo, true);
        $this->crearHojaMultidia($this->saliente, $this->vehiculo, [
            ['fecha' => $ayer, 'is_active' => false],
            ['fecha' => $hoy, 'is_active' => true, 'start_time' => '07:30:00', 'starting_kilometer' => '15000'],
        ]);

        Sanctum::actingAs($this->admin);
        $res = $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->postJson("/api/v1/projects/{$this->proyecto}/change-driver", [
                'vehicle_uuid' => $this->vehiculo,
                'outgoing_third_party_uuid' => $this->saliente,
                'incoming_third_party_uuid' => $this->entrante,
            ]);

        $res->assertStatus(422);
    }

    public function test_cambia_conductor_parte_hoja_desde_hoy_y_conserva_historial_del_saliente(): void
    {
        $anteayer = Carbon::today()->subDays(2)->toDateString();
        $ayer = Carbon::yesterday()->toDateString();
        $hoy = Carbon::today()->toDateString();
        $manana = Carbon::tomorrow()->toDateString();

        $this->asignar($this->proyecto, $this->saliente, $this->vehiculo, true);
        $hoja = $this->crearHojaMultidia($this->saliente, $this->vehiculo, [
            ['fecha' => $anteayer, 'is_active' => false],
            ['fecha' => $ayer, 'is_active' => false],
            ['fecha' => $hoy, 'is_active' => true],
            ['fecha' => $manana, 'is_active' => true],
        ]);

        Sanctum::actingAs($this->admin);
        $res = $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->postJson("/api/v1/projects/{$this->proyecto}/change-driver", [
                'vehicle_uuid' => $this->vehiculo,
                'outgoing_third_party_uuid' => $this->saliente,
                'incoming_third_party_uuid' => $this->entrante,
            ]);

        $res->assertOk()
            ->assertJsonPath('data.sheets_transferred', 2)
            ->assertJsonPath('data.effective_from', $hoy);

        // Asignación: saliente retirado (histórico) y entrante activo en el mismo vehículo.
        $this->assertDatabaseHas('project_driver_vehicles', [
            'project_uuid' => $this->proyecto,
            'third_party_uuid' => $this->saliente,
            'vehicle_uuid' => $this->vehiculo,
            'is_active' => 0,
        ]);
        $this->assertDatabaseHas('project_driver_vehicles', [
            'project_uuid' => $this->proyecto,
            'third_party_uuid' => $this->entrante,
            'vehicle_uuid' => $this->vehiculo,
            'is_active' => 1,
        ]);

        // Hoja padre anterior: recortada hasta ayer y cerrada (no retirada).
        $padreAnterior = ServiceDeliveryControlSheet::withoutGlobalScopes()->where('uuid', $hoja['padre'])->first();
        $this->assertNotNull($padreAnterior);
        $this->assertFalse((bool) $padreAnterior->is_active);
        $this->assertFalse((bool) $padreAnterior->retirada_de_proyecto);
        $this->assertSame($ayer, $padreAnterior->end_date?->toDateString());

        // Días anteriores siguen con el conductor saliente y bajo la hoja padre anterior.
        foreach ([$anteayer, $ayer] as $f) {
            $this->assertDatabaseHas('service_internal_controls', [
                'service_delivery_control_sheet_uuid' => $hoja['hijas'][$f],
                'third_party_uuid' => $this->saliente,
            ]);
            $this->assertDatabaseHas('service_delivery_control_sheet', [
                'uuid' => $hoja['hijas'][$f],
                'parent_uuid' => $hoja['padre'],
            ]);
        }

        // Días desde hoy pasan al entrante bajo una nueva hoja padre.
        $nuevoPadreUuid = DB::table('service_delivery_control_sheet')
            ->where('uuid', $hoja['hijas'][$hoy])
            ->value('parent_uuid');
        $this->assertNotNull($nuevoPadreUuid);
        $this->assertNotSame($hoja['padre'], $nuevoPadreUuid);

        foreach ([$hoy, $manana] as $f) {
            $this->assertDatabaseHas('service_internal_controls', [
                'service_delivery_control_sheet_uuid' => $hoja['hijas'][$f],
                'third_party_uuid' => $this->entrante,
            ]);
            $this->assertDatabaseHas('service_delivery_control_sheet', [
                'uuid' => $hoja['hijas'][$f],
                'parent_uuid' => $nuevoPadreUuid,
            ]);
        }

        // El conductor saliente SIGUE viendo su hoja histórica y la tarjeta del proyecto.
        Sanctum::actingAs($this->userSaliente);
        $listSaliente = $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->getJson('/api/v1/control-sheets/service-delivery-control-sheets?per_page=10');
        $listSaliente->assertOk();
        $uuidsSaliente = collect($listSaliente->json('data.data'))->pluck('uuid')->all();
        $this->assertContains($hoja['padre'], $uuidsSaliente);
        $this->assertNotContains($nuevoPadreUuid, $uuidsSaliente);

        $resumenSaliente = $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->getJson('/api/v1/control-sheets/service-delivery-control-sheets/project-summary');
        $resumenSaliente->assertOk();
        $proyectosSaliente = collect($resumenSaliente->json('data'))->pluck('uuid')->all();
        $this->assertContains($this->proyecto, $proyectosSaliente);

        // El conductor entrante ve SOLO su nueva hoja padre (no la histórica del saliente).
        Sanctum::actingAs($this->userEntrante);
        $listEntrante = $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->getJson('/api/v1/control-sheets/service-delivery-control-sheets?per_page=10');
        $listEntrante->assertOk();
        $uuidsEntrante = collect($listEntrante->json('data.data'))->pluck('uuid')->all();
        $this->assertContains($nuevoPadreUuid, $uuidsEntrante);
        $this->assertNotContains($hoja['padre'], $uuidsEntrante);
    }

    public function test_si_hoy_ya_esta_cerrada_solo_transfiere_desde_manana(): void
    {
        $hoy = Carbon::today()->toDateString();
        $manana = Carbon::tomorrow()->toDateString();

        $this->asignar($this->proyecto, $this->saliente, $this->vehiculo, true);
        $hoja = $this->crearHojaMultidia($this->saliente, $this->vehiculo, [
            ['fecha' => $hoy, 'is_active' => false],
            ['fecha' => $manana, 'is_active' => true],
        ]);

        Sanctum::actingAs($this->admin);
        $res = $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->postJson("/api/v1/projects/{$this->proyecto}/change-driver", [
                'vehicle_uuid' => $this->vehiculo,
                'outgoing_third_party_uuid' => $this->saliente,
                'incoming_third_party_uuid' => $this->entrante,
            ]);

        $res->assertOk()
            ->assertJsonPath('data.sheets_transferred', 1)
            ->assertJsonPath('data.effective_from', $manana);

        $this->assertDatabaseHas('service_internal_controls', [
            'service_delivery_control_sheet_uuid' => $hoja['hijas'][$hoy],
            'third_party_uuid' => $this->saliente,
        ]);
        $this->assertDatabaseHas('service_internal_controls', [
            'service_delivery_control_sheet_uuid' => $hoja['hijas'][$manana],
            'third_party_uuid' => $this->entrante,
        ]);
    }

    public function test_intercambia_conductores_entre_dos_vehiculos_del_mismo_proyecto(): void
    {
        $ayer = Carbon::yesterday()->toDateString();
        $hoy = Carbon::today()->toDateString();

        $this->asignar($this->proyecto, $this->saliente, $this->vehiculo, true);
        $this->asignar($this->proyecto, $this->entrante, $this->vehiculoB, true);

        $hojaA = $this->crearHojaMultidia($this->saliente, $this->vehiculo, [
            ['fecha' => $ayer, 'is_active' => false],
            ['fecha' => $hoy, 'is_active' => true],
        ]);
        $hojaB = $this->crearHojaMultidia($this->entrante, $this->vehiculoB, [
            ['fecha' => $ayer, 'is_active' => false],
            ['fecha' => $hoy, 'is_active' => true],
        ]);

        Sanctum::actingAs($this->admin);
        $res = $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->postJson("/api/v1/projects/{$this->proyecto}/change-driver", [
                'vehicle_uuid' => $this->vehiculo,
                'outgoing_third_party_uuid' => $this->saliente,
                'incoming_third_party_uuid' => $this->entrante,
            ]);

        $res->assertOk()
            ->assertJsonPath('data.is_swap', true)
            ->assertJsonPath('data.swapped_vehicle_uuid', $this->vehiculoB)
            ->assertJsonPath('data.swapped_vehicle_plate', 'CHG002')
            ->assertJsonPath('data.sheets_transferred', 2);

        // Asignaciones intercambiadas conservando el historial de ambas.
        $this->assertDatabaseHas('project_driver_vehicles', [
            'project_uuid' => $this->proyecto,
            'third_party_uuid' => $this->saliente,
            'vehicle_uuid' => $this->vehiculo,
            'is_active' => 0,
        ]);
        $this->assertDatabaseHas('project_driver_vehicles', [
            'project_uuid' => $this->proyecto,
            'third_party_uuid' => $this->entrante,
            'vehicle_uuid' => $this->vehiculoB,
            'is_active' => 0,
        ]);
        $this->assertDatabaseHas('project_driver_vehicles', [
            'project_uuid' => $this->proyecto,
            'third_party_uuid' => $this->entrante,
            'vehicle_uuid' => $this->vehiculo,
            'is_active' => 1,
        ]);
        $this->assertDatabaseHas('project_driver_vehicles', [
            'project_uuid' => $this->proyecto,
            'third_party_uuid' => $this->saliente,
            'vehicle_uuid' => $this->vehiculoB,
            'is_active' => 1,
        ]);

        // Planillas de ayer conservan a su conductor original; las de hoy se intercambian.
        $this->assertDatabaseHas('service_internal_controls', [
            'service_delivery_control_sheet_uuid' => $hojaA['hijas'][$ayer],
            'third_party_uuid' => $this->saliente,
        ]);
        $this->assertDatabaseHas('service_internal_controls', [
            'service_delivery_control_sheet_uuid' => $hojaA['hijas'][$hoy],
            'third_party_uuid' => $this->entrante,
        ]);
        $this->assertDatabaseHas('service_internal_controls', [
            'service_delivery_control_sheet_uuid' => $hojaB['hijas'][$ayer],
            'third_party_uuid' => $this->entrante,
        ]);
        $this->assertDatabaseHas('service_internal_controls', [
            'service_delivery_control_sheet_uuid' => $hojaB['hijas'][$hoy],
            'third_party_uuid' => $this->saliente,
        ]);
    }

    public function test_bloquea_intercambio_si_segundo_conductor_tiene_planilla_de_hoy_en_curso(): void
    {
        $ayer = Carbon::yesterday()->toDateString();
        $hoy = Carbon::today()->toDateString();

        $this->asignar($this->proyecto, $this->saliente, $this->vehiculo, true);
        $this->asignar($this->proyecto, $this->entrante, $this->vehiculoB, true);

        $hojaA = $this->crearHojaMultidia($this->saliente, $this->vehiculo, [
            ['fecha' => $ayer, 'is_active' => false],
            ['fecha' => $hoy, 'is_active' => true],
        ]);
        $this->crearHojaMultidia($this->entrante, $this->vehiculoB, [
            ['fecha' => $ayer, 'is_active' => false],
            ['fecha' => $hoy, 'is_active' => true, 'start_time' => '08:00:00', 'starting_kilometer' => '21000'],
        ]);

        Sanctum::actingAs($this->admin);
        $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->postJson("/api/v1/projects/{$this->proyecto}/change-driver", [
                'vehicle_uuid' => $this->vehiculo,
                'outgoing_third_party_uuid' => $this->saliente,
                'incoming_third_party_uuid' => $this->entrante,
            ])
            ->assertStatus(422);

        // La transacción revierte por completo: la planilla de hoy del vehículo A no cambió.
        $this->assertDatabaseHas('service_internal_controls', [
            'service_delivery_control_sheet_uuid' => $hojaA['hijas'][$hoy],
            'third_party_uuid' => $this->saliente,
        ]);
        $this->assertDatabaseHas('project_driver_vehicles', [
            'project_uuid' => $this->proyecto,
            'third_party_uuid' => $this->saliente,
            'vehicle_uuid' => $this->vehiculo,
            'is_active' => 1,
        ]);
    }

    public function test_rechaza_sin_permisos_o_si_entrante_ya_esta_en_el_mismo_vehiculo(): void
    {
        $this->asignar($this->proyecto, $this->saliente, $this->vehiculo, true);
        $this->asignar($this->proyecto, $this->entrante, $this->vehiculo, true);

        Sanctum::actingAs($this->sinPermiso);
        $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->postJson("/api/v1/projects/{$this->proyecto}/change-driver", [
                'vehicle_uuid' => $this->vehiculo,
                'outgoing_third_party_uuid' => $this->saliente,
                'incoming_third_party_uuid' => $this->entrante,
            ])
            ->assertStatus(403);

        Sanctum::actingAs($this->admin);
        $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->postJson("/api/v1/projects/{$this->proyecto}/change-driver", [
                'vehicle_uuid' => $this->vehiculo,
                'outgoing_third_party_uuid' => $this->saliente,
                'incoming_third_party_uuid' => $this->entrante,
            ])
            ->assertStatus(422);
    }

    public function test_revierte_cambio_de_conductor_y_recompone_hoja_padre_original(): void
    {
        $ayer = Carbon::yesterday()->toDateString();
        $hoy = Carbon::today()->toDateString();
        $manana = Carbon::tomorrow()->toDateString();

        $this->asignar($this->proyecto, $this->saliente, $this->vehiculo, true);
        $hoja = $this->crearHojaMultidia($this->saliente, $this->vehiculo, [
            ['fecha' => $ayer, 'is_active' => false],
            ['fecha' => $hoy, 'is_active' => true],
            ['fecha' => $manana, 'is_active' => true],
        ]);

        Sanctum::actingAs($this->admin);
        $cambio = $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->postJson("/api/v1/projects/{$this->proyecto}/change-driver", [
                'vehicle_uuid' => $this->vehiculo,
                'outgoing_third_party_uuid' => $this->saliente,
                'incoming_third_party_uuid' => $this->entrante,
            ])
            ->assertOk();

        $changeUuid = $cambio->json('data.change_uuid');
        $this->assertNotEmpty($changeUuid);

        $nuevoPadreUuid = DB::table('service_delivery_control_sheet')
            ->where('uuid', $hoja['hijas'][$hoy])
            ->value('parent_uuid');
        $this->assertNotSame($hoja['padre'], $nuevoPadreUuid);

        // El detalle del proyecto expone `ultimo_cambio_conductor` en la asignación activa
        // y marca al conductor saliente con `fue_cambio_conductor: true` (etiqueta "Cambio", no "Relevo").
        $detalle = $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->getJson("/api/v1/projects/{$this->proyecto}")
            ->assertOk();
        $asignacionActiva = collect($detalle->json('data.assignments'))
            ->first(fn ($a) => $a['is_active'] && $a['third_party_uuid'] === $this->entrante);
        $this->assertSame($changeUuid, $asignacionActiva['ultimo_cambio_conductor']['uuid'] ?? null);
        $asignacionSalienteDetalle = collect($detalle->json('data.assignments'))
            ->first(fn ($a) => ! $a['is_active'] && $a['third_party_uuid'] === $this->saliente);
        $this->assertTrue($asignacionSalienteDetalle['fue_cambio_conductor'] ?? false);

        // Revertir cambio.
        $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->postJson("/api/v1/projects/{$this->proyecto}/driver-changes/{$changeUuid}/revert")
            ->assertOk()
            ->assertJsonPath('data.sheets_reverted', 2);

        // Asignaciones restauradas.
        $this->assertDatabaseHas('project_driver_vehicles', [
            'project_uuid' => $this->proyecto,
            'third_party_uuid' => $this->saliente,
            'vehicle_uuid' => $this->vehiculo,
            'is_active' => 1,
        ]);
        $this->assertDatabaseHas('project_driver_vehicles', [
            'project_uuid' => $this->proyecto,
            'third_party_uuid' => $this->entrante,
            'vehicle_uuid' => $this->vehiculo,
            'is_active' => 0,
        ]);

        // Hoja padre original restaurada y hoja padre temporal eliminada.
        $padreOriginal = ServiceDeliveryControlSheet::withoutGlobalScopes()->where('uuid', $hoja['padre'])->first();
        $this->assertTrue((bool) $padreOriginal->is_active);
        $this->assertSame($manana, $padreOriginal->end_date?->toDateString());
        $this->assertDatabaseMissing('service_delivery_control_sheet', ['uuid' => $nuevoPadreUuid]);

        foreach ([$hoy, $manana] as $f) {
            $this->assertDatabaseHas('service_delivery_control_sheet', [
                'uuid' => $hoja['hijas'][$f],
                'parent_uuid' => $hoja['padre'],
            ]);
            $this->assertDatabaseHas('service_internal_controls', [
                'service_delivery_control_sheet_uuid' => $hoja['hijas'][$f],
                'third_party_uuid' => $this->saliente,
            ]);
        }
    }

    public function test_revierte_intercambio_entre_dos_vehiculos(): void
    {
        $ayer = Carbon::yesterday()->toDateString();
        $hoy = Carbon::today()->toDateString();

        $this->asignar($this->proyecto, $this->saliente, $this->vehiculo, true);
        $this->asignar($this->proyecto, $this->entrante, $this->vehiculoB, true);

        $hojaA = $this->crearHojaMultidia($this->saliente, $this->vehiculo, [
            ['fecha' => $ayer, 'is_active' => false],
            ['fecha' => $hoy, 'is_active' => true],
        ]);
        $hojaB = $this->crearHojaMultidia($this->entrante, $this->vehiculoB, [
            ['fecha' => $ayer, 'is_active' => false],
            ['fecha' => $hoy, 'is_active' => true],
        ]);

        Sanctum::actingAs($this->admin);
        $cambio = $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->postJson("/api/v1/projects/{$this->proyecto}/change-driver", [
                'vehicle_uuid' => $this->vehiculo,
                'outgoing_third_party_uuid' => $this->saliente,
                'incoming_third_party_uuid' => $this->entrante,
            ])
            ->assertOk();

        $changeUuid = $cambio->json('data.change_uuid');

        $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->postJson("/api/v1/projects/{$this->proyecto}/driver-changes/{$changeUuid}/revert")
            ->assertOk()
            ->assertJsonPath('data.is_swap', true)
            ->assertJsonPath('data.sheets_reverted', 2);

        $this->assertDatabaseHas('service_internal_controls', [
            'service_delivery_control_sheet_uuid' => $hojaA['hijas'][$hoy],
            'third_party_uuid' => $this->saliente,
        ]);
        $this->assertDatabaseHas('service_internal_controls', [
            'service_delivery_control_sheet_uuid' => $hojaB['hijas'][$hoy],
            'third_party_uuid' => $this->entrante,
        ]);
        $this->assertDatabaseHas('project_driver_vehicles', [
            'project_uuid' => $this->proyecto,
            'third_party_uuid' => $this->saliente,
            'vehicle_uuid' => $this->vehiculo,
            'is_active' => 1,
        ]);
        $this->assertDatabaseHas('project_driver_vehicles', [
            'project_uuid' => $this->proyecto,
            'third_party_uuid' => $this->entrante,
            'vehicle_uuid' => $this->vehiculoB,
            'is_active' => 1,
        ]);
    }

    public function test_bloquea_reversion_si_el_nuevo_conductor_ya_inicio_una_planilla(): void
    {
        $ayer = Carbon::yesterday()->toDateString();
        $hoy = Carbon::today()->toDateString();

        $this->asignar($this->proyecto, $this->saliente, $this->vehiculo, true);
        $hoja = $this->crearHojaMultidia($this->saliente, $this->vehiculo, [
            ['fecha' => $ayer, 'is_active' => false],
            ['fecha' => $hoy, 'is_active' => true],
        ]);

        Sanctum::actingAs($this->admin);
        $cambio = $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->postJson("/api/v1/projects/{$this->proyecto}/change-driver", [
                'vehicle_uuid' => $this->vehiculo,
                'outgoing_third_party_uuid' => $this->saliente,
                'incoming_third_party_uuid' => $this->entrante,
            ])
            ->assertOk();

        $changeUuid = $cambio->json('data.change_uuid');

        // El nuevo conductor inicia su planilla de hoy.
        DB::table('service_delivery_control_sheet')
            ->where('uuid', $hoja['hijas'][$hoy])
            ->update(['start_time' => '09:00:00', 'starting_kilometer' => '32000']);

        $this->withHeaders(['X-Company-UUID' => $this->empresa])
            ->postJson("/api/v1/projects/{$this->proyecto}/driver-changes/{$changeUuid}/revert")
            ->assertStatus(422);

        $this->assertDatabaseHas('project_driver_vehicles', [
            'project_uuid' => $this->proyecto,
            'third_party_uuid' => $this->entrante,
            'vehicle_uuid' => $this->vehiculo,
            'is_active' => 1,
        ]);
    }
}
