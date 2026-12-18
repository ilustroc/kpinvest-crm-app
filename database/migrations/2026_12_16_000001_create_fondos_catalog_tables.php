<?php

use Database\Seeders\CosechasFondosSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fondos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 30)->unique('fondos_codigo_unique');
            $table->string('etiqueta', 50);
            $table->string('nombre_legal', 150);
            $table->string('cna_sufijo', 10)->nullable()->unique('fondos_cna_sufijo_unique');
            $table->boolean('es_default')->default(false);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('cosechas_fondos', function (Blueprint $table) {
            $table->id();
            $table->string('cosecha', 100)->unique('cosechas_fondos_cosecha_unique');
            $table->foreignId('fondo_id')
                ->constrained('fondos')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->boolean('activo')->default(true);
            $table->string('observacion', 255)->nullable();
            $table->timestamps();

            $table->index(['fondo_id', 'activo'], 'cosechas_fondos_fondo_activo_index');
        });

        (new CosechasFondosSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('cosechas_fondos');
        Schema::dropIfExists('fondos');
    }
};
