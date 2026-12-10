<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('pgsql')->hasTable('cobranza_ventas_mayor')) {
            Schema::connection('pgsql')->create('cobranza_ventas_mayor', function (Blueprint $table) {
                $table->id();
                $table->string('id_documento', 120)->unique();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::connection('pgsql')->dropIfExists('cobranza_ventas_mayor');
    }
};
