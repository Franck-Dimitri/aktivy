<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commandes d'abonnement payées en ligne, et événements reçus de Mercy Pay. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('plan', 20);
            $table->string('billing', 10);
            $table->unsignedSmallInteger('extra_packs')->default(0);
            $table->unsignedSmallInteger('supervisor_packs')->default(0);
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3)->default('XAF');
            // Détail du calcul, figé à la commande
            $table->json('details')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->boolean('livemode');
            $table->string('checkout_session', 80)->nullable()->unique();
            $table->text('checkout_url')->nullable();
            $table->string('payment_reference', 80)->nullable()->unique();
            $table->string('failure_code', 60)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('subscription_payment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'created_at']);
        });

        Schema::create('payment_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id', 80)->unique();
            $table->string('type', 60)->index();
            $table->boolean('livemode');
            $table->json('payload');
            $table->string('status', 20)->default('received')->index();
            $table->string('note', 255)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('subscription_orders');
    }
};
