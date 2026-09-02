<?php

declare(strict_types=1);

namespace ViewCallSiteOneOfSeveral;

use App\Models\User;

use function view;

/**
 * @param array{title: string, user: User}|array{title: string, extra: int} $data
 */
function shapes(array $data): void
{
    view('signed-template', $data);
}

/**
 * @param array{title: string, user: User}|array{title: int, user: User} $data
 */
function shapeTypes(array $data): void
{
    view('signed-template', $data);
}

/**
 * @param 'title'|'user' $key
 */
function key(string $key, User $user): void
{
    view('signed-template', ['title' => 'Hello', $key => $user]);
}

/**
 * @param array{title?: string} $overrides
 */
function optionalOverride(array $overrides, User $user): void
{
    view('signed-template', ['title' => 'Hello', 'user' => $user, ...$overrides]);
}

/**
 * @param 'title'|'user' $name
 */
function compactName(string $name, string $title, User $user): void
{
    view('signed-template', compact('title', $name));
}

/**
 * @param array{title: string, user: User}|array{title: string} $data
 */
function with(array $data): void
{
    view('signed-template')->with($data);
}

function compactLater(string $title, User $user): void
{
    $view = view('signed-template');
    $view->with(compact('title', 'user'));
}
