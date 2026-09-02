<?php

declare(strict_types=1);

namespace ViewCallSiteComponentView;

use App\Models\User;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;
use Livewire\Component as LivewireComponent;

use function view;

abstract class Base extends Component
{
    public string $title = 'Hello';

    public User $user;
}

final class Returned extends Base
{
    public function render(): View
    {
        return $this->user->exists ? view('signed-template') : $this->view('signed-template');
    }
}

final class ReturnedVariable extends Base
{
    public function render(): View
    {
        $view = view('signed-template');

        return $view;
    }
}

final class ReturnedClosure extends Base
{
    public function render(): Closure
    {
        return function (array $data): View {
            return view('signed-template');
        };
    }
}

final class RenderedPartial extends Base
{
    public function render(): View
    {
        $partial = view('signed-template')->render();
        $rows = array_map(fn (int $row): View => view('signed-template'), [1]);

        return view('static_content', ['partial' => $partial, 'rows' => $rows]);
    }
}

final class Helper extends Base
{
    public function render(): View
    {
        return $this->page();
    }

    private function page(): View
    {
        return view('signed-template');
    }
}

final class Page extends LivewireComponent
{
    public string $title = 'Hello';

    public User $user;

    public function render(): View
    {
        return view('signed-template')->layout('layouts.base-layout')->title('Page');
    }

    public function download(): string
    {
        return view('signed-template')->render();
    }
}

final class LayoutThenWith extends LivewireComponent
{
    public function render(): View
    {
        return view('signed-template')->layout('layouts.base-layout')->with(['title' => 'Hello', 'user' => new User()]);
    }
}
