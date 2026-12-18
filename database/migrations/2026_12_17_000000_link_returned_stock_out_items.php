<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_out_line_items', function (Blueprint $table): void {
            $table->foreignId('returned_customer_return_line_id')->nullable()->unique()
                ->constrained('customer_return_lines')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('stock_out_line_items')->whereNotNull('returned_customer_return_line_id')->exists()) {
            throw new RuntimeException('Cannot drop customer return links while any are in use.');
        }
        Schema::table('stock_out_line_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('returned_customer_return_line_id');
        });
    }
};
