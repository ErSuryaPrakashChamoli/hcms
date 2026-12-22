<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * RMS contract 1.4 (owner, 2026-12-22): a recruitment system tells HumIQ that a person it handed over has left
 * (separation.raised), or takes that back (separation.withdrawn). HR approves it here (the exit opens with no notice, the
 * sign-in ends at once and the clearance and full and final follow) or turns it down with a reason sent back.
 *
 * pending → approved (exit_case_id set) / rejected / withdrawn (by the recruitment system while pending). `open_key`
 * ("employee:<id>") is set only while pending, unique per tenant: one waiting request per employee. One row per RMS
 * reference per connection. Never deleted.
 *
 * Connections made before this one were given the event types and webhook events of their day: the new ones are added to
 * recruitment connections that list theirs, and to the webhook endpoints bound to them.
 */
return new class extends Migration
{
    private const INBOUND = ['separation.raised', 'separation.withdrawn'];

    private const WEBHOOKS = ['employee.separation_started', 'employee.separation_rejected', 'employee.separation_withdrawn', 'employee.separation_date_changed', 'employee.separation_completed'];

    public function up(): void
    {
        Schema::create('recruitment_separation_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('integration_system_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inbound_event_id')->nullable()->constrained('inbound_events', 'id', 'recruitment_separation_requests_event_fk')->nullOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recruitment_hand_over_id')->nullable()->constrained('recruitment_hand_overs', 'id', 'recruitment_separation_requests_hand_over_fk')->nullOnDelete();
            $table->string('rms_reference', 64);
            $table->string('application_reference', 191);
            $table->string('status', 16)->default('pending');
            $table->string('open_key', 64)->nullable();
            $table->string('exit_type', 32);
            $table->string('rms_reason', 40)->nullable();
            $table->string('rms_reason_label', 100)->nullable();
            $table->text('remarks')->nullable();
            $table->date('joined_on')->nullable();
            $table->date('last_working_day');
            $table->unsignedInteger('days_served')->nullable();
            $table->string('alert', 10)->nullable();
            $table->string('raised_by_name', 150)->nullable();
            $table->string('raised_by_email', 191)->nullable();
            $table->timestamp('raised_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users', 'id', 'recruitment_separation_requests_decided_by_fk')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 1000)->nullable();
            $table->foreignId('exit_case_id')->nullable()->constrained('exit_cases', 'id', 'recruitment_separation_requests_exit_fk')->nullOnDelete();
            $table->timestamp('withdrawn_at')->nullable();
            $table->string('withdrawal_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['integration_system_id', 'rms_reference'], 'recruitment_separation_requests_reference_unique');
            $table->unique(['tenant_id', 'open_key'], 'recruitment_separation_requests_open_unique');
            $table->index(['tenant_id', 'status'], 'recruitment_separation_requests_status_index');
            $table->index(['tenant_id', 'employee_id'], 'recruitment_separation_requests_employee_index');
        });

        DB::table('integration_systems')->where('kind', 'recruitment')->whereNotNull('allowed_event_types')->orderBy('id')->get(['id', 'allowed_event_types'])
            ->each(function (object $system): void {
                $types = json_decode((string) $system->allowed_event_types, true);
                if (is_array($types) && $types !== []) {
                    DB::table('integration_systems')->where('id', $system->id)->update(['allowed_event_types' => json_encode(array_values(array_unique([...$types, ...self::INBOUND])))]);
                }
            });

        $recruitment = DB::table('integration_systems')->where('kind', 'recruitment')->pluck('id');
        DB::table('webhook_endpoints')->whereIn('integration_system_id', $recruitment)->orderBy('id')->get(['id', 'events'])
            ->each(function (object $endpoint): void {
                $events = json_decode((string) $endpoint->events, true);
                if (is_array($events) && $events !== []) {
                    DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['events' => json_encode(array_values(array_unique([...$events, ...self::WEBHOOKS])))]);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('recruitment_separation_requests');

        DB::table('integration_systems')->where('kind', 'recruitment')->whereNotNull('allowed_event_types')->orderBy('id')->get(['id', 'allowed_event_types'])
            ->each(function (object $system): void {
                $types = json_decode((string) $system->allowed_event_types, true);
                if (is_array($types)) {
                    DB::table('integration_systems')->where('id', $system->id)->update(['allowed_event_types' => json_encode(array_values(array_diff($types, self::INBOUND)))]);
                }
            });
        DB::table('webhook_endpoints')->whereNotNull('integration_system_id')->orderBy('id')->get(['id', 'events'])
            ->each(function (object $endpoint): void {
                $events = json_decode((string) $endpoint->events, true);
                if (is_array($events)) {
                    DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['events' => json_encode(array_values(array_diff($events, self::WEBHOOKS)))]);
                }
            });
    }
};
