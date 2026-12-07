<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Inventaires du commercial : quantités comptées en magasin, et leur écart avec le stock de l'application. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('control_visit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('counted_at');
            $table->timestamps();

            $table->index(['company_id', 'counted_at']);
            $table->index(['site_id', 'counted_at']);
        });

        Schema::create('stock_count_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_count_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('product_name');
            $table->string('unit')->nullable();
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->integer('stock_before');
            $table->unsignedInteger('sold')->default(0);
            $table->unsignedInteger('counted');
            $table->integer('gap');
            $table->boolean('applied')->default(true);
            $table->timestamps();

            $table->unique(['stock_count_id', 'site_product_id']);
            $table->index('site_product_id');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('stock_count_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', fn (Blueprint $table) => $table->dropConstrainedForeignId('stock_count_id'));
        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_counts');
    }
};
