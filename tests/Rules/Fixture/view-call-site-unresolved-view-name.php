<?php

declare(strict_types=1);

namespace ViewCallSiteUnresolvedViewName;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;

use function view;

/**
 * @param array<mixed> $arguments
 * @param list<string> $names
 */
function unknown(string $name, array $arguments, array $names): void
{
    view($name);
    view(...$arguments);
    View::first($names);
    Mail::send($names);
    new Content(text: $name);
}

/**
 * @param 'empty'|'static_content' $name
 */
function known(string $name, Mailable $mailable, bool $flag): void
{
    view($name);
    view();
    Mail::send($mailable);
    Mail::send(['raw' => 'Hello']);
    new Content(view: 'empty', text: $flag ? 'empty' : null);
}
