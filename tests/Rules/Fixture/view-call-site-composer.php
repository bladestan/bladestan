<?php

declare(strict_types=1);

namespace ViewCallSiteComposer;

use function view;

view('context.composed');
view('context/composed');
view('context.composed-wrong-type');
view('context.composed-child');
view('context.composed-child-needs-layout-data');
view('context.composed-failing');
