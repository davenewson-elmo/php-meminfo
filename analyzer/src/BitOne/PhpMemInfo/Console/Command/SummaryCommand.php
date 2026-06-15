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
 * Summarises a memory dump: total objects, memory by class, deep size attribution.
 */
class SummaryCommand extends Command
{
    protected static $defaultName = 'summary';

    protected function configure(): void
    {
        $this
            ->setDescription('Show memory summary grouped by class/type')
            ->addArgument('dump-file', InputArgument::REQUIRED, 'Path to the php-meminfo JSON dump')
            ->addOption('top', 't', InputOption::VALUE_REQUIRED, 'Show only top N classes', '30')
            ->addOption('orphans-only', 'o', InputOption::VALUE_NONE, 'Only summarise orphaned objects')
            ->addOption('deep', 'd', InputOption::VALUE_NONE, 'Include deep (retained) size column');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dumpFile = $input->getArgument('dump-file');
        $top = (int) $input->getOption('top');
        $orphansOnly = $input->getOption('orphans-only');
        $showDeep = $input->getOption('deep');

        $ctx = new AnalysisContext();
        $ctx->load($dumpFile);

        $header = $ctx->getHeader();
        $output->writeln(sprintf(
            '<info>Memory usage:</info> %s (real: %s)',
            AnalysisContext::formatBytes($header['memory_usage'] ?? 0),
            AnalysisContext::formatBytes($header['memory_usage_real'] ?? 0)
        ));
        $output->writeln(sprintf('<info>Total items:</info> %d', $ctx->getItemCount()));

        $filterAddrs = null;
        if ($orphansOnly) {
            $filterAddrs = $ctx->findOrphans();
            $output->writeln(sprintf('<info>Orphaned items:</info> %d', count($filterAddrs)));
        }

        $summary = $ctx->getClassSummary($filterAddrs);

        $deepSizes = [];
        if ($showDeep) {
            $allDeep = $ctx->computeDeepSizes();
            foreach ($summary as $class => $_) {
                $deepSizes[$class] = 0;
            }
            $addresses = $filterAddrs ?? array_keys($ctx->getItems());
            foreach ($addresses as $addr) {
                $item = $ctx->getItem($addr);
                if ($item === null) {
                    continue;
                }
                $label = ($item['type'] ?? '') === 'object'
                    ? ($item['class'] ?? '(anonymous)')
                    : ($item['type'] ?? 'unknown');
                $deepSizes[$label] = ($deepSizes[$label] ?? 0) + ($allDeep[$addr] ?? 0);
            }
        }

        $output->writeln('');
        $headerFmt = $showDeep
            ? '<comment>%-60s %8s %12s %12s</comment>'
            : '<comment>%-60s %8s %12s</comment>';
        $output->writeln(sprintf(
            $headerFmt,
            'Class / Type',
            'Count',
            'Shallow Size',
            ...($showDeep ? ['Deep Size'] : [])
        ));
        $output->writeln(str_repeat('-', $showDeep ? 96 : 82));

        $shown = 0;
        foreach ($summary as $class => $data) {
            if ($shown >= $top) {
                break;
            }

            $line = sprintf(
                '%-60s %8d %12s',
                strlen($class) > 58 ? '...' . substr($class, -55) : $class,
                $data['count'],
                AnalysisContext::formatBytes($data['size'])
            );

            if ($showDeep) {
                $line .= sprintf(' %12s', AnalysisContext::formatBytes($deepSizes[$class] ?? 0));
            }

            $output->writeln($line);
            $shown++;
        }

        return Command::SUCCESS;
    }
}
