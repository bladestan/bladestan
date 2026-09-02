<?php

declare(strict_types=1);

namespace ViewCallSiteFirstExisting;

use Illuminate\Support\Facades\View;

function firstExists(): void
{
    View::first(['signed-template', 'static_content'], ['title' => 'Hello']);
}

function laterCandidatesAreNotRendered(): void
{
    View::first(['static_content', 'signed-template', 'foo']);
}

function skipsMissing(): void
{
    View::first(['optional-override', 'signed-template', 'static_content'], ['title' => 'Hello']);
}

function unknownBeforeExisting(string $name): void
{
    View::first([$name, 'signed-template', 'static_content'], ['title' => 'Hello']);
}
