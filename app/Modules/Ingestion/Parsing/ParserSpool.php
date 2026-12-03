<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Parsing;

use App\Modules\Ingestion\Enums\ParsingFailure;
use DirectoryIterator;

final class ParserSpool
{
    /** @var resource */
    public readonly mixed $stream;

    private readonly string $path;

    public function __construct()
    {
        $root = self::root();
        if (! is_dir($root) && ! @mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new ParseException(ParsingFailure::Infrastructure);
        }
        if (is_link($root) || ! self::privateDirectory($root)) {
            throw new ParseException(ParsingFailure::Infrastructure);
        }

        $this->path = $root.'/parse-'.bin2hex(random_bytes(16));
        $stream = @fopen($this->path, 'x+b');
        if ($stream === false) {
            throw new ParseException(ParsingFailure::Infrastructure);
        }
        if (! @chmod($this->path, 0600) || ! flock($stream, LOCK_EX | LOCK_NB)) {
            fclose($stream);
            @unlink($this->path);

            throw new ParseException(ParsingFailure::Infrastructure);
        }

        $this->stream = $stream;
    }

    public function close(): void
    {
        // Unlink while a locked handle is still open so the sweeper cannot race this close.
        @unlink($this->path);
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    public static function prune(): void
    {
        $root = self::root();
        if (is_link($root) || ! self::privateDirectory($root)) {
            return;
        }

        $cutoff = time() - 3600;
        $removed = 0;
        foreach (new DirectoryIterator($root) as $entry) {
            if ($removed >= 1000) {
                break;
            }
            if ($entry->isLink() || ! $entry->isFile() || ! preg_match('/^parse-[0-9a-f]{32}$/D', $entry->getFilename())
                || $entry->getMTime() > $cutoff) {
                continue;
            }

            $stream = @fopen($entry->getPathname(), 'rb');
            if ($stream === false) {
                continue;
            }
            try {
                if (flock($stream, LOCK_EX | LOCK_NB) && @unlink($entry->getPathname())) {
                    $removed++;
                }
            } finally {
                fclose($stream);
            }
        }
    }

    private static function root(): string
    {
        return config('ingestion.parser_snapshot_root');
    }

    private static function privateDirectory(string $root): bool
    {
        $permissions = @fileperms($root);

        return is_dir($root) && $permissions !== false && ($permissions & 0077) === 0;
    }
}
