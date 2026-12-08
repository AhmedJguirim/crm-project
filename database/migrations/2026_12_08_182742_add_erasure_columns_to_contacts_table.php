<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->timestamp('erased_at')->nullable();
            $table->foreignId('erased_by_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }
};
