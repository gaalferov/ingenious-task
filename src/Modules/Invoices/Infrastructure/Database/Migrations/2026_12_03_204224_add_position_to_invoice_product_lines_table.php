<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Keeps the product lines in the order they were entered. The unique index also serves
     * lookups by invoice_id, which PostgreSQL does not index for a foreign key by itself.
     * No default: the table holds no rows before this module writes to it.
     */
    public function up(): void
    {
        Schema::table('invoice_product_lines', static function (Blueprint $table): void {
            $table->integer('position');
            $table->unique(['invoice_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::table('invoice_product_lines', static function (Blueprint $table): void {
            $table->dropUnique(['invoice_id', 'position']);
            $table->dropColumn('position');
        });
    }
};
