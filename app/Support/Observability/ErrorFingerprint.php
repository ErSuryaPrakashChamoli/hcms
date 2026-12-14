<?php

namespace App\Support\Observability;

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Operability: what the error reporter stores about an exception, and nothing more.
 *
 * - Fingerprint: class + location + normalised message (sha256). The location is the throw site, or the first frame in
 *   application code when the exception is thrown inside vendor/, so one framework line does not merge unrelated callers.
 * - Message: normalised so the same fault groups as one error and carries no data: secrets and identifiers (the log
 *   redaction patterns), e-mail addresses, URL paths and queries, UUIDs, ULIDs, long hex, quoted values (identifiers such as
 *   column, key and class names are kept) and numbers are replaced. A query exception keeps the driver message and the SQL
 *   with its placeholders, never the bindings.
 * - Frames: application frames as path:line and Class->method, never arguments.
 */
final class ErrorFingerprint
{
    private const MAX_MESSAGE = 1000;

    /**
     * @return array{fingerprint: string, class: string, message: string, file: string, line: int, trace: list<string>, previous: list<string>}
     */
    public static function describe(Throwable $e): array
    {
        [$file, $line] = self::location($e);
        $message = self::message($e);
        $previous = [];
        for ($p = $e->getPrevious(), $i = 0; $p !== null && $i < 3; $p = $p->getPrevious(), $i++) {
            $previous[] = $p::class.': '.Str::limit(self::message($p), 300);
        }

        return [
            'fingerprint' => hash('sha256', $e::class.'|'.$file.'|'.$line.'|'.$message),
            'class' => $e::class,
            'message' => $message,
            'file' => $file,
            'line' => $line,
            'trace' => self::frames($e),
            'previous' => $previous,
        ];
    }

    public static function message(Throwable $e): string
    {
        $raw = $e instanceof QueryException
            ? ($e->getPrevious()?->getMessage() ?? Str::before($e->getMessage(), ' (Connection:')).' [SQL: '.Str::limit((string) $e->getSql(), 600).']'
            : $e->getMessage();
        if ($e instanceof QueryException) {
            // A list of placeholders varies with the list's length; it is one query shape.
            $raw = (string) preg_replace('/\(\s*\?(?:\s*,\s*\?)+\s*\)/', '(?, …)', $raw);
        }

        return self::redact($raw);
    }

    /** Normalises any text that may carry data (messages, exception strings) into a shape that carries none. */
    public static function redact(string $text): string
    {
        $text = str_replace(base_path().DIRECTORY_SEPARATOR, '', mb_scrub($text, 'UTF-8'));
        $text = RedactSensitiveLogData::scrub($text);
        // A value written after a secret's name ("password hunter2", "token: abc", "api_key=…").
        $text = (string) preg_replace('/\b(pass(?:word|code|phrase)?|secret|token|api[_-]?key|private[_-]?key|otp|pin)(\s*[=:]\s*|\s+)("[^"]*"|\'[^\']*\'|[^\s,;)]+)/i', '$1$2[redacted]', $text);
        $text = (string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $text);
        $text = (string) preg_replace('~\b(https?)://([^/\s?#\'"]+)[^\s\'"]*~i', '$1://$2/…', $text);
        $text = (string) preg_replace('/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', '[uuid]', $text);
        $text = (string) preg_replace('/\b[0-9A-HJKMNP-TV-Z]{26}\b/', '[id]', $text);
        $text = (string) preg_replace('/\b[0-9a-f]{16,}\b/i', '[hex]', $text);
        $text = (string) preg_replace_callback('/(["\'`])((?:(?!\1).){0,500}?)\1/u', fn (array $m) => self::identifier($m[2]) ? $m[0] : $m[1].'?'.$m[1], $text);
        // Every digit run (ids, amounts, dates, codes) except a driver's SQLSTATE code.
        $parts = (array) preg_split('/(SQLSTATE\[[0-9A-Za-z]{5}\])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            $parts[$i] = $i % 2 === 0 ? (string) preg_replace('/\d+(?:\.\d+)*/', 'N', (string) $part) : $part;
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', implode('', $parts)));

        return Str::limit($text === '' ? '(no message)' : $text, self::MAX_MESSAGE, '…');
    }

    /** A path relative to the application root. */
    public static function relative(string $path): string
    {
        return Str::after($path, base_path().DIRECTORY_SEPARATOR);
    }

    /** @return array{0: string, 1: int} */
    private static function location(Throwable $e): array
    {
        $file = $e->getFile();
        $line = $e->getLine();
        if (self::isVendor($file)) {
            foreach ($e->getTrace() as $frame) {
                if (isset($frame['file']) && ! self::isVendor($frame['file'])) {
                    $file = $frame['file'];
                    $line = (int) ($frame['line'] ?? 0);
                    break;
                }
            }
        }

        return [Str::limit(self::relative($file), 500, ''), (int) $line];
    }

    /** @return list<string> application frames only, without arguments */
    private static function frames(Throwable $e): array
    {
        $frames = [self::relative($e->getFile()).':'.$e->getLine()];
        foreach ($e->getTrace() as $frame) {
            if (count($frames) >= 12) {
                break;
            }
            if (! isset($frame['file']) || self::isVendor($frame['file'])) {
                continue;
            }
            $call = isset($frame['class']) ? class_basename($frame['class']).($frame['type'] ?? '->').($frame['function'] ?? '') : ($frame['function'] ?? '');
            $frames[] = self::relative($frame['file']).':'.($frame['line'] ?? 0).($call !== '' ? ' '.$call : '');
        }

        return $frames;
    }

    private static function isVendor(string $file): bool
    {
        return str_contains($file, DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR);
    }

    /** Column, key, table, permission and class names are kept; any other quoted value is data. */
    private static function identifier(string $value): bool
    {
        return preg_match('/^[a-z][a-z0-9_.]{0,119}$/', $value) === 1
            || (preg_match('/^[A-Za-z0-9_\\\\:]{1,200}$/', $value) === 1 && (str_contains($value, '\\') || str_contains($value, '::')));
    }
}
