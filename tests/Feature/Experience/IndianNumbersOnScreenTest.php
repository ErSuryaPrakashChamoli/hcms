<?php

use App\Filament\Pages\PaidDays;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Support\Number;

it('shows Filament number columns, entries and page counts in lakhs', function () {
    expect(Table::make(app(PaidDays::class))->getDefaultNumberLocale())->toBe('en_IN')
        ->and(Schema::make()->getDefaultNumberLocale())->toBe('en_IN')
        ->and(Number::format(1130386))->toBe('11,30,386')
        ->and(Number::format(1130386, 2, locale: 'en_IN'))->toBe('11,30,386.00');
});
