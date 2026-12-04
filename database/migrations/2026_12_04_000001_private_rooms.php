<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Selfies are now encrypted on the phone with the room's key (the server only ever holds
        // ciphertext). Old plain pictures are removed, and every picture knows which phone sent it.
        DB::table('avatars')->delete();
        Schema::table('avatars', function (Blueprint $table) {
            $table->string('owner', 16)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('avatars', function (Blueprint $table) {
            $table->dropColumn('owner');
        });
    }
};
