<?php

namespace App\Filament\Support\Forms;

use Filament\Forms\Components\TimePicker;

/** Filament's TimePicker with an accessible trigger (see AccessibleDateTimeTrigger); bound in the container by HumIqUi. */
class PeopleTimePicker extends TimePicker
{
    use AccessibleDateTimeTrigger;
}
