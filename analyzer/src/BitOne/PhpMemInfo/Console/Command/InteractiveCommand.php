<?php

declare(strict_types=1);

namespace BitOne\PhpMemInfo\Console\Command;

use BitOne\PhpMemInfo\Analyzer\AnalysisContext;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\Question;

/**
 * Interactive guided analysis of a memory dump.
 *
 * Loads a dump, shows a quick overview, and presents a menu of actions
 * so you don't need to know the individual command names or flags.
 */
class InteractiveCommand extends Command
{
    protected static $defaultName = 'interactive';

    protected function configure(): void
    {
        $this
            ->setDescription('Guided interactive analysis of a memory dump')
            ->addArgument('dump', InputArgument::REQUIRED, 'Path to a php-meminfo JSON dump');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dumpFile = $input->getArgument('dump');

        if (!file_exists($dumpFile)) {
            $output->writeln("<error>File not found: $dumpFile</error>");
            return Command::FAILURE;
        }

        $output->writeln('');
        $output->writeln('<comment>php-meminfo Analyzer</comment>');
        $output->writeln('');
        $output->writeln('  Take two dumps at different points (e.g. iteration 5 and 6 of a loop).');
        $output->writeln('  Use <info>diff</info> to compare them and see what grew between snapshots.');
        $output->writeln('  Use <info>query</info> to search for specific classes in the dump.');
        $output->writeln('  Use <info>ref-path</info> to trace an object back to its root and see why it is still alive.');
        $output->writeln('');
        $output->writeln('  All commands are also available directly:');
        $output->writeln('    php bin/analyzer summary /path/to/dump.json');
        $output->writeln('    php bin/analyzer diff /path/to/dump_A.json /path/to/dump_B.json');
        $output->writeln('');
        $output->writeln('<info>Loading dump...</info> ' . $dumpFile);

        $ctx = new AnalysisContext();
        $ctx->load($dumpFile);

        $header = $ctx->getHeader();
        $itemCount = $ctx->getItemCount();
        $orphans = $ctx->findOrphans();
        $orphanCount = count($orphans);

        $output->writeln('');
        $output->writeln('<info>== Dump Overview ==</info>');
        $output->writeln(sprintf('  Memory:  %s (emalloc) / %s (real)',
            AnalysisContext::formatBytes($header['memory_usage'] ?? 0),
            AnalysisContext::formatBytes($header['memory_usage_real'] ?? 0)
        ));
        $output->writeln(sprintf('  Items:   %s', number_format($itemCount)));
        $output->writeln(sprintf('  Orphans: %s', number_format($orphanCount)));
        $output->writeln('');

        $helper = $this->getHelper('question');

        while (true) {
            $question = new ChoiceQuestion(
                'What would you like to do?',
                [
                    'summary'    => 'Summary — top classes by count and size',
                    'orphans'    => 'Leak report — find orphaned cycles with break suggestions',
                    'survivors'  => 'GC survivors — objects that survived gc_collect_cycles()',
                    'query'      => 'Search — find items by class name',
                    'ref-path'   => 'Trace — show how an item reaches root (by address)',
                    'diff'       => 'Diff — compare with a second dump to find growth',
                    'quit'       => 'Quit',
                ],
                'summary'
            );
            $question->setErrorMessage('Invalid choice: %s');

            $choice = $helper->ask($input, $output, $question);
            $output->writeln('');

            switch ($choice) {
                case 'summary':
                    $this->runSubCommand('summary', ['dump-file' => $dumpFile], $output);
                    break;

                case 'orphans':
                    $this->runSubCommand('leak-report', ['dump-file' => $dumpFile], $output);
                    break;

                case 'survivors':
                    $this->runSubCommand('survivors', ['dump-file' => $dumpFile], $output);
                    break;

                case 'query':
                    $classQ = new Question('  Class name (or partial match): ');
                    $className = $helper->ask($input, $output, $classQ);
                    if ($className) {
                        $this->runSubCommand('query', [
                            'dump-file' => $dumpFile,
                            '--class' => $className,
                        ], $output);
                    }
                    break;

                case 'ref-path':
                    $addrQ = new Question('  Item address (0x...): ');
                    $addr = $helper->ask($input, $output, $addrQ);
                    if ($addr) {
                        $this->runSubCommand('ref-path', [
                            'dump-file' => $dumpFile,
                            'address' => $addr,
                        ], $output);
                    }
                    break;

                case 'diff':
                    $diffQ = new Question('  Path to second (later) dump: ');
                    $dumpB = $helper->ask($input, $output, $diffQ);
                    if ($dumpB && file_exists($dumpB)) {
                        $this->runSubCommand('diff', [
                            'dump-a' => $dumpFile,
                            'dump-b' => $dumpB,
                        ], $output);
                    } elseif ($dumpB) {
                        $output->writeln("<error>  File not found: $dumpB</error>");
                    }
                    break;

                case 'quit':
                    $output->writeln('Bye.');
                    return Command::SUCCESS;
            }

            $output->writeln('');
        }
    }

    private function runSubCommand(string $name, array $args, OutputInterface $output): void
    {
        $command = $this->getApplication()->find($name);
        $subInput = new ArrayInput($args);
        $subInput->setInteractive(false);

        try {
            $command->run($subInput, $output);
        } catch (\Throwable $e) {
            $output->writeln('<error>  Error: ' . $e->getMessage() . '</error>');
        }
    }
}
