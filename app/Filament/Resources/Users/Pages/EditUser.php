<?php

namespace App\Filament\Resources\Users\Pages;

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\MultiFactor;
use App\Domain\Identity\Services\PasswordResets;
use App\Domain\Identity\Services\RoleGrants;
use App\Domain\Identity\Services\SessionSecurity;
use App\Domain\Identity\Services\TemporaryPasswords;
use App\Domain\Identity\Services\UserInvitations;
use App\Domain\Platform\Support\DemoOrganisation;
use App\Filament\Resources\Users\Concerns\SavesAccessScope;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\GovernedEdit;
use App\Filament\Support\Pages\PeopleEditRecord;
use App\Filament\Support\SignInActions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use RuntimeException;

class EditUser extends PeopleEditRecord
{
    use GovernedEdit, SavesAccessScope;

    protected static string $resource = UserResource::class;

    private ?string $emailBefore = null;

    /** @var list<int> */
    private array $rolesBefore = [];

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['access_scope'] = $this->currentAccessScope($this->getRecord());

        return $data;
    }

    /** SaaS.10: before validation, because Filament saves the roles relationship while it reads the form state. */
    protected function beforeValidate(): void
    {
        $this->rolesBefore = $this->getRecord()->roles()->pluck('roles.id')->map(fn ($id) => (int) $id)->all();
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->emailBefore = $this->getRecord()->getOriginal('email');

        return $this->extractAccessScope($data);
    }

    protected function afterSave(): void
    {
        $this->persistAccessScope($this->getRecord(), $this->data['audit_reason'] ?? null);
        app(RoleGrants::class)->recordChange($this->getRecord(), $this->rolesBefore, auth()->user(), $this->data['audit_reason'] ?? null);

        // SaaS.2: a new address is unproven. An invited user is re-invited at the new address (the earlier invitation
        // stops working); an active user is asked to verify the new address at their next request.
        $user = $this->getRecord();
        if ($this->emailBefore !== null && $this->emailBefore !== $user->email) {
            if ($user->status === UserStatus::Invited) {
                app(TemporaryPasswords::class)->email($user, auth()->user(), 'E-mail address changed');
            } else {
                $user->sendEmailVerificationNotification();
            }
        }
    }

    protected function getHeaderActions(): array
    {
        $reason = fn () => Textarea::make('reason')->label('Reason')->required()->minLength(5)->maxLength(500);
        $can = fn (string $ability) => fn (User $record) => auth()->user()->can($ability, $record);

        return [
            ActionGroup::make([
                // Owner decision 2026-10-31: a temporary password, e-mailed (the invitation for an invited user) or shown once.
                ...SignInActions::forUser(fn () => $this->getRecord()),
                Action::make('revokeInvitation')
                    ->label('Revoke invitation')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->visible(fn (User $record) => $record->status === UserStatus::Invited && ($record->mustReplacePassword() || app(UserInvitations::class)->latestFor($record)?->isPending()))
                    ->authorize($can('update'))
                    ->schema([$reason()])
                    ->action(fn (User $record, array $data) => $this->attempt(function () use ($record, $data) {
                        app(UserInvitations::class)->revokePendingFor($record, auth()->user(), $data['reason']);
                        app(TemporaryPasswords::class)->withdraw($record, auth()->user(), $data['reason']);
                    }, 'Invitation revoked.')),
                Action::make('sendPasswordReset')
                    ->label('Send password reset link')
                    ->icon('heroicon-o-key')
                    ->visible(fn (User $record) => $record->status === UserStatus::Active && ! DemoOrganisation::isSharedAccount($record))
                    ->authorize($can('update'))
                    ->requiresConfirmation()
                    ->action(fn (User $record) => $this->attempt(fn () => app(PasswordResets::class)->request($record->email), 'If the account can sign in, a reset link is on its way.')),
                Action::make('resetMfa')
                    ->label('Reset multi-factor authentication')
                    ->icon('heroicon-o-device-phone-mobile')
                    ->color('danger')
                    ->visible(fn (User $record) => $record->hasMfaEnabled() && auth()->user()->isNot($record))
                    ->authorize(fn (User $record) => auth()->user()->can('security.manage') && auth()->user()->can('update', $record))
                    ->requiresConfirmation()
                    ->modalDescription('Removes their authenticator and signs them out everywhere.')
                    ->schema([$reason()])
                    ->action(fn (User $record, array $data) => $this->attempt(fn () => app(MultiFactor::class)->reset($record, $data['reason'], auth()->user()), 'Multi-factor authentication reset.')),
                Action::make('turnOffMfa')
                    ->label('Turn off multi-factor authentication')
                    ->icon('heroicon-o-lock-open')
                    ->color('danger')
                    ->visible(fn (User $record) => ! $record->mfaTurnedOff() && auth()->user()->isNot($record) && ! DemoOrganisation::isSharedAccount($record))
                    ->authorize(fn (User $record) => auth()->user()->can('security.manage') && auth()->user()->can('update', $record))
                    ->requiresConfirmation()
                    ->modalDescription('They sign in with their password only, whatever the security policy says.')
                    ->schema([$reason()])
                    ->action(fn (User $record, array $data) => $this->attempt(fn () => app(MultiFactor::class)->turnOff($record, $data['reason'], auth()->user()), 'Multi-factor authentication turned off.')),
                Action::make('turnOnMfa')
                    ->label('Turn on multi-factor authentication')
                    ->icon('heroicon-o-lock-closed')
                    ->visible(fn (User $record) => $record->mfaTurnedOff() && auth()->user()->isNot($record))
                    ->authorize(fn (User $record) => auth()->user()->can('security.manage') && auth()->user()->can('update', $record))
                    ->requiresConfirmation()
                    ->modalDescription('The security policy applies to them again.')
                    ->action(fn (User $record) => $this->attempt(fn () => app(MultiFactor::class)->turnOn($record, auth()->user()), 'Multi-factor authentication turned on.')),
                Action::make('signOutEverywhere')
                    ->label('Sign out everywhere')
                    ->icon('heroicon-o-arrow-right-start-on-rectangle')
                    ->visible(fn (User $record) => $record->status !== UserStatus::Invited && auth()->user()->isNot($record))
                    ->authorize($can('update'))
                    ->requiresConfirmation()
                    ->schema([$reason()])
                    ->action(fn (User $record, array $data) => $this->attempt(fn () => app(SessionSecurity::class)->revokeUser($record, $data['reason'], auth()->user()), 'Signed out on every device.')),
            ])->label('Account')->icon('heroicon-o-shield-check')->button()->dropdownWidth(Width::ExtraSmall),
            DeleteAction::make()->hidden(fn (User $record) => DemoOrganisation::isSharedAccount($record)),
        ];
    }

    public function temporaryPasswordShownAction(): Action
    {
        return SignInActions::shown();
    }

    private function attempt(callable $work, string $success): void
    {
        try {
            $work();
            Notification::make()->success()->title($success)->send();
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }
}
