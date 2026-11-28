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
        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('description', 255);
            $table->decimal('quantity', 10, 2);
            $table->decimal('unit_price', 10, 2);
            $table->decimal('line_total', 10, 2);
            $table->timestamps();

            $table->unique(['invoice_id', 'position']);
            $table->index('organization_id');
        });

        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_quantity_positive_check CHECK (quantity > 0)');
        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_unit_price_not_negative_check CHECK (unit_price >= 0)');
        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_position_positive_check CHECK (position >= 1)');
        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_line_total_check CHECK (line_total = round(quantity * unit_price, 2))');
    }
};
