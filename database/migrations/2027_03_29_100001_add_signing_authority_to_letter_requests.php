<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The signing authority a letter is sent under (docs/architecture/letters.md, "Sent to the employee"): name, designation and
 * a copy of the signature as they were on the day, so a later change of the authority never changes a letter already sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('letter_signing_requests', function (Blueprint $table) {
            $table->foreignId('letter_signatory_id')->nullable()->constrained('letter_signatories', indexName: 'letter_signing_signatory_fk')->nullOnDelete();
            $table->string('signatory_name')->nullable();
            $table->string('signatory_designation')->nullable();
            $table->string('signatory_signature_disk', 32)->nullable();
            $table->string('signatory_signature_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('letter_signing_requests', function (Blueprint $table) {
            $table->dropForeign('letter_signing_signatory_fk');
            $table->dropColumn(['letter_signatory_id', 'signatory_name', 'signatory_designation', 'signatory_signature_disk', 'signatory_signature_path']);
        });
    }
};
