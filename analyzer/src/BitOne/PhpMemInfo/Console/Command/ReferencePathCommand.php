<?php

declare(strict_types=1);

namespace BitOne\PhpMemInfo\Console\Command;

use BitOne\PhpMemInfo\Analyzer\AnalysisContext;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Show the reference path from a root variable to a given item.
 * If the item is orphaned, reports that instead.
 */
class ReferencePathCommand extends Command
{
    protected static $defaultName = 'ref-path';

    protected function configure(): void
    {
        $this
            ->setDescription('Show reference path from root to a specific item')
            ->addArgument('dump-file', InputArgument::REQUIRED, 'Path to the php-meminfo JSON dump')
            ->addArgument('address', InputArgument::REQUIRED, 'Address (hex) of the item to trace');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dumpFile = $input->getArgument('dump-file');
        $address = $input->getArgument('address');

        $ctx = new AnalysisContext();
        $ctx->load($dumpFile);

        $item = $ctx->getItem($address);
        if ($item === null) {
            $output->writeln(sprintf('<error>Item not found: %s</error>', $address));
            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            '<info>Item:</info> %s [%s] size=%s',
            $ctx->getItemLabel($address),
            $address,
            AnalysisContext::formatBytes($item['size'] ?? 0)
        ));

        if ($ctx->isOrphan($address)) {
            $output->writeln('');
            $output->writeln('<comment>This item is ORPHANED (not reachable from any root variable)</comment>');

            $cycle = $ctx->findCycle($address);
            if (!empty($cycle)) {
                $output->writeln('');
                $output->writeln('<info>Cycle detected:</info>');
                foreach ($cycle as $step) {
                    $output->writeln(sprintf(
                        '  %s -[%s]-> %s',
                        $ctx->getItemLabel($step['address']),
                        $step['property'],
                        $ctx->getItemLabel($step['target'])
                    ));
                }
            }

            return Command::SUCCESS;
        }

        $path = $ctx->findReferencePath($address);
        if (empty($path)) {
            $output->writeln('<comment>No reference path found (item may be a root itself)</comment>');
            return Command::SUCCESS;
        }

        $output->writeln('');
        $output->writeln('<info>Reference path from root:</info>');
        foreach ($path as $i => $step) {
            $indent = str_repeat('  ', $i);
            $output->writeln(sprintf(
                '%s%s -[%s]->',
                $indent,
                $ctx->getItemLabel($step['address']),
                $step['property']
            ));
        }
        $output->writeln(sprintf(
            '%s%s',
            str_repeat('  ', count($path)),
            $ctx->getItemLabel($address)
        ));

        return Command::SUCCESS;
    }
}
