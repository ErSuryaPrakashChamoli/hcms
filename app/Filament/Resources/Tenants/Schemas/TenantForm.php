<?php

namespace App\Filament\Resources\Tenants\Schemas;

use App\Domain\Platform\Enums\TenantStatus;
use App\Filament\Support\AuditReasonField;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class TenantForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Tenant')
                    ->columns(2)
                    ->schema([
                        Select::make('tier')->options(config('humiq.enterprise.tiers'))->default('shared')->required(),
                        Select::make('region')->label('Data region')->options(config('humiq.enterprise.regions'))->placeholder('Default'),
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255)
                            ->live(onBlur: true)
                            // The address follows the name only while the operator has not typed one of their own (empty, or
                            // still the one the previous name gave); a chosen address is never overwritten (2026-12-02).
                            ->afterStateUpdated(function ($state, $old, callable $set, callable $get, string $operation): void {
                                $slug = (string) $get('slug');
                                if ($operation === 'create' && ($slug === '' || $slug === Str::slug((string) $old))) {
                                    $set('slug', Str::slug((string) $state));
                                }
                            }),
                        TextInput::make('slug')
                            ->required()
                            ->alphaDash()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        // SaaS.2: chosen at creation only. Afterwards the status changes through Suspend / Reactivate,
                        // which require a reason, end sessions and are audited.
                        Select::make('status')
                            // SaaS.9: a tenant starts in use; closed and deleted are reached only through offboarding. On
                            // edit the (disabled) field shows whatever status the tenant has.
                            ->options(fn (string $operation) => $operation === 'create'
                                ? [TenantStatus::Trial->value => TenantStatus::Trial->getLabel(), TenantStatus::Active->value => TenantStatus::Active->getLabel()]
                                : TenantStatus::class)
                            ->default(TenantStatus::Active)
                            ->required()
                            ->disabledOn('edit')
                            ->dehydrated(fn (string $operation) => $operation === 'create')
                            ->helperText(fn (string $operation) => $operation === 'edit' ? 'Use Suspend or Reactivate on the tenants list.' : null),
                        // Tenant metadata only: nothing enforces trials, tiers or regions yet (commercial work is deferred).
                        DateTimePicker::make('trial_ends_at')->label('Trial ends (metadata)')->native(false),
                    ]),
                Section::make('Locale defaults')
                    ->columns(4)
                    ->schema([
                        TextInput::make('country_code')->required()->default('IN')->length(2),
                        TextInput::make('timezone')->required()->default('Asia/Kolkata')->maxLength(64),
                        TextInput::make('locale')->required()->default('en')->maxLength(16),
                        TextInput::make('currency')->required()->default('INR')->length(3),
                    ]),
                Section::make('First administrator')
                    ->description('Provisioned as Tenant Super Admin together with the system roles, default features and settings. They receive an invitation e-mail and choose their own password.')
                    ->columns(2)
                    ->visibleOn('create')
                    ->schema([
                        TextInput::make('admin_name')->label('Name')->required()->dehydrated(false),
                        TextInput::make('admin_email')->label('Email')->email()->required()->dehydrated(false)->unique('users', 'email'),
                    ]),
                // SaaS.8: required: provisioning and every edit are operator actions on both audit chains.
                AuditReasonField::make()->required()->minLength(5),
            ]);
    }
}
