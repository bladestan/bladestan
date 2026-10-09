<?php

declare(strict_types=1);

/** @param array<string, mixed> $data */
function sharedDataThatMayBeReplaced(array $data): mixed
{
    return view('context.shared-wrong-type-unresolved', $data);
}
