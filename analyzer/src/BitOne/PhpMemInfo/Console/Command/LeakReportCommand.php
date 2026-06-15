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
 * Find orphaned objects that form reference cycles (memory leaks).
 *
 * For each orphaned cluster, reports:
 * - The objects involved and their classes
 * - The cycle path with class names and property names
 * - The RETAINED SIZE of the entire cluster (total memory including children reachable only through the cycle)
 * - A suggestion for which property to null to break the cycle and free the most memory
 */
class LeakReportCommand extends Command
{
    protected static $defaultName = 'leak-report';

    protected function configure(): void
    {
        $this
            ->setDescription('Find orphaned object cycles (memory leaks) with retained size and break suggestions')
            ->addArgument('dump-file', InputArgument::REQUIRED, 'Path to the php-meminfo JSON dump')
            ->addOption('top', 't', InputOption::VALUE_REQUIRED, 'Show only top N clusters by retained size', '20')
            ->addOption('min-size', null, InputOption::VALUE_REQUIRED, 'Minimum retained size in bytes to report', '0')
            ->addOption('class', 'c', InputOption::VALUE_REQUIRED, 'Filter to clusters containing this class (substring)')
            ->addOption('show-objects', null, InputOption::VALUE_NONE, 'List individual objects in each cluster');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dumpFile = $input->getArgument('dump-file');
        $top = (int) $input->getOption('top');
        $minSize = (int) $input->getOption('min-size');
        $classFilter = $input->getOption('class');
        $showObjects = $input->getOption('show-objects');

        $ctx = new AnalysisContext();
        $ctx->load($dumpFile);

        $output->writeln('<info>Finding orphaned objects...</info>');
        $orphans = $ctx->findOrphans();

        // Filter to objects only (cycles are between objects)
        $orphanObjects = [];
        foreach ($orphans as $addr) {
            $item = $ctx->getItem($addr);
            if ($item !== null && ($item['type'] ?? '') === 'object') {
                $orphanObjects[] = $addr;
            }
        }

        $output->writeln(sprintf('  Total items: %d', $ctx->getItemCount()));
        $output->writeln(sprintf('  Orphaned items: %d', count($orphans)));
        $output->writeln(sprintf('  Orphaned objects: %d', count($orphanObjects)));

        if (empty($orphanObjects)) {
            $output->writeln('');
            $output->writeln('<info>No orphaned objects found. No leaks detected.</info>');
            return Command::SUCCESS;
        }

        // Group orphans into connected components
        $output->writeln('');
        $output->writeln('<info>Grouping into connected components...</info>');
        $components = $ctx->findConnectedComponents($orphans);

        $output->writeln(sprintf('  Found %d connected components', count($components)));

        // Analyse each component
        $clusters = [];
        foreach ($components as $i => $component) {
            // Check if component contains any objects
            $objectCount = 0;
            $classes = [];
            foreach ($component as $addr) {
                $item = $ctx->getItem($addr);
                if ($item !== null && ($item['type'] ?? '') === 'object') {
                    $objectCount++;
                    $class = $item['class'] ?? '(anonymous)';
                    $classes[$class] = ($classes[$class] ?? 0) + 1;
                }
            }

            if ($objectCount === 0) {
                continue; // Skip non-object components
            }

            // Class filter
            if ($classFilter !== null) {
                $matchesFilter = false;
                foreach ($classes as $class => $_) {
                    if (stripos($class, $classFilter) !== false) {
                        $matchesFilter = true;
                        break;
                    }
                }
                if (!$matchesFilter) {
                    continue;
                }
            }

            // Find cycles within this component (deduplicated by address set)
            $cycles = [];
            $seenCycleSignatures = [];
            foreach ($component as $addr) {
                $item = $ctx->getItem($addr);
                if ($item === null || ($item['type'] ?? '') !== 'object') {
                    continue;
                }
                $cycle = $ctx->findCycle($addr);
                if (!empty($cycle)) {
                    // Deduplicate: normalize cycle to a canonical signature
                    $addrs = array_map(fn($s) => $s['address'], $cycle);
                    sort($addrs);
                    $sig = implode('|', $addrs);
                    if (!isset($seenCycleSignatures[$sig])) {
                        $seenCycleSignatures[$sig] = true;
                        $cycles[] = $cycle;
                    }
                }
            }

            // Calculate retained size of entire component
            $retainedSize = $ctx->computeClusterRetainedSize($component);

            if ($retainedSize < $minSize) {
                continue;
            }

            // Suggest cycle break point
            $breakSuggestion = null;
            if (!empty($cycles)) {
                $breakSuggestion = $ctx->suggestCycleBreak($component);
            }

            // Shallow size of just this component
            $shallowSize = 0;
            foreach ($component as $addr) {
                $shallowSize += $ctx->getShallowSize($addr);
            }

            $clusters[] = [
                'component' => $component,
                'object_count' => $objectCount,
                'total_count' => count($component),
                'classes' => $classes,
                'cycles' => $cycles,
                'shallow_size' => $shallowSize,
                'retained_size' => $retainedSize,
                'break_suggestion' => $breakSuggestion,
            ];
        }

        // Sort by retained size descending
        usort($clusters, fn(array $a, array $b) => $b['retained_size'] <=> $a['retained_size']);

        // Report
        $output->writeln('');
        $output->writeln(sprintf('<info>Found %d leak clusters (object components with cycles)</info>', count($clusters)));

        $totalRetained = 0;
        foreach ($clusters as $c) {
            $totalRetained += $c['retained_size'];
        }
        $output->writeln(sprintf('<info>Total retained memory in leak clusters:</info> %s', AnalysisContext::formatBytes($totalRetained)));

        $output->writeln('');
        $output->writeln(str_repeat('=', 100));

        $shown = 0;
        foreach ($clusters as $idx => $cluster) {
            if ($shown >= $top) {
                $remaining = count($clusters) - $top;
                $output->writeln(sprintf("\n... and %d more clusters", $remaining));
                break;
            }

            $output->writeln('');
            $output->writeln(sprintf(
                '<info>Cluster #%d</info> | %d objects (%d total items) | Shallow: %s | <comment>Retained: %s</comment>',
                $idx + 1,
                $cluster['object_count'],
                $cluster['total_count'],
                AnalysisContext::formatBytes($cluster['shallow_size']),
                AnalysisContext::formatBytes($cluster['retained_size'])
            ));

            // Class breakdown
            $output->writeln('  <info>Classes:</info>');
            arsort($cluster['classes']);
            $classesShown = 0;
            foreach ($cluster['classes'] as $class => $count) {
                if ($classesShown >= 15) {
                    $output->writeln(sprintf('    ... and %d more classes', count($cluster['classes']) - 15));
                    break;
                }
                $output->writeln(sprintf('    %4d x %s', $count, $class));
                $classesShown++;
            }

            // Cycles
            if (!empty($cluster['cycles'])) {
                $output->writeln(sprintf('  <info>Cycles found:</info> %d', count($cluster['cycles'])));
                foreach (array_slice($cluster['cycles'], 0, 3) as $ci => $cycle) {
                    $output->writeln(sprintf('    <comment>Cycle %d (%d edges):</comment>', $ci + 1, count($cycle)));
                    foreach ($cycle as $step) {
                        $sourceLabel = $ctx->getItemLabel($step['address']);
                        $targetLabel = $ctx->getItemLabel($step['target']);
                        $output->writeln(sprintf(
                            '      %s ->$%s-> %s',
                            $this->shortenClass($sourceLabel),
                            $step['property'],
                            $this->shortenClass($targetLabel)
                        ));
                    }
                }
                if (count($cluster['cycles']) > 3) {
                    $output->writeln(sprintf('    ... and %d more cycles', count($cluster['cycles']) - 3));
                }
            }

            // Break suggestion
            if ($cluster['break_suggestion'] !== null) {
                $suggestion = $cluster['break_suggestion'];
                $output->writeln('');
                $output->writeln('  <comment>Suggested fix to break the cycle:</comment>');
                $output->writeln(sprintf(
                    '    Null the property: <info>%s->$%s</info>',
                    $this->shortenClass($ctx->getItemLabel($suggestion['source'])),
                    $suggestion['property']
                ));
                $output->writeln(sprintf(
                    '    Target: %s',
                    $this->shortenClass($ctx->getItemLabel($suggestion['target']))
                ));
                $output->writeln(sprintf(
                    '    Estimated freed memory: <info>%s</info>',
                    AnalysisContext::formatBytes($suggestion['freed_estimate'])
                ));

                // Generate PHP code hint
                $sourceClass = $ctx->getItem($suggestion['source'])['class'] ?? null;
                if ($sourceClass !== null) {
                    $output->writeln('');
                    $output->writeln(sprintf(
                        '    PHP: <info>$instance->%s = null;</info>  // on %s',
                        $suggestion['property'],
                        $this->shortenClass($sourceClass)
                    ));
                }
            }

            // Individual objects (if requested)
            if ($showObjects) {
                $output->writeln('  <info>Objects:</info>');
                $objShown = 0;
                foreach ($cluster['component'] as $addr) {
                    $item = $ctx->getItem($addr);
                    if ($item === null || ($item['type'] ?? '') !== 'object') {
                        continue;
                    }
                    if ($objShown >= 50) {
                        $output->writeln(sprintf('    ... and %d more objects', $cluster['object_count'] - 50));
                        break;
                    }
                    $output->writeln(sprintf(
                        '    %s  %s  %s',
                        $addr,
                        $item['class'] ?? '?',
                        AnalysisContext::formatBytes($item['size'] ?? 0)
                    ));
                    $objShown++;
                }
            }

            $output->writeln(str_repeat('-', 100));
            $shown++;
        }

        return Command::SUCCESS;
    }

    /**
     * Shorten a fully-qualified class name to the last 2 segments.
     */
    private function shortenClass(string $class): string
    {
        $parts = explode('\\', $class);
        if (count($parts) <= 2) {
            return $class;
        }
        return '...' . implode('\\', array_slice($parts, -2));
    }
}
