<?php

declare(strict_types=1);

/*
 * This file is part of PHP CS Fixer.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *     Dariusz Rumiński <dariusz.ruminski@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace PhpCsFixer;

use App\BladeFormatter;
use App\Fixers\LaravelBlade\Fixer as LaravelBladeFixer;
use App\Fixers\LaravelBlade\NoUnusedImportsFixer as BladeAwareNoUnusedImportsFixer;
use App\Fixers\LaravelBlade\SkipBladeFilesFixer;
use App\Fixers\PrettierCacheFingerprint;
use App\Fixers\TypeAnnotationsOnlyFixer;
use PhpCsFixer\ConfigurationException\InvalidFixerConfigurationException;
use PhpCsFixer\Fixer\ConfigurableFixerInterface;
use PhpCsFixer\Fixer\FixerInterface;
use PhpCsFixer\Fixer\Import\FullyQualifiedStrictTypesFixer;
use PhpCsFixer\Fixer\Import\GlobalNamespaceImportFixer;
use PhpCsFixer\Fixer\Import\NoUnusedImportsFixer;
use PhpCsFixer\Fixer\Strict\DeclareStrictTypesFixer;
use PhpCsFixer\Fixer\WhitespacesAwareFixerInterface;
use PhpCsFixer\RuleSet\RuleSetInterface;
use Symfony\Component\Finder\Finder as SymfonyFinder;
use Symfony\Component\Finder\SplFileInfo;

/**
 * This overrides the default "FixerFactory" to register
 * Pint's custom fixers alongside the built-in ones,
 * ensuring they are available in parallel worker processes.
 *
 * @internal
 */
final class FixerFactory
{
    /**
     * Fixers that inject, remove or rewrite import statements and
     * therefore corrupt raw "<?php" chunks inside Blade templates.
     *
     * @var list<class-string<FixerInterface>>
     */
    private const BLADE_UNSAFE_FIXERS = [
        FullyQualifiedStrictTypesFixer::class,
        GlobalNamespaceImportFixer::class,
        DeclareStrictTypesFixer::class,
    ];

    private FixerNameValidator $nameValidator;

    /**
     * Lazy-loaded, use `getFixers()`.
     *
     * @var list<FixerInterface>|null
     */
    private ?array $fixers = null;

    /**
     * Built-in fixers are kept as class names until they are needed.
     *
     * @var array<string, class-string<FixerInterface>|FixerInterface>
     */
    private array $fixersByName = [];

    public function __construct()
    {
        $this->nameValidator = new FixerNameValidator;
    }

    public function setWhitespacesConfig(WhitespacesFixerConfig $config): self
    {
        foreach ($this->resolveFixers() as $fixer) {
            if ($fixer instanceof WhitespacesAwareFixerInterface) {
                $fixer->setWhitespacesConfig($config);
            }
        }

        return $this;
    }

    /**
     * @return list<FixerInterface>
     */
    public function getFixers(): array
    {
        $this->fixers = Utils::sortFixers($this->resolveFixers());

        return $this->fixers;
    }

    /**
     * Get fixer by its name. A built-in fixer is instantiated when it is first needed.
     */
    public function getFixer(string $name): FixerInterface
    {
        if (! isset($this->fixersByName[$name])) {
            throw new \UnexpectedValueException(\sprintf('Rule "%s" does not exist.', $name));
        }

        if (\is_string($this->fixersByName[$name])) {
            $this->fixersByName[$name] = $this->createBuiltInFixer($this->fixersByName[$name]);
        }

        return $this->fixersByName[$name];
    }

    /**
     * @return $this
     */
    public function registerBuiltInFixers(): self
    {
        static $builtInFixers = null;

        if ($builtInFixers === null) {
            /** @var list<array{string, class-string<FixerInterface>}> */
            $builtInFixers = [];

            $finder = SymfonyFinder::create()->files()
                ->in(dirname(__DIR__).'/vendor/friendsofphp/php-cs-fixer/src/Fixer')
                ->exclude(['Internal'])
                ->name('*Fixer.php')
                ->depth(1);

            /** @var SplFileInfo $file */
            foreach ($finder as $file) {
                $relativeNamespace = $file->getRelativePath();
                $fixerClass = 'PhpCsFixer\Fixer\\'.($relativeNamespace !== '' ? $relativeNamespace.'\\' : '').$file->getBasename('.php');
                $builtInFixers[] = [Utils::camelCaseToUnderscore($file->getBasename('Fixer.php')), $fixerClass];
            }
        }

        foreach ($builtInFixers as [$name, $class]) {
            $this->register($name, $class, false);
        }

        $this->registerCustomFixers([
            new TypeAnnotationsOnlyFixer,
            new LaravelBladeFixer(resolve(BladeFormatter::class)),
            new PrettierCacheFingerprint,
        ]);

        return $this;
    }

    /**
     * @param  iterable<FixerInterface>  $fixers
     * @return $this
     */
    public function registerCustomFixers(iterable $fixers): self
    {
        foreach ($fixers as $fixer) {
            if (isset($this->fixersByName[$fixer->getName()])) {
                continue;
            }

            $this->registerFixer($fixer, true);
        }

        return $this;
    }

    /**
     * @return $this
     */
    public function registerFixer(FixerInterface $fixer, bool $isCustom): self
    {
        $this->register($fixer->getName(), $fixer, $isCustom);

        return $this;
    }

    /**
     * @return $this
     */
    public function useRuleSet(RuleSetInterface $ruleSet): self
    {
        $fixersByName = [];
        $fixerConflicts = [];

        $fixerNames = array_keys($ruleSet->getRules());
        foreach ($fixerNames as $name) {
            $fixer = $this->getFixer($name);
            $config = $ruleSet->getRuleConfiguration($name);

            if ($config !== null) {
                if ($fixer instanceof ConfigurableFixerInterface) {
                    if (\count($config) < 1) {
                        throw new InvalidFixerConfigurationException($fixer->getName(), 'Configuration must be an array and may not be empty.');
                    }

                    $fixer->configure($config);
                } else {
                    throw new InvalidFixerConfigurationException($fixer->getName(), 'Is not configurable.');
                }
            }

            $fixersByName[$name] = $fixer;
            $conflicts = array_values(array_intersect($this->getFixersConflicts($fixer), $fixerNames));

            if (\count($conflicts) > 0) {
                $fixerConflicts[$name] = $conflicts;
            }
        }

        if (\count($fixerConflicts) > 0) {
            throw new \UnexpectedValueException($this->generateConflictMessage($fixerConflicts));
        }

        $this->fixers = null;
        $this->fixersByName = $fixersByName;

        return $this;
    }

    public function hasRule(string $name): bool
    {
        return isset($this->fixersByName[$name]);
    }

    /**
     * @param  class-string<FixerInterface>|FixerInterface  $fixer
     */
    private function register(string $name, string|FixerInterface $fixer, bool $isCustom): void
    {
        if ($this->hasRule($name)) {
            throw new \UnexpectedValueException(\sprintf('Fixer named "%s" is already registered.', $name));
        }

        if (! $this->nameValidator->isValid($name, $isCustom)) {
            throw new \UnexpectedValueException(\sprintf('Fixer named "%s" has invalid name.', $name));
        }

        $this->fixers = null;
        $this->fixersByName[$name] = $fixer;
    }

    /**
     * @param  class-string<FixerInterface>  $class
     */
    private function createBuiltInFixer(string $class): FixerInterface
    {
        $fixer = new $class;

        if ($fixer instanceof NoUnusedImportsFixer) {
            $fixer = new BladeAwareNoUnusedImportsFixer($fixer);
        }

        if (in_array($class, self::BLADE_UNSAFE_FIXERS, true)) {
            $fixer = new SkipBladeFilesFixer($fixer);
        }

        return $fixer;
    }

    /**
     * @return list<FixerInterface>
     */
    private function resolveFixers(): array
    {
        return $this->fixers ??= \array_map($this->getFixer(...), array_keys($this->fixersByName));
    }

    /**
     * @return list<string>
     */
    private function getFixersConflicts(FixerInterface $fixer): array
    {
        return [
            'blank_lines_before_namespace' => [
                'no_blank_lines_before_namespace',
                'single_blank_line_before_namespace',
            ],
            'no_blank_lines_before_namespace' => ['single_blank_line_before_namespace'],
            'single_import_per_statement' => ['group_import'],
        ][$fixer->getName()] ?? [];
    }

    /**
     * @param  array<string, list<string>>  $fixerConflicts
     */
    private function generateConflictMessage(array $fixerConflicts): string
    {
        $message = 'Rule contains conflicting fixers:';
        $report = [];

        foreach ($fixerConflicts as $fixer => $fixers) {
            $report[$fixer] = array_values(array_filter(
                $fixers,
                static fn (string $candidate): bool => ! \array_key_exists($candidate, $report) || ! \in_array($fixer, $report[$candidate], true),
            ));

            if (\count($report[$fixer]) > 0) {
                $message .= \sprintf("\n- \"%s\" with %s", $fixer, Utils::naturalLanguageJoin($report[$fixer]));
            }
        }

        return $message;
    }
}
