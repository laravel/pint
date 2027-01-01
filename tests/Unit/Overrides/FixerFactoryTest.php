<?php

use App\Fixers\LaravelBlade\NoUnusedImportsFixer;
use App\Fixers\LaravelBlade\SkipBladeFilesFixer;
use Symfony\Component\Process\Process;

it('creates built-in fixers only when a rule set needs them', function () {
    // Other tests may have loaded the vendor factory and its fixers already, so this runs in a fresh process.
    $process = new Process([PHP_BINARY], dirname(__DIR__, 3), input: <<<'PHP'
    <?php
    require 'vendor/autoload.php';
    require 'overrides/FixerFactory.php';
    (require 'bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    $factory = (new PhpCsFixer\FixerFactory)->registerBuiltInFixers()->useRuleSet(
        new PhpCsFixer\RuleSet\RuleSet(['declare_strict_types' => true, 'no_unused_imports' => true]),
    );

    echo json_encode([
        class_exists(PhpCsFixer\Fixer\Strict\StrictParamFixer::class, false),
        ...array_map(get_class(...), $factory->getFixers()),
    ]);
    PHP);

    expect(json_decode($process->mustRun()->getOutput(), true))
        ->toBe([false, SkipBladeFilesFixer::class, NoUnusedImportsFixer::class]);
});
