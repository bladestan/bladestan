<?php

declare(strict_types=1);

namespace ViewCallSiteMergeData;

use App\Models\User;
use Illuminate\Contracts\Support\MessageBag;
use Illuminate\Contracts\View\Factory;
use Illuminate\Support\Facades\Response;

use function view;

function mergeData(User $user): void
{
    view('signed-template', ['title' => 'Hello'], ['user' => $user]);
    view('signed-template', ['title' => 'Hello'], ['title' => 5]);
}

function definedVariables(string $title, User $user): void
{
    view('signed-template', get_defined_vars());
}

function definedVariablesWithout(string $title): void
{
    view('signed-template', get_defined_vars());
}

/**
 * @param list<string> $views
 */
function first(Factory $factory, array $views, string $title): void
{
    $factory->first(['signed-template'], [], get_defined_vars());
}

// Neither is about the variables of the view.
function otherWithMethods(User $user, MessageBag $messageBag): void
{
    Response::view('signed-template', ['title' => 'Hello', 'user' => $user])->withCookie('name', 'value');
    response()->view('signed-template', ['title' => 'Hello'])->withCookie('name', 'value');
    view('signed-template', ['title' => 'Hello'])->withErrors($messageBag, 'login');
}
