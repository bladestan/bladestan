<?php

declare(strict_types=1);

namespace ViewCallSiteKnownData;

use App\Models\User;

use function view;

const TITLE = 'title';

function spread(): void
{
    $data = ['title' => 'Hello'];
    view('signed-template', [...$data]);
}

/**
 * @param array<string, mixed> $data
 */
function opaqueSpread(array $data): void
{
    view('signed-template', [...$data]);
    view('signed-template', ...$data);
}

function integerKey(): void
{
    view('signed-template', ['title' => 'Hello', 'stray', 5 => 'stray']);
}

function compactNames(string $title): void
{
    view('signed-template', compact(['title']));
}

/**
 * @param list<string> $names
 */
function opaqueCompact(array $names): void
{
    view('signed-template', compact($names));
}

function withCompact(string $title): void
{
    view('signed-template')->with(compact('title'));
}

function withVariable(): void
{
    $data = ['title' => 'Hello'];
    view('signed-template')->with($data);
}

function withConstantKey(): void
{
    view('signed-template')->with(TITLE, 'Hello');
}

// The array changes after the view is created, so its shape there says nothing.
function withVariableLater(User $user): void
{
    $data = ['title' => 'Hello'];
    $view = view('signed-template');
    $data['user'] = $user;
    $view->with($data);
}

function lastWins(User $user): void
{
    view('signed-template', ['user' => $user])->with('title', 5)->with('title', 'Hello');
}
