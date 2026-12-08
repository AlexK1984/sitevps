<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('balance_kopecks')->default(0);
        });
        DB::table('payment_settings')->update(['telegram_stars_enabled' => false]);

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('tariff_id')->nullable()->change();
            $table->string('purpose', 32)->default('subscription')->index();
            $table->string('checkout_idempotency_key', 100)->nullable()->unique();
        });
        DB::table('orders')
            ->where('status', 'pending')
            ->whereIn('payment_method', ['yookassa', 'nowpayments'])
            ->update(['purpose' => 'wallet_topup']);

        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 32);
            $table->bigInteger('amount_kopecks');
            $table->unsignedBigInteger('balance_after_kopecks');
            $table->string('reason', 255);
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_transactions');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['purpose']);
            $table->dropUnique(['checkout_idempotency_key']);
            $table->dropColumn(['purpose', 'checkout_idempotency_key']);
            $table->foreignId('tariff_id')->nullable(false)->change();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('balance_kopecks');
        });
    }
};
