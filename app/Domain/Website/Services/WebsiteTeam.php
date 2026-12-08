<?php

namespace App\Domain\Website\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\PasswordPolicy;
use App\Domain\Identity\Services\SessionSecurity;
use App\Domain\Website\Notifications\WebsiteTeamInvitation;
use App\Domain\Website\Support\WebsiteAccess;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The website team (Platform → Public website → Team): the SEO, digital marketing and content people who edit the
 * public website. Only platform operators add, change, suspend or remove members. A member is a platform-level account
 * with no tenant that is not an operator: it signs in at /studio only, after choosing a password from the invitation
 * and setting up an authenticator app. Removing a member keeps the account (for the audit trail) but signs it out for
 * good. Every change is audited on the platform chain.
 */
final class WebsiteTeam
{
    public const BROKER = 'website_team';

    public const INVALID = 'This link is not valid any more. Ask for a new invitation, or use “Forgot password” on the studio sign-in page.';

    public function __construct(private readonly AuditRecorder $audit, private readonly PasswordPolicy $policy, private readonly SessionSecurity $sessions) {}

    /** @return Collection<int, User> members, newest first (removed ones are not listed) */
    public function members(): Collection
    {
        return User::query()->whereNull('tenant_id')->where('is_platform_admin', false)->whereNotNull('website_role')
            ->orderByDesc('id')->get();
    }

    /**
     * Add a member and e-mail the invitation (or, with $sendEmail false, leave it to invitationLink()).
     *
     * @param  list<string>  $capabilities
     *
     * @throws InvalidArgumentException with a message for the operator
     */
    public function invite(string $name, string $email, array $capabilities, User $actor, bool $sendEmail = true): User
    {
        $this->assertOperator($actor);
        $email = mb_strtolower(trim($email));
        $name = trim($name);
        $capabilities = WebsiteAccess::clean($capabilities);
        if ($name === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter the person’s name and e-mail address.');
        }
        if ($capabilities === []) {
            throw new InvalidArgumentException('Give the member at least one permission.');
        }
        if (User::query()->where('email', $email)->exists()) {
            throw new InvalidArgumentException('That e-mail address already has a HumIQ account. Use another address for the website team.');
        }

        $user = DB::transaction(function () use ($name, $email, $capabilities) {
            $user = new User;
            $user->forceFill([
                'tenant_id' => null, 'is_platform_admin' => false, 'name' => mb_substr($name, 0, 120), 'email' => $email,
                'password' => Str::random(48), 'status' => UserStatus::Invited,
                'website_role' => WebsiteAccess::roleFor($capabilities), 'website_permissions' => $capabilities,
            ])->save();

            return $user;
        });
        $this->record(AuditAction::Create, $actor, $user, ['role' => $user->website_role, 'permissions' => $capabilities]);
        if ($sendEmail) {
            $this->sendInvitation($user, $actor);
        }

        return $user;
    }

    /** @param list<string> $capabilities */
    public function update(User $member, string $name, array $capabilities, User $actor): void
    {
        $this->assertOperator($actor);
        $this->assertMember($member);
        $capabilities = WebsiteAccess::clean($capabilities);
        if ($capabilities === []) {
            throw new InvalidArgumentException('Give the member at least one permission (or remove them from the team).');
        }
        $before = ['role' => $member->website_role, 'permissions' => $member->website_permissions];
        $member->forceFill(['name' => mb_substr(trim($name), 0, 120) ?: $member->name, 'website_role' => WebsiteAccess::roleFor($capabilities), 'website_permissions' => $capabilities])->save();
        $this->record(AuditAction::PermissionChanged, $actor, $member, ['before' => $before, 'role' => $member->website_role, 'permissions' => $capabilities]);
    }

    /** E-mail a new invitation link (any earlier link stops working). */
    public function sendInvitation(User $member, User $actor): void
    {
        $this->assertOperator($actor);
        $this->assertInvited($member);
        $url = $this->newInvitationUrl($member);
        $member->notify(new WebsiteTeamInvitation($url, app(Website::class)->published()->name(), WebsiteAccess::roleLabel($member->website_role), self::invitationHours()));
        $this->record(AuditAction::Submitted, $actor, $member, ['invitation' => 'sent']);
    }

    /**
     * A new invitation link for the operator to hand over themselves (chat, WhatsApp), for when e-mail is not an option.
     * It is the same link the e-mail carries: any earlier link stops working. The link itself is never stored or audited.
     */
    public function invitationLink(User $member, User $actor): string
    {
        $this->assertOperator($actor);
        $this->assertInvited($member);
        $url = $this->newInvitationUrl($member);
        $this->record(AuditAction::Submitted, $actor, $member, ['invitation' => 'link']);

        return $url;
    }

    /** How long an invitation link works. */
    public static function invitationHours(): int
    {
        return (int) round(((int) config('auth.passwords.'.self::BROKER.'.expire', 4320)) / 60);
    }

    /**
     * The studio's "Forgot password": a link only for a member who may sign in (or is still invited). The caller answers
     * the same either way and in the same time, so the page never tells whether an address is on the team.
     */
    public function requestReset(string $email): void
    {
        $user = User::query()->where('email', mb_strtolower(trim($email)))->first();
        if ($user === null || ! WebsiteAccess::isMember($user) || ! in_array($user->status, [UserStatus::Active, UserStatus::Invited], true)) {
            return;
        }
        $token = Password::broker(self::BROKER)->createToken($user);
        $url = Filament::getPanel('studio')->getResetPasswordUrl($token, $user);
        $hours = (int) round(((int) config('auth.passwords.'.self::BROKER.'.expire', 4320)) / 60);
        $user->notify(new WebsiteTeamInvitation($url, app(Website::class)->published()->name(), WebsiteAccess::roleLabel($user->website_role), $hours, reset: $user->status === UserStatus::Active));
    }

    /**
     * Choose a password from an invitation or reset link. The platform password rules apply; every other session of the
     * member ends; an invited member becomes active (activated()).
     *
     * @throws ValidationException when the password breaks the rules
     */
    public function reset(string $email, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): bool
    {
        return DB::transaction(function () use ($email, $token, $password): bool {
            $user = User::query()->where('email', mb_strtolower(trim($email)))->lockForUpdate()->first();
            $broker = Password::broker(self::BROKER);
            if ($user === null || ! WebsiteAccess::isMember($user) || ! in_array($user->status, [UserStatus::Active, UserStatus::Invited], true) || ! $broker->tokenExists($user, $token)) {
                return false;
            }
            $this->policy->assertAcceptable($user, $password);
            $status = $broker->reset(['email' => $user->email, 'token' => $token, 'password' => $password], function (User $user, #[\SensitiveParameter] string $password): void {
                $user->forceFill(['password' => $password, 'password_changed_at' => now()])->save();
                $this->sessions->revokeUser($user, 'Password chosen from a website studio link', $user, 'password_reset');
                event(new PasswordReset($user));
            });

            return $status === Password::PASSWORD_RESET;
        });
    }

    /** Suspend (signed out, cannot sign in) or let back in. */
    public function setSuspended(User $member, bool $suspended, User $actor): void
    {
        $this->assertOperator($actor);
        $this->assertMember($member);
        $status = $suspended ? UserStatus::Suspended : ($member->getAttributes()['password_changed_at'] ?? null ? UserStatus::Active : UserStatus::Invited);
        $member->forceFill(['status' => $status])->save();
        $this->record(AuditAction::StatusChange, $actor, $member, ['status' => $status->value]);
    }

    /** Take the person off the team for good: the account stays for the audit trail but can never sign in again. */
    public function remove(User $member, User $actor): void
    {
        $this->assertOperator($actor);
        $this->assertMember($member);
        $member->forceFill(['status' => UserStatus::Suspended, 'website_role' => null, 'website_permissions' => null, 'password' => Str::random(64), 'remember_token' => null])->save();
        $this->record(AuditAction::Delete, $actor, $member, ['removed' => true]);
    }

    /** After a member chooses a password from the invitation: the account becomes active and the address is verified. */
    public function activated(User $member): void
    {
        if (! WebsiteAccess::isMember($member) || $member->status !== UserStatus::Invited) {
            return;
        }
        $member->forceFill(['status' => UserStatus::Active, 'email_verified_at' => $member->email_verified_at ?? now(), 'password_changed_at' => now()])->save();
        $this->audit->record(AuditAction::StatusChange, 'website', null, [], null, entityLabel: 'Website team member '.$member->name, actor: $member,
            metadata: ['member_id' => $member->id, 'status' => 'active', 'via' => 'invitation'], platform: true);
    }

    private function assertOperator(User $actor): void
    {
        if (! $actor->isPlatformAdmin()) {
            throw new InvalidArgumentException('Only platform operators manage the website team.');
        }
    }

    private function assertMember(User $member): void
    {
        if (! WebsiteAccess::isMember($member)) {
            throw new InvalidArgumentException('That person is not on the website team.');
        }
    }

    private function assertInvited(User $member): void
    {
        $this->assertMember($member);
        if ($member->status !== UserStatus::Invited) {
            throw new InvalidArgumentException('This member has already chosen a password. They can use “Forgot password” on the studio sign-in page.');
        }
    }

    /** A new password-choosing link on the studio (the broker keeps one token per person, so earlier links stop working). */
    private function newInvitationUrl(User $member): string
    {
        return Filament::getPanel('studio')->getResetPasswordUrl(Password::broker(self::BROKER)->createToken($member), $member);
    }

    private function record(AuditAction $action, User $actor, User $member, array $metadata): void
    {
        $this->audit->record($action, 'website', null, [], null, entityLabel: 'Website team member '.$member->name, actor: $actor,
            metadata: ['member_id' => $member->id, 'email' => $member->email] + $metadata, platform: true);
    }
}
