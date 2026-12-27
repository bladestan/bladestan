<?php

declare(strict_types=1);

namespace App\Contexts\Widgets;

use Livewire\Component;

/**
 * Registered under an alias in TestServiceProvider, outside
 * livewire.class_namespace, so only Livewire's registry can resolve it.
 */
class AliasedWidget extends Component
{
    public string $label;

    public function mount(int $sourceId): void
    {
    }
}
