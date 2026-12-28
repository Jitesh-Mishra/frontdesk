<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An append-only log of what happened. GHL remains the source of truth
        // for contacts, calls and appointments.
        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->string('source');                 // "ghl" or "slack"
            $table->string('type');                   // e.g. "call_ended", "command_call"
            $table->string('external_id');            // the sender's ID, used to spot duplicates
            $table->string('direction')->nullable();  // "inbound" or "outbound"
            $table->string('contact_id')->nullable();
            $table->string('contact_name')->nullable();
            $table->text('summary')->nullable();
            $table->json('payload')->nullable();      // only the extra fields we need
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();                     // created_at and updated_at

            // Enforces idempotency at the database level.
            $table->unique(['source', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('events');
    }
};
