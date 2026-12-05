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
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('billing_street', 255)->nullable();
            $table->string('billing_zip', 255)->nullable();
            $table->string('billing_city', 255)->nullable();
            $table->string('billing_country', 255)->nullable();
        });
    }
};
