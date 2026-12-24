<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('worldx_kept', function (Blueprint $table): void {
            // Names, sizes and checksums of what was put away. Null for what was put away before this was written down.
            $table->longText('seal')->nullable();
            // What server.properties said before.
            $table->json('props')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('worldx_kept')) {
            Schema::table('worldx_kept', fn (Blueprint $table) => $table->dropColumn(['seal', 'props']));
        }
    }
};
