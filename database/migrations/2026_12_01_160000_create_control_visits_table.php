<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visites de contrôle du commercial et fiches des hôtesses. À part de « visits » (journées des hôtesses) :
 * une visite de contrôle ne doit jamais compter comme une présence.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('control_visits', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('checked_in_at');
            $table->timestamp('checked_out_at')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('distance_m')->nullable();
            $table->unsignedInteger('accuracy_m')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->string('status', 20)->default('in_progress');
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['company_id', 'checked_in_at']);
            $table->index(['site_id', 'checked_in_at']);
        });

        Schema::create('hostess_controls', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('control_visit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('hostess_id')->constrained('users')->cascadeOnDelete();
            $table->string('presence', 10);
            $table->boolean('outfit_ok')->nullable();
            $table->boolean('shelf_ok')->nullable();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->string('comment', 500)->nullable();
            $table->string('photo_path')->nullable();
            $table->timestamps();

            $table->unique(['control_visit_id', 'hostess_id']);
            $table->index(['hostess_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hostess_controls');
        Schema::dropIfExists('control_visits');
    }
};
