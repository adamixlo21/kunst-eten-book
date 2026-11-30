<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('withdrawals', function (Blueprint $table) {
            $table->foreignId('duplicate_of_id')
                ->nullable()
                ->constrained('withdrawals')
                ->restrictOnDelete();

            $table->text('resolution_reason')
                ->nullable();

            $table->timestamp('resolved_at')
                ->nullable();

            $table->foreignId('resolved_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('withdrawals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('duplicate_of_id');
            $table->dropConstrainedForeignId('resolved_by');

            $table->dropColumn([
                'resolution_reason',
                'resolved_at',
            ]);
        });
    }
};
