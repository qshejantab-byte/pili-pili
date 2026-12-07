<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An optional note for a whole send ("serve together", "allergy at this table"), printed on every ticket. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('send_batches', function (Blueprint $table) {
            $table->string('note', 200)->nullable()->after('client_uuid');
        });
    }

    public function down(): void
    {
        Schema::table('send_batches', function (Blueprint $table) {
            $table->dropColumn('note');
        });
    }
};
