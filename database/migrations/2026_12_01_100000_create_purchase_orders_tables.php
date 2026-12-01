<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            // L'hôtesse qui a rempli le bon ; vide pour un bon automatique
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Donné à l'envoi, propre à chaque entreprise (BC-2026-0001)
            $table->string('number', 30)->nullable();
            // pending : demandé à l'hôtesse ; sent : envoyé au gérant ; delivered ; cancelled
            $table->string('status', 20)->default('pending');
            $table->boolean('is_automatic')->default(false);
            // Bon rempli à la main (remis au magasin) : les quantités sont sur la photo
            $table->boolean('is_paper')->default(false);
            // Sans réponse de l'hôtesse à cette heure, le bon part tout seul
            $table->timestamp('auto_send_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->date('due_on')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'status']);
            $table->index(['site_id', 'status']);
        });

        Schema::create('purchase_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_product_id')->nullable()->constrained()->nullOnDelete();
            // Copie : le bon reste lisible si le produit change de nom ou de prix
            $table->string('product_name');
            $table->string('unit', 50)->nullable();
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->unsignedInteger('stock');
            $table->unsignedInteger('suggested');
            $table->unsignedInteger('quantity')->default(0);
            $table->unsignedInteger('delivered')->nullable();
            $table->timestamps();

            $table->unique(['purchase_order_id', 'site_product_id']);
        });

        Schema::create('purchase_order_photos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('path');
            $table->unsignedInteger('size')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_photos');
        Schema::dropIfExists('purchase_order_lines');
        Schema::dropIfExists('purchase_orders');
    }
};
