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
            require static::presetPath($localConfiguration->preset()),
            $localConfiguration->rules(),
        );

        $fingerprints = resolve(EnsurePrettierIsConfigured::class)->cacheFingerprints();

        if ($fingerprints !== []) {
            $rules[(new PrettierCacheFingerprint)->getName()] = ['fingerprints' => $fingerprints];
        }

        return $rules;
    }

    /**
     * Compile the configuration for the current run to a PHP CS Fixer config file.
     *
     * The main process and PHP CS Fixer's parallel workers both load this file through
     * PHP CS Fixer's own "--config" option, so every process runs the exact same rules
     * and custom fixers, without Pint having to hand the rules over in another way.
     */
    public static function compile(): string
    {
        // Written straight into the file tempnam() created, which only this user can read or write...
        $path = tempnam(sys_get_temp_dir(), 'pint-config-');

        register_shutdown_function(fn () => @unlink($path));

        file_put_contents($path, sprintf(
            "<?php\n\nreturn \\%s::fromCompiled(%s);\n",
            static::class,
            var_export([
                'rules' => static::rules(),
                'finder' => resolve(ConfigurationJsonRepository::class)->finder(),
            ], true),
        ));

        return $path;
    }

    /**
     * Creates a PHP CS Fixer Configuration from a compiled configuration.
     *
     * @param  array{rules: array<string, mixed>, finder: array<string, mixed>}  $compiled
     */
    public static function fromCompiled(array $compiled): ConfigInterface
    {
        app()->instance(static::LOADED_RULES, $compiled['rules']);

        return (new Config)
            ->setParallelConfig(ParallelConfigFactory::detect())
            ->setFinder(static::finderFrom($compiled['finder'], $compiled['rules']))
            ->setRules($compiled['rules'])
            ->setRiskyAllowed(true)
            ->setUsingCache(true)
            ->setUnsupportedPhpVersionAllowed(true)
            ->registerCustomFixers(static::customFixers());
    }

    /**
     * The rules of the configuration PHP CS Fixer loaded in this process, if any.
     *
     * @return array<string, mixed>|null
     */
    public static function loadedRules(): ?array
    {
        return app()->bound(static::LOADED_RULES) ? app(static::LOADED_RULES) : null;
    }

    /**
     * Get the path of the given preset's rules.
     */
    public static function presetPath(string $preset): string
    {
        return implode(DIRECTORY_SEPARATOR, [dirname(__DIR__, 2), 'resources', 'presets', "{$preset}.php"]);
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

        return static::finderFrom($localConfiguration->finder(), $localConfiguration->rules());
    }

    /**
     * Creates the finder instance from the given finder options and rules.
     *
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $rules
     * @return Finder
     */
    protected static function finderFrom(array $options, array $rules)
    {
        $finder = Finder::create()
            ->notName(static::notName($rules))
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
     * @param  array<string, mixed>|null  $rules
     * @return array<int, string>
     */
    public static function notName(?array $rules = null)
    {
        $notName = static::$notName;

        if (static::shouldExcludeBladeFiles($rules)) {
            $notName[] = '*.blade.php';
        }

        return $notName;
    }

    /**
     * Determine whether blade files should be excluded from formatting.
     *
     * @param  array<string, mixed>|null  $rules
     * @return bool
     */
    protected static function shouldExcludeBladeFiles(?array $rules = null)
    {
        $rules ??= resolve(ConfigurationJsonRepository::class)->rules();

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
