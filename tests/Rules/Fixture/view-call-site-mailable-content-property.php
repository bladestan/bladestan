<?php

declare(strict_types=1);

namespace ViewCallSiteMailableContentProperty;

use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;

final class Welcome extends Mailable
{
    public function __construct(
        public User $user,
    ) {
    }

    public function content(): Content
    {
        return new Content(view: 'signed-template', with: ['title' => 'Hello']);
    }
}
