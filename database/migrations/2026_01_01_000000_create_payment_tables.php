<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('request_key_hash', 64)->unique();
            $table->char('request_fingerprint', 64);
            $table->string('provider', 32);
            $table->string('provider_reference', 100);
            $table->unsignedInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('scenario', 16);
            $table->string('status', 16);
            $table->unique(['provider', 'provider_reference']);
        });

        Schema::create('payment_transitions', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('payment_id')->constrained()->cascadeOnDelete();
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16);
            $table->string('source', 16);
            $table->timestamp('created_at');
        });

        Schema::create('webhook_events', function (Blueprint $table): void {
            $table->string('provider', 32);
            $table->string('event_id', 100);
            $table->foreignUuid('payment_id')->constrained()->cascadeOnDelete();
            $table->char('payload_hash', 64);
            $table->primary(['provider', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('payment_transitions');
        Schema::dropIfExists('payments');
    }
};
