<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // CREACION DE ROLES
        $superAdmin = Role::firstOrCreate(['name' => 'SUPERADMIN', 'guard_name' => 'api']);
        $adminEmpresa = Role::firstOrCreate(['name' => 'ADMIN_EMPRESA', 'guard_name' => 'api']);
        $empleado = Role::firstOrCreate(['name' => 'EMPLEADO', 'guard_name' => 'api']);
        $afiliado = Role::firstOrCreate(['name' => 'AFILIADO', 'guard_name' => 'api']);
        $conductor = Role::firstOrCreate(['name' => 'CONDUCTOR', 'guard_name' => 'api']);
        $sucursal = Role::firstOrCreate(['name' => 'SUCURSAL', 'guard_name' => 'api']);

        $adminEmpresaPerms = Permission::query()->whereIn('name', [
            'users.index',

            'companies.update',
            'companies.profile',

            'contacts.index',
            'contacts.create',
            'contacts.update',
            'contacts.delete',

            'branches.index',
            'branches.create',
            'branches.update',
            'branches.delete',
            'branches.profile',

            'economic_activities.index',
            'economic_activities.create',
            'economic_activities.update',
            'economic_activities.delete',
            'economic_activities.profile',

            'bank_details.index',
            'bank_details.create',
            'bank_details.update',
            'bank_details.delete',
            'bank_details.profile',

            'tax_information.index',
            'tax_information.create',
            'tax_information.update',
            'tax_information.delete',

            'enabling_resolutions.index',
            'enabling_resolutions.create',
            'enabling_resolutions.update',
            'enabling_resolutions.delete',

            'conveyor_capacity.index',
            'conveyor_capacity.create',
            'conveyor_capacity.update',
            'conveyor_capacity.delete',

            'experiences.index',
            'experiences.create',
            'experiences.update',
            'experiences.delete',

            'rup_records.index',
            'rup_records.create',
            'rup_records.update',
            'rup_records.delete',
            'rup_records.profile',

            'financial_statements.index',
            'financial_statements.create',
            'financial_statements.update',
            'financial_statements.delete',
            'financial_statements.profile',

            'tax_declarations.index',
            'tax_declarations.create',
            'tax_declarations.update',
            'tax_declarations.delete',
            'tax_declarations.profile',

            'occupational_safety_records.index',
            'occupational_safety_records.create',
            'occupational_safety_records.update',
            'occupational_safety_records.delete',
            'occupational_safety_records.profile',

            'customer.index',
            'customer.create',
            'customer.update',
            'customer.delete',
            'customer.profile',

            'supplier.index',
            'supplier.create',
            'supplier.update',
            'supplier.delete',
            'supplier.profile',

            'employee.index',
            'employee.create',
            'employee.update',
            'employee.delete',
            'employee.profile',

            'employmentContracts.index',
            'employmentContracts.create',
            'employmentContracts.update',
            'employmentContracts.delete',
            'employmentContracts.show',


            'affiliate.index',
            'affiliate.create',
            'affiliate.update',
            'affiliate.delete',
            'affiliate.profile',

            'driver.index',
            'driver.create',
            'driver.update',
            'driver.delete',
            'driver.profile',

            'third_parties.index',
            'third_parties.create',
            'third_parties.update',
            'third_parties.delete',
            'third_parties.profile',

            'cost_centers.index',
            'cost_centers.create',
            'cost_centers.update',
            'cost_centers.delete',

            'affiliate_admin_charges.index',
            'affiliate_admin_charges.create',
            'affiliate_admin_charges.update',
            'affiliate_admin_charges.delete',
            'affiliate_admin_charges.profile',

            'vehicles.index',
            'vehicles.create',
            'vehicles.update',
            'vehicles.delete',
            'vehicles.profile',
            'vehicles.change_branch',
            'vehicles.history_pdf',
            'vehicles.technical_sheet_pdf',

            'reports.vehicles.index',
            'reports.vehicles.export-excel',
            'reports.vehicles.export-pdf',

            'reports.vehicle_activity.index',
            'reports.vehicle_activity.export-excel',
            'reports.vehicle_activity.export-pdf',

            'reports.mileage.index',
            'reports.mileage.export-excel',
            'reports.mileage.export-pdf',

            'vehicle_documents.index',
            'vehicle_documents.create',
            'vehicle_documents.update',
            'vehicle_documents.delete',
            'vehicle_documents.profile',

            'operation_cards.index',
            'operation_cards.create',
            'operation_cards.update',
            'operation_cards.delete',

            'business_collaboration_agreements.index',
            'business_collaboration_agreements.create',
            'business_collaboration_agreements.update',
            'business_collaboration_agreements.delete',

            'rental_contracts.index',
            'rental_contracts.create',
            'rental_contracts.update',
            'rental_contracts.delete',
            'rental_contracts.show',
            'rental_installments.update',

            'maintenance.index',
            'maintenance.create',
            'maintenance.update',
            'maintenance.delete',
            'maintenance.forecast',

            'maintenance_parts.index',
            'maintenance_parts.create',
            'maintenance_parts.update',
            'maintenance_parts.delete',

            'fuel_logs.index',
            'fuel_logs.create',
            'fuel_logs.update',
            'fuel_logs.delete',

            'fuel_requests.index',
            'fuel_requests.create',
            'fuel_requests.approve',
            'fuel_requests.reject',
            'fuel_requests.cancel',

            'vehicle_inspections.index',
            'vehicle_inspections.create',
            'vehicle_inspections.update',
            'vehicle_inspections.delete',

            'inspection_results.index',
            'inspection_results.create',
            'inspection_results.update',
            'inspection_results.delete',

            'driver_licenses.index',
            'driver_licenses.create',
            'driver_licenses.update',
            'driver_licenses.delete',

            'security_contributions.index',
            'security_contributions.create',
            'security_contributions.update',
            'security_contributions.delete',

            'territorial_directors.index',
            'territorial_directors.create',
            'territorial_directors.update',
            'territorial_directors.delete',
            'territorial_directors.toggle-status',

            'procedures.index',
            'procedures.create',
            'procedures.update',
            'procedures.delete',

            'fleet_service_contracts.index',
            'fleet_service_contracts.create',
            'fleet_service_contracts.update',
            'fleet_service_contracts.delete',

            'radicacion_to.index',
            'radicacion_to.create',
            'radicacion_to.update',

            'service_provision_contracts.index',
            'service_provision_contracts.create',
            'service_provision_contracts.update',
            'service_provision_contracts.delete',

            'capacity_inventory.index',
            'capacity_inventory.create',
            'capacity_inventory.update',
            'capacity_inventory.delete',

            'objects_contracts.index',
            'objects_contracts.create',
            'objects_contracts.update',
            'objects_contracts.delete',

            'brands.index',
            'brands.create',
            'brands.update',
            'brands.delete',

            'vehicle_classes.index',
            'vehicle_classes.create',
            'vehicle_classes.update',
            'vehicle_classes.delete',

            'inspection_items.index',
            'inspection_items.create',
            'inspection_items.update',
            'inspection_items.delete',

            'withholdings.index',
            'withholdings.create',
            'withholdings.update',
            'withholdings.delete',

            'contractors.index',
            'contractors.create',
            'contractors.update',
            'contractors.delete',

            'fuec.index',
            'fuec.create',
            'fuec.update',
            'fuec.delete',
            'fuec.profile',
            'fuec.renew',

            'system_configurations.index',
            'system_configurations.create',
            'system_configurations.update',
            'system_configurations.delete',

            'control_sheets.index',
            'control_sheets.create',
            'control_sheets.update',
            'control_sheets.delete',

            'service_delivery_control_sheets.index',
            'service_delivery_control_sheets.view',
            'service_delivery_control_sheets.create',
            'service_delivery_control_sheets.update',
            'service_delivery_control_sheets.delete',
            'service_delivery_control_sheets.history_pdf',
            'service_delivery_control_sheets.technical_sheet_pdf',
            'service_delivery_control_sheets.cold_chain_pdf',
            // SPEC-002 §4: excepción al cierre, para que una planilla incompleta
            // no quede abierta para siempre ni exija inventar evidencia.
            'service_delivery_control_sheets.close_exception',

            'projects.index',
            'projects.create',
            'projects.update',
            'projects.delete',
            'projects.profile',

            'billing_providers.index',
            'billing_providers.create',
            'billing_providers.update',
            'billing_providers.delete',

            'billing_resolutions.index',
            'billing_resolutions.create',
            'billing_resolutions.update',
            'billing_resolutions.delete',

            'commercial_invoices.index',
            'commercial_invoices.create',
            'commercial_invoices.update',
            'commercial_invoices.delete',
            'commercial_invoices.profile',

            'electronic_invoices.index',

            'credit_notes.index',
            'credit_notes.create',
            'credit_notes.update',
            'credit_notes.delete',

            'debit_notes.index',
            'debit_notes.create',
            'debit_notes.update',
            'debit_notes.delete',

            'locations.view',
            'locations.track',
            'locations.history',
            'locations.geofences',
            'locations.alerts',
        ], 'and', false)->get();

        $empleadoPerms = Permission::query()->whereIn('name', [''], 'and', false)->get();
        $afiliadoPerms = Permission::query()->whereIn('name', [
            'driver.index',
            'driver.create',
            'driver.update',
            'driver.profile',

            'vehicles.index',
            'vehicles.profile',
            'vehicles.change_branch',
            'vehicles.history_pdf',
            'vehicles.technical_sheet_pdf',

            'vehicle_documents.index',
            'vehicle_documents.profile',

            'operation_cards.index',

            'business_collaboration_agreements.index',

            'rental_contracts.index',
            'rental_contracts.show',

            'maintenance.index',
            'maintenance.create',
            'maintenance.update',
            'maintenance.forecast',

            'maintenance_parts.index',
            'maintenance_parts.create',
            'maintenance_parts.update',

            'fuel_logs.index',
            'fuel_logs.create',
            'fuel_logs.update',

            'vehicle_inspections.index',
            'vehicle_inspections.create',
            'vehicle_inspections.update',

            'inspection_results.index',
            'inspection_results.create',
            'inspection_results.update',

            'driver_licenses.index',
            'driver_licenses.create',
            'driver_licenses.update',

            'security_contributions.index',
            'security_contributions.create',

            'fuec.index',
            'fuec.create',
            'fuec.profile',

            // Rastreo de SUS conductores (AlcanceAfiliado acota el resultado en el backend).
            'locations.view',
            'locations.history',

        ], 'and', false)->get();
        $conductorPerms = Permission::query()->whereIn('name', [
            'vehicle_inspections.index',
            'vehicle_inspections.create',

            'fuel_logs.index',
            'fuel_logs.create',

            'fuel_requests.index',
            'fuel_requests.create',
            'fuel_requests.cancel',

            'fuec.index',
            'fuec.profile',

            'control_sheets.index',
            'control_sheets.create',

            'service_delivery_control_sheets.index',
            'service_delivery_control_sheets.create',
            'service_delivery_control_sheets.history_pdf',

            'locations.track',
        ], 'and', false)->get();

        $sucursalPerms = Permission::query()->whereIn('name', [

            'customer.index',
            'customer.create',
            'customer.update',
            'customer.delete',
            'customer.profile',

            'supplier.index',
            'supplier.create',
            'supplier.update',
            'supplier.delete',
            'supplier.profile',

            'employee.index',
            'employee.create',
            'employee.update',
            'employee.delete',
            'employee.profile',

            'vehicles.index',
            'vehicles.create',
            'vehicles.update',
            'vehicles.delete',
            'vehicles.profile',
            'vehicles.change_branch',
            'vehicles.history_pdf',
            'vehicles.technical_sheet_pdf',

            'reports.vehicles.index',
            'reports.vehicles.export-excel',
            'reports.vehicles.export-pdf',

            'reports.vehicle_activity.index',
            'reports.vehicle_activity.export-excel',
            'reports.vehicle_activity.export-pdf',

            'reports.mileage.index',
            'reports.mileage.export-excel',
            'reports.mileage.export-pdf',

            'vehicle_documents.index',
            'vehicle_documents.create',
            'vehicle_documents.update',
            'vehicle_documents.delete',
            'vehicle_documents.profile',

            'operation_cards.index',
            'operation_cards.create',
            'operation_cards.update',
            'operation_cards.delete',

            'business_collaboration_agreements.index',
            'business_collaboration_agreements.create',
            'business_collaboration_agreements.update',
            'business_collaboration_agreements.delete',

            'rental_contracts.index',
            'rental_contracts.create',
            'rental_contracts.update',
            'rental_contracts.delete',
            'rental_contracts.show',
            'rental_installments.update',

            'maintenance.index',
            'maintenance.create',
            'maintenance.update',
            'maintenance.delete',
            'maintenance.forecast',

            'maintenance_parts.index',
            'maintenance_parts.create',
            'maintenance_parts.update',

            'fuel_logs.index',
            'fuel_logs.create',
            'fuel_logs.update',

            'vehicle_inspections.index',
            'vehicle_inspections.create',
            'vehicle_inspections.update',

            'inspection_results.index',
            'inspection_results.create',
            'inspection_results.update',

            'driver_licenses.index',
            'driver_licenses.create',
            'driver_licenses.update',

            'security_contributions.index',
            'security_contributions.create',
            'security_contributions.update',

            'contractors.index',
            'contractors.create',
            'contractors.update',

            'fuec.index',
            'fuec.create',
            'fuec.update',
            'fuec.profile',

            'control_sheets.index',
            'control_sheets.create',

            'service_delivery_control_sheets.index',
            'service_delivery_control_sheets.create',
            'service_delivery_control_sheets.history_pdf',

            'locations.track',

            'brands.index',
            'brands.create',
            'brands.update',

            'vehicle_classes.index',
            'vehicle_classes.create',
            'vehicle_classes.update',
        ], 'and', false)->get();


        // 1. Asignar TODOS los permisos al SUPERADMIN
        $superAdmin->syncPermissions(Permission::all());

        // 2. Sincronizar permisos específicos para el resto
        $adminEmpresa->syncPermissions($adminEmpresaPerms);
        $empleado->syncPermissions($empleadoPerms);
        $afiliado->syncPermissions($afiliadoPerms);
        $conductor->syncPermissions($conductorPerms);
        $sucursal->syncPermissions($sucursalPerms);

        $this->command->info('✅ Roles creados y permisos asignados correctamente.');

        $this->command->table(
            ['Rol', 'Cantidad de Permisos'],
            [
                ['SUPERADMIN',     $superAdmin->permissions()->count()],
                ['ADMIN_EMPRESA',  $adminEmpresa->permissions()->count()],
                ['EMPLEADO',       $empleado->permissions()->count()],
                ['AFILIADO',       $afiliado->permissions()->count()],
                ['CONDUCTOR',      $conductor->permissions()->count()],
                ['SUCURSAL',       $sucursal->permissions()->count()],
            ]
        );
    }
}
