<?php

declare(strict_types=1);

namespace ViewCallSiteWithReturn;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

use function redirect;
use function view;

function earlyReturn(bool $flag, User $user): View
{
    $view = view('signed-template', ['title' => 'Hello']);
    if ($flag) {
        return $view;
    }

    $view->with('user', $user);

    return $view;
}

function earlyReturnOfSomethingElse(bool $flag, User $user): View|RedirectResponse
{
    $view = view('signed-template', ['title' => 'Hello']);
    if ($flag) {
        return redirect('/');
    }

    $view->with('user', $user);

    return $view;
}

function givenBeforeEveryReturn(bool $flag, User $user): View
{
    $view = view('signed-template', ['title' => 'Hello']);
    if ($flag) {
        $view->with('user', $user);

        return $view;
    }

    $view->with('user', new User());

    return $view;
}

function returnInOtherArm(bool $flag, User $user): View
{
    $view = view('signed-template', ['title' => 'Hello']);
    if ($flag) {
        $view->with('user', $user);
    } else {
        return $view;
    }

    return $view;
}
