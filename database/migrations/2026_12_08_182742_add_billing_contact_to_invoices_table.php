<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('billing_contact_name', 255)->nullable();
            $table->string('billing_contact_email', 255)->nullable();
            $table->string('billing_contact_phone', 255)->nullable();
        });
    }
};
