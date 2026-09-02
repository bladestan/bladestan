<?php

declare(strict_types=1);

namespace ViewCallSiteWithConditional;

use App\Models\User;
use Illuminate\Contracts\View\View;
use RuntimeException;

use function view;

function onlyIf(bool $flag, User $user): void
{
    $view = view('signed-template', ['title' => 'Hello']);
    if ($flag) {
        $view->with('user', $user);
    }
}

function shortCircuit(bool $flag, User $user): void
{
    $view = view('signed-template', ['title' => 'Hello']);
    $flag && $view->with('user', $user);
}

function nestedGap(bool $flag, bool $other, User $user): void
{
    $view = view('signed-template', ['title' => 'Hello']);
    if ($flag) {
        if ($other) {
            $view->with('user', $user);
        }
    } else {
        $view->with('user', $user);
    }
}

function everyArm(int $number, User $user): void
{
    $view = view('signed-template', ['title' => 'Hello']);
    if ($number === 1) {
        $view->with('user', $user);
    } elseif ($number === 2) {
        throw new RuntimeException();
    } else {
        $view->with('user', new User());
    }
}

function everyCase(int $number, User $user): void
{
    $view = view('signed-template', ['title' => 'Hello']);
    switch ($number) {
        case 1:
        case 2:
            $view->with('user', $user);
            break;
        default:
            $view->with('user', new User());
    }
}

function everyReturn(bool $flag, User $user): View
{
    $view = view('signed-template', ['title' => 'Hello']);
    if ($flag) {
        return $view->with('user', $user);
    }

    return $view->with('user', new User());
}

function sameBranch(bool $flag, User $user): void
{
    if ($flag) {
        $view = view('signed-template', ['title' => 'Hello']);
        $view->with('user', $user);
    }
}

function replacesDefault(bool $flag, User $user): void
{
    $view = view('signed-template', ['title' => 'Hello', 'user' => $user]);
    if ($flag) {
        $view->with('user', new User());
    }
}
