<?php

use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Organisation\Models\Company;
use App\Domain\Organisation\Models\Department;
use App\Domain\Organisation\Models\Designation;
use App\Domain\Organisation\Resolution\MasterResolver;
use App\Domain\Organisation\Resolution\Models\MasterReferenceMapping;
use App\Domain\Organisation\Resolution\Resolution;
use App\Domain\Organisation\Resolution\ResolutionReport;
use App\Domain\Organisation\Resolution\ResolutionStatus;
use App\Livewire\Resolution\ReferenceReview;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
| The review of an upload's references (docs/architecture/name-resolution.md): each name once, grouped by what it is, and
| what a person may do about one that did not resolve (take a suggestion, pick a record, add it as new). Choices are
| drafts until Apply, which settles them all through the service (each one re-checked) and asks for ONE re-check.
*/

beforeEach(function () {
    $this->travelTo('2026-11-23 10:00:00');
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->admin = tenantUser($this->tenant, ['*']);
    $this->actingAs($this->admin);

    $this->mk = Company::factory()->create(['name' => 'Markedge Technologies', 'code' => 'MK']);
    $this->fe = Company::factory()->create(['name' => 'FynnEdge Advisory', 'code' => 'FE']);
    $this->hrMk = Department::factory()->create(['name' => 'Human Resources', 'code' => 'HR', 'company_id' => $this->mk->id]);
    $this->hrFe = Department::factory()->create(['name' => 'Human Resources', 'code' => 'FE-HR', 'company_id' => $this->fe->id]);

    $session = app(MasterResolver::class)->session($this->admin, 'employee_imports:5');
    $session->resolve('department', 'Human Resources', companyId: $this->mk->id, sheet: 'Employees', row: 2, column: 'Department');
    $session->resolve('department', 'Human Resource', companyId: $this->mk->id, sheet: 'Employees', row: 3, column: 'Department');
    $session->resolve('department', 'Unknown Department', companyId: $this->mk->id, sheet: 'Employees', row: 4, column: 'Department');
    $this->report = $session->report();
    $this->key = fn (ResolutionStatus $status) => $this->report->entries($status)[0]['key'];
    $this->review = fn () => Livewire::test(ReferenceReview::class, ['report' => $this->report->toArray(), 'scope' => 'employee_imports:5']);
});

it('lists what needs attention once per name, grouped by kind, with the company, the rows and what may be done', function () {
    $unmatched = ($this->key)(ResolutionStatus::Unmatched);
    ($this->review)()
        ->assertSee('Human Resource')->assertSee('Unknown Department')->assertSee('Markedge Technologies')
        ->assertSee('2 names need your answer')->assertSee('Best match')
        ->assertSee('Add “Unknown Department” as new')->assertSeeHtml("decide('{$unmatched}', {$this->hrMk->id})") // a short list is shown whole: one click
        ->assertSee('0 of 2 answered')
        ->assertDontSee('FE-HR')->assertDontSeeHtml("decide('{$unmatched}', {$this->hrFe->id})") // FynnEdge's namesake is not offered to a Markedge row
        ->assertSee('Matched by HumIQ')->set('all', true)->assertSeeHtml('<strong>Human Resources (HR)</strong>');
});

it('writes nothing until Apply, then settles every choice and asks for one re-check', function () {
    $suggested = ($this->key)(ResolutionStatus::Suggested);
    $unmatched = ($this->key)(ResolutionStatus::Unmatched);
    $review = ($this->review)()
        ->call('decide', $suggested, $this->hrMk->id)->call('decide', $unmatched, ReferenceReview::NEW)
        ->assertSee('Human Resources (HR)')->assertSee('New department: Unknown Department')->assertSee('2 of 2 answered')
        ->assertSee('All answered')->assertSee('Also adds 1 department')
        ->assertNotDispatched('references-resolved');
    expect(MasterReferenceMapping::query()->count())->toBe(0)->and(Department::query()->where('name', 'Unknown Department')->exists())->toBeFalse();

    $review->call('apply')->assertDispatched('references-resolved', scope: 'employee_imports:5', applied: true)
        ->assertSee('Answered by you')->assertSee('added')->assertNotified('Names settled: 1 added as new, 1 matched to existing records');

    expect(MasterReferenceMapping::query()->where('value', 'Human Resource')->where('scope', 'employee_imports:5')->value('record_id'))->toBe($this->hrMk->id)
        ->and(app(MasterResolver::class)->session($this->admin, 'employee_imports:5')->resolve('department', 'Human Resource', companyId: $this->mk->id))
        ->id->toBe($this->hrMk->id)->via->toBe(Resolution::VIA_MAPPING)
        ->and(Department::query()->where('name', 'Unknown Department')->first())->company_id->toBe($this->mk->id)->code->toBe('UNKNOWN_DEPARTMENT');
});

it('decides a whole group at once: names that match nothing are added, near misses take their closest match, never the other way round', function () {
    $suggested = ($this->key)(ResolutionStatus::Suggested);
    $unmatched = ($this->key)(ResolutionStatus::Unmatched);
    $review = ($this->review)()->call('decideAll', 'department', 'new');
    expect($review->get('decision'))->toBe([$unmatched => ReferenceReview::NEW]); // "Human Resource" may be a typo: never added in bulk

    $review->call('decideAll', '*', 'suggested');
    expect($review->get('decision'))->toBe([$unmatched => ReferenceReview::NEW, $suggested => $this->hrMk->id]);

    $review->call('decideAll', 'department', 'clear');
    expect($review->get('decision'))->toBe([]);
});

it('picks a record from the full list and can remember it', function () {
    $key = ($this->key)(ResolutionStatus::Unmatched);
    ($this->review)()->call('pick', $key)->set("decision.{$key}", (string) $this->hrMk->id)->set('remember', true)->call('apply');

    expect(MasterReferenceMapping::query()->where('value', 'Unknown Department')->first())
        ->record_id->toBe($this->hrMk->id)->scope->toBeNull()->company_id->toBe($this->mk->id);
});

it('adds a name of a list shared by companies once, for every company that names it', function () {
    $session = app(MasterResolver::class)->session($this->admin, 'employee_imports:6');
    $session->resolve('designation', 'Solution Architect', companyId: $this->mk->id, sheet: 'Employees', row: 2, column: 'Designation');
    $session->resolve('designation', 'Solution Architect', companyId: $this->fe->id, sheet: 'Employees', row: 3, column: 'Designation');

    Livewire::test(ReferenceReview::class, ['report' => $session->report()->toArray(), 'scope' => 'employee_imports:6'])
        ->call('decideAll', 'designation', 'new')->assertSee('Also adds 1 designation')->call('apply')
        ->assertDispatched('references-resolved')->assertNotified('Names settled: 1 added as new');

    $designations = Designation::query()->where('name', 'Solution Architect')->get();
    $later = app(MasterResolver::class)->session($this->admin, 'employee_imports:6');
    expect($designations)->toHaveCount(1)
        ->and($later->resolve('designation', 'Solution Architect', companyId: $this->mk->id)->id)->toBe($designations->first()->id)
        ->and($later->resolve('designation', 'Solution Architect', companyId: $this->fe->id)->id)->toBe($designations->first()->id);
});

it('keeps a refused choice open with the reason, and hides what the person may not do', function () {
    $viewer = tenantUser($this->tenant, ['organisation.view']);
    app(AccessScopes::class)->assign($viewer, ['company' => [$this->fe->id]], 'FynnEdge only');
    $this->actingAs($viewer->fresh());
    $suggested = ($this->key)(ResolutionStatus::Suggested);

    ($this->review)()
        ->assertDontSee('as new')
        ->call('decide', ($this->key)(ResolutionStatus::Unmatched), ReferenceReview::NEW)->assertSet('decision', [])
        ->call('decide', $suggested, $this->hrMk->id)->call('apply')
        ->assertNotDispatched('references-resolved')
        ->assertNotified('1 name could not be settled')
        ->assertSet("failed.{$suggested}", fn ($reason) => is_string($reason) && $reason !== '');

    expect(MasterReferenceMapping::query()->count())->toBe(0)->and(Department::query()->where('name', 'Unknown Department')->exists())->toBeFalse();
});

it('offers to continue to the rows when it is the upload\'s first step', function () {
    Livewire::test(ReferenceReview::class, ['report' => $this->report->toArray(), 'scope' => 'employee_imports:5', 'namesFirst' => true])
        ->assertSee('2 names need your answer')->assertSee('Skip for now')
        ->call('continueToRows')->assertDispatched('references-skipped', scope: 'employee_imports:5');
});

it('does not let the browser change the report or the upload', function () {
    expect(fn () => ($this->review)()->set('scope', 'employee_imports:99'))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => ($this->review)()->set('report', []))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('keeps a large file\'s review small: what needs attention first, a hundred names at a time, the rest counted', function () {
    $entry = fn (string $value, ResolutionStatus $status) => [
        'key' => sha1($value), 'master' => 'department', 'master_label' => 'Department', 'company_id' => $this->mk->id, 'company' => 'Markedge Technologies',
        'value' => $value, 'name' => null, 'code' => null, 'supplied' => $value, 'status' => $status->value, 'id' => $status->ok() ? $this->hrMk->id : null,
        'via' => $status->ok() ? 'code' : null, 'record' => $status->ok() ? 'Human Resources (HR)' : null, 'message' => $status->ok() ? null : "Department '{$value}' does not exist.",
        'warnings' => [], 'candidates' => [], 'count' => 2, 'at' => array_map(fn (int $r) => ['sheet' => 'Employees', 'row' => $r, 'column' => 'Department'], range(2, 21)),
    ];
    $entries = [...array_map(fn (int $i) => $entry("Missing {$i}", ResolutionStatus::Unmatched), range(1, 600)),
        ...array_map(fn (int $i) => $entry("Code {$i}", ResolutionStatus::Matched), range(1, 250))];
    $report = ResolutionReport::fromArray(['scope' => 'employee_imports:8', 'entries' => $entries]);

    $review = $report->forReview()->toArray();
    expect($review['entries'])->toHaveCount(ResolutionReport::REVIEW_ATTENTION + ResolutionReport::REVIEW_MATCHED)
        ->and($review['entries'][0]['at'])->toHaveCount(ResolutionReport::REVIEW_OCCURRENCES)
        ->and($review['hidden'])->toBe(['attention' => 100, 'attention_count' => 200, 'matched' => 50, 'matched_count' => 100])
        ->and(ResolutionReport::fromArray($review)->toArray())->toBe($review);

    $page = Livewire::test(ReferenceReview::class, ['report' => $report->toArray(), 'scope' => 'employee_imports:8'])
        ->assertSee('Missing 1')->assertDontSee('Missing 600')->assertViewHas('entries', fn (array $rows) => count($rows) === ReferenceReview::PAGE)
        ->assertSee('500 names need your answer')->assertSeeInOrder(['Matched by HumIQ', '250'])
        ->assertSeeInOrder(['Show 100 more', 'of 400'])
        ->assertSee('100 more names: correct them in your file.');
    $page->call('showMore')->assertViewHas('entries', fn (array $rows) => count($rows) === 2 * ReferenceReview::PAGE)->assertSeeInOrder(['Show 100 more', 'of 300'])
        ->set('all', true)->assertSeeHtml('<p class="pos-match-note"><span>50 more</span></p>');

    expect(fn () => $page->set('shown', 100000))->toThrow(CannotUpdateLockedPropertyException::class);
});
