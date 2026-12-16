<?php

use App\Factories\ConfigurationFactory;
use App\Repositories\ConfigurationJsonRepository;
use App\Support\PhpFragmentFormatter;
use Tests\TestCase;

/*
| The formatter reads the active preset off the configuration repository, which
| is normally built from the command's input. There is no command here, so the
| repository is bound by hand to the preset Pint defaults to.
*/
uses(TestCase::class)->beforeEach(function () {
    app()->singleton(
        ConfigurationJsonRepository::class,
        fn () => new ConfigurationJsonRepository(null, 'laravel'),
    );
});

it('keeps the imports of a "<?php ... ?>" island it formats', function () {
    // The island is formatted on its own, so the markup that uses "CalculationMode"
    // is as far out of sight here as it is for the run over the whole file.
    $in = <<<'PHP'
    <?php

    use App\Enums\CalculationMode;
    use App\Models\User;

    $default = "all";
    ?>

    PHP;

    $out = (new PhpFragmentFormatter)->format($in);

    expect($out)->toContain('use App\Enums\CalculationMode;')
        ->toContain('use App\Models\User;')
        // The rest of the preset still runs over the island.
        ->toContain("\$default = 'all';");
});

it('keeps the imports of a fragment it formats', function () {
    $in = <<<'PHP'
    <?php
    use App\Models\User;
    $default = "all";

    PHP;

    $out = (new PhpFragmentFormatter)->format($in, fragment: true);

    expect($out)->toContain('use App\Models\User;')
        ->toContain("\$default = 'all';");
});

it('keeps the imports of a single file component it formats', function () {
    $in = <<<'PHP'
    <?php

    use App\Models\User;
    use Illuminate\View\Component;

    new class extends Component
    {
        public string $mode = "all";
    };
    ?>

    PHP;

    $out = (new PhpFragmentFormatter)->format($in);

    expect($out)->toContain('use App\Models\User;')
        ->toContain('use Illuminate\View\Component;')
        ->toContain("public string \$mode = 'all';");
});

it('returns unparseable code unchanged instead of throwing', function () {
    $in = <<<'PHP'
    <?php
    $x = 1;
    @extends('layouts.app')
    PHP;

    $out = (new PhpFragmentFormatter)->format($in);

    expect($out)->toBe($in);
});

it('returns unparseable fragment unchanged instead of throwing', function () {
    $in = <<<'PHP'
    <?php
    $x = [
    PHP;

    $out = (new PhpFragmentFormatter)->format($in, fragment: true);

    expect($out)->toBe($in);
});

it('formats an island the same way twice', function () {
    $in = <<<'PHP'
    <?php

    use App\Enums\CalculationMode;

    $default = "all";
    ?>

    PHP;

    $formatter = new PhpFragmentFormatter;

    $once = $formatter->format($in);

    expect($formatter->format($once))->toBe($once);
});

it('keeps the closing tag of an island when the preset enables it through a rule set', function (string $preset) {
    // "@PER-CS", "@PSR12" and "@Symfony" all enable "no_closing_tag", which would strip
    // the closing tag the island needs. The denylist has to apply to the expanded rules.
    app()->singleton(
        ConfigurationJsonRepository::class,
        fn () => new ConfigurationJsonRepository(null, $preset),
    );

    $out = (new PhpFragmentFormatter)->format("<?php \$label = \"Total\"; ?>\n");

    expect($out)->toContain('?>');
})->with(['per', 'psr12', 'symfony']);

it('uses the rules of the configuration PHP CS Fixer loaded', function () {
    // Parallel workers have no command input, only the compiled configuration.
    ConfigurationFactory::fromCompiled(['rules' => ['@PER-CS' => true, 'single_quote' => true], 'finder' => [], 'notName' => []]);

    $out = (new PhpFragmentFormatter)->format("<?php \$label = \"Total\"; ?>\n");

    expect($out)->toContain("'Total'")->toContain('?>');
});
