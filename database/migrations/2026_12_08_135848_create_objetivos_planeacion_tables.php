<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('objetivos_planeacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('cat_planes_estatales_desarrollo');
            $table->string('instrumento');
            $table->string('clave', 100);
            $table->string('identidad', 64)->unique();
            $table->text('objetivo');
            $table->string('clave_tematica', 100)->nullable();
            $table->text('tematica')->nullable();
            $table->text('documento_fuente')->nullable();
            $table->timestamps();
        });

        Schema::create('indicador_objetivo_planeacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('indicador_id')->constrained('indicadors')->cascadeOnDelete();
            $table->foreignId('objetivo_id')->constrained('objetivos_planeacion')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['indicador_id', 'objetivo_id']);
        });

        Schema::create('indicador_estado_objetivos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('indicador_id')->unique()->constrained('indicadors')->cascadeOnDelete();
            $table->string('estado', 30);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('indicador_estado_objetivos');
        Schema::dropIfExists('indicador_objetivo_planeacion');
        Schema::dropIfExists('objetivos_planeacion');
    }
};
