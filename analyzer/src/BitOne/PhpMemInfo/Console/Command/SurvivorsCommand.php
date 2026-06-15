<?php

declare(strict_types=1);

namespace BitOne\PhpMemInfo\Console\Command;

use BitOne\PhpMemInfo\Analyzer\AnalysisContext;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Survivors command: find objects in uncollectable cycles.
 *
 * After gc_collect_cycles() is called, any remaining orphaned objects are
 * "survivors" -- they're in uncollectable cycles that PHP's GC cannot free.
 *
 * This command:
 * - Filters orphaned objects from the dump
 * - Groups them by connected component (objects reachable from each other)
 * - For each component: finds all cycles, calculates total size, suggests break points
 */
class SurvivorsCommand extends Command
{
    protected static $defaultName = 'survivors';

    protected function configure(): void
    {
        $this
            ->setDescription('Find GC survivors: orphaned objects in uncollectable cycles')
            ->addArgument('dump-file', InputArgument::REQUIRED, 'Path to the php-meminfo JSON dump (taken after gc_collect_cycles)')
            ->addOption('top', 't', InputOption::VALUE_REQUIRED, 'Show only top N components by retained size', '20')
            ->addOption('min-objects', null, InputOption::VALUE_REQUIRED, 'Minimum object count to report a component', '2')
            ->addOption('class', 'c', InputOption::VALUE_REQUIRED, 'Filter to components containing this class (substring)')
            ->addOption('verbose-cycles', null, InputOption::VALUE_NONE, 'Show full cycle paths for each component')
            ->addOption('show-fix', null, InputOption::VALUE_NONE, 'Generate PHP code snippets for fixing each leak');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dumpFile = $input->getArgument('dump-file');
        $top = (int) $input->getOption('top');
        $minObjects = (int) $input->getOption('min-objects');
        $classFilter = $input->getOption('class');
        $verboseCycles = $input->getOption('verbose-cycles');
        $showFix = $input->getOption('show-fix');

        $ctx = new AnalysisContext();
        $ctx->load($dumpFile);

        $header = $ctx->getHeader();
        $output->writeln(sprintf(
            '<info>Memory:</info> %s | <info>Items:</info> %d',
            AnalysisContext::formatBytes($header['memory_usage'] ?? 0),
            $ctx->getItemCount()
        ));

        // Find all orphans
        $output->writeln('');
        $output->writeln('<info>Scanning for orphaned items (not reachable from any root)...</info>');
        $orphans = $ctx->findOrphans();
        $output->writeln(sprintf('  Orphaned items: %d', count($orphans)));

        if (empty($orphans)) {
            $output->writeln('');
            $output->writeln('<info>No orphaned items found. Memory is clean after GC.</info>');
            return Command::SUCCESS;
        }

        // Orphan memory
        $totalOrphanSize = 0;
        foreach ($orphans as $addr) {
            $totalOrphanSize += $ctx->getShallowSize($addr);
        }
        $output->writeln(sprintf('  Orphaned memory: %s', AnalysisContext::formatBytes($totalOrphanSize)));

        // Group into connected components
        $output->writeln('');
        $output->writeln('<info>Grouping orphans into connected components...</info>');
        $components = $ctx->findConnectedComponents($orphans);
        $output->writeln(sprintf('  Components: %d', count($components)));

        // Analyse each component
        $analysed = [];
        foreach ($components as $component) {
            // Count objects and classes
            $objectAddrs = [];
            $classes = [];
            $allTypes = [];
            foreach ($component as $addr) {
                $item = $ctx->getItem($addr);
                if ($item === null) {
                    continue;
                }

                $type = $item['type'] ?? 'unknown';
                $allTypes[$type] = ($allTypes[$type] ?? 0) + 1;

                if ($type === 'object') {
                    $objectAddrs[] = $addr;
                    $class = $item['class'] ?? '(anonymous)';
                    $classes[$class] = ($classes[$class] ?? 0) + 1;
                }
            }

            if (count($objectAddrs) < $minObjects) {
                continue;
            }

            // Class filter
            if ($classFilter !== null) {
                $match = false;
                foreach ($classes as $class => $_) {
                    if (stripos($class, $classFilter) !== false) {
                        $match = true;
                        break;
                    }
                }
                if (!$match) {
                    continue;
                }
            }

            // Find cycles (deduplicated by address set signature)
            $cycles = [];
            $seenCycleSignatures = [];
            foreach ($objectAddrs as $addr) {
                $cycle = $ctx->findCycle($addr);
                if (!empty($cycle)) {
                    $addrs = array_map(fn($s) => $s['address'], $cycle);
                    sort($addrs);
                    $sig = implode('|', $addrs);
                    if (!isset($seenCycleSignatures[$sig])) {
                        $seenCycleSignatures[$sig] = true;
                        $cycles[] = $cycle;
                    }
                }
            }

            // Retained size
            $retainedSize = $ctx->computeClusterRetainedSize($component);

            // Shallow size
            $shallowSize = 0;
            foreach ($component as $addr) {
                $shallowSize += $ctx->getShallowSize($addr);
            }

            // Break suggestion
            $breakSuggestion = $ctx->suggestCycleBreak($component);

            $analysed[] = [
                'component' => $component,
                'object_addrs' => $objectAddrs,
                'object_count' => count($objectAddrs),
                'total_count' => count($component),
                'classes' => $classes,
                'types' => $allTypes,
                'cycles' => $cycles,
                'cycle_count' => count($cycles),
                'shallow_size' => $shallowSize,
                'retained_size' => $retainedSize,
                'break_suggestion' => $breakSuggestion,
            ];
        }

        // Sort by retained size descending
        usort($analysed, fn(array $a, array $b) => $b['retained_size'] <=> $a['retained_size']);

        // Summary
        $totalSurvivorRetained = 0;
        $totalCyclicComponents = 0;
        foreach ($analysed as $a) {
            $totalSurvivorRetained += $a['retained_size'];
            if ($a['cycle_count'] > 0) {
                $totalCyclicComponents++;
            }
        }

        $output->writeln('');
        $output->writeln('<info>== Survivor Summary ==</info>');
        $output->writeln(sprintf('  Analysed components: %d', count($analysed)));
        $output->writeln(sprintf('  Components with cycles: %d', $totalCyclicComponents));
        $output->writeln(sprintf('  Total retained memory: <comment>%s</comment>', AnalysisContext::formatBytes($totalSurvivorRetained)));
        $output->writeln('');

        if (empty($analysed)) {
            $output->writeln('<info>No significant survivor components found.</info>');
            return Command::SUCCESS;
        }

        // Detailed reports
        $output->writeln(str_repeat('=', 100));

        $shown = 0;
        $fixSnippets = [];

        foreach ($analysed as $idx => $comp) {
            if ($shown >= $top) {
                $remaining = count($analysed) - $top;
                $output->writeln(sprintf("\n... and %d more components", $remaining));
                break;
            }

            $hasCycles = $comp['cycle_count'] > 0;
            $label = $hasCycles ? '<error> UNCOLLECTABLE </error>' : '<comment> no cycles </comment>';

            $output->writeln('');
            $output->writeln(sprintf(
                '<info>Component #%d</info> %s | %d objects (%d items) | Shallow: %s | <comment>Retained: %s</comment>',
                $idx + 1,
                $label,
                $comp['object_count'],
                $comp['total_count'],
                AnalysisContext::formatBytes($comp['shallow_size']),
                AnalysisContext::formatBytes($comp['retained_size'])
            ));

            // Type breakdown
            if (count($comp['types']) > 1) {
                $typeParts = [];
                foreach ($comp['types'] as $type => $count) {
                    $typeParts[] = "{$count} {$type}";
                }
                $output->writeln('  Types: ' . implode(', ', $typeParts));
            }

            // Class breakdown
            $output->writeln('  <info>Classes:</info>');
            arsort($comp['classes']);
            $classesShown = 0;
            foreach ($comp['classes'] as $class => $count) {
                if ($classesShown >= 10) {
                    $output->writeln(sprintf('    ... and %d more classes', count($comp['classes']) - 10));
                    break;
                }
                $output->writeln(sprintf('    %4d x %s', $count, $class));
                $classesShown++;
            }

            // Cycles
            if ($hasCycles) {
                $output->writeln(sprintf('  <info>Cycles:</info> %d found', $comp['cycle_count']));

                $cyclesToShow = $verboseCycles ? $comp['cycles'] : array_slice($comp['cycles'], 0, 2);
                foreach ($cyclesToShow as $ci => $cycle) {
                    $output->writeln(sprintf('    <comment>Cycle %d (%d edges):</comment>', $ci + 1, count($cycle)));
                    foreach ($cycle as $step) {
                        $sourceLabel = $ctx->getItemLabel($step['address']);
                        $targetLabel = $ctx->getItemLabel($step['target']);
                        $output->writeln(sprintf(
                            '      %s -[$%s]-> %s',
                            $this->shortenClass($sourceLabel),
                            $step['property'],
                            $this->shortenClass($targetLabel)
                        ));
                    }
                }

                if (!$verboseCycles && $comp['cycle_count'] > 2) {
                    $output->writeln(sprintf('    ... %d more cycles (use --verbose-cycles to show all)', $comp['cycle_count'] - 2));
                }
            }

            // Break suggestion
            if ($comp['break_suggestion'] !== null) {
                $suggestion = $comp['break_suggestion'];
                $sourceClass = $ctx->getItem($suggestion['source'])['class'] ?? null;
                $targetClass = $ctx->getItem($suggestion['target'])['class'] ?? null;

                $output->writeln('');
                $output->writeln('  <comment>Recommended fix:</comment>');
                $output->writeln(sprintf(
                    '    Null <info>%s->$%s</info> (target: %s)',
                    $sourceClass ? $this->shortenClass($sourceClass) : $suggestion['source'],
                    $suggestion['property'],
                    $targetClass ? $this->shortenClass($targetClass) : $suggestion['target']
                ));
                $output->writeln(sprintf(
                    '    Estimated freed: <info>%s</info>',
                    AnalysisContext::formatBytes($suggestion['freed_estimate'])
                ));

                if ($showFix && $sourceClass !== null) {
                    $fixSnippets[] = [
                        'component' => $idx + 1,
                        'class' => $sourceClass,
                        'property' => $suggestion['property'],
                        'target_class' => $targetClass,
                        'freed' => $suggestion['freed_estimate'],
                    ];
                }
            }

            $output->writeln(str_repeat('-', 100));
            $shown++;
        }

        // PHP fix snippets
        if ($showFix && !empty($fixSnippets)) {
            $output->writeln('');
            $output->writeln('<info>== Suggested PHP Fix Code ==</info>');
            $output->writeln('');
            $output->writeln('// Add this cleanup code before the objects go out of scope,');
            $output->writeln('// or in a __destruct / reset method:');
            $output->writeln('');

            foreach ($fixSnippets as $fix) {
                $output->writeln(sprintf(
                    '// Component #%d: %s -> %s (frees ~%s)',
                    $fix['component'],
                    $this->shortenClass($fix['class']),
                    $fix['target_class'] ? $this->shortenClass($fix['target_class']) : '?',
                    AnalysisContext::formatBytes($fix['freed'])
                ));

                // Generate appropriate code based on property name
                $prop = $fix['property'];
                if (is_numeric($prop)) {
                    // Array index
                    $output->writeln(sprintf(
                        '// $instance[%s] = null;  // or unset($instance[%s]);',
                        $prop,
                        $prop
                    ));
                } else {
                    $output->writeln(sprintf(
                        '// $instance->%s = null;',
                        $prop
                    ));
                }
                $output->writeln('');
            }
        }

        return Command::SUCCESS;
    }

    private function shortenClass(string $class): string
    {
        $parts = explode('\\', $class);
        if (count($parts) <= 2) {
            return $class;
        }
        return '...' . implode('\\', array_slice($parts, -2));
    }
}
