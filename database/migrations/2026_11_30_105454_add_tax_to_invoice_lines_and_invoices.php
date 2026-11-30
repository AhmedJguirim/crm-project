<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('line_tax', 10, 2)->default(0);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->decimal('tax_total', 10, 2)->default(0);
        });

        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_tax_rate_range_check CHECK (tax_rate >= 0 AND tax_rate <= 100)');
        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_line_tax_check CHECK (line_tax = round(line_total * tax_rate / 100, 2))');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_tax_total_not_negative_check CHECK (tax_total >= 0)');
    }
};
