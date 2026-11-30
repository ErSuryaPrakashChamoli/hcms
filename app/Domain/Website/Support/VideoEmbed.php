<?php

namespace App\Domain\Website\Support;

/**
 * A video section's link turned into a privacy-friendly player: YouTube plays from youtube-nocookie.com and Vimeo with
 * do-not-track. Only the video's id is taken from what the operator typed, so nothing else can reach the page. The
 * player loads when the visitor presses play (resources/js/site.js), so a page view alone never contacts the provider.
 */
final class VideoEmbed
{
    /** @return array{provider: string, id: string, embed: string, watch: string}|null */
    public static function parse(?string $url): ?array
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        if (preg_match('~^https?://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/|youtube-nocookie\.com/embed/)([A-Za-z0-9_-]{11})~i', $url, $m)) {
            return ['provider' => 'YouTube', 'id' => $m[1], 'embed' => 'https://www.youtube-nocookie.com/embed/'.$m[1].'?autoplay=1&rel=0', 'watch' => 'https://www.youtube.com/watch?v='.$m[1]];
        }
        if (preg_match('~^https?://(?:www\.|player\.)?vimeo\.com/(?:video/)?([0-9]{6,12})~i', $url, $m)) {
            return ['provider' => 'Vimeo', 'id' => $m[1], 'embed' => 'https://player.vimeo.com/video/'.$m[1].'?autoplay=1&dnt=1', 'watch' => 'https://vimeo.com/'.$m[1]];
        }

        return null;
    }

    /** A validation rule closure for Filament fields. */
    public static function rule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (filled($value) && self::parse((string) $value) === null) {
                $fail('Paste a YouTube or Vimeo link, e.g. https://www.youtube.com/watch?v=… or https://vimeo.com/123456789.');
            }
        };
    }
}
