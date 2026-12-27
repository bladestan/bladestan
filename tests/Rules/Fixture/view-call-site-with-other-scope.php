<?php

declare(strict_types=1);

namespace ViewCallSiteWithOtherScope;

use App\Models\User;
use Illuminate\Contracts\View\View;

use function view;

final class PageController
{
    public function show(User $user): View
    {
        $view = view('signed-template', ['title' => 'Hello', 'user' => $user]);

        return $view;
    }

    // Same variable name, different view.
    public function compose(View $view): void
    {
        $view->with('title', 42);
    }

    // A closure sees a variable it captures, and an arrow function sees all but
    // the ones its parameters replace.
    public function nested(User $user): void
    {
        $view = view('signed-template', ['user' => $user]);

        $unrelated = static function (View $view): void {
            $view->with('title', 42);
        };
        $shadowed = static fn (View $view): View => $view->with('title', 42);
        $captured = static function () use ($view): void {
            $view->with('title', 'Hello');
        };
    }

    public function arrow(User $user): void
    {
        $view = view('signed-template', ['user' => $user]);

        $visible = static fn (): View => $view->with('title', 'Hello');
    }
}
