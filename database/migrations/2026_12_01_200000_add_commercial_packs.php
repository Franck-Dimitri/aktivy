<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pack commercial (+1 commercial), sur le modèle du pack superviseur. */
return new class extends Migration
{
    private const COLUMNS = [
        'companies' => ['plan_commercial_packs', 'next_commercial_packs'],
        'subscription_payments' => ['commercial_packs'],
        'subscription_orders' => ['commercial_packs'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            Schema::table($table, function (Blueprint $t) use ($columns) {
                foreach ($columns as $column) {
                    $t->unsignedSmallInteger($column)->default(0);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn($columns));
        }
    }
};
