<?php

use LaravelZero\Framework\Exceptions\ConsoleException;
use Symfony\Component\Process\Process;

it('fixes code using a custom fixer class registered in pint.json', function () {
    [$statusCode, $output] = run('default', [
        'path' => base_path('tests/Fixtures/custom-fixer/comment.php'),
        '--config' => base_path('tests/Fixtures/custom-fixer/pint.json'),
    ]);

    expect($statusCode)->toBe(1)
        ->and($output)->toContain('App/remove_comment')
        ->and($output)->toContain('-// This comment should be removed by the custom fixer.');
});

it('fails clearly when a custom fixer class does not exist', function () {
    run('default', [
        'path' => base_path('tests/Fixtures/custom-fixer-invalid-class/comment.php'),
        '--config' => base_path('tests/Fixtures/custom-fixer-invalid-class/pint.json'),
    ]);
})->throws(ConsoleException::class, 'Custom fixer [App\\Fixers\\DoesNotExist] declared in "customRules" could not be found.');

it('fails clearly when a custom fixer class does not implement FixerInterface', function () {
    run('default', [
        'path' => base_path('tests/Fixtures/custom-fixer-not-a-fixer/comment.php'),
        '--config' => base_path('tests/Fixtures/custom-fixer-not-a-fixer/pint.json'),
    ]);
})->throws(ConsoleException::class, 'Custom fixer [Tests\\Fixtures\\CustomFixer\\NotAFixer] must implement [PhpCsFixer\\Fixer\\FixerInterface].');

it('registers custom fixer classes in parallel workers', function () {
    $directory = sys_get_temp_dir().'/pint-custom-fixer-'.bin2hex(random_bytes(6));
    mkdir($directory);

    register_shutdown_function(function () use ($directory) {
        array_map('unlink', glob($directory.'/*'));
        @rmdir($directory);
    });

    foreach (range(1, 40) as $i) {
        copy(base_path('tests/Fixtures/custom-fixer/comment.php'), "{$directory}/file{$i}.php");
    }

    $process = new Process([
        'php', 'pint', '--parallel', '--max-processes', '2', '--test',
        '--config', base_path('tests/Fixtures/custom-fixer/pint.json'),
        $directory,
    ], base_path(), ['AI_AGENT' => null, 'CLAUDECODE' => null, 'CLAUDE_CODE' => null]);

    $process->setTimeout(120);
    $process->run();

    $output = str_replace('\\/', '/', $process->getOutput().$process->getErrorOutput());

    expect($output)->not->toContain('unknown fixers')
        ->and($output)->toContain('App/remove_comment')
        ->and($process->getExitCode())->toBe(1);
});
