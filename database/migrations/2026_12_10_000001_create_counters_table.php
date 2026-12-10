<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Request limits and health counters: one row per counter, bumped with a single atomic statement.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('counters', function (Blueprint $table) {
            $table->string('k', 120)->primary();
            $table->unsignedInteger('n')->default(0);
            $table->unsignedInteger('until')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('counters');
    }
};
