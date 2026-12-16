<?php

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->tmp = sys_get_temp_dir().'/pint-parallel-'.bin2hex(random_bytes(6));

    mkdir($this->tmp.'/app', 0777, true);
});

afterEach(function () {
    (new Filesystem)->deleteDirectory($this->tmp);
});

it('applies custom fixers in parallel workers', function () {
    // PHP CS Fixer only hands files to workers when there are more than fit in one
    // worker's batch (10 by default), so this needs more files than that.
    foreach (range(1, 30) as $i) {
        file_put_contents($this->tmp."/app/File{$i}.php", "<?php\n\n// Remove me\n\$a = {$i};\n");
    }

    file_put_contents($this->tmp.'/pint.json', json_encode([
        'preset' => 'laravel',
        'rules' => ['Pint/phpdoc_type_annotations_only' => true],
    ]));

    $process = new Process([
        'php', 'pint', '--parallel', '--max-processes=2', '--config', $this->tmp.'/pint.json', $this->tmp,
    ], base_path());

    $process->setTimeout(120);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput().$process->getOutput());

    foreach (range(1, 30) as $i) {
        expect(file_get_contents($this->tmp."/app/File{$i}.php"))->toBe("<?php\n\n\$a = {$i};\n");
    }
});
