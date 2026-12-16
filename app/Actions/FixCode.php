<?php

namespace App\Actions;

use App\Factories\ConfigurationFactory;
use App\Factories\ConfigurationResolverFactory;
use App\Output\ProgressOutput;
use LaravelZero\Framework\Exceptions\ConsoleException;
use PhpCsFixer\Console\ConfigurationResolver;
use PhpCsFixer\Differ\NullDiffer;
use PhpCsFixer\Error\ErrorsManager;
use PhpCsFixer\Runner\Parallel\ParallelConfig;
use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;
use PhpCsFixer\Runner\Runner;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

class FixCode
{
    /**
     * Creates a new Fix Code instance.
     *
     * @param  ErrorsManager  $errors
     * @param  EventDispatcher  $events
     * @param  InputInterface  $input
     * @param  OutputInterface  $output
     * @param  ProgressOutput  $progress
     * @return void
     */
    public function __construct(
        protected $errors,
        protected $events,
        protected $input,
        protected $output,
        protected $progress,
    ) {
        //
    }

    /**
     * Fixes the project resolved by the current input and output.
     *
     * @return array{int, array<string, array{appliedFixers: array<int, string>, diff: string}>}
     */
    public function execute()
    {
        try {
            [$resolver, $totalFiles] = ConfigurationResolverFactory::fromIO($this->input, $this->output);
        } catch (ConsoleException $exception) {
            if ($exception->getExitCode() !== 0) {
                throw $exception;
            }

            return [0, []];
        }

        if (is_null($this->input->getOption('format')) && ! ConfigurationResolverFactory::runningInAgent()) {
            $this->progress->subscribe();
        }

        $previous = $this->input->getOption('parallel')
            ? ConfigurationFactory::exposeCustomFixersToWorkers()
            : null;

        try {
            /** @var array<string, array{appliedFixers: array<int, string>, diff: string}> $changes */
            $changes = (new Runner(
                $resolver->getFinder(),
                $resolver->getFixers(),
                $resolver->getDiffer(),
                $this->events,
                $this->errors,
                $resolver->getLinter(),
                $resolver->isDryRun(),
                $resolver->getCacheManager(),
                $resolver->getDirectory(),
                $resolver->shouldStopOnViolation(),
                $this->getParallelConfig($resolver),
                $this->getWorkerInput($resolver),
            ))->fix();
        } finally {
            if ($previous !== null) {
                ConfigurationFactory::restoreCustomFixersEnvironment($previous);
            }
        }

        return tap([$totalFiles, $changes], fn () => $this->progress->unsubscribe());
    }

    /**
     * Get the ParallelConfig for the number of cores.
     */
    private function getParallelConfig(ConfigurationResolver $resolver): ParallelConfig
    {
        if (! $this->input->getOption('parallel')) {
            return ParallelConfigFactory::sequential();
        }

        $maxProcesses = intval($this->input->getOption('max-processes') ?? 0);

        if ($maxProcesses < 1) {
            return $resolver->getParallelConfig();
        }

        $parallelConfig = $resolver->getParallelConfig();

        return new ParallelConfig(
            $maxProcesses,
            $parallelConfig->getFilesPerProcess(),
            $parallelConfig->getProcessTimeout()
        );
    }

    /**
     * Get the input PHP CS Fixer uses to build the parallel worker commands.
     */
    private function getWorkerInput(ConfigurationResolver $resolver): InputInterface
    {
        $input = new ArrayInput([], new InputDefinition([
            new InputOption('diff', null, InputOption::VALUE_REQUIRED),
            new InputOption('stop-on-violation', null, InputOption::VALUE_REQUIRED),
            new InputOption('allow-risky', null, InputOption::VALUE_REQUIRED),
            new InputOption('config', null, InputOption::VALUE_REQUIRED),
            new InputOption('rules', null, InputOption::VALUE_REQUIRED),
            new InputOption('using-cache', null, InputOption::VALUE_REQUIRED),
            new InputOption('cache-file', null, InputOption::VALUE_REQUIRED),
        ]));

        $input->setOption('diff', ! $resolver->getDiffer() instanceof NullDiffer);
        $input->setOption('stop-on-violation', $resolver->shouldStopOnViolation());
        $input->setOption('allow-risky', $resolver->getRiskyAllowed() ? 'yes' : 'no');
        $input->setOption('rules', json_encode($resolver->getRules()));
        $input->setOption('using-cache', $resolver->getUsingCache() ? 'yes' : 'no');
        $input->setOption('cache-file', $this->input->getOption('cache-file'));

        return $input;
    }
}
