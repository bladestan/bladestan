<?php

declare(strict_types=1);

namespace ViewCallSiteFacadeAlias;

\View::make('signed-template', ['title' => 'Hello']);
\View::first(['signed-template'], ['title' => 'Hello']);
\Mail::send('signed-template', ['title' => 'Hello']);
\Response::view('signed-template', ['title' => 'Hello']);
