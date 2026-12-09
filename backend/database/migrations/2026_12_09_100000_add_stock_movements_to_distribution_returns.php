<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a return put back into stock, line by line: [{item_code, item_name, inventory_item_id, quantity,
 * target: "load"|"warehouse", load_item_id}]. Lines marked "return only (not for sale)" are not listed.
 * Deleting or rejecting the return takes exactly these quantities back out. Null on returns made
 * before this column existed: their stock is left as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('distribution_returns', function (Blueprint $t) {
            if (!Schema::hasColumn('distribution_returns', 'stock_movements')) {
                $t->json('stock_movements')->nullable()->after('notes');
            }
        });
    }

    public function down(): void
    {
        Schema::table('distribution_returns', function (Blueprint $t) {
            if (Schema::hasColumn('distribution_returns', 'stock_movements')) {
                $t->dropColumn('stock_movements');
            }
        });
    }
};
