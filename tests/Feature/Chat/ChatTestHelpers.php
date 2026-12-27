<?php

use App\Domain\Chat\Services\ChatAccess;
use App\Domain\Employment\Actions\HireEmployeeAction;
use App\Domain\Identity\Models\User;
use App\Domain\Organisation\Models\Company;
use App\Support\Tenancy\TenantContext;

function chatSetUp($test): void
{
    // Whatever this machine's own .env says.
    config(['humiq.chat.media.key' => null, 'humiq.chat.relay' => ['urls' => '', 'secret' => ''], 'broadcasting.connections.reverb.key' => null]);
    $test->tenant = provisionTenant('Chat A');
    $test->other = provisionTenant('Chat B');
    actAsTenant($test->tenant);
    $test->boss = chatPerson('Meera');
    $test->asha = chatPerson('Asha', $test->boss);
    $test->ravi = chatPerson('Ravi', $test->boss);
    $test->lead = chatPerson('Leena', null, [ChatAccess::CREATE_GROUP]);
}

function chatPerson(string $name, $manager = null, array $permissions = [])
{
    $user = tenantUser(app(TenantContext::class)->current(), $permissions, ['name' => $name]);
    $company = Company::query()->orderBy('id')->first() ?? Company::factory()->create();

    return app(HireEmployeeAction::class)->handle(['first_name' => $name, 'last_name' => 'Rao'], ['joining_date' => '2025-01-01', 'work_email' => $user->email, 'user_id' => $user->id],
        ['company_id' => $company->id], $manager?->id);
}

/** Asks as this person; every request starts afresh, as from their own browser. */
function chatAs($employee, string $method, string $path, array $data = [])
{
    app('auth')->forgetGuards();
    $user = $employee instanceof User ? $employee : User::query()->findOrFail($employee->user_id);

    return test()->actingAs($user)->json($method, "/chat/{$path}", $data);
}

function chatSync($employee, array $data = [])
{
    return chatAs($employee, 'POST', 'sync', $data)->assertOk()->json();
}
