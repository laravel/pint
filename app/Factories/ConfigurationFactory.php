<?php

namespace App\Factories;

use App\Actions\EnsurePrettierIsConfigured;
use App\BladeFormatter;
use App\Fixers\LaravelBlade\Fixer;
use App\Fixers\PrettierCacheFingerprint;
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
     * Creates a PHP CS Fixer Configuration with the given array of rules.
     *
     * @param  array<string, array<string, array<int|string, string|int|string[]>|bool|string>|bool>  $rules
     * @return ConfigInterface
     */
    public static function preset($rules)
    {
        $mergedRules = array_merge($rules, resolve(ConfigurationJsonRepository::class)->rules());

        $fingerprints = resolve(EnsurePrettierIsConfigured::class)->cacheFingerprints();

        if ($fingerprints !== []) {
            $mergedRules[(new PrettierCacheFingerprint)->getName()] = ['fingerprints' => $fingerprints];
        }

        return (new Config)
            ->setParallelConfig(ParallelConfigFactory::detect())
            ->setFinder(self::finder())
            ->setRules($mergedRules)
            ->setRiskyAllowed(true)
            ->setUsingCache(true)
            ->setUnsupportedPhpVersionAllowed(true)
            ->registerCustomFixers(self::customFixers());
    }

    /**
     * The list of custom fixers Pint registers.
     *
     * @return array<int, FixerInterface>
     */
    public static function customFixers()
    {
        return [
            new Fixer(resolve(BladeFormatter::class)),
            new PrettierCacheFingerprint,
            ...self::userRegisteredFixers(),
        ];
    }

    /**
     * The environment variable used to hand the "customRules" classes to parallel workers.
     */
    public const CUSTOM_RULES_ENV = 'PINT_CUSTOM_RULES';

    /**
     * Instantiate the custom fixer classes registered under the "customRules"
     * key of the local configuration.
     *
     * @return array<int, FixerInterface>
     */
    protected static function userRegisteredFixers()
    {
        return self::instantiateFixers(resolve(ConfigurationJsonRepository::class)->customFixers());
    }

    /**
     * Instantiate the custom fixer classes the main process handed to this
     * parallel worker, which has no access to the "pint.json" file.
     *
     * @return array<int, FixerInterface>
     */
    public static function workerRegisteredFixers()
    {
        $classes = json_decode((string) getenv(self::CUSTOM_RULES_ENV), true);

        return self::instantiateFixers(is_array($classes) ? $classes : []);
    }

    /**
     * Expose the local "customRules" classes to the parallel workers spawned
     * from this process, returning the previous value so it can be restored.
     */
    public static function exposeCustomFixersToWorkers(): string|false
    {
        $previous = getenv(self::CUSTOM_RULES_ENV);

        putenv(self::CUSTOM_RULES_ENV.'='.json_encode(
            resolve(ConfigurationJsonRepository::class)->customFixers()
        ));

        return $previous;
    }

    /**
     * Restore the value returned by "exposeCustomFixersToWorkers".
     */
    public static function restoreCustomFixersEnvironment(string|false $previous): void
    {
        putenv($previous === false ? self::CUSTOM_RULES_ENV : self::CUSTOM_RULES_ENV.'='.$previous);
    }

    /**
     * @param  array<int, string>  $classes
     * @return array<int, FixerInterface>
     */
    protected static function instantiateFixers(array $classes)
    {
        return collect($classes)
            ->map(function (string $class) {
                if (! class_exists($class)) {
                    abort(1, sprintf(
                        'Custom fixer [%s] declared in "customRules" could not be found.',
                        $class,
                    ));
                }

                $fixer = new $class;

                if (! $fixer instanceof FixerInterface) {
                    abort(1, sprintf(
                        'Custom fixer [%s] must implement [%s].',
                        $class,
                        FixerInterface::class,
                    ));
                }

                return $fixer;
            })
            ->all();
    }

    /**
     * Creates the finder instance.
     *
     * @return Finder
     */
    public static function finder()
    {
        $localConfiguration = resolve(ConfigurationJsonRepository::class);

        $finder = Finder::create()
            ->notName(static::notName())
            ->exclude(static::$exclude)
            ->ignoreDotFiles(true)
            ->ignoreVCS(true);

        foreach ($localConfiguration->finder() as $method => $arguments) {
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
