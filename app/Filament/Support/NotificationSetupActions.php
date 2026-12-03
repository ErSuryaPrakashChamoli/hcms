<?php

namespace App\Filament\Support;

use App\Domain\Notifications\Exceptions\NotificationInUseException;
use App\Domain\Notifications\Models\NotificationRule;
use App\Domain\Notifications\Models\NotificationTemplate;
use App\Domain\Notifications\Services\NotificationSetup;
use App\Domain\Notifications\Support\NotificationUse;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;

/** F18: New, Edit and Delete for notification rules and templates, all through NotificationSetup. */
final class NotificationSetupActions
{
    /** @param  class-string<NotificationRule|NotificationTemplate>  $model */
    public static function create(string $model): CreateAction
    {
        return CreateAction::make()->using(fn (array $data) => app(NotificationSetup::class)->create($model, $data, auth()->user()));
    }

    public static function edit(): EditAction
    {
        return EditAction::make()->using(function (NotificationRule|NotificationTemplate $record, array $data, Action $action) {
            $reason = AuditReasonField::extract($data);
            self::guarded(fn () => app(NotificationSetup::class)->update($record, $data, auth()->user(), $reason), $action, 'Not saved');

            return $record;
        });
    }

    public static function delete(): DeleteAction
    {
        $refusal = fn (NotificationRule|NotificationTemplate $record): ?string => $record instanceof NotificationRule
            ? app(NotificationUse::class)->ruleDeletionRefusal($record)
            : app(NotificationUse::class)->templateDeletionRefusal($record);

        return DeleteAction::make()
            ->modalHeading(fn (NotificationRule|NotificationTemplate $record) => ($refusal($record) === null ? 'Delete ' : 'In use: ').$record->name)
            ->modalDescription(fn (NotificationRule|NotificationTemplate $record) => $refusal($record) ?? 'This cannot be undone. Notices already sent stay in the delivery log.')
            ->modalSubmitAction(fn (Action $action, NotificationRule|NotificationTemplate $record) => $refusal($record) === null ? $action : false)
            ->schema([
                Textarea::make(AuditReasonField::NAME)->label('Reason for deleting')->helperText('Recorded in the audit trail.')->rows(2)->required()->maxLength(1000)
                    ->visible(fn (NotificationRule|NotificationTemplate $record) => $refusal($record) === null),
            ])
            ->using(function (NotificationRule|NotificationTemplate $record, array $data, Action $action): bool {
                self::guarded(fn () => app(NotificationSetup::class)->delete($record, auth()->user(), (string) AuditReasonField::extract($data)), $action, 'Not deleted');

                return true;
            });
    }

    /** A refusal is a notice on the page (the form stays open), never the server-error page. */
    private static function guarded(callable $change, Action $action, string $title): void
    {
        try {
            $change();
        } catch (NotificationInUseException $e) {
            Notification::make()->danger()->title($title)->body($e->getMessage())->persistent()->send();
            $action->halt();
        }
    }
}
