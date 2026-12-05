<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('contact_id')->nullable()->change();
            $table->foreignId('company_id')->nullable()->constrained()->noActionOnDelete();
            $table->index('company_id');
        });

        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_billed_party_check CHECK (num_nonnulls(company_id, contact_id) >= 1)');
    }
};
