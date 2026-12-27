<?php

declare(strict_types=1);

namespace BladestanGenerateEnumFixture;

use App\Enums\Partial;

use function view;

final class Document
{
    public function __construct(
        private readonly Partial $template,
    ) {
    }

    public function render(): string
    {
        return view(
            view: "partials.{$this->template->value}",
            data: ['template' => $this->template],
        )->render();
    }
}
