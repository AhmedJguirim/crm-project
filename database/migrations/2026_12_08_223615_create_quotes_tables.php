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
        Schema::create('quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->noActionOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->noActionOnDelete();
            $table->foreignId('deal_id')->nullable()->constrained()->nullOnDelete();
            $table->string('quote_number');
            $table->string('status');
            $table->string('currency', 3);
            $table->decimal('amount', 10, 2)->default(0);
            $table->decimal('tax_total', 10, 2)->default(0);
            $table->decimal('default_tax_rate', 5, 2)->default(0);
            $table->string('tax_exempt_note', 500)->nullable();
            $table->date('issued_at');
            $table->date('valid_until');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('converted_invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->timestamp('converted_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'quote_number']);
            $table->unique('converted_invoice_id');
            $table->index('organization_id');
            $table->index('contact_id');
            $table->index('company_id');
            $table->index('deal_id');
            $table->index('status');
        });

        DB::statement('ALTER TABLE quotes ADD CONSTRAINT quotes_billed_party_check CHECK (num_nonnulls(company_id, contact_id) >= 1)');
        DB::statement('ALTER TABLE quotes ADD CONSTRAINT quotes_amount_not_negative_check CHECK (amount >= 0)');
        DB::statement('ALTER TABLE quotes ADD CONSTRAINT quotes_tax_total_not_negative_check CHECK (tax_total >= 0)');
        DB::statement('ALTER TABLE quotes ADD CONSTRAINT quotes_default_tax_rate_range_check CHECK (default_tax_rate >= 0 AND default_tax_rate <= 100)');
        DB::statement('ALTER TABLE quotes ADD CONSTRAINT quotes_valid_until_check CHECK (valid_until >= issued_at)');
        DB::statement('ALTER TABLE quotes ADD CONSTRAINT quotes_converted_check CHECK (converted_invoice_id IS NULL OR converted_at IS NOT NULL)');

        Schema::create('quote_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('quote_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('description', 255);
            $table->decimal('quantity', 10, 2);
            $table->decimal('unit_price', 10, 2);
            $table->decimal('line_total', 10, 2);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('line_tax', 10, 2)->default(0);
            $table->timestamps();

            $table->unique(['quote_id', 'position']);
            $table->index('organization_id');
        });

        DB::statement('ALTER TABLE quote_lines ADD CONSTRAINT quote_lines_quantity_positive_check CHECK (quantity > 0)');
        DB::statement('ALTER TABLE quote_lines ADD CONSTRAINT quote_lines_unit_price_not_negative_check CHECK (unit_price >= 0)');
        DB::statement('ALTER TABLE quote_lines ADD CONSTRAINT quote_lines_position_positive_check CHECK (position >= 1)');
        DB::statement('ALTER TABLE quote_lines ADD CONSTRAINT quote_lines_line_total_check CHECK (line_total = round(quantity * unit_price, 2))');
        DB::statement('ALTER TABLE quote_lines ADD CONSTRAINT quote_lines_tax_rate_range_check CHECK (tax_rate >= 0 AND tax_rate <= 100)');
        DB::statement('ALTER TABLE quote_lines ADD CONSTRAINT quote_lines_line_tax_check CHECK (line_tax = round(line_total * tax_rate / 100, 2))');

        Schema::create('quote_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedBigInteger('last_sequence');
            $table->timestamps();

            $table->unique(['organization_id', 'year']);
        });
    }
};
