<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('library_fonts', function (Blueprint $table) {
            $table->id();
            // Nom utilisé dans le HTML (font-family) et proposé pour le texte
            $table->string('name', 64)->unique();
            // Empreinte SHA-256 et extension : nom du fichier servi au Pi
            $table->string('file', 80)->unique();
            $table->unsignedInteger('size');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_fonts');
    }
};
