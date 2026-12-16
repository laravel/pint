<?php

use App\Factories\ConfigurationFactory;
use App\Repositories\ConfigurationJsonRepository;
use Illuminate\Filesystem\Filesystem;
use Tests\TestCase;

/*
| Compiling resolves Pint's custom fixers, and the Blade one needs the booted
| application's Prettier binding.
*/
uses(TestCase::class)->beforeEach(function () {
    $this->tmp = sys_get_temp_dir().'/pint-compile-'.bin2hex(random_bytes(6));

    mkdir($this->tmp);
})->afterEach(function () {
    (new Filesystem)->deleteDirectory($this->tmp);
});

it('compiles the configuration to a file PHP CS Fixer can load', function () {
    file_put_contents($this->tmp.'/pint.json', json_encode([
        'preset' => 'psr12',
        'rules' => ['Pint/phpdoc_type_annotations_only' => true],
        'notName' => ['Skipped.php'],
    ]));
    file_put_contents($this->tmp.'/Kept.php', "<?php\n");
    file_put_contents($this->tmp.'/Skipped.php', "<?php\n");

    app()->singleton(
        ConfigurationJsonRepository::class,
        fn () => new ConfigurationJsonRepository($this->tmp.'/pint.json', null),
    );

    $config = require ConfigurationFactory::compile();

    $files = array_map(
        fn ($file) => $file->getFilename(),
        iterator_to_array($config->getFinder()->in($this->tmp), false),
    );

    $customFixers = array_map(fn ($fixer) => $fixer->getName(), $config->getCustomFixers());

    expect($config->getRules())->toBe(ConfigurationFactory::rules())
        ->and($config->getRules())->toHaveKeys(['@PSR12', 'Pint/phpdoc_type_annotations_only'])
        ->and($files)->toBe(['Kept.php'])
        ->and($customFixers)->toContain('Pint/phpdoc_type_annotations_only', 'Pint/laravel_blade')
        ->and(ConfigurationFactory::activeRules())->toBe($config->getRules());
});
