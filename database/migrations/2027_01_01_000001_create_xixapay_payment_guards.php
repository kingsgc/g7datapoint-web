<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('xixapay_receipts', function (Blueprint $table) {
            $table->string('reference', 190)->primary();
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });
        Schema::create('xixapay_dynamic_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('account_number', 32)->index();
            $table->decimal('amount', 16, 2);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('xixapay_payout_requests', function (Blueprint $table) {
            $table->string('reference', 190)->primary();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('withdraw_reference', 190)->nullable();
            $table->timestamps();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('xixapay_payout_requests');
        Schema::dropIfExists('xixapay_dynamic_accounts');
        Schema::dropIfExists('xixapay_receipts');
    }
};
