<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('annee_scolaires')) {
            return;
        }

        Schema::create('annee_scolaires', function (Blueprint $table) {
            $table->id();
            $table->string('nom'); // Ex: "2024-2025"
            $table->date('date_debut');
            $table->date('date_fin');
            $table->boolean('active')->default(false); // Une seule année peut être active
            $table->text('description')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('annee_scolaires');
    }
};
