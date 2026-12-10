<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->enum('payment_method', ['qris', 'cod'])->default('cod')->after('total_amount');
            $table->enum('payment_status', ['unpaid', 'waiting_verification', 'paid', 'pay_at_pickup'])
                ->default('pay_at_pickup')
                ->after('payment_method');
            $table->string('payment_proof')->nullable()->after('payment_status');
            $table->timestamp('payment_submitted_at')->nullable()->after('payment_proof');
            $table->string('pickup_code')->nullable()->unique()->after('pickup_time');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['pickup_code']);
            $table->dropColumn([
                'payment_method',
                'payment_status',
                'payment_proof',
                'payment_submitted_at',
                'pickup_code',
            ]);
        });
    }
};
