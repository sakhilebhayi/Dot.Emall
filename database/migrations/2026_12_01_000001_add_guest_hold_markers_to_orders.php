<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-1 (F-01, F-09): keyed hashes of a guest checkout's client address and browser session, so the unpaid-order caps
 * and a promo's per-buyer limit are not reset by typing a new e-mail. Additive and nullable: nothing is backfilled,
 * signed-in orders leave them empty, and the raw address is never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'buyer_ip_hash')) {
                $table->string('buyer_ip_hash', 32)->nullable()->index();
            }

            if (! Schema::hasColumn('orders', 'buyer_session_hash')) {
                $table->string('buyer_session_hash', 32)->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        foreach (['buyer_ip_hash', 'buyer_session_hash'] as $column) {
            if (Schema::hasColumn('orders', $column)) {
                Schema::table('orders', function (Blueprint $table) use ($column) {
                    $table->dropIndex([$column]);
                    $table->dropColumn($column);
                });
            }
        }
    }
};
