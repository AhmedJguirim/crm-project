<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('tax_exempt_note', 500)->nullable();
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->string('tax_exempt_note', 500)->nullable();
        });
    }
};
