<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan d'action hebdomadaire du commercial : les magasins prévus jour par jour et ses objectifs,
 * envoyé à ses responsables (de préférence le samedi, pour la semaine suivante).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('action_plans', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Lundi de la semaine planifiée
            $table->date('week_start');
            // { "mon": { "site_ids": [1, 2], "note": "…" }, … }
            $table->json('days');
            $table->text('objectives')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'week_start']);
            $table->index(['company_id', 'week_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('action_plans');
    }
};
