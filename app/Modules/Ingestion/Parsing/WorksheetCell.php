<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Parsing;

use App\Modules\Ingestion\Enums\ParsingFailure;
use Closure;
use XMLReader;

/** Bounded XML state for one worksheet cell. */
final class WorksheetCell
{
    public ?string $raw = null;

    public string $text = '';

    public bool $inline = false;

    public bool $formula = false;

    private bool $readingValue = false;

    private bool $rich = false;

    private ?int $textDepth = null;

    public function __construct(public readonly int $column, public readonly string $type, public readonly ?int $style) {}

    /** @param Closure(XMLReader,int,string&,?int&,bool&,ParseLimits):void $stringText */
    public function read(XMLReader $node, ParseLimits $limits, Closure $stringText): void
    {
        if ($node->depth === 4 && $node->namespaceURI === 'http://schemas.openxmlformats.org/spreadsheetml/2006/main') {
            $this->readValueElement($node);
        }
        if ($this->readingValue && $node->depth > 4) {
            if ($node->depth !== 5 || ! in_array($node->nodeType, [
                XMLReader::TEXT, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE,
            ], true)) {
                throw new ParseException(ParsingFailure::Malformed);
            }
            $this->raw .= $node->value;
            $limits->check(strlen($this->raw) <= $limits->cellBytes);
        }
        if ($this->inline) {
            $stringText($node, 5, $this->text, $this->textDepth, $this->rich, $limits);
        }
    }

    private function readValueElement(XMLReader $node): void
    {
        if ($node->localName === 'f' && $node->nodeType === XMLReader::ELEMENT) {
            if ($this->formula) {
                throw new ParseException(ParsingFailure::Malformed);
            }
            $this->formula = true;
        } elseif ($node->localName === 'v') {
            if ($node->nodeType === XMLReader::ELEMENT) {
                if ($this->raw !== null || $this->inline) {
                    throw new ParseException(ParsingFailure::Malformed);
                }
                $this->raw = '';
            }
            $this->readingValue = $node->nodeType === XMLReader::ELEMENT && ! $node->isEmptyElement;
        } elseif ($node->localName === 'is' && $node->nodeType === XMLReader::ELEMENT) {
            if ($this->inline || $this->raw !== null || $this->type !== 'inlineStr') {
                throw new ParseException(ParsingFailure::Malformed);
            }
            $this->inline = true;
        }
    }
}
