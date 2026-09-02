<?php

declare(strict_types=1);

namespace BladestanGenerateFixture;

use App\Models\User;

use function view;

// Two sites of the same view: $title is passed as both string and int (their
// union), and $user is passed by only one site (so it becomes nullable).
view('signed-template', [
    'title' => 'Hello World',
    'user' => new User(),
]);

view('signed-template', [
    'title' => 123,
]);

function mixedValue(): mixed
{
    return null;
}

// Two sites of 'bar': the mixed one must not absorb the User of the other.
view('bar', [
    'thing' => new User(),
]);

view('bar', [
    'thing' => mixedValue(),
]);

// Two sites of 'static_content' with unions inside their generics, which
// merging must not split apart.
/** @var array<int, User|int> $arrayItems */
$arrayItems = [];
view('static_content', [
    'items' => $arrayItems,
]);

/** @var \Illuminate\Support\Collection<int, string|int> $collectionItems */
$collectionItems = new \Illuminate\Support\Collection();
view('static_content', [
    'items' => $collectionItems,
]);
