<?php

namespace App\Domain\Website\Models;

use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An image in the public website's media library (App\Domain\Website\Services\MediaLibrary): the logo, the favicon,
 * share images and pictures on pages and blog posts. The file sits on the private disk; visitors get it from
 * /media/{key}. Platform-owned (Markedge's marketing material), never a tenant's data.
 */
#[Fillable(['key', 'title', 'alt', 'original_name', 'mime', 'bytes', 'width', 'height', 'path', 'uploaded_by'])]
class WebsiteMedia extends Model
{
    protected $table = 'website_media';

    protected function casts(): array
    {
        return ['bytes' => 'integer', 'width' => 'integer', 'height' => 'integer'];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function url(): string
    {
        return route('website.media', ['key' => $this->key]);
    }
}
