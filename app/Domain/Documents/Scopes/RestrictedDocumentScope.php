<?php

namespace App\Domain\Documents\Scopes;

use App\Domain\Documents\Services\DocumentAccess;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Documents governance: documents of a restricted document type reach only the people DocumentAccess names, on every
 * EmployeeDocument query — the Employee 360 folder and Documents list, My profile and My HR, search, reports, the
 * "Download all" zips, counts, the read API. An API-key request never reads them; a signed-in person (or a job running as
 * one, ScreenAccess::as) gets DocumentAccess::constrain; system contexts (console, queue workers, platform bypass,
 * AccessScope::withoutScoping) are not limited, so versions, reminders, joining checks and retention see every document.
 * Services that must work on a document whatever the reader lift this scope by name.
 */
final class RestrictedDocumentScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (AccessScope::suspended() || app(TenantContext::class)->isBypassed()) {
            return;
        }
        if (app()->bound('request') && request()->attributes->has('api_key')) {
            app(DocumentAccess::class)->constrainForIntegration($builder);

            return;
        }
        $user = auth()->user();
        if ($user instanceof User) {
            app(DocumentAccess::class)->constrain($builder, $user);
        }
    }
}
