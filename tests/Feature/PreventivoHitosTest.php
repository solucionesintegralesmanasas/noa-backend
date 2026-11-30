<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Support\InsertaFilas;
use Tests\TestCase;

/**
 * Regla de hitos de la proyección de mantenimiento preventivo:
 * un servicio cumple el hito cuando cae en él o dentro de la tolerancia
 * de anticipación (1.500 km), y solo cuenta si está Finalizado.
 */
class PreventivoHitosTest extends TestCase
{
    use InsertaFilas, RefreshDatabase;

    private string $empresaUuid;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-25');

        $this->empresaUuid = $this->insertar('companies', [
            'business_name' => 'TRANSPORTES SIN BARRERAS S.A.S',
            'trade_name' => 'TSB S.A.S',
            'is_active' => true,
        ]);

        request()->attributes->set('current_company_uuid', $this->empresaUuid);

        Schema::disableForeignKeyConstraints();
        $this->user = User::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin Mantenimiento',
            'email' => Str::random(8).'@test.local',
            'password' => Hash::make('secreto123'),
            'is_active' => true,
        ]);
        Schema::enableForeignKeyConstraints();

        setPermissionsTeamId(null);
        $this->user->assignRole(Role::findOrCreate('SUPERADMIN', 'api'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // -------------------------------------------------- helpers de semilla

    private function vehiculo(string $placa): string
    {
        return $this->insertar('vehicles', [
            'company_uuid' => $this->empresaUuid,
            'vehicle_license_plate' => $placa,
            'is_active' => true,
        ]);
    }

    private function preventivo(string $vehicle, int $km, string $estado = 'Finalizado', string $fecha = '2026-11-20'): string
    {
        return $this->insertar('maintenance', [
            'company_uuid' => $this->empresaUuid,
            'vehicle_uuid' => $vehicle,
            'maintenance_type' => 'PREVENTIVA',
            'mileage' => $km,
            'service_description' => 'Cambio de aceite y filtros',
            'maintenance_date' => $fecha,
            'status' => $estado,
        ]);
    }

    private function inspeccion(string $vehicle, int $km, string $fecha = '2026-11-20'): string
    {
        return $this->insertar('vehicle_inspections', [
            'company_uuid' => $this->empresaUuid,
            'vehicle_uuid' => $vehicle,
            'inspection_date' => $fecha,
            'mileage' => $km,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function pronostico(string $vehicle): array
    {
        Sanctum::actingAs($this->user, ['*']);

        /** @var TestResponse $response */
        $response = $this->withHeaders(['X-Company-UUID' => $this->empresaUuid])
            ->getJson('/api/v1/fleet-management/vehicles/'.$vehicle.'/maintenance-forecast');

        $response->assertOk()->assertJsonPath('success', true);

        return $response->json('data');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function plan(array $data, string $planId): array
    {
        return collect($data['forecasts'])->firstWhere('plan_id', $planId);
    }

    // --------------------------------------------------------------- pruebas

    public function test_vehiculo_nuevo_con_preventivo_en_5000_apunta_al_hito_de_10000(): void
    {
        $v = $this->vehiculo('NEW001');
        $this->preventivo($v, 5000);

        $plan = $this->plan($this->pronostico($v), '5k-10k');

        $this->assertSame(5000, $plan['current_mileage']);
        $this->assertSame(5000, $plan['last_maintenance_mileage']);
        $this->assertNull($plan['milestone_fulfilled']);
        $this->assertSame(10000, $plan['next_due_mileage']);
        $this->assertSame(5000, $plan['km_remaining']);
        $this->assertSame('OPTIMO', $plan['status']);
        $this->assertSame(50, $plan['progress_percentage']);
    }

    public function test_preventivo_exacto_en_el_hito_avanza_al_siguiente(): void
    {
        $v = $this->vehiculo('HIT001');
        $this->preventivo($v, 40000);

        $plan = $this->plan($this->pronostico($v), '5k-10k');

        $this->assertSame(40000, $plan['milestone_fulfilled']);
        $this->assertSame('2026-11-20', $plan['milestone_fulfilled_date']);
        $this->assertSame(50000, $plan['next_due_mileage']);
        $this->assertSame(10000, $plan['km_remaining']);
    }

    public function test_preventivo_anticipado_dentro_de_la_tolerancia_cierra_el_hito(): void
    {
        $v = $this->vehiculo('HIT002');
        $this->preventivo($v, 39200); // 800 km antes del hito de 40.000

        $plan = $this->plan($this->pronostico($v), '5k-10k');

        $this->assertSame(40000, $plan['milestone_fulfilled']);
        $this->assertSame(50000, $plan['next_due_mileage']);
        $this->assertSame(10800, $plan['km_remaining']);
        $this->assertSame('OPTIMO', $plan['status']);
    }

    public function test_preventivo_170_km_antes_del_hito_no_reaparece_a_los_170_km(): void
    {
        $v = $this->vehiculo('PUR459');
        $this->preventivo($v, 419830);

        $plan = $this->plan($this->pronostico($v), '5k-10k');

        $this->assertSame(420000, $plan['milestone_fulfilled']);
        $this->assertSame(430000, $plan['next_due_mileage']);
        $this->assertSame(10170, $plan['km_remaining']);
        $this->assertSame('OPTIMO', $plan['status']);
    }

    public function test_preventivo_anulado_no_cierra_hitos(): void
    {
        $v = $this->vehiculo('ANU001');
        $this->preventivo($v, 50000, 'Anulado');

        $plan = $this->plan($this->pronostico($v), '5k-10k');

        $this->assertSame(0, $plan['last_maintenance_mileage']);
        $this->assertNull($plan['milestone_fulfilled']);
        $this->assertSame(10000, $plan['next_due_mileage']);
    }

    public function test_correctivo_no_cierra_hitos_pero_sube_el_kilometraje_actual(): void
    {
        $v = $this->vehiculo('COR001');
        $this->preventivo($v, 40000);
        $this->insertar('maintenance', [
            'company_uuid' => $this->empresaUuid,
            'vehicle_uuid' => $v,
            'maintenance_type' => 'CORRECTIVA',
            'mileage' => 45000,
            'service_description' => 'Pastillas de freno',
            'maintenance_date' => '2026-11-22',
            'status' => 'Finalizado',
        ]);

        $plan = $this->plan($this->pronostico($v), '5k-10k');

        $this->assertSame(45000, $plan['current_mileage']);
        $this->assertSame(40000, $plan['milestone_fulfilled']);
        $this->assertSame(50000, $plan['next_due_mileage']);
        $this->assertSame(5000, $plan['km_remaining']);
    }

    public function test_sin_preventivos_parte_de_cero_y_usa_el_kilometraje_actual(): void
    {
        $v = $this->vehiculo('SIN001');
        $this->inspeccion($v, 8000);

        $plan = $this->plan($this->pronostico($v), '5k-10k');

        $this->assertNull($plan['milestone_fulfilled']);
        $this->assertSame(10000, $plan['next_due_mileage']);
        $this->assertSame(2000, $plan['km_remaining']);
        $this->assertSame(80, $plan['progress_percentage']);
    }

    public function test_solo_toma_el_preventivo_del_vehiculo_consultado(): void
    {
        $v = $this->vehiculo('AIS001');
        $otro = $this->vehiculo('AIS002');
        $this->preventivo($v, 40000);
        $this->preventivo($otro, 50000);

        $plan = $this->plan($this->pronostico($v), '5k-10k');

        $this->assertSame(40000, $plan['last_maintenance_mileage']);
        $this->assertSame(50000, $plan['next_due_mileage']);
    }
}
