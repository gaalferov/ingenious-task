<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Rows published before this migration predate the tracking: they are marked handled at their
     * publishing time, so `outbox:redeliver` does not publish the whole history again.
     */
    public function up(): void
    {
        Schema::table('outbox_messages', static function (Blueprint $table): void {
            $table->timestamp('handled_at')->nullable();
            $table->smallInteger('redeliveries')->default(0);
        });

        DB::table('outbox_messages')
            ->whereNotNull('published_at')
            ->update(['handled_at' => DB::raw('published_at')]);
    }

    public function down(): void
    {
        Schema::table('outbox_messages', static function (Blueprint $table): void {
            $table->dropColumn(['handled_at', 'redeliveries']);
        });
    }
};
