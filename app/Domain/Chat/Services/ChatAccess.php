<?php

namespace App\Domain\Chat\Services;

use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Platform\Services\FeatureFlags;
use App\Support\Tenancy\TenantContext;

/**
 * Who may message and call: everyone of the organisation who works there and can sign in, without a permission. People who
 * have not joined yet, former employees, business partners and Markedge's operators may not. Making a group needs
 * `chat.create_group`; the organisation can switch the whole thing off (feature `communication.chat`).
 */
final class ChatAccess
{
    public const FEATURE = 'communication.chat';

    public const CREATE_GROUP = 'chat.create_group';

    public function __construct(private readonly TenantContext $tenants, private readonly FeatureFlags $features) {}

    public function allowed(?User $user): bool
    {
        if ($user === null || $user->tenant_id === null || $this->tenants->id() !== (int) $user->tenant_id
            || ! $user->isActive() || $user->isPartner() || $user->isPreJoiner() || ! $this->features->enabled(self::FEATURE)) {
            return false;
        }
        // An administrator without an employee record may; someone whose employment has not begun, or is over, may not.
        $employee = AccessScope::withoutScoping(fn () => Employee::query()->where('user_id', $user->getKey())->first(['id', 'lifecycle_state']));

        return $employee === null ? ! in_array('alumni', $user->roleSlugs(), true) : $employee->lifecycle_state->isEmployed();
    }

    public function mayCreateGroup(User $user): bool
    {
        return $user->hasPermission(self::CREATE_GROUP);
    }
}
