<?php

declare(strict_types=1);

namespace App\Modules\Exceptions;

enum ReviewAction: string
{
    case Start = 'start';
    case Attach = 'attach';
    case Acknowledge = 'acknowledge';
    case Assign = 'assign';
    case Classify = 'classify';
    case Note = 'note';
    case Resolve = 'resolve';
    case Reopen = 'reopen';
}
