<?php

namespace App\Filament\Pages;

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\MultiFactor;
use App\Domain\Website\Enums\EnquiryStatus;
use App\Domain\Website\Enums\PostStatus;
use App\Domain\Website\Models\WebsiteEnquiry;
use App\Domain\Website\Models\WebsiteMedia;
use App\Domain\Website\Models\WebsitePost;
use App\Domain\Website\Models\WebsiteRevision;
use App\Domain\Website\Services\Enquiries;
use App\Domain\Website\Services\MediaLibrary;
use App\Domain\Website\Services\Posts;
use App\Domain\Website\Services\Website;
use App\Domain\Website\Services\WebsiteTeam;
use App\Domain\Website\Support\SeoChecks;
use App\Domain\Website\Support\SiteContent;
use App\Domain\Website\Support\SiteDefaults;
use App\Domain\Website\Support\WebsiteAccess;
use App\Filament\Support\Website\WebsiteForms;
use App\Support\Mail\MailFailures;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Platform → Public website (and the Website studio, App\Filament\Studio\Pages\WebsiteStudio): the CMS for the marketing
 * site. Pages and their sections, header menus, announcement, footer, site and brand, search engines and redirects,
 * tracking and consent are edited as one shared draft; Preview shows it as visitors would see it; Publish makes it live.
 * The blog's posts have their own draft → published lifecycle. Media holds the pictures; Enquiries the leads (with where
 * they came from); History restores an earlier version; Team (operators only) lets SEO, marketing and content people in.
 *
 * Every area and button follows the person's permissions (App\Domain\Website\Support\WebsiteAccess): platform operators
 * may do everything; a website team member only what their role allows.
 */
class PlatformWebsitePage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = 'Platform';

    protected static ?string $navigationLabel = 'Public website';

    protected static ?string $title = 'Public website';

    protected static ?string $slug = 'platform-website';

    protected static ?int $navigationSort = 11;

    protected string $view = 'filament.pages.platform-website';

    /** The open area of the editor (see areas()). */
    #[Url(as: 'area')]
    public string $area = 'pages';

    #[Url(as: 'enquiries')]
    public string $enquiryFilter = 'new';

    #[Url(as: 'posts')]
    public string $postFilter = 'all';

    public string $search = '';

    public static function canAccess(): bool
    {
        return WebsiteAccess::canEnter(auth()->user());
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $areas = $this->areas();
        if (! array_key_exists($this->area, $areas)) {
            $this->area = (string) array_key_first($areas);
        }
    }

    public function getHeader(): ?View
    {
        return view('filament.shell.empty');
    }

    /** Whether the signed-in person holds any of these permissions. */
    public function can(string ...$capabilities): bool
    {
        return WebsiteAccess::allowsAny(auth()->user(), $capabilities);
    }

    public function isOperator(): bool
    {
        return WebsiteAccess::isPlatformAdmin(auth()->user());
    }

    /** @return array<string, array{label: string, icon: string}> the areas this person may open, in order */
    public function areas(): array
    {
        $all = [
            'pages' => ['Pages', 'heroicon-o-document-duplicate', ['content', 'seo']],
            'blog' => ['Blog', 'heroicon-o-newspaper', ['blog', 'blog_publish', 'settings']],
            'media' => ['Media', 'heroicon-o-photo', ['content', 'blog', 'seo', 'settings']],
            'header' => ['Header and menus', 'heroicon-o-bars-3-bottom-left', ['content']],
            'announcement' => ['Announcement bar', 'heroicon-o-megaphone', ['content']],
            'footer' => ['Footer', 'heroicon-o-bars-3', ['content']],
            'seo' => ['Search engines', 'heroicon-o-magnifying-glass', ['seo']],
            'redirects' => ['Redirects', 'heroicon-o-arrows-right-left', ['seo']],
            'marketing' => ['Tracking and consent', 'heroicon-o-chart-bar', ['marketing']],
            'enquiries' => ['Enquiries', 'heroicon-o-inbox', ['leads']],
            'site' => ['Site and brand', 'heroicon-o-globe-alt', ['settings']],
            'legal' => ['Legal details', 'heroicon-o-scale', ['settings']],
            'sign_in' => ['Sign-in page', 'heroicon-o-key', null],
            'team' => ['Team', 'heroicon-o-user-group', null],
            'history' => ['History', 'heroicon-o-clock', ['publish']],
        ];
        $out = [];
        foreach ($all as $key => [$label, $icon, $needs]) {
            if ($needs === null ? $this->isOperator() : $this->can(...$needs)) {
                $out[$key] = ['label' => $label, 'icon' => $icon];
            }
        }

        return $out;
    }

    public function open(string $area): void
    {
        if (array_key_exists($area, $this->areas())) {
            $this->area = $area;
            $this->search = '';
        }
    }

    public function website(): Website
    {
        return app(Website::class);
    }

    public function draft(): SiteContent
    {
        return $this->website()->draft();
    }

    /** @return array{live: ?WebsiteRevision, draft: ?WebsiteRevision, changed: list<string>, enabled: bool} */
    public function status(): array
    {
        $website = $this->website();

        return ['live' => $website->live(), 'draft' => $website->draftRevision(), 'changed' => $website->changedAreas(), 'enabled' => $website->published()->enabled()];
    }

    public function areaChanged(string $area): bool
    {
        $label = Website::AREAS[$area === 'blog' ? 'blog' : $area] ?? null;

        return $label !== null && in_array($label, $this->status()['changed'], true);
    }

    /** @return Collection<int, WebsiteEnquiry> */
    public function enquiries(): Collection
    {
        return app(Enquiries::class)->list(EnquiryStatus::tryFrom($this->enquiryFilter));
    }

    public function newEnquiries(): int
    {
        return $this->can('leads') ? app(Enquiries::class)->newCount() : 0;
    }

    /** @return Collection<int, WebsiteRevision> */
    public function history(): Collection
    {
        return $this->website()->history();
    }

    /** @return Collection<int, WebsitePost> */
    public function posts(): Collection
    {
        return app(Posts::class)->forEditor($this->postFilter, $this->search !== '' ? $this->search : null);
    }

    /** @return Collection<int, WebsiteMedia> */
    public function media(): Collection
    {
        return app(MediaLibrary::class)->all($this->search !== '' ? $this->search : null);
    }

    /** @return Collection<int, User> */
    public function members(): Collection
    {
        return $this->isOperator() ? app(WebsiteTeam::class)->members() : collect();
    }

    /** @return array{score: int, total: int, issues: list<string>} */
    public function seo(array $page): array
    {
        return SeoChecks::page($this->draft(), $page);
    }

    public function previewUrl(string $slug = ''): string
    {
        return route('website.preview', $slug === '' ? [] : ['slug' => $slug]);
    }

    public function postPreviewUrl(WebsitePost $post): string
    {
        return $this->previewUrl($this->draft()->blogBase().'/'.$post->slug);
    }

    /** @param array<string, mixed> $page */
    public function blockSummary(array $page): string
    {
        $labels = collect((array) ($page['blocks'] ?? []))->map(fn ($b) => SiteDefaults::BLOCKS[$b['type'] ?? ''] ?? null)->filter()->values();

        return $labels->isEmpty() ? 'No sections yet' : $labels->countBy()->map(fn ($n, $label) => $n > 1 ? "{$label} ×{$n}" : $label)->implode(' · ');
    }

    // ------------------------------------------------------------------ Draft and publish

    public function previewAction(): Action
    {
        return Action::make('preview')->label('Preview')->icon(Heroicon::OutlinedEye)->color('gray')
            ->url(fn () => $this->previewUrl(), shouldOpenInNewTab: true);
    }

    public function publishAction(): Action
    {
        return Action::make('publish')->label('Publish')->icon(Heroicon::OutlinedRocketLaunch)->color('primary')
            ->authorize(fn () => $this->can('publish'))
            ->disabled(fn () => ! $this->website()->canPublish())
            ->tooltip(fn () => $this->website()->canPublish() ? null : 'Nothing to publish: no unpublished changes.')
            ->modalHeading('Publish the website')
            ->modalDescription(function () {
                $changed = $this->website()->changedAreas();
                $live = $this->website()->live() === null;

                return ($live ? 'First publish at '.url('/').'. ' : '')
                    .($changed === [] ? 'The draft matches the live site.' : 'Changed: '.implode(', ', $changed).'.');
            })
            ->schema([Textarea::make('note')->label('What changed (for the history)')->rows(2)->maxLength(500)])
            ->modalSubmitActionLabel('Publish now')
            ->action(function (array $data): void {
                $this->guard(fn () => $this->website()->publish(auth()->user(), $data['note'] ?? null), 'The website is published');
            });
    }

    public function discardAction(): Action
    {
        return Action::make('discard')->label('Discard draft')->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')
            ->authorize(fn () => $this->can('publish'))
            ->visible(fn () => $this->website()->draftRevision() !== null)
            ->requiresConfirmation()->modalHeading('Discard unpublished changes?')
            ->modalDescription('Every unpublished change is lost for good.')
            ->modalSubmitActionLabel('Discard changes')->modalIconColor('danger')
            ->action(fn () => $this->guard(fn () => $this->website()->discardDraft(auth()->user()), 'Draft discarded'));
    }

    public function restoreAction(): Action
    {
        return Action::make('restore')->label('Restore into draft')->icon(Heroicon::OutlinedArrowPath)->color('gray')->size('sm')
            ->authorize(fn () => $this->can('publish'))
            ->requiresConfirmation()->modalHeading('Restore this version into the draft?')
            ->modalDescription('The draft is replaced with this version.')
            ->action(function (array $arguments): void {
                $revision = WebsiteRevision::query()->findOrFail((int) ($arguments['revision'] ?? 0));
                $this->guard(fn () => $this->website()->restore($revision, auth()->user()), 'Restored into the draft — preview it, then publish');
            });
    }

    // ------------------------------------------------------------------ Areas

    public function editSiteAction(): Action
    {
        return $this->areaWizard('editSite', 'site', 'Site and brand', WebsiteForms::siteSteps())->authorize(fn () => $this->can('settings'));
    }

    public function editLegalAction(): Action
    {
        return $this->areaWizard('editLegal', 'legal', 'Legal details', WebsiteForms::legalSteps())->authorize(fn () => $this->can('settings'));
    }

    public function editAnnouncementAction(): Action
    {
        return Action::make('editAnnouncement')->label('Edit announcement')->icon(Heroicon::OutlinedPencilSquare)
            ->authorize(fn () => $this->can('content'))
            ->modalHeading('Announcement bar')->modalWidth(Width::ThreeExtraLarge)
            ->fillForm(fn () => $this->draft()->section('announcement'))
            ->schema(WebsiteForms::announcementSchema())
            ->action(fn (array $data) => $this->saveArea('announcement', $data));
    }

    public function editHeaderAction(): Action
    {
        return Action::make('editHeader')->label('Header buttons')->icon(Heroicon::OutlinedCursorArrowRays)->color('gray')
            ->authorize(fn () => $this->can('content'))
            ->modalHeading('Header buttons')->modalWidth(Width::TwoExtraLarge)
            ->fillForm(fn () => $this->draft()->section('header'))
            ->schema(WebsiteForms::headerButtonsSchema())
            ->action(function (array $data): void {
                $header = $this->draft()->section('header');
                $this->saveArea('header', ['sign_in_label' => $data['sign_in_label'] ?? '', 'cta_label' => $data['cta_label'] ?? '', 'cta_url' => $data['cta_url'] ?? ''] + $header);
            });
    }

    public function editFooterAction(): Action
    {
        return $this->areaWizard('editFooter', 'footer', 'Footer', WebsiteForms::footerSteps())->authorize(fn () => $this->can('content'));
    }

    public function editSignInAction(): Action
    {
        return $this->areaWizard('editSignIn', 'sign_in', 'Sign-in page', WebsiteForms::signInSteps())->authorize(fn () => $this->isOperator());
    }

    public function editSeoAction(): Action
    {
        return $this->areaWizard('editSeo', 'seo', 'Search engines and sharing', WebsiteForms::seoSteps())->authorize(fn () => $this->can('seo'));
    }

    public function editMarketingAction(): Action
    {
        return $this->areaWizard('editMarketing', 'marketing', 'Tracking and consent', WebsiteForms::marketingSteps())->authorize(fn () => $this->can('marketing'));
    }

    public function editBlogSettingsAction(): Action
    {
        return Action::make('editBlogSettings')->label('Blog settings')->icon(Heroicon::OutlinedCog6Tooth)->color('gray')
            ->authorize(fn () => $this->can('settings'))
            ->modalHeading('Blog settings')->modalWidth(Width::ThreeExtraLarge)
            ->fillForm(fn () => $this->draft()->blog())
            ->schema(WebsiteForms::blogSettingsSchema())
            ->action(fn (array $data) => $this->saveArea('blog', $data));
    }

    // ------------------------------------------------------------------ Menus

    public function addMenuAction(): Action
    {
        return Action::make('addMenu')->label('Add menu')->icon(Heroicon::OutlinedPlus)
            ->authorize(fn () => $this->can('content'))
            ->modalHeading('New menu')->slideOver()->modalWidth(Width::FourExtraLarge)
            ->fillForm(['feature' => ['enabled' => false], 'columns' => []])
            ->steps(WebsiteForms::menuSteps())
            ->action(fn (array $data) => $this->guard(fn () => $this->website()->saveMenu(null, WebsiteForms::clean($data), auth()->user()), 'Menu added to the draft'));
    }

    public function editMenuAction(): Action
    {
        return Action::make('editMenu')->label('Edit')->icon(Heroicon::OutlinedPencilSquare)->size('sm')->color('gray')
            ->authorize(fn () => $this->can('content'))
            ->modalHeading(fn (array $arguments) => 'Menu: '.($this->menu($arguments)['label'] ?? ''))->slideOver()->modalWidth(Width::FourExtraLarge)
            ->fillForm(fn (array $arguments) => $this->menu($arguments) + ['feature' => ['enabled' => false]])
            ->steps(WebsiteForms::menuSteps())
            ->action(fn (array $data, array $arguments) => $this->guard(fn () => $this->website()->saveMenu((int) $arguments['index'], WebsiteForms::clean($data), auth()->user()), 'Menu saved to the draft'));
    }

    public function moveMenuAction(): Action
    {
        return Action::make('moveMenu')->iconButton()->icon(fn (array $arguments) => ($arguments['by'] ?? 1) < 0 ? Heroicon::OutlinedArrowUp : Heroicon::OutlinedArrowDown)
            ->authorize(fn () => $this->can('content'))
            ->label(fn (array $arguments) => ($arguments['by'] ?? 1) < 0 ? 'Move up' : 'Move down')->color('gray')->size('sm')
            ->action(fn (array $arguments) => $this->guard(fn () => $this->website()->moveMenu((int) $arguments['index'], (int) $arguments['by'] < 0 ? -1 : 1, auth()->user()), null));
    }

    public function deleteMenuAction(): Action
    {
        return Action::make('deleteMenu')->iconButton()->icon(Heroicon::OutlinedTrash)->label('Remove menu')->color('danger')->size('sm')
            ->authorize(fn () => $this->can('content'))
            ->requiresConfirmation()->modalHeading(fn (array $arguments) => 'Remove the "'.($this->menu($arguments)['label'] ?? '').'" menu?')
            ->action(fn (array $arguments) => $this->guard(fn () => $this->website()->deleteMenu((int) $arguments['index'], auth()->user()), 'Menu removed from the draft'));
    }

    // ------------------------------------------------------------------ Pages

    public function addPageAction(): Action
    {
        return Action::make('addPage')->label('Add page')->icon(Heroicon::OutlinedPlus)
            ->authorize(fn () => $this->can('content'))
            ->modalHeading('New page')->slideOver()->modalWidth(Width::FiveExtraLarge)
            ->fillForm(['status' => 'published', 'blocks' => [
                ['type' => 'hero', 'data' => ['tone' => 'ink', 'visual' => 'orbit', 'title' => '', 'chips' => []]],
                ['type' => 'cta', 'data' => ['heading' => 'See it with your own policies', 'primary_label' => 'Book a demo', 'primary_url' => '/contact']],
            ]])
            ->steps(fn () => $this->pageSteps())
            ->action(fn (array $data) => $this->guard(fn () => $this->website()->savePage(null, $this->pageData($data, []), auth()->user()), 'Page added to the draft'));
    }

    /** Owner, 2026-11-29: pages HumIQ ships with that this site lacks (new tools such as the income tax calculator). */
    public function addFromLibraryAction(): Action
    {
        return Action::make('addFromLibrary')->label('Add from library')->icon(Heroicon::OutlinedSquaresPlus)->color('gray')
            ->authorize(fn () => $this->can('content'))
            ->visible(fn () => $this->website()->libraryPages() !== [])
            ->badge(fn () => count(array_intersect(SiteDefaults::NEW_IN_LIBRARY, array_keys($this->website()->libraryPages()))) ?: null)
            ->modalHeading('Add pages from the library')->modalWidth(Width::TwoExtraLarge)
            ->fillForm(fn () => ['slugs' => array_values(array_intersect(SiteDefaults::NEW_IN_LIBRARY, array_keys($this->website()->libraryPages()))), 'links' => true])
            ->schema(fn () => [
                CheckboxList::make('slugs')->label('Pages')->required()->bulkToggleable()->columns(1)
                    ->options(fn () => collect($this->website()->libraryPages())->mapWithKeys(fn (string $title, string $slug) => [$slug => $title])->all())
                    ->descriptions(fn () => collect($this->website()->libraryPages())->mapWithKeys(fn (string $title, string $slug) => [$slug => '/'.$slug.(in_array($slug, SiteDefaults::NEW_IN_LIBRARY, true) ? ' · new' : '')])->all()),
                Toggle::make('links')->label('Also link them where pages of their kind are listed'),
            ])
            ->action(fn (array $data) => $this->guard(fn () => $this->website()->addLibraryPages((array) ($data['slugs'] ?? []), auth()->user(), (bool) ($data['links'] ?? false)), 'Pages added to the draft'));
    }

    public function editPageAction(): Action
    {
        return Action::make('editPage')->label('Edit')->icon(Heroicon::OutlinedPencilSquare)->size('sm')->color('gray')
            ->authorize(fn () => $this->can('content'))
            ->modalHeading(fn (array $arguments) => 'Page: '.($this->page($arguments)['title'] ?? ''))->slideOver()->modalWidth(Width::FiveExtraLarge)
            ->fillForm(fn (array $arguments) => WebsiteForms::fillPage($this->page($arguments)) + ['redirect_old' => true])
            ->steps(fn () => $this->pageSteps(editing: true))
            ->action(function (array $data, array $arguments): void {
                $original = $this->page($arguments);
                $redirect = (bool) ($data['redirect_old'] ?? false);
                unset($data['redirect_old']);
                $this->guard(fn () => $this->website()->savePage((string) $arguments['slug'], $this->pageData($data, $original), auth()->user(), $redirect), 'Page saved to the draft');
            });
    }

    /** SEO-only editing of a page (its search and sharing fields), for people with the SEO permission. */
    public function editPageSeoAction(): Action
    {
        return Action::make('editPageSeo')->iconButton()->icon(Heroicon::OutlinedMagnifyingGlass)->label('Search and sharing')->color('gray')->size('sm')
            ->authorize(fn () => $this->can('seo'))
            ->modalHeading(fn (array $arguments) => 'Search and sharing: '.($this->page($arguments)['title'] ?? ''))->modalWidth(Width::ThreeExtraLarge)
            ->fillForm(fn (array $arguments) => $this->page($arguments))
            ->schema(WebsiteForms::pageSeoSchema())
            ->action(function (array $data, array $arguments): void {
                $page = $this->page($arguments);
                foreach (self::SEO_FIELDS as $field) {
                    $page[$field] = $data[$field] ?? null;
                }
                $page = WebsiteForms::clean($page);
                $this->guard(fn () => $this->website()->savePage((string) $arguments['slug'], $page, auth()->user()), 'Search settings saved to the draft');
            });
    }

    public function duplicatePageAction(): Action
    {
        return Action::make('duplicatePage')->iconButton()->icon(Heroicon::OutlinedDocumentDuplicate)->label('Duplicate')->color('gray')->size('sm')
            ->authorize(fn () => $this->can('content'))
            ->modalHeading('Duplicate page')->modalWidth(Width::Large)
            ->fillForm(fn (array $arguments) => ['title' => ($this->page($arguments)['title'] ?? 'Page').' (copy)', 'slug' => trim(($arguments['slug'] ?: 'home').'-copy', '/')])
            ->schema(fn () => array_slice(WebsiteForms::pageSteps()[0]->getChildComponents(), 0, 2))
            ->action(function (array $data, array $arguments): void {
                $page = $this->page($arguments);
                $page['title'] = $data['title'];
                $page['slug'] = $data['slug'];
                $page['status'] = 'hidden';
                $this->guard(fn () => $this->website()->savePage(null, $page, auth()->user()), 'Copy added to the draft as a hidden page');
            });
    }

    public function deletePageAction(): Action
    {
        return Action::make('deletePage')->iconButton()->icon(Heroicon::OutlinedTrash)->label('Remove page')->color('danger')->size('sm')
            ->authorize(fn () => $this->can('content'))
            ->visible(fn (array $arguments) => ($arguments['slug'] ?? '') !== '')
            ->modalHeading(fn (array $arguments) => 'Remove "'.($this->page($arguments)['title'] ?? '').'"?')
            ->modalDescription('Menu and footer links to it stay.')
            ->schema([
                TextInput::make('redirect_to')->label('Send visitors of the old address to (recommended)')->placeholder('/ or /pricing')->maxLength(300)
                    ->helperText('Blank shows "page not found"'),
            ])
            ->modalSubmitActionLabel('Remove page')->color('danger')
            ->action(fn (array $data, array $arguments) => $this->guard(fn () => $this->website()->deletePage((string) $arguments['slug'], auth()->user(), $data['redirect_to'] ?? null), 'Page removed from the draft'));
    }

    // ------------------------------------------------------------------ Redirects

    public function addRedirectAction(): Action
    {
        return Action::make('addRedirect')->label('Add redirect')->icon(Heroicon::OutlinedPlus)
            ->authorize(fn () => $this->can('seo'))
            ->modalHeading('New redirect')->modalWidth(Width::TwoExtraLarge)
            ->schema(WebsiteForms::redirectSchema())
            ->action(fn (array $data) => $this->guard(fn () => $this->website()->saveRedirect(null, $data, auth()->user()), 'Redirect added to the draft'));
    }

    public function editRedirectAction(): Action
    {
        return Action::make('editRedirect')->label('Edit')->icon(Heroicon::OutlinedPencilSquare)->size('sm')->color('gray')
            ->authorize(fn () => $this->can('seo'))
            ->modalHeading('Redirect')->modalWidth(Width::TwoExtraLarge)
            ->fillForm(fn (array $arguments) => ['code' => '301'] + (array) ($this->draft()->redirects()[(int) ($arguments['index'] ?? -1)] ?? []))
            ->schema(WebsiteForms::redirectSchema())
            ->action(fn (array $data, array $arguments) => $this->guard(fn () => $this->website()->saveRedirect((int) $arguments['index'], $data, auth()->user()), 'Redirect saved to the draft'));
    }

    public function deleteRedirectAction(): Action
    {
        return Action::make('deleteRedirect')->iconButton()->icon(Heroicon::OutlinedTrash)->label('Remove redirect')->color('danger')->size('sm')
            ->authorize(fn () => $this->can('seo'))
            ->requiresConfirmation()->modalHeading('Remove this redirect?')
            ->action(fn (array $arguments) => $this->guard(fn () => $this->website()->deleteRedirect((int) $arguments['index'], auth()->user()), 'Redirect removed from the draft'));
    }

    // ------------------------------------------------------------------ Media

    public function uploadMediaAction(): Action
    {
        return Action::make('uploadMedia')->label('Upload pictures')->icon(Heroicon::OutlinedArrowUpTray)
            ->authorize(fn () => $this->can('content', 'blog', 'seo', 'settings'))
            ->modalHeading('Upload pictures')->modalWidth(Width::TwoExtraLarge)
            ->schema(WebsiteForms::uploadSchema())
            ->modalSubmitActionLabel('Upload')
            ->action(function (array $data): void {
                try {
                    $keys = WebsiteForms::storeUploads($data);
                    Notification::make()->success()->title(count($keys).' '.str('picture')->plural(count($keys)).' added to Media')->send();
                } catch (InvalidArgumentException $e) {
                    Notification::make()->danger()->title('Not uploaded')->body($e->getMessage())->persistent()->send();
                }
            });
    }

    public function editMediaAction(): Action
    {
        return Action::make('editMedia')->label('Details')->icon(Heroicon::OutlinedPencilSquare)->size('sm')->color('gray')
            ->authorize(fn () => $this->can('content', 'blog', 'seo', 'settings'))
            ->modalHeading('Picture details')->modalWidth(Width::TwoExtraLarge)
            ->fillForm(fn (array $arguments) => WebsiteMedia::query()->find((int) ($arguments['media'] ?? 0))?->only(['title', 'alt']) ?? [])
            ->schema([
                TextInput::make('title')->label('Title')->required()->maxLength(160),
                TextInput::make('alt')->label('Alt text')->maxLength(250),
            ])
            ->action(function (array $data, array $arguments): void {
                $media = WebsiteMedia::query()->findOrFail((int) $arguments['media']);
                app(MediaLibrary::class)->update($media, (string) $data['title'], $data['alt'] ?? null, auth()->user());
                Notification::make()->success()->title('Picture details saved')->send();
            });
    }

    public function deleteMediaAction(): Action
    {
        return Action::make('deleteMedia')->iconButton()->icon(Heroicon::OutlinedTrash)->label('Delete picture')->color('danger')->size('sm')
            ->authorize(fn () => $this->can('content', 'blog', 'seo', 'settings'))
            ->requiresConfirmation()->modalHeading('Delete this picture?')
            ->modalDescription('This cannot be undone.')
            ->action(function (array $arguments): void {
                $media = WebsiteMedia::query()->findOrFail((int) $arguments['media']);
                $this->guard(fn () => app(MediaLibrary::class)->delete($media, auth()->user()), 'Picture deleted');
            });
    }

    // ------------------------------------------------------------------ Blog posts

    public function addPostAction(): Action
    {
        return Action::make('addPost')->label('New post')->icon(Heroicon::OutlinedPlus)
            ->authorize(fn () => $this->can('blog', 'blog_publish'))
            ->modalHeading('New blog post')->slideOver()->modalWidth(Width::FiveExtraLarge)
            ->fillForm(['status' => 'draft', 'author_name' => auth()->user()?->name])
            ->steps(fn () => WebsiteForms::postSteps($this->can('blog_publish')))
            ->action(fn (array $data) => $this->guard(fn () => app(Posts::class)->save(null, $this->postData($data), auth()->user()), 'Post saved'));
    }

    public function editPostAction(): Action
    {
        return Action::make('editPost')->label('Edit')->icon(Heroicon::OutlinedPencilSquare)->size('sm')->color('gray')
            ->authorize(fn () => $this->can('blog', 'blog_publish'))
            ->visible(fn (array $arguments) => $this->canEditPost($this->post($arguments)))
            ->modalHeading(fn (array $arguments) => 'Post: '.($this->post($arguments)?->title ?? ''))->slideOver()->modalWidth(Width::FiveExtraLarge)
            ->fillForm(fn (array $arguments) => ($post = $this->post($arguments)) ? $post->only(['title', 'slug', 'excerpt', 'body', 'cover', 'category', 'tags', 'author_name', 'author_role', 'featured', 'seo_title', 'seo_description', 'noindex'])
                + ['status' => $post->status->value, 'published_at' => $post->published_at?->format('Y-m-d H:i')] : [])
            ->steps(fn () => WebsiteForms::postSteps($this->can('blog_publish')))
            ->action(function (array $data, array $arguments): void {
                $post = $this->post($arguments) ?? abort(404);
                abort_unless($this->canEditPost($post), 403);
                $this->guard(fn () => app(Posts::class)->save($post, $this->postData($data, $post), auth()->user()), 'Post saved');
            });
    }

    public function publishPostAction(): Action
    {
        return Action::make('publishPost')->label(fn (array $arguments) => $this->post($arguments)?->status === PostStatus::Published ? 'Unpublish' : 'Publish')
            ->icon(fn (array $arguments) => $this->post($arguments)?->status === PostStatus::Published ? Heroicon::OutlinedEyeSlash : Heroicon::OutlinedRocketLaunch)
            ->size('sm')->color('gray')
            ->authorize(fn () => $this->can('blog_publish'))
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments) => $this->post($arguments)?->status === PostStatus::Published ? 'Take this post down?' : 'Publish this post?')
            ->modalDescription(fn (array $arguments) => $this->post($arguments)?->status === PostStatus::Published
                ? 'It leaves the blog straight away.'
                : 'It shows now or on its scheduled date, if the blog is on.')
            ->action(function (array $arguments): void {
                $post = $this->post($arguments) ?? abort(404);
                $to = $post->status === PostStatus::Published ? PostStatus::Draft : PostStatus::Published;
                $this->guard(fn () => app(Posts::class)->setStatus($post, $to, auth()->user()), $to === PostStatus::Published ? 'Post published' : 'Post moved back to draft');
            });
    }

    public function duplicatePostAction(): Action
    {
        return Action::make('duplicatePost')->iconButton()->icon(Heroicon::OutlinedDocumentDuplicate)->label('Duplicate')->color('gray')->size('sm')
            ->authorize(fn () => $this->can('blog', 'blog_publish'))
            ->action(function (array $arguments): void {
                $post = $this->post($arguments) ?? abort(404);
                $this->guard(fn () => app(Posts::class)->duplicate($post, auth()->user()), 'Copy saved as a draft');
            });
    }

    public function deletePostAction(): Action
    {
        return Action::make('deletePost')->iconButton()->icon(Heroicon::OutlinedTrash)->label('Delete post')->color('danger')->size('sm')
            ->authorize(fn () => $this->can('blog_publish'))
            ->requiresConfirmation()->modalHeading(fn (array $arguments) => 'Delete “'.($this->post($arguments)?->title ?? '').'”?')
            ->modalDescription('Deleted for good, so add a redirect if it was published.')
            ->action(function (array $arguments): void {
                $post = $this->post($arguments) ?? abort(404);
                $this->guard(fn () => app(Posts::class)->delete($post, auth()->user()), 'Post deleted');
            });
    }

    public function filterPosts(string $filter): void
    {
        $this->postFilter = in_array($filter, ['all', 'draft', 'scheduled', 'published'], true) ? $filter : 'all';
    }

    // ------------------------------------------------------------------ Enquiries

    public function enquiryStatusAction(): Action
    {
        return Action::make('enquiryStatus')->label('Update')->icon(Heroicon::OutlinedCheckCircle)->color('gray')->size('sm')
            ->authorize(fn () => $this->can('leads'))
            ->modalHeading('Update enquiry')->modalWidth(Width::Medium)
            ->fillForm(fn (array $arguments) => ['status' => WebsiteEnquiry::query()->find((int) $arguments['enquiry'])?->status?->value ?? 'new'])
            ->schema([Radio::make('status')->label('Status')->options(collect(EnquiryStatus::cases())->mapWithKeys(fn (EnquiryStatus $s) => [$s->value => $s->label()])->all())->required()])
            ->action(function (array $data, array $arguments): void {
                $enquiry = WebsiteEnquiry::query()->findOrFail((int) $arguments['enquiry']);
                app(Enquiries::class)->setStatus($enquiry, EnquiryStatus::from((string) $data['status']), auth()->user());
                Notification::make()->success()->title('Enquiry updated')->send();
            });
    }

    /** Erase an enquiry, e.g. when the person asks for their details to be deleted (the Privacy Policy promises this). */
    public function eraseEnquiryAction(): Action
    {
        return Action::make('eraseEnquiry')->label('Delete')->icon(Heroicon::OutlinedTrash)->color('danger')->size('sm')->iconButton()
            ->tooltip('Delete this enquiry')
            ->authorize(fn () => $this->can('leads'))
            ->requiresConfirmation()->modalHeading('Delete this enquiry for good?')
            ->modalDescription('This cannot be undone, and only the number and reason are kept.')
            ->schema([Textarea::make('reason')->label('Reason')->required()->rows(2)->maxLength(300)->placeholder('e.g. The visitor asked us to delete their details')])
            ->action(function (array $data, array $arguments): void {
                $enquiry = WebsiteEnquiry::query()->findOrFail((int) $arguments['enquiry']);
                app(Enquiries::class)->erase($enquiry, (string) $data['reason'], auth()->user());
                Notification::make()->success()->title('Enquiry deleted')->send();
            });
    }

    public function exportEnquiriesAction(): Action
    {
        return Action::make('exportEnquiries')->label('Export CSV')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
            ->authorize(fn () => $this->can('leads'))
            ->action(function (): StreamedResponse {
                $status = EnquiryStatus::tryFrom($this->enquiryFilter);
                $csv = app(Enquiries::class)->csv($status, auth()->user());

                return response()->streamDownload(fn () => print ($csv), 'website-enquiries-'.($status?->value ?? 'all').'-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
            });
    }

    public function filterEnquiries(string $status): void
    {
        $this->enquiryFilter = in_array($status, ['new', 'contacted', 'closed', 'all'], true) ? $status : 'new';
    }

    // ------------------------------------------------------------------ Team (platform operators only)

    public function inviteMemberAction(): Action
    {
        return Action::make('inviteMember')->label('Invite member')->icon(Heroicon::OutlinedUserPlus)
            ->authorize(fn () => $this->isOperator())
            ->modalHeading('Invite to the website team')
            ->modalDescription('They sign in at '.url('/studio').' with an authenticator app.')
            ->modalWidth(Width::ThreeExtraLarge)
            ->fillForm(['role' => 'editor', 'permissions' => WebsiteAccess::ROLES['editor'][2], 'send' => 'email'])
            ->schema([
                ...WebsiteForms::memberSchema(creating: true),
                Radio::make('send')->label('Send by')->options(['email' => 'E-mail', 'link' => 'Link to copy'])->inline()->required(),
            ])
            ->modalSubmitActionLabel('Invite')
            ->action(function (array $data): void {
                $byLink = ($data['send'] ?? 'email') === 'link';
                $member = null;
                try {
                    $sent = app(MailFailures::class)->sent(function () use ($data, $byLink, &$member): void {
                        $member = app(WebsiteTeam::class)->invite((string) $data['name'], (string) $data['email'], (array) ($data['permissions'] ?? []), auth()->user(), sendEmail: ! $byLink);
                    });
                } catch (InvalidArgumentException $e) {
                    Notification::make()->danger()->title($e->getMessage())->persistent()->send();

                    return;
                }
                if ($sent && ! $byLink) {
                    Notification::make()->success()->title('Invitation sent')->send();

                    return;
                }
                // Asked for a link, or the e-mail did not go out ("Mail could not be sent." is already on screen).
                $this->showInvitationLink($member);
            });
    }

    /** A new invitation link to copy, for an invited member (e-mail not working, or quicker by chat). */
    public function copyInviteLinkAction(): Action
    {
        return Action::make('copyInviteLink')->label('Copy link')->icon(Heroicon::OutlinedLink)->size('sm')->color('gray')
            ->authorize(fn () => $this->isOperator())
            ->visible(fn (array $arguments) => $this->member($arguments)?->status === UserStatus::Invited)
            ->requiresConfirmation()->modalIcon(Heroicon::OutlinedLink)
            ->modalHeading(fn (array $arguments) => 'Invitation link for '.($this->member($arguments)?->name ?? ''))
            ->modalDescription('The earlier link stops working.')
            ->modalSubmitActionLabel('Make link')
            ->action(fn (array $arguments) => $this->showInvitationLink($this->member($arguments) ?? abort(404)));
    }

    public function invitationLinkShownAction(): Action
    {
        return Action::make('invitationLinkShown')
            ->authorize(fn () => $this->isOperator())
            ->modalHeading(fn (array $arguments) => 'Invitation link for '.($arguments['name'] ?? ''))
            ->modalWidth(Width::Large)
            ->modalContent(fn (array $arguments) => view('filament.partials.invitation-link', [
                'link' => (string) ($arguments['link'] ?? ''), 'email' => (string) ($arguments['email'] ?? ''), 'hours' => WebsiteTeam::invitationHours(),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Done');
    }

    private function showInvitationLink(User $member): void
    {
        try {
            $link = app(WebsiteTeam::class)->invitationLink($member, auth()->user());
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return;
        }
        $this->replaceMountedAction('invitationLinkShown', ['link' => $link, 'name' => $member->name, 'email' => $member->email]);
    }

    public function editMemberAction(): Action
    {
        return Action::make('editMember')->label('Edit')->icon(Heroicon::OutlinedPencilSquare)->size('sm')->color('gray')
            ->authorize(fn () => $this->isOperator())
            ->modalHeading(fn (array $arguments) => 'Team member: '.($this->member($arguments)?->name ?? ''))->modalWidth(Width::ThreeExtraLarge)
            ->fillForm(fn (array $arguments) => ($m = $this->member($arguments)) ? ['name' => $m->name, 'email' => $m->email, 'role' => $m->website_role, 'permissions' => (array) $m->website_permissions] : [])
            ->schema(WebsiteForms::memberSchema(creating: false))
            ->action(function (array $data, array $arguments): void {
                $member = $this->member($arguments) ?? abort(404);
                $this->guard(fn () => app(WebsiteTeam::class)->update($member, (string) $data['name'], (array) ($data['permissions'] ?? []), auth()->user()), 'Member saved');
            });
    }

    public function resendInviteAction(): Action
    {
        return Action::make('resendInvite')->label('Resend invitation')->icon(Heroicon::OutlinedEnvelope)->size('sm')->color('gray')
            ->authorize(fn () => $this->isOperator())
            ->visible(fn (array $arguments) => $this->member($arguments)?->status === UserStatus::Invited)
            ->requiresConfirmation()->modalDescription('The earlier link stops working.')
            ->action(function (array $arguments): void {
                $member = $this->member($arguments) ?? abort(404);
                $this->guard(fn () => app(WebsiteTeam::class)->sendInvitation($member, auth()->user()), 'Invitation sent again');
            });
    }

    public function suspendMemberAction(): Action
    {
        return Action::make('suspendMember')->label(fn (array $arguments) => $this->member($arguments)?->status === UserStatus::Suspended ? 'Let back in' : 'Suspend')
            ->icon(Heroicon::OutlinedNoSymbol)->size('sm')->color('gray')
            ->authorize(fn () => $this->isOperator())
            ->requiresConfirmation()
            ->modalDescription(fn (array $arguments) => $this->member($arguments)?->status === UserStatus::Suspended ? 'They can sign in to the studio again.' : 'They are signed out and cannot sign in.')
            ->action(function (array $arguments): void {
                $member = $this->member($arguments) ?? abort(404);
                $suspend = $member->status !== UserStatus::Suspended;
                $this->guard(fn () => app(WebsiteTeam::class)->setSuspended($member, $suspend, auth()->user()), $suspend ? 'Member suspended' : 'Member can sign in again');
            });
    }

    /** Turn multi-factor authentication off for one member (password only at /studio), or back on (MultiFactor::turnOff/turnOn). */
    public function memberMfaAction(): Action
    {
        $off = fn (array $arguments): bool => (bool) $this->member($arguments)?->mfaTurnedOff();

        return Action::make('memberMfa')->label(fn (array $arguments) => $off($arguments) ? 'Turn on MFA' : 'Turn off MFA')
            ->icon(fn (array $arguments) => $off($arguments) ? Heroicon::OutlinedLockClosed : Heroicon::OutlinedLockOpen)->size('sm')->color('gray')
            ->authorize(fn () => $this->isOperator())
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments) => ($off($arguments) ? 'Turn on' : 'Turn off').' multi-factor authentication for '.($this->member($arguments)?->name ?? '').'?')
            ->modalDescription(fn (array $arguments) => $off($arguments) ? 'They set up an authenticator app at their next sign-in.' : 'They sign in to the studio with their password only.')
            ->schema(fn (array $arguments) => $off($arguments) ? [] : [Textarea::make('reason')->label('Reason')->required()->minLength(5)->maxLength(500)])
            ->action(function (array $data, array $arguments): void {
                $member = $this->member($arguments) ?? abort(404);
                $mfa = app(MultiFactor::class);
                $member->mfaTurnedOff()
                    ? $this->guard(fn () => $mfa->turnOn($member, auth()->user()), 'Multi-factor authentication turned on')
                    : $this->guard(fn () => $mfa->turnOff($member, (string) $data['reason'], auth()->user()), 'Multi-factor authentication turned off');
            });
    }

    public function removeMemberAction(): Action
    {
        return Action::make('removeMember')->iconButton()->icon(Heroicon::OutlinedUserMinus)->label('Remove from team')->color('danger')->size('sm')
            ->authorize(fn () => $this->isOperator())
            ->requiresConfirmation()->modalHeading(fn (array $arguments) => 'Remove '.($this->member($arguments)?->name ?? '').' from the team?')
            ->modalDescription('They can come back only with another e-mail address.')
            ->action(function (array $arguments): void {
                $member = $this->member($arguments) ?? abort(404);
                $this->guard(fn () => app(WebsiteTeam::class)->remove($member, auth()->user()), 'Removed from the team');
            });
    }

    // ------------------------------------------------------------------ Helpers

    /** The page fields only someone with the SEO permission may change. */
    private const SEO_FIELDS = ['seo_title', 'seo_description', 'share_image', 'canonical', 'noindex', 'hide_from_sitemap'];

    /** @return list<Step> the page wizard; without the SEO permission there is no "Search and sharing" step */
    private function pageSteps(bool $editing = false): array
    {
        return WebsiteForms::pageSteps($editing, $this->can('seo'));
    }

    /** @param list<Step> $steps */
    private function areaWizard(string $name, string $area, string $heading, array $steps): Action
    {
        return Action::make($name)->label('Edit')->icon(Heroicon::OutlinedPencilSquare)
            ->modalHeading($heading)->modalWidth(Width::ThreeExtraLarge)
            ->fillForm(fn () => $this->draft()->section($area))
            ->steps($steps)
            ->action(fn (array $data) => $this->saveArea($area, $data));
    }

    private function saveArea(string $area, array $data): void
    {
        $this->guard(fn () => $this->website()->saveArea($area, WebsiteForms::clean($data), auth()->user()), (Website::AREAS[$area] ?? 'Changes').' saved to the draft');
    }

    /** @return array<string, mixed> */
    private function menu(array $arguments): array
    {
        return (array) ($this->draft()->section('header')['menus'][(int) ($arguments['index'] ?? -1)] ?? []);
    }

    /** @return array<string, mixed> */
    private function page(array $arguments): array
    {
        return $this->draft()->page((string) ($arguments['slug'] ?? ''), includeHidden: true) ?? [];
    }

    private function post(array $arguments): ?WebsitePost
    {
        return WebsitePost::query()->find((int) ($arguments['post'] ?? 0));
    }

    private function member(array $arguments): ?User
    {
        $member = User::query()->find((int) ($arguments['member'] ?? 0));

        return WebsiteAccess::isMember($member) ? $member : null;
    }

    /** Writers edit drafts; published and scheduled posts need the publish permission. */
    private function canEditPost(?WebsitePost $post): bool
    {
        return $post !== null && ($this->can('blog_publish') || ($this->can('blog') && $post->status === PostStatus::Draft));
    }

    /**
     * Form state back to a stored page; fields the person may not change are kept from the original.
     *
     * @return array<string, mixed>
     */
    private function pageData(array $data, array $original): array
    {
        $data = WebsiteForms::clean($data);
        $data['slug'] = trim(mb_strtolower((string) ($data['slug'] ?? '')), '/');
        $data['blocks'] = array_values(array_filter((array) ($data['blocks'] ?? []), fn ($b) => is_array($b) && array_key_exists($b['type'] ?? '', SiteDefaults::BLOCKS)));
        // A calculator's own figures go back into the shape of its rule (WebsiteForms::calculatorFigures).
        $data = WebsiteForms::storePage($data);
        if (! $this->can('seo')) {
            foreach (self::SEO_FIELDS as $field) {
                if (array_key_exists($field, $original)) {
                    $data[$field] = $original[$field];
                } else {
                    unset($data[$field]);
                }
            }
        }

        return $data;
    }

    /** @return array<string, mixed> post form state; without the SEO permission a post's SEO fields stay as they were */
    private function postData(array $data, ?WebsitePost $post = null): array
    {
        if (! $this->can('blog_publish')) {
            $data['status'] = $post?->status->value ?? 'draft';
            $data['published_at'] = $post?->published_at?->format('Y-m-d H:i:s');
            $data['featured'] = $post?->featured ?? false;
        }
        if (! $this->can('seo') && $post !== null) {
            foreach (['seo_title', 'seo_description', 'noindex'] as $field) {
                $data[$field] = $post->{$field};
            }
        }

        return $data;
    }

    private function guard(callable $callback, ?string $success): void
    {
        try {
            $callback();
            if ($success !== null) {
                Notification::make()->success()->title($success)
                    ->body(str_ends_with($success, 'to the draft') ? 'Visitors see it only after Publish.' : null)
                    ->send();
            }
        } catch (InvalidArgumentException|RuntimeException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title(collect($e->errors())->flatten()->first() ?? 'Not saved')->persistent()->send();
        }
    }
}
