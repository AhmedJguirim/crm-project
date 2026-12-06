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
        Schema::table('custom_fields', function (Blueprint $table) {
            $table->boolean('required')->default(false);
        });

        Schema::table('company_custom_fields', function (Blueprint $table) {
            $table->boolean('required')->default(false);
        });
    }
};
