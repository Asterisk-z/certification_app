<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Archiving is the permanent step after deleting a credential: the archived
 * record can no longer be restored and its number is freed for reuse.
 *
 * The number must stay unique among live and merely-deleted credentials (a
 * deleted one can still be restored) but not against archived ones. A partial
 * unique index is not portable across SQLite and MySQL, so uniqueness moves to
 * the pair (certificate_number, archived_key): unarchived rows all carry
 * archived_key = 0, an archived row carries its own id, which never collides.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->unsignedBigInteger('archived_key')->default(0)->after('certificate_number');
            $table->timestamp('archived_at')->nullable()->after('deleted_at');
        });

        Schema::table('certificates', function (Blueprint $table) {
            $table->dropUnique('certificates_certificate_number_unique');
            $table->unique(['certificate_number', 'archived_key']);
        });
    }

    /**
     * Fails if an archived number has since been reused — the global unique
     * index cannot hold both rows.
     */
    public function down(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->dropUnique(['certificate_number', 'archived_key']);
            $table->unique('certificate_number');
        });

        Schema::table('certificates', function (Blueprint $table) {
            $table->dropColumn(['archived_key', 'archived_at']);
        });
    }
};
