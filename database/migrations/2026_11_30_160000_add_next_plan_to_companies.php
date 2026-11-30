<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Forfait inférieur déjà payé, qui prend effet à la fin du forfait en cours. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('next_plan', 20)->nullable();
            $table->unsignedSmallInteger('next_plan_months')->nullable();
            $table->unsignedSmallInteger('next_extra_packs')->default(0);
            $table->unsignedSmallInteger('next_supervisor_packs')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn(['next_plan', 'next_plan_months', 'next_extra_packs', 'next_supervisor_packs']));
    }
};
