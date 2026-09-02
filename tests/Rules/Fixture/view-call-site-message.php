<?php

declare(strict_types=1);

namespace ViewCallSiteMessage;

use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Messages\MailMessage;

use function view;

// Laravel only supplies $message to mail views, so it is missing here.
function missing(): void
{
    view('flash-message', []);
}

function provided(): void
{
    view('flash-message', ['message' => 'Saved']);
}

// The mailer supplies $message, though not as the string this template wants.
function mail(Mailable $mailable): void
{
    $mailable->markdown('flash-message');
}

function notification(MailMessage $mailMessage): void
{
    $mailMessage->markdown('flash-message');
}
