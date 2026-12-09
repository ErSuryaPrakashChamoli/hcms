<?php

namespace App\Filament\Support\Website;

use App\Domain\Compliance\Support\RuleParameters;
use App\Domain\Website\Services\MediaLibrary;
use App\Domain\Website\Services\Posts;
use App\Domain\Website\Services\Website;
use App\Domain\Website\Support\CalculatorRules;
use App\Domain\Website\Support\MinimumWages;
use App\Domain\Website\Support\SiteContent;
use App\Domain\Website\Support\SiteDefaults;
use App\Domain\Website\Support\SiteIcons;
use App\Domain\Website\Support\SiteLink;
use App\Domain\Website\Support\VideoEmbed;
use App\Domain\Website\Support\WebsiteAccess;
use App\Filament\Support\Compliance\RuleParameterFields;
use App\Support\Branding\Themes;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The public website editor's forms (Platform → Public website). Each area opens as a short step-by-step wizard; a page's
 * sections are a Builder of the block types the site renders (resources/views/website/blocks). Links accept only site
 * paths, https addresses, mailto: and tel: (SiteLink).
 */
final class WebsiteForms
{
    public static function link(string $name, string $label = 'Link', bool $required = false): TextInput
    {
        return TextInput::make($name)->label($label)->maxLength(500)->placeholder('/pricing or https://…')
            ->rule(fn () => SiteLink::rule())->required($required);
    }

    public static function icon(string $name = 'icon'): Select
    {
        return Select::make($name)->label('Icon')->options(SiteIcons::pickerOptions())->searchable()->native(false)->placeholder('No icon');
    }

    public static function hue(string $name = 'hue'): Select
    {
        return Select::make($name)->label('Colour')->options(SiteIcons::HUES)->native(false)->default('iris')->selectablePlaceholder(false);
    }

    public static function visual(string $name = 'visual', string $default = 'workspace'): Select
    {
        return Select::make($name)->label('Illustration')->options(SiteDefaults::VISUALS)->native(false)->default($default)->selectablePlaceholder(false);
    }

    /**
     * A picture from the media library (stored as its key), with "upload a new one" right in the picker.
     */
    public static function image(string $name, string $label = 'Picture'): Select
    {
        return Select::make($name)->label($label)->native(false)->searchable()->allowHtml()->placeholder('No picture')
            ->options(fn () => app(MediaLibrary::class)->options())
            ->getSearchResultsUsing(fn (string $search) => app(MediaLibrary::class)->all($search)->take(50)->mapWithKeys(fn ($m) => [$m->key => MediaLibrary::optionLabel($m)])->all())
            ->getOptionLabelUsing(fn ($value) => ($m = app(MediaLibrary::class)->find((string) $value)) ? MediaLibrary::optionLabel($m) : null)
            ->createOptionForm(self::uploadSchema(multiple: false))
            ->createOptionModalHeading('Upload a picture')
            ->createOptionUsing(function (array $data): ?string {
                try {
                    return self::storeUploads($data)[0] ?? null;
                } catch (InvalidArgumentException $e) {
                    // The upload window stays open with the reason (a refused picture was a server error before).
                    Notification::make()->danger()->title('Not uploaded')->body($e->getMessage())->persistent()->send();

                    throw new Halt;
                }
            });
    }

    /** @return list<Component|Field> the media upload form (one or several pictures, a title and alt text) */
    public static function uploadSchema(bool $multiple = true): array
    {
        return [
            FileUpload::make('files')->label($multiple ? 'Pictures' : 'Picture')->required()->storeFiles(false)->multiple($multiple)->maxFiles($multiple ? 20 : 1)
                ->image()->acceptedFileTypes(array_keys(MediaLibrary::MIMES))->maxSize(MediaLibrary::MAX_KB)
                ->helperText('JPEG, PNG, WebP or GIF, up to 5 MB each.'),
            TextInput::make('title')->label($multiple ? 'Title (blank: from the file name)' : 'Title')->maxLength(160),
            TextInput::make('alt')->label('Alt text')->maxLength(250),
        ];
    }

    /**
     * Store the pictures from uploadSchema() in the media library.
     *
     * @return list<string> the new keys
     *
     * @throws InvalidArgumentException
     */
    public static function storeUploads(array $data): array
    {
        $keys = [];
        // One picture (a picture field's upload window) arrives as the file itself, several (Media) as a list: casting
        // the single file with (array) gave its properties, so a logo upload stored nothing (owner, 2026-12-09).
        foreach (Arr::wrap($data['files'] ?? null) as $file) {
            if ($file instanceof TemporaryUploadedFile) {
                $keys[] = app(MediaLibrary::class)->store((string) $file->getRealPath(), $file->getClientOriginalName(), $data['title'] ?? null, $data['alt'] ?? null, auth()->user())->key;
            }
        }
        if ($keys === []) {
            throw new InvalidArgumentException('Choose a picture to upload.');
        }

        return $keys;
    }

    /** A list of short lines stored as [{text}] (chips, bullets, plan features, points). */
    public static function lines(string $name, string $label, string $add, int $max = 8): Repeater
    {
        return self::storedAs('text', Repeater::make($name)->label($label)->simple(TextInput::make('text')->hiddenLabel()->required()->maxLength(160))
            ->addActionLabel($add)->defaultItems(0)->maxItems($max)->reorderableWithButtons());
    }

    /**
     * A one-field list whose items are stored as [{key: value}], the shape the website reads. A simple repeater works on
     * plain values: without this its boxes were filled with the whole item ("[object Object]"), a line typed in was stored
     * as plain text and never shown on the site, and since Filament 5.12 such a page could not be saved (2026-12-03).
     */
    private static function storedAs(string $key, Repeater $list): Repeater
    {
        return $list
            ->afterStateHydrated(function (Repeater $component) use ($key): void {
                $component->rawState(array_map(fn ($item) => is_array($item) ? ($item[$key] ?? null) : $item, $component->getRawState() ?? []));
                $component->hydrateItems();
            })
            ->mutateDehydratedStateUsing(fn (Repeater $component, ?array $state): array => array_map(fn ($value) => [$key => $value], $component->dehydrateItems($state)));
    }

    /** @return list<Step> */
    public static function siteSteps(): array
    {
        return [
            Step::make('Site')->schema([
                Toggle::make('enabled')->label('Public website is on')
                    ->helperText('Off: "/" opens the workspace sign-in once you publish.'),
                TextInput::make('name')->label('Site name')->required()->maxLength(40),
                TextInput::make('tagline')->label('Tagline')->maxLength(80),
            ]),
            Step::make('Contact')->schema([
                TextInput::make('contact_email')->label('Sales e-mail')->email()->maxLength(190),
                TextInput::make('contact_phone')->label('Sales phone')->tel()->maxLength(40),
            ]),
            Step::make('Logo and icon')->schema([
                Radio::make('theme')->label('Theme')->options(Themes::options())->inline()->required()->default(Themes::DEFAULT),
                self::image('logo', 'Logo')->helperText('Wide transparent PNG or WebP, about 64 pixels tall or more.'),
                self::image('logo_on_dark', 'Logo for dark backgrounds (optional)'),
                Toggle::make('logo_name')->label('Show the site name beside the logo')->default(true),
                self::image('favicon', 'Browser tab icon (favicon)')->helperText('Square PNG, 512 × 512 pixels.'),
            ]),
            Step::make('Page not found')->schema([
                TextInput::make('not_found_title')->label('Heading')->maxLength(80),
                Textarea::make('not_found_text')->label('Text')->rows(2)->maxLength(240),
            ]),
        ];
    }

    /** @return list<Component|Field> */
    public static function announcementSchema(): array
    {
        return [
            Toggle::make('enabled')->label('Show the announcement bar')->live(),
            Grid::make(['default' => 1, 'md' => 3])->schema([
                TextInput::make('badge')->label('Badge')->maxLength(16)->placeholder('New'),
                TextInput::make('text')->label('Message')->maxLength(160)->columnSpan(['md' => 2])->required(fn (Get $get) => (bool) $get('enabled')),
                TextInput::make('link_label')->label('Link text')->maxLength(40),
                self::link('link_url', 'Link')->columnSpan(['md' => 2]),
            ]),
        ];
    }

    /** @return list<Field> */
    public static function headerButtonsSchema(): array
    {
        return [
            TextInput::make('sign_in_label')->label('Sign-in button text')->maxLength(30)->helperText('Blank hides the button.'),
            TextInput::make('cta_label')->label('Main button text')->maxLength(30)->helperText('Blank hides the button.'),
            self::link('cta_url', 'Main button link'),
        ];
    }

    /** @return list<Step> */
    public static function menuSteps(): array
    {
        return [
            Step::make('Menu')->schema([
                TextInput::make('label')->label('Menu name')->required()->maxLength(30),
                self::link('url', 'Link'),
            ]),
            Step::make('Columns')->schema([
                Repeater::make('columns')->label('Columns')->hiddenLabel()
                    ->schema([
                        TextInput::make('heading')->label('Column heading')->maxLength(40)->placeholder('e.g. Time & pay'),
                        Repeater::make('links')->label('Links')->schema([
                            Grid::make(['default' => 1, 'md' => 2])->schema([
                                TextInput::make('label')->label('Name')->required()->maxLength(40),
                                self::link('url', 'Link', true),
                                TextInput::make('description')->label('Short description')->maxLength(60)->columnSpan(['md' => 2]),
                                self::icon(),
                                self::hue(),
                                TextInput::make('badge')->label('Badge')->maxLength(12)->placeholder('e.g. New'),
                            ]),
                        ])->itemLabel(fn (array $state) => $state['label'] ?? null)->collapsible()->collapsed()->cloneable()->reorderableWithButtons()
                            ->addActionLabel('Add link')->defaultItems(1)->maxItems(12),
                    ])
                    ->itemLabel(fn (array $state) => filled($state['heading'] ?? null) ? $state['heading'] : 'Column')
                    ->collapsible()->reorderableWithButtons()->addActionLabel('Add column')->defaultItems(0)->maxItems(4),
            ]),
            Step::make('Feature card')->schema([
                Toggle::make('feature.enabled')->label('Show a feature card')->live(),
                Grid::make(['default' => 1, 'md' => 2])->visible(fn (Get $get) => (bool) $get('feature.enabled'))->schema([
                    TextInput::make('feature.eyebrow')->label('Small heading')->maxLength(30),
                    TextInput::make('feature.title')->label('Title')->maxLength(70)->required(fn (Get $get) => (bool) $get('feature.enabled')),
                    Textarea::make('feature.text')->label('Text')->rows(2)->maxLength(200)->columnSpan(['md' => 2]),
                    TextInput::make('feature.cta_label')->label('Link text')->maxLength(40),
                    self::link('feature.cta_url', 'Link'),
                    self::visual('feature.visual', 'none')->columnSpan(['md' => 2]),
                ]),
            ]),
            Step::make('Footer strip')->schema([
                TextInput::make('footer_text')->label('Text')->maxLength(80),
                TextInput::make('footer_link_label')->label('Link text')->maxLength(40),
                self::link('footer_link_url', 'Link'),
            ]),
        ];
    }

    /**
     * The page wizard. $editing adds "send the old address to the new one"; without $withSeo there is no "Search and
     * sharing" step (people without the SEO permission).
     *
     * @return list<Step>
     */
    public static function pageSteps(bool $editing = false, bool $withSeo = true): array
    {
        return array_values(array_filter([
            Step::make('Page')->schema([
                TextInput::make('title')->label('Page title')->required()->maxLength(80),
                TextInput::make('slug')->label('Address')->prefix(url('/').'/')->maxLength(120)
                    ->helperText('Lower case like product/payroll, blank for the home page.')
                    ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                        try {
                            app(Website::class)->assertSlugAllowed(trim(mb_strtolower((string) $value), '/'));
                        } catch (InvalidArgumentException $e) {
                            $fail($e->getMessage());
                        }
                    }),
                Radio::make('status')->label('Visibility')->options(['published' => 'Visible to visitors (once published)', 'hidden' => 'Hidden: only the website team can preview it'])->default('published')->required(),
                ...($editing ? [Toggle::make('redirect_old')->label('If the address changes, send the old address to the new one (301 redirect)')->default(true)
                    ->helperText('Keeps search rankings and links people saved.')] : []),
            ]),
            Step::make('Sections')->schema([
                self::blocks(),
            ]),
            $withSeo ? Step::make('Search and sharing')->schema(self::pageSeoSchema()) : null,
        ]));
    }

    /** @return list<Component|Field> a page's search and sharing fields (the page wizard's last step, and the SEO-only editor) */
    public static function pageSeoSchema(): array
    {
        return [
            Text::make(fn (Get $get) => self::serpPreview((string) $get('seo_title'), (string) $get('title'), (string) $get('slug'), (string) $get('seo_description'))),
            TextInput::make('seo_title')->label('Title in search results')->maxLength(70)->live(debounce: 600)
                ->helperText(fn (?string $state) => 'Blank uses the page title. '.mb_strlen((string) $state).' / 60 characters.'),
            Textarea::make('seo_description')->label('Description in search results')->rows(2)->maxLength(170)->live(debounce: 600)
                ->helperText(fn (?string $state) => mb_strlen((string) $state).' of 120–155 characters'),
            self::image('share_image', 'Share image')->helperText('1200 × 630 pixels.'),
            TextInput::make('canonical')->label('Canonical address (advanced)')->maxLength(300)->placeholder('Blank: this page’s own address')->rule(fn () => SiteLink::rule())
                ->helperText('Only if search engines should prefer another address.'),
            Grid::make(['default' => 1, 'md' => 2])->schema([
                Toggle::make('noindex')->label('Hide from search engines'),
                Toggle::make('hide_from_sitemap')->label('Leave out of the sitemap'),
            ]),
        ];
    }

    /** A Google-style result preview for the page being edited. */
    /**
     * Owner, 2026-11-29 ("add it to the CMS so the admin can make changes"): the income tax, PF and bonus calculators
     * follow the rule version in force on Compliance rules — payroll's figures, so a law change published there reaches
     * the page — or figures set on this page, drawn as Compliance rules draws them (RuleParameterFields: % rates, ₹
     * amounts, slab tables). The bonus calculator's minimum wages are HumIQ's table or one set on the page.
     *
     * Form state "custom_{kind}" is RuleParameterFields' state; the page stores the rule-shaped payload as "custom"
     * (fillPage() and storePage() convert), which CalculatorRules::forBlock() lays over the rule's figures.
     *
     * @return list<Component|Field>
     */
    private static function calculatorFigures(): array
    {
        $ruled = fn (Get $get) => array_key_exists((string) $get('kind'), CalculatorRules::RULES);
        $fields = [
            // The figures stored on the page, carried while the block follows the rules (storePage keeps them).
            Hidden::make('custom'),
            Radio::make('figures')->label('Statutory figures')->default('rules')->live()->visible($ruled)
                ->options(['rules' => 'Follow Compliance rules (recommended)', 'page' => 'Set them on this page'])
                ->descriptions([
                    'rules' => 'The figures payroll uses today.',
                    'page' => 'Your own figures. Update them when the law changes.',
                ])
                ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                    $kind = (string) $get('kind');
                    // The hidden fields already hold blanks, so "empty" means no figure typed anywhere in them.
                    if ($state === 'page' && isset(CalculatorRules::RULES[$kind]) && self::allBlank($get('custom_'.$kind))) {
                        $set('custom_'.$kind, RuleParameterFields::fill(CalculatorRules::RULES[$kind], CalculatorRules::editable($kind)));
                    }
                }),
            Text::make(fn (Get $get) => self::figuresInForce((string) $get('kind')))
                ->visible(fn (Get $get) => $ruled($get) && $get('figures') !== 'page'),
        ];
        foreach (CalculatorRules::RULES as $kind => $code) {
            $fields[] = Fieldset::make('Figures on this page')->statePath('custom_'.$kind)->columns(2)->columnSpanFull()
                ->schema(fn () => RuleParameterFields::schema($code, CalculatorRules::editable($kind)))
                ->visible(fn (Get $get) => $get('kind') === $kind && $get('figures') === 'page');
        }

        $fields[] = Radio::make('wages')->label('Minimum wages by state')->default('humiq')->live()
            ->options(['humiq' => 'HumIQ table', 'page' => 'Set them on this page'])
            ->descriptions([
                'humiq' => 'Updated with HumIQ releases.',
                'page' => 'Your own table.',
            ])
            ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                if ($state === 'page' && self::allBlank($get('minimum_wages'))) {
                    $set('minimum_wages', MinimumWages::rows());
                }
            })
            ->visible(fn (Get $get) => $get('kind') === 'bonus');
        $fields[] = Text::make(function (Get $get): string {
            $c = MinimumWages::coverage(MinimumWages::table());

            return "Minimum wages held for {$c['held']} of {$c['of']} areas".($c['latest'] ? ', latest from '.Carbon::parse($c['latest'])->format('j M Y') : '').'. Visitors type the rest.';
        })->visible(fn (Get $get) => $get('kind') === 'bonus' && $get('wages') !== 'page');
        // One collapsed row per state (its rates on the row), opening into the fields: 39 states fit on a screen.
        $fields[] = Repeater::make('minimum_wages')->label('Minimum wages (₹ a month)')->columnSpanFull()
            ->schema([
                Select::make('state')->label('State, UT or Central sphere area')->options(MinimumWages::names())->required()->searchable()->distinct()->columnSpan(2),
                DatePicker::make('from')->label('In force from')->native(false),
                ...array_map(fn (string $skill, string $label) => TextInput::make($skill)->label($label)->numeric()->minValue(0)->step('any')->prefix('₹'), array_keys(MinimumWages::SKILLS), MinimumWages::SKILLS),
                TextInput::make('category')->label('Employment or zone')->maxLength(120)->columnSpan(2),
                TextInput::make('source')->label('Source (link to the notification)')->url()->maxLength(500)->columnSpan(2),
            ])->columns(4)
            ->collapsed()->itemLabel(fn (array $state): string => self::wageRowLabel($state))
            ->addActionLabel('Add a state')->reorderable(false)->defaultItems(0)->dehydratedWhenHidden()
            ->helperText('Blank: the visitor types the rate.')
            ->visible(fn (Get $get) => $get('kind') === 'bonus' && $get('wages') === 'page');

        return $fields;
    }

    /** Whether a form value holds nothing typed (blank fields at any depth). */
    private static function allBlank(mixed $value): bool
    {
        return collect(Arr::flatten(Arr::wrap($value)))->every(fn ($v) => blank($v));
    }

    /** "Maharashtra · ₹14,155 · ₹14,990 · ₹15,766 · — · from 1 Jul 2026" for a collapsed minimum-wage row. */
    private static function wageRowLabel(array $state): string
    {
        $name = MinimumWages::names()[$state['state'] ?? ''] ?? 'New row';
        $amounts = array_map(fn (string $skill) => is_numeric($state[$skill] ?? null) ? CalculatorRules::inr((int) round((float) $state[$skill])) : '—', array_keys(MinimumWages::SKILLS));
        $from = filled($state['from'] ?? null) ? ' · from '.Carbon::parse($state['from'])->format('j M Y') : '';

        return $name.' · '.implode(' · ', $amounts).$from;
    }

    /** The figures a calculator follows from Compliance rules today, read only. */
    private static function figuresInForce(string $kind): HtmlString
    {
        if (! isset(CalculatorRules::RULES[$kind])) {
            return new HtmlString('');
        }
        $code = CalculatorRules::RULES[$kind];
        $figures = CalculatorRules::figures($kind);
        $rule = $figures['rule'];
        $head = $rule['name'] !== null
            ? e($rule['name']).' v'.$rule['version'].($rule['from'] ? ', in force from '.e($rule['from']) : '').($rule['verified'] ? '' : ' — not yet verified by a second administrator')
            : 'No rule loaded yet, so HumIQ\'s own figures are used.';
        $website = array_flip((array) ($figures['website_only'] ?? []));
        $rows = '';
        foreach (RuleParameters::rows($code, CalculatorRules::editable($kind)) as $row) {
            $note = isset($website[$row['path']]) ? ' (a website figure: the rule does not set it)' : '';
            $rows .= '<div class="pos-site-figures-row"><dt>'.e($row['label']).'</dt><dd>'.e($row['text']).e($note).'</dd></div>';
        }
        $change = WebsiteAccess::isPlatformAdmin(auth()->user()) ? ' Change them on Compliance rules.' : ' A platform administrator changes them on Compliance rules.';

        return new HtmlString('<dl class="pos-site-figures" aria-label="Figures in force"><p class="pos-site-figures-head">'.$head.'.'.e($change).'</p>'.$rows.'</dl>');
    }

    /** A stored page as the page form's state: each calculator's own figures as the fields that edit them. */
    public static function fillPage(array $page): array
    {
        foreach ((array) ($page['blocks'] ?? []) as $i => $block) {
            $kind = (string) ($block['data']['kind'] ?? '');
            if (($block['type'] ?? null) === 'calculator' && isset(CalculatorRules::RULES[$kind]) && is_array($block['data']['custom'] ?? null)) {
                $template = CalculatorRules::editable($kind);
                $page['blocks'][$i]['data']['custom_'.$kind] = RuleParameterFields::fill(CalculatorRules::RULES[$kind], self::shaped($template, $block['data']['custom']));
            }
        }

        return $page;
    }

    /** The page form's state as a stored page: each calculator's own figures back in the shape of its rule. */
    public static function storePage(array $page): array
    {
        foreach ((array) ($page['blocks'] ?? []) as $i => $block) {
            if (($block['type'] ?? null) !== 'calculator' || ! is_array($block['data'] ?? null)) {
                continue;
            }
            $data = $block['data'];
            $kind = (string) ($data['kind'] ?? '');
            $state = $data['custom_'.$kind] ?? null;
            foreach (array_keys(CalculatorRules::RULES) as $other) {
                unset($data['custom_'.$other]);
            }
            if (! isset(CalculatorRules::RULES[$kind])) {
                unset($data['custom'], $data['figures']);
            } elseif (($data['figures'] ?? 'rules') === 'page' && is_array($state) && $state !== []) {
                $data['custom'] = RuleParameterFields::payload(CalculatorRules::RULES[$kind], $state, CalculatorRules::editable($kind));
            } elseif (! is_array($data['custom'] ?? null) || $data['custom'] === []) {
                // Following the rules: figures set earlier stay stored, so choosing "this page" again brings them back.
                unset($data['custom']);
            }
            if ($kind !== 'bonus') {
                unset($data['wages'], $data['minimum_wages']);
            }
            $page['blocks'][$i]['data'] = $data;
        }

        return $page;
    }

    /** Stored figures in the template's shape (keys the rule gained since are the rule's; keys it lost are dropped). */
    private static function shaped(array $template, array $stored): array
    {
        $out = [];
        foreach ($template as $key => $value) {
            $out[$key] = is_array($value) && ! array_is_list($value) && is_array($stored[$key] ?? null)
                ? self::shaped($value, $stored[$key])
                : (array_key_exists($key, $stored) ? $stored[$key] : $value);
        }

        return $out;
    }

    public static function serpPreview(string $seoTitle, string $title, string $slug, string $description): HtmlString
    {
        $site = app(Website::class)->draft();
        $slug = trim(mb_strtolower($slug), '/');
        $shown = $seoTitle !== '' ? $seoTitle : ($slug === '' ? (string) ($site->section('seo')['title'] ?? $title) : $title.' · '.$site->name());
        $description = $description !== '' ? $description : (string) ($site->section('seo')['description'] ?? '');

        return new HtmlString('<div class="pos-site-serp" aria-label="Search result preview"><span class="pos-site-serp-url">'.e(parse_url(url('/'), PHP_URL_HOST).($slug !== '' ? ' › '.str_replace('/', ' › ', $slug) : '')).'</span>'
            .'<span class="pos-site-serp-title">'.e(Str::limit($shown, 62)).'</span><span class="pos-site-serp-text">'.e(Str::limit($description, 158)).'</span></div>');
    }

    public static function blocks(): Builder
    {
        $heading = [
            TextInput::make('eyebrow')->label('Small heading')->maxLength(40),
            TextInput::make('heading')->label('Heading')->maxLength(100),
            Textarea::make('text')->label('Introduction')->rows(2)->maxLength(300),
        ];

        return Builder::make('blocks')->label('Sections')->hiddenLabel()
            ->blocks([
                Block::make('hero')->label(fn (?array $state) => 'Hero'.(filled($state['title'] ?? null) ? ' · '.$state['title'] : ''))->icon('heroicon-o-sparkles')->schema([
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        TextInput::make('eyebrow')->label('Small heading')->maxLength(50),
                        Radio::make('tone')->label('Background')->options(['ink' => 'Deep ink (dark)', 'light' => 'Light'])->default('ink')->inline(),
                        TextInput::make('title')->label('Headline')->required()->maxLength(80),
                        TextInput::make('highlight')->label('Highlighted words')->maxLength(60)->helperText('Shown on a new line in the accent italic.'),
                        Textarea::make('text')->label('Text')->rows(3)->maxLength(320)->columnSpan(['md' => 2]),
                        TextInput::make('primary_label')->label('Main button text')->maxLength(30),
                        self::link('primary_url', 'Main button link'),
                        TextInput::make('secondary_label')->label('Second button text')->maxLength(30),
                        self::link('secondary_url', 'Second button link'),
                        self::visual(),
                        self::image('image', 'Or your own picture'),
                        TextInput::make('image_alt')->label('Picture alt text')->maxLength(250)->columnSpan(['md' => 2]),
                    ]),
                    self::lines('chips', 'Proof points under the buttons', 'Add point', 4),
                ]),
                Block::make('features')->label(fn (?array $state) => 'Feature grid'.(filled($state['heading'] ?? null) ? ' · '.$state['heading'] : ''))->icon('heroicon-o-squares-2x2')->schema([
                    ...$heading,
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        Radio::make('columns')->label('Cards per row')->options(['2' => 'Two', '3' => 'Three', '4' => 'Four'])->default('3')->inline(),
                        Radio::make('tone')->label('Background')->options(['light' => 'Light', 'tint' => 'Tinted', 'ink' => 'Deep ink'])->default('light')->inline(),
                    ]),
                    Repeater::make('items')->label('Cards')->schema([
                        Grid::make(['default' => 1, 'md' => 2])->schema([
                            TextInput::make('title')->label('Title')->required()->maxLength(60),
                            self::link('url', 'Link (optional)'),
                            Textarea::make('text')->label('Text')->rows(2)->maxLength(240)->columnSpan(['md' => 2]),
                            self::icon(),
                            self::hue(),
                        ]),
                    ])->itemLabel(fn (array $state) => $state['title'] ?? null)->collapsible()->collapsed()->cloneable()->reorderableWithButtons()->addActionLabel('Add card')->maxItems(16),
                ]),
                Block::make('spotlight')->label(fn (?array $state) => 'Spotlight'.(filled($state['heading'] ?? null) ? ' · '.$state['heading'] : ''))->icon('heroicon-o-light-bulb')->schema([
                    ...$heading,
                    self::lines('bullets', 'Ticked points', 'Add point', 6),
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        self::visual(),
                        self::hue(),
                        self::image('image', 'Or your own picture'),
                        TextInput::make('image_alt')->label('Picture alt text')->maxLength(250),
                        Toggle::make('reverse')->label('Illustration on the left'),
                        TextInput::make('cta_label')->label('Link text')->maxLength(40),
                        self::link('cta_url', 'Link'),
                    ]),
                ]),
                Block::make('stats')->label('Figures')->icon('heroicon-o-chart-bar')->schema([
                    TextInput::make('heading')->label('Heading')->maxLength(80),
                    Repeater::make('items')->label('Figures')->schema([
                        Grid::make(['default' => 1, 'md' => 3])->schema([
                            TextInput::make('value')->label('Figure')->required()->maxLength(12),
                            TextInput::make('label')->label('What it counts')->maxLength(80)->columnSpan(['md' => 2]),
                        ]),
                    ])->maxItems(4)->reorderableWithButtons()->addActionLabel('Add figure')
                        ->helperText('Use only figures you can stand behind.'),
                ]),
                Block::make('steps')->label('Steps')->icon('heroicon-o-list-bullet')->schema([
                    ...$heading,
                    Repeater::make('items')->label('Steps')->schema([
                        TextInput::make('title')->label('Step')->required()->maxLength(60),
                        Textarea::make('text')->label('Text')->rows(2)->maxLength(200),
                    ])->maxItems(4)->reorderableWithButtons()->addActionLabel('Add step'),
                ]),
                Block::make('logos')->label('Customer names')->icon('heroicon-o-building-office')->schema([
                    TextInput::make('heading')->label('Heading')->maxLength(60)->placeholder('Trusted by teams at'),
                    self::storedAs('name', Repeater::make('names')->label('Names')->simple(TextInput::make('name')->required()->maxLength(40))->addActionLabel('Add name')->maxItems(24)
                        ->helperText('Only customers who have agreed to be named.')),
                ]),
                Block::make('pricing')->label('Pricing plans')->icon('heroicon-o-currency-rupee')->schema([
                    ...$heading,
                    Repeater::make('plans')->label('Plans')->schema([
                        Grid::make(['default' => 1, 'md' => 3])->schema([
                            TextInput::make('name')->label('Plan')->required()->maxLength(30),
                            TextInput::make('price')->label('Price')->maxLength(20)->placeholder('₹ 99 or Custom')->helperText('Blank shows "Ask us".'),
                            TextInput::make('period')->label('Per')->maxLength(30)->placeholder('/employee/month'),
                            TextInput::make('note')->label('Note under the price')->maxLength(80)->columnSpan(['md' => 2]),
                            TextInput::make('badge')->label('Badge')->maxLength(20)->placeholder('Recommended'),
                            Textarea::make('description')->label('Who it is for')->rows(2)->maxLength(160)->columnSpan(['md' => 2]),
                            Toggle::make('highlighted')->label('Highlight this plan'),
                            TextInput::make('cta_label')->label('Button text')->maxLength(30),
                            self::link('cta_url', 'Button link')->columnSpan(['md' => 2]),
                        ]),
                        self::lines('features', 'What is included', 'Add line', 12),
                    ])->itemLabel(fn (array $state) => $state['name'] ?? null)->collapsible()->collapsed()->cloneable()->reorderableWithButtons()->maxItems(4)->addActionLabel('Add plan')
                        ->helperText('Website only, invoices use Billing → Catalogue.'),
                    TextInput::make('footnote')->label('Footnote')->maxLength(200),
                ]),
                Block::make('quote')->label('Quote')->icon('heroicon-o-chat-bubble-bottom-center-text')->schema([
                    Textarea::make('quote')->label('Quote')->required()->rows(3)->maxLength(400),
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        TextInput::make('name')->label('Who said it')->maxLength(60),
                        TextInput::make('role')->label('Role and company')->maxLength(80),
                    ]),
                ])->maxItems(4),
                Block::make('faq')->label('Questions and answers')->icon('heroicon-o-question-mark-circle')->schema([
                    TextInput::make('heading')->label('Heading')->maxLength(80),
                    Textarea::make('text')->label('Introduction')->rows(2)->maxLength(200),
                    Repeater::make('items')->label('Questions')->schema([
                        TextInput::make('question')->label('Question')->required()->maxLength(140),
                        Textarea::make('answer')->label('Answer')->required()->rows(3)->maxLength(800),
                    ])->itemLabel(fn (array $state) => $state['question'] ?? null)->collapsible()->collapsed()->reorderableWithButtons()->addActionLabel('Add question')->maxItems(20),
                ]),
                Block::make('text')->label('Text')->icon('heroicon-o-document-text')->schema([
                    TextInput::make('heading')->label('Heading')->maxLength(100),
                    MarkdownEditor::make('body')->label('Text')->maxLength(12000)
                        ->toolbarButtons(['bold', 'italic', 'link', 'heading', 'bulletList', 'orderedList', 'blockquote', 'undo', 'redo']),
                ]),
                Block::make('legal')->label(fn (?array $state) => 'Legal document'.(filled($state['title'] ?? null) ? ' · '.$state['title'] : ''))->icon('heroicon-o-scale')->schema([
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        TextInput::make('eyebrow')->label('Small heading')->maxLength(40),
                        TextInput::make('title')->label('Title (the page heading)')->required()->maxLength(100),
                    ]),
                    Textarea::make('intro')->label('Introduction')->rows(2)->maxLength(400),
                    Grid::make(['default' => 1, 'md' => 3])->schema([
                        TextInput::make('version')->label('Version')->maxLength(20)->placeholder('2026.1')
                            ->helperText('Sign-up records the version people accept.'),
                        DatePicker::make('effective')->label('Effective from'),
                        DatePicker::make('updated')->label('Last updated')->required(),
                    ]),
                    self::lines('summary', 'At a glance', 'Add point', 8),
                    Repeater::make('sections')->label('Sections')->schema([
                        Grid::make(['default' => 1, 'md' => 2])->schema([
                            TextInput::make('heading')->label('Heading')->required()->maxLength(120),
                            TextInput::make('anchor')->label('Link name')->maxLength(60)->rule('regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'),
                        ]),
                        MarkdownEditor::make('body')->label('Text')->required()->maxLength(20000)
                            ->toolbarButtons(['bold', 'italic', 'link', 'heading', 'bulletList', 'orderedList', 'table', 'undo', 'redo'])
                            ->helperText('Use ### for sub-headings and {company}, {site}, {city}, {hosting}, {email}, {privacy_email} or {grievance_email}.'),
                        Toggle::make('card')->label('Show the company and Grievance Officer details under this section'),
                    ])->itemLabel(fn (array $state) => $state['heading'] ?? null)->collapsible()->collapsed()->reorderableWithButtons()->addActionLabel('Add section')->maxItems(40),
                ]),
                Block::make('contact')->label('Contact form')->icon('heroicon-o-envelope')->schema([
                    TextInput::make('eyebrow')->label('Small heading')->maxLength(40),
                    TextInput::make('heading')->label('Heading')->required()->maxLength(100),
                    Textarea::make('text')->label('Introduction')->rows(2)->maxLength(300),
                    self::lines('points', 'Points beside the form', 'Add point', 5),
                    Toggle::make('work_email_only')->label('Work e-mail only')->default(true)->live(),
                    Textarea::make('blocked_domains')->label('Also refuse these domains')->rows(2)->maxLength(2000)->placeholder('example-mail.com, another.in')
                        ->visible(fn (Get $get) => (bool) $get('work_email_only')),
                    Radio::make('phone')->label('Mobile number')->default('verify')->required()->options([
                        'verify' => 'Required, and verified with a code sent by SMS',
                        'optional' => 'Optional, not verified',
                        'hidden' => 'Not asked',
                    ])->helperText('Verification needs an SMS provider (HUMIQ_SMS_DRIVER).'),
                    TextInput::make('success')->label('Thank-you message')->maxLength(160),
                ])->maxItems(1),
                Block::make('letter')->label(fn (?array $state) => 'Letter generator'.(filled($state['heading'] ?? null) ? ' · '.$state['heading'] : ''))->icon('heroicon-o-envelope')->schema([
                    TextInput::make('eyebrow')->label('Small heading')->maxLength(40),
                    TextInput::make('heading')->label('Heading')->required()->maxLength(100),
                    Textarea::make('text')->label('Introduction')->rows(2)->maxLength(300),
                    Textarea::make('template')->label('Letter template')->required()->rows(14)->maxLength(8000)
                        ->helperText('Write fields as {employee_name}, ending in _date for a date.'),
                ])->maxItems(1),
                Block::make('calculator')->label(fn (?array $state) => 'Calculator'.(filled($state['heading'] ?? null) ? ' · '.$state['heading'] : ''))->icon('heroicon-o-calculator')->schema([
                    Select::make('kind')->label('Calculator')->options(SiteDefaults::CALCULATORS)->required()->native(false)->live(),
                    TextInput::make('eyebrow')->label('Small heading')->maxLength(40),
                    TextInput::make('heading')->label('Heading')->required()->maxLength(100),
                    Textarea::make('text')->label('Introduction')->rows(2)->maxLength(300),
                    TextInput::make('ceiling')->label('Gratuity ceiling (₹)')->numeric()->minValue(0)
                        ->helperText('The current statutory limit, or 0 for no limit.')
                        ->visible(fn (Get $get) => $get('kind') === 'gratuity'),
                    TextInput::make('interest_rate')->label('EPF interest rate the calculator starts with')->numeric()->minValue(0)->maxValue(20)->step('0.01')->suffix('% a year')
                        ->default(CalculatorRules::PF_INTEREST_RATE)
                        ->helperText('Declared each year by the EPFO, 8.25% for 2025-26.')
                        ->visible(fn (Get $get) => $get('kind') === 'pf'),
                    ...self::calculatorFigures(),
                    Textarea::make('note')->label('Assumptions shown under the result')->rows(4)->maxLength(2400)
                        ->helperText(fn (Get $get) => array_key_exists((string) $get('kind'), CalculatorRules::RULES)
                            ? 'Follows the figures until you rewrite its opening.'
                            : null),
                ])->maxItems(1),
                Block::make('image')->label(fn (?array $state) => 'Picture'.(filled($state['caption'] ?? null) ? ' · '.$state['caption'] : ''))->icon('heroicon-o-photo')->schema([
                    self::image('image')->required(),
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        TextInput::make('alt')->label('Alt text')->maxLength(250),
                        TextInput::make('caption')->label('Caption')->maxLength(200),
                        Radio::make('size')->label('Width')->options(['content' => 'Reading width', 'wide' => 'Wide', 'full' => 'Full width'])->default('wide')->inline(),
                        self::link('url', 'Link (optional)'),
                    ]),
                ]),
                Block::make('video')->label(fn (?array $state) => 'Video'.(filled($state['heading'] ?? null) ? ' · '.$state['heading'] : ''))->icon('heroicon-o-play-circle')->schema([
                    ...$heading,
                    TextInput::make('url')->label('YouTube or Vimeo link')->required()->maxLength(300)->rule(fn () => VideoEmbed::rule()),
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        TextInput::make('title')->label('Video title (for screen readers)')->maxLength(120),
                        TextInput::make('caption')->label('Caption')->maxLength(200),
                    ]),
                    self::image('poster', 'Cover picture')->helperText('The video provider is contacted only when play is pressed.'),
                ]),
                Block::make('posts')->label('Latest blog posts')->icon('heroicon-o-newspaper')->schema([
                    ...$heading,
                    Grid::make(['default' => 1, 'md' => 3])->schema([
                        Radio::make('count')->label('How many')->options(['3' => 'Three', '6' => 'Six'])->default('3')->inline(),
                        Select::make('category')->label('From one category')->placeholder('All categories')->native(false)
                            ->options(fn () => collect(app(Posts::class)->categoryNames())->mapWithKeys(fn ($c) => [$c => $c])->all()),
                        Radio::make('tone')->label('Background')->options(['light' => 'Light', 'tint' => 'Tinted'])->default('light')->inline(),
                    ]),
                    TextInput::make('link_label')->label('Link to the blog')->maxLength(40)->placeholder('Read the blog'),
                ])->maxItems(2),
                Block::make('gallery')->label('Logo wall')->icon('heroicon-o-building-storefront')->schema([
                    TextInput::make('heading')->label('Heading')->maxLength(60)->placeholder('Trusted by teams at'),
                    Toggle::make('grayscale')->label('Show logos in grey (colour on hover)')->default(true),
                    Repeater::make('items')->label('Logos')->schema([
                        Grid::make(['default' => 1, 'md' => 3])->schema([
                            self::image('image', 'Logo')->required(),
                            TextInput::make('name')->label('Name (alt text)')->maxLength(60),
                            self::link('url', 'Link (optional)'),
                        ]),
                    ])->addActionLabel('Add logo')->maxItems(24)->reorderableWithButtons()->collapsible()
                        ->helperText('Only show customers and partners who agreed to it.'),
                ]),
                Block::make('cta')->label(fn (?array $state) => 'Call to action'.(filled($state['heading'] ?? null) ? ' · '.$state['heading'] : ''))->icon('heroicon-o-megaphone')->schema([
                    TextInput::make('heading')->label('Heading')->required()->maxLength(100),
                    Textarea::make('text')->label('Text')->rows(2)->maxLength(240),
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        TextInput::make('primary_label')->label('Main button text')->maxLength(30),
                        self::link('primary_url', 'Main button link'),
                        TextInput::make('secondary_label')->label('Second button text')->maxLength(30),
                        self::link('secondary_url', 'Second button link'),
                    ]),
                ]),
            ])
            ->blockNumbers(false)->collapsible()->collapsed()->cloneable()->reorderableWithButtons()
            ->addActionLabel('Add section')->blockPickerColumns(3);
    }

    /** @return list<Step> */
    public static function footerSteps(): array
    {
        $links = fn (string $name, string $add, int $max) => Repeater::make($name)->label('Links')->schema([
            Grid::make(['default' => 1, 'md' => 2])->schema([
                TextInput::make('label')->label('Name')->required()->maxLength(40),
                self::link('url', 'Link', true),
            ]),
        ])->itemLabel(fn (array $state) => $state['label'] ?? null)->reorderableWithButtons()->addActionLabel($add)->maxItems($max)->defaultItems(0);

        return [
            Step::make('About')->schema([
                Textarea::make('blurb')->label('Short description')->rows(3)->maxLength(200),
            ]),
            Step::make('Columns')->schema([
                Repeater::make('columns')->hiddenLabel()->schema([
                    TextInput::make('heading')->label('Heading')->required()->maxLength(30),
                    $links('links', 'Add link', 10),
                ])->itemLabel(fn (array $state) => $state['heading'] ?? null)->collapsible()->reorderableWithButtons()->addActionLabel('Add column')->maxItems(5),
            ]),
            Step::make('Legal and social')->schema([
                TextInput::make('legal')->label('Copyright line')->maxLength(120)->helperText('{year} becomes the current year.'),
                Fieldset::make('Legal links')->schema([$links('legal_links', 'Add legal link', 6)->hiddenLabel()->columnSpanFull()]),
                Repeater::make('social')->label('Social profiles')->schema([
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        Select::make('network')->label('Network')->options(['linkedin' => 'LinkedIn', 'x' => 'X', 'youtube' => 'YouTube', 'instagram' => 'Instagram', 'facebook' => 'Facebook'])->required()->native(false),
                        TextInput::make('url')->label('Profile address')->url()->required()->maxLength(300)->rule(fn () => SiteLink::rule()),
                    ]),
                ])->addActionLabel('Add profile')->maxItems(5)->defaultItems(0),
            ]),
        ];
    }

    /**
     * Website → Legal details: the facts the Terms & Conditions and Privacy Policy read through {tokens} (SiteLegal).
     *
     * @return list<Step>
     */
    public static function legalSteps(): array
    {
        return [
            Step::make('Company')->schema([
                TextInput::make('company')->label('Company’s legal name')->required()->maxLength(160)
                    ->helperText('Exactly as registered.'),
                TextInput::make('cin')->label('Corporate Identity Number (CIN)')->maxLength(21)->rule('regex:/^[A-Za-z0-9]{21}$/')
                    ->helperText('21 letters and digits.'),
                Textarea::make('registered_office')->label('Registered office address')->rows(3)->maxLength(400)
                    ->helperText('Required by law, as on the company’s record.'),
                TextInput::make('city')->label('City of the registered office')->maxLength(60)
                    ->helperText('Arbitration and court cases happen in this city.'),
                Textarea::make('office_address')->label('Office address, if different')->rows(2)->maxLength(400),
                TextInput::make('email')->label('General e-mail for legal and contract matters')->email()->maxLength(190),
            ]),
            Step::make('Grievance Officer')->description('Required by the IT Rules 2011 and the DPDP Rules 2025')->schema([
                Text::make('The pages promise acknowledgement in 24 hours and resolution in 7 days.'),
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('grievance_name')->label('Name')->maxLength(120),
                    TextInput::make('grievance_designation')->label('Title shown')->maxLength(60)->placeholder('Grievance Officer'),
                    TextInput::make('grievance_email')->label('E-mail')->email()->maxLength(190),
                    TextInput::make('grievance_phone')->label('Phone (optional)')->tel()->maxLength(40),
                ]),
                TextInput::make('privacy_email')->label('Privacy e-mail, if separate')->email()->maxLength(190),
            ]),
            Step::make('Hosting')->schema([
                TextInput::make('hosting')->label('Hosting, as it reads after “We host HumIQ …”')->maxLength(160)
                    ->placeholder('in India, on a cloud provider’s Mumbai region')
                    ->helperText('Enter only what your hosting contract confirms.'),
            ]),
        ];
    }

    /** @return list<Step> */
    public static function signInSteps(): array
    {
        return [
            Step::make('Welcome panel')->schema([
                TextInput::make('headline')->label('Headline')->required()->maxLength(40),
                TextInput::make('highlight')->label('Highlighted line')->maxLength(50)->helperText('Shown on its own line in gold italic.'),
                Textarea::make('text')->label('Text')->rows(2)->maxLength(200),
            ])->columns(1),
            Step::make('Notice')->schema([
                Toggle::make('notice_enabled')->label('Show a notice')->live(),
                Radio::make('notice_tone')->label('Kind')->options(['info' => 'Information', 'warning' => 'Warning'])->default('info')->inline()
                    ->visible(fn (Get $get) => (bool) $get('notice_enabled')),
                Textarea::make('notice_text')->label('Notice')->rows(2)->maxLength(240)->required(fn (Get $get) => (bool) $get('notice_enabled'))
                    ->visible(fn (Get $get) => (bool) $get('notice_enabled')),
            ]),
            Step::make('Help and apps')->schema([
                TextInput::make('help_label')->label('Help link text')->maxLength(40),
                TextInput::make('help_url')->label('Help link')->maxLength(300)->placeholder('https://… or mailto:…')->rule(fn () => SiteLink::rule())
                    ->helperText('A web address or mailto:, blank hides the link.'),
                Toggle::make('apps_enabled')->label('Show app store badges')->live(),
                Grid::make(['default' => 1, 'md' => 2])->visible(fn (Get $get) => (bool) $get('apps_enabled'))->schema([
                    TextInput::make('play_store_url')->label('Google Play link')->url()->maxLength(300)->rule(fn () => SiteLink::rule()),
                    TextInput::make('app_store_url')->label('App Store link')->url()->maxLength(300)->rule(fn () => SiteLink::rule()),
                ]),
            ]),
        ];
    }

    /** @return list<Step> */
    public static function seoSteps(): array
    {
        return [
            Step::make('Search results')->schema([
                TextInput::make('title')->label('Home page title in search results')->required()->maxLength(70),
                Textarea::make('description')->label('Site description')->rows(3)->maxLength(170),
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('org_name')->label('Organisation’s legal name')->maxLength(120),
                    TextInput::make('lang')->label('Language of the site')->maxLength(6)->placeholder('en or en-IN')->rule('regex:/^[a-z]{2,3}(-[A-Z]{2})?$/'),
                ]),
            ]),
            Step::make('Sharing')->schema([
                self::image('share_image', 'Default share image')->helperText('1200 × 630 pixels.'),
                TextInput::make('x_handle')->label('X (Twitter) account')->prefix('@')->maxLength(16)->rule('regex:/^@?[A-Za-z0-9_]{1,15}$/'),
            ]),
            Step::make('Indexing')->schema([
                Toggle::make('allow_indexing')->label('Allow search engines to list the website'),
            ]),
            Step::make('Verification')->schema([
                Text::make('Paste each tool’s code or its whole <meta> tag.'),
                TextInput::make('verify_google')->label('Google Search Console')->maxLength(300),
                TextInput::make('verify_bing')->label('Bing Webmaster Tools')->maxLength(300),
                TextInput::make('verify_yandex')->label('Yandex Webmaster')->maxLength(300),
                TextInput::make('verify_pinterest')->label('Pinterest')->maxLength(300),
                TextInput::make('verify_facebook')->label('Meta (Facebook) domain verification')->maxLength(300),
            ]),
        ];
    }

    /** @return list<Step> */
    public static function marketingSteps(): array
    {
        $ids = [];
        foreach (SiteContent::TRACKERS as $key => $meta) {
            $ids[] = TextInput::make($key)->label($meta['label'])->placeholder($meta['example'])->maxLength(30)
                ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail) use ($key, $meta): void {
                    $value = trim((string) $value);
                    $value = $key === 'clarity_id' ? mb_strtolower($value) : mb_strtoupper($value);
                    if ($value !== '' && ! preg_match($meta['pattern'], $value)) {
                        $fail("That does not look like a {$meta['label']} identifier (e.g. {$meta['example']}).");
                    }
                });
        }

        return [
            Step::make('Analytics and ads')->schema([
                Text::make('Nothing loads until visitors accept cookies, when the banner asks.'),
                Grid::make(['default' => 1, 'md' => 2])->schema($ids),
            ]),
            Step::make('Cookie banner')->description('Consent before tracking (DPDP Act, GDPR)')->schema([
                Radio::make('consent')->label('Banner')->required()->default('ask')->options([
                    'ask' => 'Ask first: nothing loads until the visitor accepts (recommended)',
                    'notice' => 'Inform only: tools load straight away and the banner says so',
                    'off' => 'No banner (only if your lawyers agree)',
                ]),
                Textarea::make('consent_text')->label('Banner text')->rows(2)->maxLength(300),
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('consent_accept')->label('Accept button')->maxLength(24),
                    TextInput::make('consent_reject')->label('Decline button')->maxLength(24),
                    TextInput::make('consent_link_label')->label('Policy link text')->maxLength(40)->placeholder('Privacy policy'),
                    self::link('consent_link_url', 'Policy link'),
                ]),
            ]),
        ];
    }

    /** @return list<Component|Field> */
    public static function blogSettingsSchema(): array
    {
        return [
            Toggle::make('enabled')->label('The blog is on'),
            Grid::make(['default' => 1, 'md' => 2])->schema([
                TextInput::make('base')->label('Blog address')->prefix(url('/').'/')->required()->maxLength(30)->rule('regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'),
                TextInput::make('per_page')->label('Posts per page')->numeric()->minValue(3)->maxValue(24)->default(9),
                TextInput::make('eyebrow')->label('Small heading (and breadcrumb)')->maxLength(30),
                TextInput::make('title')->label('Heading')->maxLength(80),
                Textarea::make('intro')->label('Introduction')->rows(2)->maxLength(240)->columnSpan(['md' => 2]),
                Toggle::make('show_author')->label('Show the author on posts')->default(true),
            ]),
            Fieldset::make('Call to action under every post')->schema([
                TextInput::make('cta_heading')->label('Heading')->maxLength(100)->helperText('Blank: no call to action.'),
                Textarea::make('cta_text')->label('Text')->rows(2)->maxLength(200),
                TextInput::make('cta_label')->label('Button text')->maxLength(30),
                self::link('cta_url', 'Button link'),
            ])->columns(1),
        ];
    }

    /** @return list<Step> */
    public static function postSteps(bool $canPublish): array
    {
        return [
            Step::make('Post')->schema([
                TextInput::make('title')->label('Title')->required()->maxLength(160)->live(onBlur: true)
                    ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                        if (blank($get('slug'))) {
                            $set('slug', Str::slug((string) $state));
                        }
                    }),
                TextInput::make('slug')->label('Address')->prefix(fn () => url('/'.app(Website::class)->draft()->blogBase()).'/')->maxLength(120)
                    ->rule('regex:/^[a-z0-9]+(-[a-z0-9]+)*$/')->helperText('Lower-case words joined by hyphens, blank uses the title.'),
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('category')->label('Category')->maxLength(60)->datalist(fn () => app(Posts::class)->categoryNames())->placeholder('e.g. Payroll'),
                    TagsInput::make('tags')->label('Tags')->splitKeys(['Tab', ','])->placeholder('Add a tag'),
                    TextInput::make('author_name')->label('Author')->maxLength(80)->default(fn () => auth()->user()?->name),
                    TextInput::make('author_role')->label('Author’s role')->maxLength(80),
                ]),
                Textarea::make('excerpt')->label('Summary')->rows(2)->maxLength(400),
            ]),
            Step::make('Article')->schema([
                MarkdownEditor::make('body')->label('Article')->hiddenLabel()->maxLength(100000)
                    ->toolbarButtons(['bold', 'italic', 'strike', 'link', 'heading', 'blockquote', 'codeBlock', 'bulletList', 'orderedList', 'table', 'undo', 'redo'])
                    ->helperText('Use ## for headings, ![text](/media/key.jpg) for pictures.'),
            ]),
            Step::make('Picture and SEO')->schema([
                self::image('cover', 'Cover picture')->helperText('1200 × 630 pixels.'),
                TextInput::make('seo_title')->label('Title in search results')->maxLength(70)->helperText('Blank uses the post title.'),
                Textarea::make('seo_description')->label('Description in search results')->rows(2)->maxLength(170)->helperText('Blank uses the summary.'),
                Toggle::make('noindex')->label('Hide from search engines'),
            ]),
            Step::make('Publishing')->description($canPublish ? null : 'A manager publishes it')->schema([
                Radio::make('status')->label('Status')->options(['draft' => 'Draft: only the website team can preview it', 'published' => 'Published (on the date below)'])
                    ->default('draft')->required()->disabled(! $canPublish)->dehydrated($canPublish),
                DateTimePicker::make('published_at')->label('Publish date')->seconds(false)->native(false)
                    ->helperText('Blank publishes now, a future date schedules it.')->disabled(! $canPublish)->dehydrated($canPublish),
                Toggle::make('featured')->label('Feature it first on the blog page')->disabled(! $canPublish)->dehydrated($canPublish),
            ]),
        ];
    }

    /** @return list<Component|Field> */
    public static function redirectSchema(): array
    {
        return [
            TextInput::make('from')->label('Old address')->required()->maxLength(300)->placeholder('/old-page or /blog/2019/hello.html')->prefix(url('/')),
            self::link('to', 'Send visitors to', true)->helperText('/pricing or a full https:// address.'),
            Radio::make('code')->label('Kind')->options(['301' => 'Permanent (301): the page has moved for good', '302' => 'Temporary (302): it will come back'])->default('301')->required(),
            TextInput::make('note')->label('Note')->maxLength(120)->placeholder('Why, for the team'),
        ];
    }

    /** @return list<Component|Field> */
    public static function memberSchema(bool $creating): array
    {
        $roles = collect(WebsiteAccess::ROLES)->mapWithKeys(fn ($r, $key) => [$key => $r[0]])->all() + ['custom' => 'Custom'];

        return [
            Grid::make(['default' => 1, 'md' => 2])->schema([
                TextInput::make('name')->label('Name')->required()->maxLength(120),
                TextInput::make('email')->label('Work e-mail')->email()->required($creating)->maxLength(190)->disabled(! $creating)->dehydrated($creating)
                    ->helperText($creating ? null : 'To change it, remove them and invite the new address.'),
            ]),
            Radio::make('role')->label('Role')->options($roles)->required()->live()
                ->descriptions(collect(WebsiteAccess::ROLES)->mapWithKeys(fn ($r, $key) => [$key => $r[1]])->all() + ['custom' => 'Pick the permissions yourself.'])
                ->afterStateUpdated(fn (?string $state, Set $set) => isset(WebsiteAccess::ROLES[$state]) ? $set('permissions', WebsiteAccess::ROLES[$state][2]) : null),
            CheckboxList::make('permissions')->label('Permissions')->required()->live()
                ->options(collect(WebsiteAccess::CAPABILITIES)->mapWithKeys(fn ($c, $key) => [$key => $c[0]])->all())
                ->descriptions(collect(WebsiteAccess::CAPABILITIES)->mapWithKeys(fn ($c, $key) => [$key => $c[1]])->all())
                ->afterStateUpdated(fn (?array $state, Set $set) => $set('role', WebsiteAccess::roleFor((array) $state))),
        ];
    }

    /**
     * Form state back to the stored shape: Filament keys repeater and builder items by generated ids, the site stores lists.
     *
     * @param  array<mixed>  $state
     * @return array<mixed>
     */
    public static function clean(array $state): array
    {
        $isGenerated = fn ($key) => is_string($key) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $key);
        $out = [];
        foreach ($state as $key => $value) {
            $out[$key] = is_array($value) ? self::clean($value) : (is_string($value) ? trim($value) : $value);
        }
        if ($out !== [] && collect(array_keys($out))->every($isGenerated)) {
            return array_values($out);
        }

        return $out;
    }
}
