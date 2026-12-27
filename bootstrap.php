<?php

declare(strict_types=1);

use Bladestan\Bootstrap\ForkedWorkerDetector;
use Bladestan\Bootstrap\PhpStanCommandResolver;
use Bladestan\Bootstrap\UnanalysedTemplateDetector;
use Bladestan\Discovery\TemplateDiscovery;
use Bladestan\Laravel\ApplicationBooter;

// Boots the project's Laravel application, and warns when a view directory is
// missing from PHPStan's `paths`. Templates are compiled by
// BladeTemplateParser.

// PHPStan runs this in every process, but the warnings should appear once, for
// whoever ran `analyse`.
/** @var list<string> $bladestanArgv */
$bladestanArgv = array_values(array_map(
    static fn (mixed $bladestanToken): string => is_scalar($bladestanToken) ? (string) $bladestanToken : '',
    (array) ($_SERVER['argv'] ?? []),
));
// Tests and editor integrations also load this file, with an argv of their own.
// PHPStan's binary defines __PHPSTAN_RUNNING__; its name is the fallback.
$bladestanCommandResolver = new PhpStanCommandResolver();
$bladestanIsPhpStanCli = defined('__PHPSTAN_RUNNING__')
    || str_starts_with(basename($bladestanArgv[0] ?? ''), 'phpstan');
// A forked worker inherits argv, so it takes a second check.
$bladestanIsWorkerProcess = $bladestanCommandResolver->isWorker($bladestanArgv)
    || (new ForkedWorkerDetector())->isWorker();
$bladestanIsAnalyseCommand = $bladestanIsPhpStanCli
    && ! $bladestanIsWorkerProcess
    && $bladestanCommandResolver->isAnalyse($bladestanArgv);

$bladestanReportUnanalysed = true;
/** @var list<string> $bladestanAnalysedPaths */
$bladestanAnalysedPaths = [];
/** @var list<string> $bladestanConfiguredPaths */
$bladestanConfiguredPaths = [];
$bladestanExtensionLoaded = false;
// Without the paths there is nothing to base the missing-directory warning on.
$bladestanPathsReadable = false;

// PHPStan makes its $container available in bootstrap files.
if (isset($container) && $container instanceof PHPStan\DependencyInjection\Container) {
    try {
        /** @var array{reportUnanalysedTemplates?: bool} $bladestanParameters */
        $bladestanParameters = $container->getParameter('bladestan');
        $bladestanExtensionLoaded = true;
        $bladestanReportUnanalysed = $bladestanParameters['reportUnanalysedTemplates'] ?? true;
    } catch (Throwable) {
        // extension.neon is not loaded, so there is nothing to warn about.
    }

    // An internal PHPStan parameter without a public alternative. Say so if it
    // ever disappears, or a missing view directory would go unnoticed.
    if ($bladestanExtensionLoaded) {
        try {
            /** @var list<string> $bladestanAnalysedPaths */
            $bladestanAnalysedPaths = $container->getParameter('analysedPaths');
            $bladestanPathsReadable = true;

            // The `paths` from the config file, which command-line paths
            // override in `analysedPaths`.
            try {
                /** @var list<string> $bladestanConfiguredPaths */
                $bladestanConfiguredPaths = $container->getParameter('analysedPathsFromConfig');
            } catch (Throwable) {
                $bladestanConfiguredPaths = $bladestanAnalysedPaths;
            }
        } catch (Throwable) {
            if ($bladestanIsAnalyseCommand) {
                fwrite(
                    STDERR,
                    'Warning: Bladestan could not read PHPStan\'s internal "analysedPaths" parameter, which it relies on to check that your Blade templates are among the analysed paths. '
                    . 'This usually means a PHPStan upgrade changed or removed it. If your view directory is missing from "paths", your templates will NOT be analysed and nothing will say so (view() call sites are still checked). '
                    . "Please report this at https://github.com/luxplus/bladestan/issues so the extension can be updated.\n",
                );
            }
        }
    }
}

$app = ApplicationBooter::boot();

// Based on the configured paths, so that running on just a few files does not
// trigger it.
if ($app !== null && $bladestanIsAnalyseCommand && $bladestanPathsReadable && $bladestanReportUnanalysed) {
    $bladestanNormalize = static fn (string $path): string => rtrim(
        str_replace('\\', '/', realpath($path) ?: $path),
        '/',
    );

    try {
        $bladestanViewRoots = array_values(
            array_map($bladestanNormalize, (new TemplateDiscovery())->getViewRoots())
        );

        $bladestanUnreached = (new UnanalysedTemplateDetector())->unreachedRoots(
            array_values(array_map($bladestanNormalize, $bladestanConfiguredPaths)),
            $bladestanViewRoots,
        );

        foreach ($bladestanUnreached as $bladestanUnreachedRoot) {
            fwrite(STDERR, sprintf(
                'Warning: Bladestan is not analysing the Blade templates in "%s" because it is missing from PHPStan\'s "paths" (view() call sites are still checked). '
                . "Add it to analyse your templates, or set parameters.bladestan.reportUnanalysedTemplates: false to silence.\n",
                $bladestanUnreachedRoot,
            ));
        }
    } catch (Throwable) {
        // View discovery failed; the advisory has nothing to say.
    }
}
