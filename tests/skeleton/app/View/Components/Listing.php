<?php

declare(strict_types=1);

namespace App\View\Components;

use App\Models\User;
use Illuminate\View\Component;

class Listing extends Component
{
    /**
     * @var list<User>
     */
    public array $users = [];

    /**
     * @var string
     */
    public $untypedNatively = '';

    public function total(): int|string
    {
        return 0;
    }

    public function fluent(): static
    {
        return $this;
    }

    public function render(): string
    {
        return '';
    }
}
