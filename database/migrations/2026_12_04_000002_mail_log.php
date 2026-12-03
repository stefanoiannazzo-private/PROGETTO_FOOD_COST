<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NUOVO (D44) — registro delle email inviate (per capire se un'email è partita e, se no, perché)
 * e stato dell'email sugli inviti. Il registro si svuota dopo 90 giorni.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_log', function (Blueprint $t) {
            $t->char('id', 36)->primary();
            $t->string('to_email', 190);
            $t->string('subject', 255);
            $t->string('status', 10);           // sent | failed | outbox
            $t->string('error', 500)->nullable();
            $t->dateTime('created_at', 3)->useCurrent();
            $t->index('created_at');
            $t->index('to_email');
        });
        Schema::table('invitations', function (Blueprint $t) {
            $t->string('mail_status', 10)->nullable();
            $t->dateTime('mail_at', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invitations', fn (Blueprint $t) => $t->dropColumn(['mail_status', 'mail_at']));
        Schema::dropIfExists('mail_log');
    }
};
