<?php

namespace App\Domain\Website\Enums;

/** A blog post: a draft only operators see, or published (live once its publish date has come). */
enum PostStatus: string
{
    case Draft = 'draft';
    case Published = 'published';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Published => 'Published',
        };
    }
}
