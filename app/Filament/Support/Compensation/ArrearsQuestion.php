<?php

namespace App\Filament\Support\Compensation;

use Filament\Forms\Components\Radio;

/** Owner, 2026-12-30: "Pay arrears?" wherever a back-dated salary is put into effect. No answer is chosen beforehand. */
final class ArrearsQuestion
{
    /** @param  callable(mixed): (array{months: string, payout: string}|null)  $reach  record → the closed months it reaches */
    public static function field(callable $reach): Radio
    {
        return Radio::make('arrears')->required()
            ->label(fn ($record) => self::label($reach($record)))
            ->options(fn ($record) => ['yes' => 'Yes, in '.($reach($record)['payout'] ?? 'the next open').' payroll', 'no' => 'No arrears'])
            ->visible(fn ($record) => $reach($record) !== null);
    }

    /** @param  array{months: string, payout: string}|null  $reach */
    public static function label(?array $reach): string
    {
        return $reach === null ? 'Pay arrears?' : $reach['months'].' payroll is closed. Pay the difference as arrears?';
    }

    /** @param  array<string, mixed>  $data */
    public static function answer(array $data): ?bool
    {
        return isset($data['arrears']) ? $data['arrears'] === 'yes' : null;
    }
}
