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
 * Query items in a memory dump by class, type, or other filters.
 */
class QueryCommand extends Command
{
    protected static $defaultName = 'query';

    protected function configure(): void
    {
        $this
            ->setDescription('Query items in a memory dump')
            ->addArgument('dump-file', InputArgument::REQUIRED, 'Path to the php-meminfo JSON dump')
            ->addOption('class', 'c', InputOption::VALUE_REQUIRED, 'Filter by class name (substring match)')
            ->addOption('type', 't', InputOption::VALUE_REQUIRED, 'Filter by type (object, array, string, etc.)')
            ->addOption('orphans-only', 'o', InputOption::VALUE_NONE, 'Only show orphaned items')
            ->addOption('min-size', null, InputOption::VALUE_REQUIRED, 'Minimum shallow size in bytes')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Max items to display', '50');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dumpFile = $input->getArgument('dump-file');
        $classFilter = $input->getOption('class');
        $typeFilter = $input->getOption('type');
        $orphansOnly = $input->getOption('orphans-only');
        $minSize = $input->getOption('min-size') ? (int) $input->getOption('min-size') : null;
        $limit = (int) $input->getOption('limit');

        $ctx = new AnalysisContext();
        $ctx->load($dumpFile);

        $results = [];
        foreach ($ctx->getItems() as $addr => $item) {
            if ($orphansOnly && !$ctx->isOrphan($addr)) {
                continue;
            }
            if ($typeFilter !== null && ($item['type'] ?? '') !== $typeFilter) {
                continue;
            }
            if ($classFilter !== null) {
                $class = $item['class'] ?? '';
                if (stripos($class, $classFilter) === false) {
                    continue;
                }
            }
            if ($minSize !== null && ($item['size'] ?? 0) < $minSize) {
                continue;
            }

            $results[$addr] = $item;
        }

        $output->writeln(sprintf('<info>Found %d matching items</info>', count($results)));
        $output->writeln('');

        $output->writeln(sprintf(
            '<comment>%-20s %-10s %-50s %10s %s</comment>',
            'Address',
            'Type',
            'Class / Symbol',
            'Size',
            'Orphan?'
        ));
        $output->writeln(str_repeat('-', 100));

        $shown = 0;
        foreach ($results as $addr => $item) {
            if ($shown >= $limit) {
                $output->writeln(sprintf('... and %d more', count($results) - $limit));
                break;
            }

            $label = ($item['type'] ?? '') === 'object'
                ? ($item['class'] ?? '(anonymous)')
                : ($item['symbol_name'] ?? '');

            $output->writeln(sprintf(
                '%-20s %-10s %-50s %10s %s',
                $addr,
                $item['type'] ?? '?',
                strlen($label) > 48 ? '...' . substr($label, -45) : $label,
                AnalysisContext::formatBytes($item['size'] ?? 0),
                $ctx->isOrphan($addr) ? 'YES' : 'no'
            ));
            $shown++;
        }

        return Command::SUCCESS;
    }
}
