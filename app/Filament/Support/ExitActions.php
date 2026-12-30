<?php

namespace App\Filament\Support;

use App\Domain\Assets\Services\Assets;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\WorkforceReason;
use App\Domain\Exit\Models\ExitCase;
use App\Domain\Exit\Models\ExitClearance;
use App\Domain\Exit\Models\ExitWithdrawalRequest;
use App\Domain\Exit\Models\FinalSettlement;
use App\Domain\Exit\Policies\ExitCasePolicy;
use App\Domain\Exit\Services\ExitInterviews;
use App\Domain\Exit\Services\Exits;
use App\Domain\Exit\Services\ExitWithdrawals;
use App\Domain\Exit\Services\FinalSettlements;
use App\Domain\Exit\Services\SettlementStatements;
use App\Domain\Feedback\Services\FeedbackRequests;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Letters\Models\LetterTemplate;
use App\Domain\Letters\Services\Letters;
use App\Domain\Platform\Services\SettingsRepository;
use App\Support\Money\IndianNumber;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/** Initiate, resign, clear, settle, interview, complete, alumni, letters. */
final class ExitActions
{
    public static function initiate(): Action
    {
        return Action::make('initiate')->label('Initiate exit')->icon(Heroicon::OutlinedArrowRightStartOnRectangle)->color('danger')
            ->visible(fn () => auth()->user()->can('exit.manage'))
            ->schema([
                Select::make('employee_id')->label('Employee')->required()->searchable()->options(fn () => Employee::query()->with('person')->employed()->where('lifecycle_state', '!=', 'notice_period')->get()->mapWithKeys(fn ($e) => [$e->id => "{$e->employee_code} · {$e->person?->full_name}"])->all()),
                Select::make('type')->options(config('humiq.exit.types'))->default('resignation')->required()->live(),
                DatePicker::make('resignation_date')->label('Resignation / decision date')->native(false)->default(now())->required(),
                TextInput::make('notice_days')->numeric()->minValue(0)->default(fn () => app(SettingsRepository::class)->get('exit.notice_days', 30))->visible(fn (Get $get) => ! in_array($get('type'), config('humiq.exit.immediate_types'), true)),
                DatePicker::make('last_working_day')->native(false)->placeholder('Resignation date + notice'),
                Select::make('knowledge_transfer_to')->label('Knowledge transfer to')->searchable()->placeholder('—')->options(fn () => Employee::query()->with('person')->employed()->get()->mapWithKeys(fn ($e) => [$e->id => "{$e->employee_code} · {$e->person?->full_name}"])->all()),
                // HROne setup parity CA-3: the separation reason (reasons offered to HR) and why a person may not be rehired.
                Select::make('workforce_reason_id')->label('Separation reason')->placeholder('—')->native(false)
                    ->options(fn () => WorkforceReason::query()->ofKind('separation')->where('for_approver', true)->get()->mapWithKeys(fn (WorkforceReason $r) => [$r->id => $r->name.($r->separation_kind ? ' ('.config("humiq.people.separation_kinds.{$r->separation_kind}").')' : '')])->all())
                    ->visible(fn () => WorkforceReason::query()->ofKind('separation')->where('for_approver', true)->exists()),
                Toggle::make('is_rehire_eligible')->label('Eligible for rehire')->default(true)->live(),
                Select::make('rehire_block_reason_id')->label('Why not eligible for rehire')->native(false)
                    ->options(fn () => WorkforceReason::query()->ofKind('blacklist')->pluck('name', 'id')->all())
                    ->visible(fn (Get $get) => ! $get('is_rehire_eligible') && WorkforceReason::query()->ofKind('blacklist')->exists())->required(fn (Get $get) => ! $get('is_rehire_eligible')),
                Textarea::make('reason')->rows(3)->maxLength(2000),
            ])
            ->action(fn (array $data) => ServiceDeskActions::run(function () use ($data) {
                $case = app(Exits::class)->initiate(Employee::query()->findOrFail($data['employee_id']), $data['type'], $data['reason'] ?? null, $data['resignation_date'], $data['last_working_day'] ?? null, isset($data['notice_days']) ? (int) $data['notice_days'] : null, auth()->user(), ['knowledge_transfer_to' => $data['knowledge_transfer_to'] ?? null, 'is_rehire_eligible' => (bool) ($data['is_rehire_eligible'] ?? true),
                    'workforce_reason_id' => $data['workforce_reason_id'] ?? null, 'rehire_block_reason_id' => $data['rehire_block_reason_id'] ?? null]);

                return $case->number.' initiated; last working day '.$case->last_working_day->toDateString();
            }, fn ($m) => $m));
    }

    public static function resign(): Action
    {
        return Action::make('resign')->label('Resign')->icon(Heroicon::OutlinedArrowRightStartOnRectangle)->color('danger')
            ->visible(fn () => auth()->user()->can('exit.resign') && ($me = ServiceDeskActions::me()) && $me->lifecycle_state->isEmployed() && $me->lifecycle_state->value !== 'notice_period' && ExitCase::query()->where('employee_id', $me->id)->whereIn('status', ExitCase::OPEN)->doesntExist())
            ->requiresConfirmation()->modalDescription(fn () => 'Your notice is '.app(SettingsRepository::class)->get('exit.notice_days', 30).' days from today, and HR and your manager are told.')
            ->schema([
                // HROne parity RQ-2: whose request it is.
                RequestChrome::header(fn () => ServiceDeskActions::me()),
                // HROne setup parity CA-3: the reasons the organisation offers employees, when it keeps a list.
                Select::make('workforce_reason_id')->label('Reason')->native(false)->required()
                    ->options(fn () => WorkforceReason::query()->ofKind('separation')->where('for_employee', true)->pluck('name', 'id')->all())
                    ->visible(fn () => WorkforceReason::query()->ofKind('separation')->where('for_employee', true)->exists()),
                Textarea::make('reason')->label('Reason for leaving')->required()->rows(4)->maxLength(2000),
                DatePicker::make('requested_last_day')->label('Requested last working day')->native(false)->placeholder('End of notice period')->minDate(now()),
                // HROne parity RQ-2: who accepts it (a read-only preview), who is informed, and the HR policies.
                RequestChrome::route('resignation', fn () => ServiceDeskActions::me()),
            ])
            ->action(fn (array $data) => ServiceDeskActions::run(fn () => app(Exits::class)->resign(ServiceDeskActions::me(), $data['reason'], $data['requested_last_day'] ?? null, auth()->user(), separationReasonId: isset($data['workforce_reason_id']) ? (int) $data['workforce_reason_id'] : null), 'Resignation submitted',
                fn ($case) => $case instanceof ExitCase ? RequestChrome::followUps('resignation', $case) : []));
    }

    /** @return array<int, Action> */
    public static function forCase(): array
    {
        $manage = fn () => auth()->user()->can('exit.manage');
        $own = fn (ExitCase $record) => ExitCasePolicy::isOwn(auth()->user(), $record);

        return [
            // HROne parity WO-11: accept / reject leads when the organisation asks resignations to be accepted (hidden otherwise).
            SeparationActions::decide(),
            Action::make('startClearance')->label('Start clearance')->icon(Heroicon::OutlinedClipboardDocumentCheck)->color('primary')
                ->visible(fn (ExitCase $record) => in_array($record->status, ['initiated', 'notice'], true) && $manage())
                ->requiresConfirmation()
                ->action(fn (ExitCase $record) => ServiceDeskActions::run(fn () => app(Exits::class)->startClearance($record, auth()->user()), 'Clearance started; owners notified')),
            Action::make('interview')->label(fn (ExitCase $record) => $own($record) ? 'My exit interview' : 'Record exit interview')->icon(Heroicon::OutlinedChatBubbleLeftRight)->color('gray')
                ->visible(fn (ExitCase $record) => $record->isOpen() || $record->status === 'completed')
                // HROne setup parity P13: when the separation policy asks the employee's exit interview on a feedback template,
                // the employee answers that (Feedback, My tasks) instead of the standard questions; HR may still record one.
                ->visible(fn (ExitCase $record) => ($record->isOpen() || $record->status === 'completed') && ($own($record) ? app(FeedbackRequests::class)->forSubject($record)->where('process', 'exit_interview')->where('status', '!=', 'cancelled')->isEmpty() : auth()->user()->can('exit.interview')))
                ->schema(fn (ExitCase $record) => [
                    Select::make('reason_for_leaving')->options(config('humiq.exit.interview_reasons'))->required()->default($record->interview?->reason_for_leaving),
                    Section::make('How would you rate…')->columns(2)->schema(collect(config('humiq.exit.interview_dimensions'))->map(fn ($label, $key) => Radio::make("ratings.{$key}")->label($label)->options([1 => '1', 2 => '2', 3 => '3', 4 => '4', 5 => '5'])->inline()->default($record->interview?->ratings[$key] ?? null))->values()->all()),
                    Toggle::make('would_recommend')->label('Would recommend the company as a place to work')->default($record->interview?->would_recommend),
                    Toggle::make('would_rejoin')->label('Would consider rejoining')->default($record->interview?->would_rejoin),
                    Textarea::make('liked_most')->label('What did you like most?')->rows(2)->default($record->interview?->liked_most),
                    Textarea::make('suggestions')->rows(3)->default($record->interview?->suggestions),
                ])
                ->action(fn (ExitCase $record, array $data) => ServiceDeskActions::run(fn () => app(ExitInterviews::class)->submit($record, $data, auth()->user(), $own($record)), 'Exit interview saved')),
            Action::make('letter')->label('Generate letter')->icon(Heroicon::OutlinedDocumentText)->color('gray')
                ->visible(fn (ExitCase $record) => auth()->user()->can('letter.issue'))
                ->schema([
                    Select::make('template_id')->label('Template')->required()->options(fn () => LetterTemplate::query()->where('status', 'active')->whereIn('type', ['relieving', 'experience', 'salary_certificate', 'employment_certificate', 'noc'])->pluck('name', 'id')->all()),
                    KeyValue::make('extra')->label('Extra variables')->keyLabel('Variable')->valueLabel('Value')->helperText('e.g. purpose → visa application'),
                ])
                ->action(fn (ExitCase $record, array $data) => ServiceDeskActions::run(fn () => app(Letters::class)->generate(LetterTemplate::query()->findOrFail($data['template_id']), $record->employee, $data['extra'] ?? [], auth()->user(), $record), fn ($l) => "Letter {$l->number} ".($l->status === 'approved' ? 'ready to issue' : 'sent for approval'))),
            // HROne parity WO-11 (D-WO8): withdrawn at once (as before) unless withdrawals need approval — then a request waits.
            Action::make('withdraw')->label('Withdraw resignation')->icon(Heroicon::OutlinedArrowUturnLeft)->color('warning')
                ->visible(fn (ExitCase $record) => $record->type === 'resignation' && in_array($record->status, ['initiated', 'notice', 'clearance'], true) && ($manage() || $own($record))
                    && $record->withdrawalRequests()->where('status', 'pending')->doesntExist())
                ->requiresConfirmation()
                ->modalDescription(fn () => app(ExitWithdrawals::class)->requiresApproval() ? 'The exit goes on until HR approves.' : null)
                ->schema([Textarea::make('reason')->required()->maxLength(500)])
                ->action(fn (ExitCase $record, array $data) => ServiceDeskActions::run(fn () => app(ExitWithdrawals::class)->request($record, auth()->user(), $data['reason']),
                    fn ($result) => $result instanceof ExitWithdrawalRequest ? 'Withdrawal requested; it waits for approval' : 'Resignation withdrawn; employee is active again')),
            Action::make('complete')->label('Complete exit')->icon(Heroicon::OutlinedCheckBadge)->color('success')
                ->visible(fn (ExitCase $record) => $record->isOpen() && $manage())
                ->requiresConfirmation()->modalDescription(fn (ExitCase $record) => 'Marks the employee as exited and disables their login.'
                    // HROne parity WO-11 (D-WO10): roles and team still to hand over are a warning, never a block.
                    .(($warning = SeparationActions::completionWarning($record)) !== null ? ' '.$warning : ''))
                ->schema([Checkbox::make('skip_settlement')->label('Complete without an approved settlement (e.g. death, no dues)')])
                ->action(fn (ExitCase $record, array $data) => ServiceDeskActions::run(fn () => app(Exits::class)->complete($record, auth()->user(), ! ($data['skip_settlement'] ?? false)), 'Exit completed')),
            Action::make('alumni')->label('Create alumni profile')->icon(Heroicon::OutlinedUserGroup)->color('primary')
                ->visible(fn (ExitCase $record) => $record->status === 'completed' && $record->alumni_created_at === null && $manage())
                ->schema([
                    TextInput::make('personal_email')->email()->maxLength(255),
                    TextInput::make('phone')->maxLength(32),
                    Toggle::make('portal_enabled')->label('Enable alumni portal login')->default(true),
                    Toggle::make('consent_to_contact')->label('Consented to be contacted')->default(true),
                ])
                ->action(fn (ExitCase $record, array $data) => ServiceDeskActions::run(fn () => app(Exits::class)->createAlumni($record, auth()->user(), array_filter($data, fn ($v) => $v !== null && $v !== '')), 'Alumni profile created')),
            // HROne parity WO-11: last working day, notice relaxation, approver's reason, rehire eligibility, settlement month.
            ...SeparationActions::forCase(),
        ];
    }

    /** @return array<int, Action> */
    public static function forClearance(): array
    {
        $can = fn (ExitClearance $record) => $record->status === 'pending' && $record->exitCase->status === 'clearance' && (auth()->user()->can('exit.manage') || (auth()->user()->can('exit.clear') && $record->isOwnedBy(auth()->user())));

        return [
            Action::make('clear')->label('Clear')->icon(Heroicon::OutlinedCheck)->color('success')
                ->visible($can)
                ->schema(fn (ExitClearance $record) => [
                    Section::make('Checklist')->schema(collect($record->items ?? [])->map(fn ($item, $i) => Checkbox::make("items.{$i}")->label($item['item'])->default((bool) $item['done']))->values()->all())->visible(! empty($record->items)),
                    TextInput::make('recoverable_amount')->label('Amount to recover in F&F')->numeric()->minValue(0)
                        ->default(fn () => $record->stage === 'asset' ? app(Assets::class)->suggestedRecovery(Employee::query()->withoutGlobalScope(AccessScope::class)->findOrFail($record->exitCase->employee_id)) : 0),
                    Textarea::make('remarks')->maxLength(1000),
                ])
                ->action(fn (ExitClearance $record, array $data) => ServiceDeskActions::run(fn () => app(Exits::class)->clearStage($record, auth()->user(), $data['remarks'] ?? null, (float) ($data['recoverable_amount'] ?? 0), array_map(fn ($v) => (bool) $v, $data['items'] ?? [])), 'Stage cleared')),
            Action::make('block')->label('Block')->icon(Heroicon::OutlinedHandRaised)->color('danger')
                ->visible($can)
                ->schema([Textarea::make('remarks')->required()->maxLength(1000)])
                ->action(fn (ExitClearance $record, array $data) => ServiceDeskActions::run(fn () => app(Exits::class)->blockStage($record, auth()->user(), $data['remarks']), 'Stage blocked; HR notified')),
            Action::make('unblock')->label('Reopen')->icon(Heroicon::OutlinedArrowPath)->color('gray')
                ->visible(fn (ExitClearance $record) => $record->status === 'blocked' && (auth()->user()->can('exit.manage') || $record->isOwnedBy(auth()->user())))
                ->action(function (ExitClearance $record) {
                    $record->update(['status' => 'pending']);
                    Notification::make()->success()->title('Stage reopened')->send();
                }),
            Action::make('na')->label('Not applicable')->icon(Heroicon::OutlinedMinusCircle)->color('gray')
                ->visible(fn (ExitClearance $record) => $record->status === 'pending' && auth()->user()->can('exit.manage'))
                ->schema([Textarea::make('remarks')->required()->maxLength(500)])
                ->action(fn (ExitClearance $record, array $data) => ServiceDeskActions::run(fn () => app(Exits::class)->markNotApplicable($record, auth()->user(), $data['remarks']), 'Marked not applicable')),
            // HROne parity WO-11: expected date, evidence, cancel (D-WO3) and the HR stage's hand-over of roles and team.
            ...SeparationActions::forClearance(),
        ];
    }

    /** @return array<int, Action> */
    public static function forSettlement(): array
    {
        $settle = fn () => auth()->user()->can('exit.settle');

        return [
            Action::make('calculate')->label(fn (FinalSettlement $record) => $record->status === 'draft' ? 'Calculate' : 'Recalculate')->icon(Heroicon::OutlinedCalculator)->color('primary')
                ->visible(fn (FinalSettlement $record) => $record->isEditable() && $settle())
                ->action(fn (FinalSettlement $record) => ServiceDeskActions::run(fn () => app(FinalSettlements::class)->calculate($record->exitCase, auth()->user()), fn ($s) => 'Calculated: net '.IndianNumber::format((float) $s->net_amount, 2))),
            Action::make('addLine')->label('Add line')->icon(Heroicon::OutlinedPlus)->color('gray')
                ->visible(fn (FinalSettlement $record) => $record->isEditable() && $settle())
                ->schema([
                    Select::make('type')->options(['earning' => 'Earning', 'deduction' => 'Deduction'])->required(),
                    TextInput::make('name')->required()->maxLength(255)->placeholder('Incentive, loan recovery, bonus…'),
                    TextInput::make('amount')->numeric()->minValue(0.01)->required(),
                    Textarea::make('note')->maxLength(500),
                ])
                ->action(fn (FinalSettlement $record, array $data) => ServiceDeskActions::run(fn () => app(FinalSettlements::class)->addLine($record, $data['type'], $data['name'], (float) $data['amount'], $data['note'] ?? null), 'Line added')),
            Action::make('approve')->label('Approve')->icon(Heroicon::OutlinedCheckBadge)->color('success')
                ->visible(fn (FinalSettlement $record) => $record->status === 'calculated' && $settle())
                ->requiresConfirmation()->modalDescription('Freezes the lines and posts leave encashment to the ledger.')
                ->schema([Textarea::make('note')->maxLength(500)])
                ->action(fn (FinalSettlement $record, array $data) => ServiceDeskActions::run(fn () => app(FinalSettlements::class)->approve($record, auth()->user(), $data['note'] ?? null), 'Settlement approved')),
            Action::make('paid')->label('Mark paid')->icon(Heroicon::OutlinedBanknotes)->color('success')
                ->visible(fn (FinalSettlement $record) => $record->status === 'approved' && $settle())
                ->schema([TextInput::make('reference')->label('Payment reference')->required()->maxLength(255)])
                ->action(fn (FinalSettlement $record, array $data) => ServiceDeskActions::run(fn () => app(FinalSettlements::class)->markPaid($record, $data['reference'], auth()->user()), 'Settlement paid')),
            // The printable statement: an F&F statement letter through the letter factory (approval, issue to the employee).
            Action::make('statement')->label('F&F statement')->icon(Heroicon::OutlinedDocumentText)->color('gray')
                ->visible(fn (FinalSettlement $record) => in_array($record->status, ['approved', 'paid'], true) && app(SettlementStatements::class)->mayGenerate(auth()->user(), $record)
                    && app(SettlementStatements::class)->waiting($record) === null)
                ->requiresConfirmation()
                ->action(fn (FinalSettlement $record) => ServiceDeskActions::run(fn () => app(SettlementStatements::class)->generate($record, auth()->user()),
                    fn ($letter) => "Letter {$letter->number} ".($letter->status === 'approved' ? 'ready to issue' : 'sent for approval'))),
        ];
    }
}
