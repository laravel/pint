<?php

namespace App\Factories;

use App\Actions\EnsurePrettierIsConfigured;
use App\BladeFormatter;
use App\Fixers\LaravelBlade\Fixer;
use App\Fixers\PrettierCacheFingerprint;
use App\Fixers\TypeAnnotationsOnlyFixer;
use App\Repositories\ConfigurationJsonRepository;
use PhpCsFixer\Config;
use PhpCsFixer\ConfigInterface;
use PhpCsFixer\Finder;
use PhpCsFixer\Fixer\FixerInterface;
use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;

class ConfigurationFactory
{
    /**
     * The list of files to ignore.
     *
     * @var array<int, string>
     */
    protected static $notName = [
        '_ide_helper_actions.php',
        '_ide_helper_models.php',
        '_ide_helper.php',
        '.phpstorm.meta.php',
    ];

    /**
     * The list of folders to ignore.
     *
     * @var array<int, string>
     */
    protected static $exclude = [
        'bootstrap/cache',
        'build',
        'node_modules',
        'storage',
    ];

    /**
     * The container key holding the rules of the loaded configuration.
     */
    protected const LOADED_RULES = 'pint.loaded-rules';

    /**
     * Resolve the rules for the current run: the preset, the "pint.json" rules, and Pint's own.
     *
     * @return array<string, mixed>
     */
    public static function rules()
    {
        $localConfiguration = resolve(ConfigurationJsonRepository::class);

        $rules = array_merge(
            require dirname(__DIR__, 2)."/resources/presets/{$localConfiguration->preset()}.php",
            $localConfiguration->rules(),
        );

        $fingerprints = resolve(EnsurePrettierIsConfigured::class)->cacheFingerprints();

        if ($fingerprints !== []) {
            $rules[(new PrettierCacheFingerprint)->getName()] = ['fingerprints' => $fingerprints];
        }

        return $rules;
    }

    /**
     * Compile the run's configuration to a file the main process and its parallel workers load via "--config".
     */
    public static function compile(): string
    {
        // tempnam() creates the file atomically, readable by this user only...
        $path = tempnam(sys_get_temp_dir(), 'pint-config-');

        register_shutdown_function(fn () => @unlink($path));

        file_put_contents($path, sprintf(
            "<?php\n\nreturn \\%s::fromCompiled(%s);\n",
            static::class,
            var_export([
                'rules' => static::rules(),
                'finder' => resolve(ConfigurationJsonRepository::class)->finder(),
                'notName' => static::notName(),
            ], true),
        ));

        return $path;
    }

    /**
     * Creates a PHP CS Fixer Configuration from a compiled configuration.
     *
     * @param  array{rules: array<string, mixed>, finder: array<string, mixed>, notName: array<int, string>}  $compiled
     */
    public static function fromCompiled(array $compiled): ConfigInterface
    {
        app()->instance(static::LOADED_RULES, $compiled['rules']);

        return (new Config)
            ->setParallelConfig(ParallelConfigFactory::detect())
            ->setFinder(static::finderFrom($compiled['finder'], $compiled['notName']))
            ->setRules($compiled['rules'])
            ->setRiskyAllowed(true)
            ->setUsingCache(true)
            ->setUnsupportedPhpVersionAllowed(true)
            ->registerCustomFixers(static::customFixers());
    }

    /**
     * The rules of the configuration loaded in this process, or the run's rules if none is (e.g. in tests).
     *
     * @return array<string, mixed>
     */
    public static function activeRules(): array
    {
        return app()->bound(static::LOADED_RULES) ? app(static::LOADED_RULES) : static::rules();
    }

    /**
     * The list of custom fixers Pint registers.
     *
     * @return array<int, FixerInterface>
     */
    public static function customFixers()
    {
        return [
            new TypeAnnotationsOnlyFixer,
            new Fixer(resolve(BladeFormatter::class)),
            new PrettierCacheFingerprint,
        ];
    }

    /**
     * Creates the finder instance.
     *
     * @return Finder
     */
    public static function finder()
    {
        $localConfiguration = resolve(ConfigurationJsonRepository::class);

        return static::finderFrom($localConfiguration->finder(), static::notName());
    }

    /**
     * Creates the finder instance from the given finder options and file names to ignore.
     *
     * @param  array<string, mixed>  $options
     * @param  array<int, string>  $notName
     * @return Finder
     */
    protected static function finderFrom(array $options, array $notName)
    {
        $finder = Finder::create()
            ->notName($notName)
            ->exclude(static::$exclude)
            ->ignoreDotFiles(true)
            ->ignoreVCS(true);

        foreach ($options as $method => $arguments) {
            if (! method_exists($finder, $method)) {
                abort(1, sprintf('Option [%s] is not valid.', $method));
            }

            $finder->{$method}($arguments);
        }

        return $finder;
    }

    /**
     * The list of files to ignore, accounting for the [Pint/Laravel_blade].
     *
     * @return array<int, string>
     */
    public static function notName()
    {
        $notName = static::$notName;

        if (static::shouldExcludeBladeFiles()) {
            $notName[] = '*.blade.php';
        }

        return $notName;
    }

    /**
     * Determine whether blade files should be excluded from formatting.
     *
     * @return bool
     */
    protected static function shouldExcludeBladeFiles()
    {
        $rules = resolve(ConfigurationJsonRepository::class)->rules();

        return ($rules['Pint/laravel_blade'] ?? false) === false;
    }

    /**
     * Check if a file path should be excluded based on finder rules.
     */
    public static function isPathExcluded(string $filePath): bool
    {
        $localConfiguration = resolve(ConfigurationJsonRepository::class);
        $basePath = getcwd();

        $relativePath = str_starts_with($filePath, $basePath)
            ? substr($filePath, strlen($basePath) + 1)
            : $filePath;

        $relativePath = str_replace('\\', '/', $relativePath);
        $fileName = basename($filePath);

        foreach (static::notName() as $pattern) {
            if (fnmatch($pattern, $fileName)) {
                return true;
            }
        }

        foreach (static::$exclude as $excludedFolder) {
            $excludedFolder = str_replace('\\', '/', $excludedFolder);
            if (str_starts_with($relativePath, $excludedFolder.'/') || $relativePath === $excludedFolder) {
                return true;
            }
        }

        $finderConfig = $localConfiguration->finder();

        if (isset($finderConfig['notName'])) {
            foreach ((array) $finderConfig['notName'] as $pattern) {
                if (fnmatch($pattern, $fileName)) {
                    return true;
                }
            }
        }

        if (isset($finderConfig['exclude'])) {
            foreach ((array) $finderConfig['exclude'] as $excludedFolder) {
                $excludedFolder = str_replace('\\', '/', $excludedFolder);
                if (str_starts_with($relativePath, $excludedFolder.'/') || $relativePath === $excludedFolder) {
                    return true;
                }
            }
        }

        if (isset($finderConfig['notPath'])) {
            foreach ((array) $finderConfig['notPath'] as $pattern) {
                if (fnmatch($pattern, $relativePath)) {
                    return true;
                }
            }
        }

        return false;
    }
}
