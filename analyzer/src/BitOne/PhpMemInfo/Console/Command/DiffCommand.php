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
 * Two-dump differential analysis.
 *
 * Compares dump B against dump A and shows:
 * - Objects present in B but not in A, grouped by class
 * - Total memory growth attributed to each class
 * - Focus on ORPHANED new objects (leak candidates)
 */
class DiffCommand extends Command
{
    protected static $defaultName = 'diff';

    protected function configure(): void
    {
        $this
            ->setDescription('Compare two dumps to find memory growth and new leak candidates')
            ->addArgument('dump-a', InputArgument::REQUIRED, 'Path to the EARLIER php-meminfo JSON dump')
            ->addArgument('dump-b', InputArgument::REQUIRED, 'Path to the LATER php-meminfo JSON dump')
            ->addOption('top', 't', InputOption::VALUE_REQUIRED, 'Show only top N classes', '30')
            ->addOption('orphans-only', 'o', InputOption::VALUE_NONE, 'Only show new objects that are orphaned in dump B')
            ->addOption('show-cycles', null, InputOption::VALUE_NONE, 'Detect cycles among new orphaned objects');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dumpFileA = $input->getArgument('dump-a');
        $dumpFileB = $input->getArgument('dump-b');
        $top = (int) $input->getOption('top');
        $orphansOnly = $input->getOption('orphans-only');
        $showCycles = $input->getOption('show-cycles');

        // Load both dumps
        $output->writeln('<info>Loading dump A...</info> ' . $dumpFileA);
        $ctxA = new AnalysisContext();
        $ctxA->load($dumpFileA);

        $output->writeln('<info>Loading dump B...</info> ' . $dumpFileB);
        $ctxB = new AnalysisContext();
        $ctxB->load($dumpFileB);

        // Memory overview
        $headerA = $ctxA->getHeader();
        $headerB = $ctxB->getHeader();
        $memA = $headerA['memory_usage'] ?? 0;
        $memB = $headerB['memory_usage'] ?? 0;
        $memDelta = $memB - $memA;

        $output->writeln('');
        $output->writeln('<info>== Memory Overview ==</info>');
        $output->writeln(sprintf('  Dump A: %s (%d items)', AnalysisContext::formatBytes($memA), $ctxA->getItemCount()));
        $output->writeln(sprintf('  Dump B: %s (%d items)', AnalysisContext::formatBytes($memB), $ctxB->getItemCount()));
        $output->writeln(sprintf(
            '  Delta:  %s%s (%+d items)',
            $memDelta >= 0 ? '+' : '',
            AnalysisContext::formatBytes(abs($memDelta)),
            $ctxB->getItemCount() - $ctxA->getItemCount()
        ));

        // Find items present in B but not A (by address)
        $itemsA = $ctxA->getItems();
        $itemsB = $ctxB->getItems();

        $newAddresses = [];
        $removedAddresses = [];

        foreach ($itemsB as $addr => $_) {
            if (!isset($itemsA[$addr])) {
                $newAddresses[] = $addr;
            }
        }

        foreach ($itemsA as $addr => $_) {
            if (!isset($itemsB[$addr])) {
                $removedAddresses[] = $addr;
            }
        }

        $output->writeln('');
        $output->writeln(sprintf('  New items in B:     %d', count($newAddresses)));
        $output->writeln(sprintf('  Removed from A:     %d', count($removedAddresses)));

        // Orphan analysis on new items
        $newOrphans = [];
        $newRooted = [];
        foreach ($newAddresses as $addr) {
            if ($ctxB->isOrphan($addr)) {
                $newOrphans[] = $addr;
            } else {
                $newRooted[] = $addr;
            }
        }

        $output->writeln(sprintf('  New orphaned items: %d', count($newOrphans)));
        $output->writeln(sprintf('  New rooted items:   %d', count($newRooted)));

        // Calculate total memory of new orphans
        $orphanMemory = 0;
        foreach ($newOrphans as $addr) {
            $orphanMemory += $ctxB->getShallowSize($addr);
        }
        $output->writeln(sprintf('  New orphan memory:  %s', AnalysisContext::formatBytes($orphanMemory)));

        // Class breakdown of new items
        $filterAddrs = $orphansOnly ? $newOrphans : $newAddresses;

        $output->writeln('');
        $output->writeln(sprintf(
            '<info>== %s New Items by Class ==</info>',
            $orphansOnly ? 'Orphaned' : 'All'
        ));

        $classSummary = $ctxB->getClassSummary($filterAddrs);

        if (empty($classSummary)) {
            $output->writeln('  No new items to report.');
            return Command::SUCCESS;
        }

        $output->writeln(sprintf(
            '<comment>  %-55s %8s %12s</comment>',
            'Class / Type',
            'Count',
            'Size'
        ));
        $output->writeln('  ' . str_repeat('-', 78));

        $shown = 0;
        foreach ($classSummary as $class => $data) {
            if ($shown >= $top) {
                break;
            }

            $output->writeln(sprintf(
                '  %-55s %8d %12s',
                strlen($class) > 53 ? '...' . substr($class, -50) : $class,
                $data['count'],
                AnalysisContext::formatBytes($data['size'])
            ));
            $shown++;
        }

        // Per-class diff: compare A summary vs B summary
        $output->writeln('');
        $output->writeln('<info>== Class Count Changes (B vs A) ==</info>');

        $summaryA = $ctxA->getClassSummary();
        $summaryB = $ctxB->getClassSummary();

        $allClasses = array_unique(array_merge(array_keys($summaryA), array_keys($summaryB)));
        $diffs = [];
        foreach ($allClasses as $class) {
            $countA = $summaryA[$class]['count'] ?? 0;
            $countB = $summaryB[$class]['count'] ?? 0;
            $sizeA = $summaryA[$class]['size'] ?? 0;
            $sizeB = $summaryB[$class]['size'] ?? 0;
            $countDelta = $countB - $countA;
            $sizeDelta = $sizeB - $sizeA;

            if ($countDelta !== 0) {
                $diffs[$class] = [
                    'count_a' => $countA,
                    'count_b' => $countB,
                    'count_delta' => $countDelta,
                    'size_a' => $sizeA,
                    'size_b' => $sizeB,
                    'size_delta' => $sizeDelta,
                ];
            }
        }

        // Sort by size delta descending
        uasort($diffs, fn(array $a, array $b) => abs($b['size_delta']) <=> abs($a['size_delta']));

        $output->writeln(sprintf(
            '<comment>  %-50s %8s %8s %10s %12s</comment>',
            'Class / Type',
            'In A',
            'In B',
            'Delta',
            'Size Delta'
        ));
        $output->writeln('  ' . str_repeat('-', 92));

        $shown = 0;
        foreach ($diffs as $class => $d) {
            if ($shown >= $top) {
                break;
            }

            $sizeDeltaStr = ($d['size_delta'] >= 0 ? '+' : '') . AnalysisContext::formatBytes(abs($d['size_delta']));
            $countDeltaStr = ($d['count_delta'] >= 0 ? '+' : '') . $d['count_delta'];

            $output->writeln(sprintf(
                '  %-50s %8d %8d %10s %12s',
                strlen($class) > 48 ? '...' . substr($class, -45) : $class,
                $d['count_a'],
                $d['count_b'],
                $countDeltaStr,
                $sizeDeltaStr
            ));
            $shown++;
        }

        // Trace ref-paths for classes that grew
        if (!empty($diffs)) {
            $output->writeln('');
            $output->writeln('<info>== Ref-Paths for Growing Classes ==</info>');
            $output->writeln('  Sampling new instances of each growing class to show where they are rooted.');
            $output->writeln('');

            $addrsA = array_keys($ctxA->getItems());
            $addrsASet = array_flip($addrsA);

            $traced = 0;
            foreach ($diffs as $class => $d) {
                if ($d['count_delta'] <= 0) {
                    continue;
                }
                // Skip scalars — only trace objects
                if (in_array($class, ['string', 'array', 'int', 'bool', 'null', 'float', 'int|float'], true)) {
                    continue;
                }

                // Find instances of this class in B that weren't in A (by address)
                $newInstances = [];
                foreach ($ctxB->getItems() as $addr => $item) {
                    if (($item['class'] ?? $item['type'] ?? '') === $class && !isset($addrsASet[$addr])) {
                        $newInstances[] = $addr;
                        if (count($newInstances) >= 3) {
                            break; // Sample up to 3
                        }
                    }
                }

                if (empty($newInstances)) {
                    continue;
                }

                $output->writeln(sprintf('  <comment>%s</comment> (+%d instances)', $class, $d['count_delta']));

                foreach ($newInstances as $addr) {
                    $path = $ctxB->findReferencePath($addr);
                    if (!empty($path)) {
                        $pathParts = [];
                        foreach ($path as $step) {
                            $label = $ctxB->getItemLabel($step['address']);
                            $prop = $step['property'] ?? '';
                            $pathParts[] = $prop ? "$label.\$$prop" : $label;
                        }
                        // Show the path, truncated if very long
                        $pathStr = implode(' -> ', $pathParts);
                        if (strlen($pathStr) > 120) {
                            $pathStr = implode(' -> ', array_slice($pathParts, 0, 3))
                                . ' -> ... -> '
                                . implode(' -> ', array_slice($pathParts, -2));
                        }
                        $output->writeln("    $addr: $pathStr");
                    } else {
                        // Orphaned — check for cycle
                        $cycle = $ctxB->findCycle($addr);
                        if (!empty($cycle)) {
                            $cycleParts = array_map(fn($a) => $ctxB->getItemLabel($a), $cycle);
                            $output->writeln("    $addr: (orphan, cycle: " . implode(' -> ', $cycleParts) . ')');
                        } else {
                            $output->writeln("    $addr: (orphan, no cycle)");
                        }
                    }
                }
                $output->writeln('');

                if (++$traced >= 10) {
                    $output->writeln('  (showing top 10 growing classes)');
                    break;
                }
            }
        }

        // Cycle detection among new orphans
        if ($showCycles && !empty($newOrphans)) {
            $output->writeln('');
            $output->writeln('<info>== Cycles Among New Orphaned Objects ==</info>');

            // Only consider new orphaned objects
            $newOrphanObjects = [];
            foreach ($newOrphans as $addr) {
                $item = $ctxB->getItem($addr);
                if ($item !== null && ($item['type'] ?? '') === 'object') {
                    $newOrphanObjects[] = $addr;
                }
            }

            if (empty($newOrphanObjects)) {
                $output->writeln('  No new orphaned objects to check for cycles.');
            } else {
                $components = $ctxB->findConnectedComponents($newOrphans);

                $cyclicComponents = 0;
                foreach ($components as $component) {
                    // Check if this component has any cycles
                    $hasCycle = false;
                    foreach ($component as $addr) {
                        $item = $ctxB->getItem($addr);
                        if ($item === null || ($item['type'] ?? '') !== 'object') {
                            continue;
                        }
                        $cycle = $ctxB->findCycle($addr);
                        if (!empty($cycle)) {
                            $hasCycle = true;
                            break;
                        }
                    }

                    if (!$hasCycle) {
                        continue;
                    }

                    $cyclicComponents++;
                    $retainedSize = $ctxB->computeClusterRetainedSize($component);
                    $classes = [];
                    foreach ($component as $addr) {
                        $item = $ctxB->getItem($addr);
                        if ($item !== null && ($item['type'] ?? '') === 'object') {
                            $class = $item['class'] ?? '(anonymous)';
                            $classes[$class] = ($classes[$class] ?? 0) + 1;
                        }
                    }

                    $output->writeln(sprintf(
                        '  Component: %d items, retained %s',
                        count($component),
                        AnalysisContext::formatBytes($retainedSize)
                    ));
                    arsort($classes);
                    foreach (array_slice($classes, 0, 5, true) as $class => $count) {
                        $output->writeln(sprintf('    %4d x %s', $count, $class));
                    }

                    $breakSuggestion = $ctxB->suggestCycleBreak($component);
                    if ($breakSuggestion !== null) {
                        $output->writeln(sprintf(
                            '    Break: %s->$%s (frees ~%s)',
                            $this->shortenClass($ctxB->getItemLabel($breakSuggestion['source'])),
                            $breakSuggestion['property'],
                            AnalysisContext::formatBytes($breakSuggestion['freed_estimate'])
                        ));
                    }
                    $output->writeln('');
                }

                if ($cyclicComponents === 0) {
                    $output->writeln('  No cycles found among new orphaned objects.');
                } else {
                    $output->writeln(sprintf('  Total cyclic components: %d', $cyclicComponents));
                }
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
