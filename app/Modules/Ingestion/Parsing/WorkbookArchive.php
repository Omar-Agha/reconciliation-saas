<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Parsing;

use App\Modules\Ingestion\Enums\ParsingFailure;
use Generator;
use XMLReader;
use ZipArchive;

final class WorkbookArchive
{
    private ZipArchive $zip;

    /** @var array<string, array{index:int,size:int,crc:int}> */
    private array $parts = [];

    /** @param resource $snapshot */
    public function __construct($snapshot, private readonly ParseLimits $limits)
    {
        $this->zip = new ZipArchive;
        if ($this->zip->open(stream_get_meta_data($snapshot)['uri'], ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new ParseException(ParsingFailure::Malformed);
        }

        try {
            $limits->check($this->zip->numFiles <= $limits->zipEntries);
            $total = 0;
            $names = [];
            for ($index = 0; $index < $this->zip->numFiles; $index++) {
                $part = $this->zip->statIndex($index);
                if ($part === false) {
                    throw new ParseException(ParsingFailure::Malformed);
                }

                $name = $part['name'];
                $folded = strtolower(rtrim($name, '/'));
                if (! self::validPath($name) || isset($names[$folded]) || $part['encryption_method'] !== 0
                    || preg_match('~(?:^|/)(?:externallinks|embeddings|activex|vbaproject[^/]*)(?:/|$)~', $folded)) {
                    throw new ParseException(ParsingFailure::Unsupported);
                }
                $names[$folded] = true;
                $total += $part['size'];
                $limits->check($total <= $limits->zipBytes && $part['size'] <= $limits->partBytes
                    && $part['size'] <= $limits->zipRatio * max(1, $part['comp_size']));
                $this->parts[$name] = ['index' => $index, 'size' => $part['size'], 'crc' => $part['crc']];
            }
        } catch (\Throwable $exception) {
            $this->zip->close();

            throw $exception;
        }
    }

    public function close(): void
    {
        $this->zip->close();
    }

    public static function validPath(string $path): bool
    {
        return $path === '_rels/.rels' || (strlen($path) <= 255 && preg_match('~^(?:[A-Za-z0-9_][A-Za-z0-9_.-]*/)*[A-Za-z0-9_\[][A-Za-z0-9_.\[\]-]*/?$~D', $path) === 1);
    }

    /** @return Generator<int, XMLReader> */
    public function xml(string $path): Generator
    {
        $part = $this->parts[$path] ?? throw new ParseException(ParsingFailure::Malformed);
        $source = @$this->zip->getStreamIndex($part['index']);
        if ($source === false) {
            throw new ParseException(ParsingFailure::Malformed);
        }
        try {
            $spool = new ParserSpool;
        } catch (\Throwable $exception) {
            fclose($source);

            throw $exception;
        }
        $copy = $spool->stream;

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = null;
        try {
            $this->copyXml($source, $copy, $part['size'], $part['crc']);
            rewind($copy);
            $reader = XMLReader::fromStream($copy, 'UTF-8', LIBXML_NONET | (defined('LIBXML_NO_XXE') ? (int) constant('LIBXML_NO_XXE') : 0));
            while ($reader->read()) {
                $this->limits->check($reader->depth <= $this->limits->xmlDepth);
                if (in_array($reader->nodeType, [XMLReader::DOC_TYPE, XMLReader::ENTITY_REF, XMLReader::PI], true)) {
                    throw new ParseException(ParsingFailure::Unsupported);
                }
                yield $reader;
            }
            if (libxml_get_last_error() !== false) {
                throw new ParseException(ParsingFailure::Malformed);
            }
        } catch (\ValueError|\RuntimeException $exception) {
            if ($exception instanceof ParseException) {
                throw $exception;
            }
            throw new ParseException(ParsingFailure::Malformed);
        } finally {
            $reader?->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            fclose($source);
            $spool->close();
        }
    }

    /** @param resource $source @param resource $copy */
    private function copyXml($source, $copy, int $size, int $crc): void
    {
        $bytes = 0;
        $token = 0;
        $previous = '';
        $ending = '<';
        $quote = null;
        $digest = hash_init('crc32b');
        while (! feof($source)) {
            $buffer = @fread($source, 65536);
            if ($buffer === false || ($buffer === '' && ! feof($source))) {
                throw new ParseException(ParsingFailure::Malformed);
            }
            $bytes += strlen($buffer);
            $this->limits->check($bytes <= $size);
            if (str_contains($buffer, "\0") || str_contains($previous.$buffer, '<!')) {
                throw new ParseException(ParsingFailure::Unsupported);
            }
            $previous = substr($buffer, -1);
            // Bound XML text and markup tokens before libxml can allocate them.
            foreach (preg_split('/([<>"\'])/', $buffer, flags: PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
                $token += strlen($piece);
                if ($token > $this->limits->xmlTokenBytes) {
                    throw new ParseException(ParsingFailure::Limit);
                }
                if ($quote !== null) {
                    if ($piece === $quote) {
                        $quote = null;
                    }
                } elseif ($piece === $ending) {
                    $ending = $ending === '<' ? '>' : '<';
                    $token = 0;
                } elseif ($ending === '>' && ($piece === '"' || $piece === "'")) {
                    $quote = $piece;
                }
            }

            hash_update($digest, $buffer);
            if (fwrite($copy, $buffer) !== strlen($buffer)) {
                throw new ParseException(ParsingFailure::Infrastructure);
            }
        }

        if ($bytes !== $size || hash_final($digest) !== sprintf('%08x', $crc)) {
            throw new ParseException(ParsingFailure::Malformed);
        }
    }
}
