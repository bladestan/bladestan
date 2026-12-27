<?php

declare(strict_types=1);

namespace ViewCallSiteReservedNames;

use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

use function view;

view('context.shared');
view('context.shared-wrong-type');
view('context.component-only');
view('context.loop');

final class Card extends Component
{
    public function render(): View
    {
        return view('context.component-only');
    }
}
