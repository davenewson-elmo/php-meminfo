<?php

namespace BitOne\PhpMemInfo\Console;

use BitOne\PhpMemInfo\Console\Command\DiffCommand;
use BitOne\PhpMemInfo\Console\Command\InteractiveCommand;
use BitOne\PhpMemInfo\Console\Command\LeakReportCommand;
use BitOne\PhpMemInfo\Console\Command\QueryCommand;
use BitOne\PhpMemInfo\Console\Command\ReferencePathCommand;
use BitOne\PhpMemInfo\Console\Command\SummaryCommand;
use BitOne\PhpMemInfo\Console\Command\SurvivorsCommand;
use Symfony\Component\Console\Application as BaseApplication;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @author    Benoit Jacquemont <benoit.jacquemont@gmail.com>
 * @copyright 2016 Benoit Jacquemont
 * @license   http://opensource.org/licenses/MIT MIT
 */
class Application extends BaseApplication
{
    public function __construct()
    {
        parent::__construct('PHP Meminfo Dump Analyzer', '0.1');

        $this->add(new InteractiveCommand());
        $this->add(new SummaryCommand());
        $this->add(new QueryCommand());
        $this->add(new ReferencePathCommand());
        $this->add(new DiffCommand());
        $this->add(new LeakReportCommand());
        $this->add(new SurvivorsCommand());
    }

    /**
     * If the first argument is a file rather than a command name,
     * rewrite the input to: interactive <file>
     *
     * This lets you run:
     *   php bin/analyzer /path/to/dump.json
     * instead of:
     *   php bin/analyzer interactive /path/to/dump.json
     */
    public function doRun(InputInterface $input, OutputInterface $output): int
    {
        $name = $input->getFirstArgument();

        if ($name !== null && !$this->has($name) && is_file($name)) {
            $input = new ArgvInput(['analyzer', 'interactive', $name]);
        }

        return parent::doRun($input, $output);
    }
}
