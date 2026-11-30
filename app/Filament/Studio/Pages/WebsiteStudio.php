<?php

namespace App\Filament\Studio\Pages;

use App\Filament\Pages\PlatformWebsitePage;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * The Website studio's only page (/studio/website): the same website editor as Platform → Public website, for website
 * team members (SEO, digital marketing, content). What each person sees and may do follows their permissions
 * (App\Domain\Website\Support\WebsiteAccess); the sign-in page and the team stay with platform operators.
 */
class WebsiteStudio extends PlatformWebsitePage
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = null;

    protected static ?string $navigationLabel = 'Website';

    protected static ?string $title = 'Website studio';

    protected static ?string $slug = 'website';

    protected static ?int $navigationSort = 1;
}
