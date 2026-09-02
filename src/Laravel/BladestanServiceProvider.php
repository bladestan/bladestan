<?php

declare(strict_types=1);

namespace Bladestan\Laravel;

use Bladestan\Console\GenerateBladeSignaturesCommand;
use Illuminate\Support\ServiceProvider;

final class BladestanServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([GenerateBladeSignaturesCommand::class]);
        }
    }
}
