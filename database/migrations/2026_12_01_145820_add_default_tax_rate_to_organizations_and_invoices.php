<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->decimal('default_tax_rate', 5, 2)->default(0);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->decimal('default_tax_rate', 5, 2)->default(0);
        });

        DB::statement('ALTER TABLE organizations ADD CONSTRAINT organizations_default_tax_rate_range_check CHECK (default_tax_rate >= 0 AND default_tax_rate <= 100)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_default_tax_rate_range_check CHECK (default_tax_rate >= 0 AND default_tax_rate <= 100)');
    }
};
