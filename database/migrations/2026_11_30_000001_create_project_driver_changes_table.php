<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_driver_changes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->uuid('company_uuid')->index();
            $table->uuid('project_uuid')->index();
            $table->uuid('vehicle_uuid');
            $table->uuid('outgoing_third_party_uuid');
            $table->uuid('incoming_third_party_uuid');
            $table->boolean('is_swap')->default(false);
            $table->uuid('swapped_vehicle_uuid')->nullable();
            $table->date('effective_from')->nullable();
            $table->json('snapshot')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamp('reverted_at')->nullable()->index();
            $table->uuid('reverted_by')->nullable();
            $table->timestamps();

            $table->index(['project_uuid', 'reverted_at'], 'idx_pdc_project_reverted');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_driver_changes');
    }
};
