<?php

declare(strict_types=1);

namespace ViewCallSiteViewNames;

use Illuminate\Contracts\View\Factory;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;

use function view;

const NAME = 'signed-template';
const DATA = ['title' => 'Hello'];

function constant(): void
{
    view(NAME, DATA);
}

function variable(): void
{
    $name = 'signed-template';
    view($name, DATA);
}

function eitherView(bool $flag): void
{
    view($flag ? 'signed-template' : 'flash-message', DATA);
}

function unknown(string $name): void
{
    view($name, DATA);
}

function namedArguments(): void
{
    view(data: DATA, view: 'signed-template');
}

function helperFactory(): void
{
    view()->first(['optional-override', 'signed-template'], DATA);
}

function contract(Factory $factory): void
{
    $factory->renderWhen(true, 'signed-template');
}

function facade(): void
{
    View::first(['signed-template'], DATA);
    View::renderUnless(false, 'signed-template', DATA);
}

function emptyEach(): void
{
    View::renderEach('render-each-item', ['a'], 'item', 'flash-message');
    View::renderEach('render-each-item', ['a'], 'item', 'raw|Nothing');
}

function content(): void
{
    new Content(view: NAME, with: DATA);
}

function mail(): void
{
    Mail::send('signed-template', DATA);
    Mail::send(['text' => 'signed-template', 'raw' => 'Not a view'], DATA);
}

// A route group can supply parameters, so only what is passed is checked.
function route(): void
{
    Route::view('/page', 'signed-template', DATA);
    Route::view('/page', 'signed-template', ['title' => 5]);
}

function htmlIsContent(Mailable $mailable): void
{
    $mailable->html('<h1>Hello</h1>');
}
