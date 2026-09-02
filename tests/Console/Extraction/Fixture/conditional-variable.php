<?php

declare(strict_types=1);

namespace BladestanConditionalVariableFixture;

use App\Models\User;

use function view;

/**
 * @param array{title: string, user?: User} $data
 */
function render(array $data): void
{
    view('signed-template', $data);
}
