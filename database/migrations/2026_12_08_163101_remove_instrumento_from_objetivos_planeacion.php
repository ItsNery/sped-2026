<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('objetivos_planeacion', function (Blueprint $table) {
            $table->dropColumn('instrumento');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('No es posible reconstruir automáticamente el nombre anterior del instrumento.');
    }
};
