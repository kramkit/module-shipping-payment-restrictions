<?php

declare(strict_types=1);

namespace KramKit\ShippingPaymentRestrictions\Console;

use KramKit\ShippingPaymentRestrictions\Model\RegressionSuite;
use KramKit\ShippingPaymentRestrictions\Model\Simulator;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Simulate extends Command
{
    private const MAX_BYTES = 300000;

    public function __construct(private readonly Simulator $simulator, private readonly State $state)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:restrictions:simulate')
            ->setDescription('Compare live and proposed checkout rules against a JSON scenario.')
            ->addArgument('scenario', InputArgument::REQUIRED, 'Local JSON scenario file')
            ->addOption('draft', null, InputOption::VALUE_REQUIRED, 'Include an exported draft in the proposed rules')
            ->addOption(
                'fail-on-empty',
                null,
                InputOption::VALUE_NONE,
                'Return 2 if a proposed list is empty or a delivery has no payment'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $file = $input->getOption('draft');
            $scenario = $this->read($input->getArgument('scenario'));
            $draft = $file === null ? null : $this->read($file);
            $suite = array_key_exists('cases', $scenario);
            if ($suite && !is_array($scenario['cases'])) {
                throw new \InvalidArgumentException('Supply a list of checkout cases.');
            }
            $report = $this->state->emulateAreaCode(
                Area::AREA_ADMINHTML,
                fn() => $suite
                    ? (new RegressionSuite())->run($this->simulator, $scenario['cases'], $draft)
                    : $this->simulator->compare($scenario, $draft)
            );
            $output->writeln(json_encode(
                $report,
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
            ), OutputInterface::OUTPUT_RAW);
            if ($suite && !$report['passed']) {
                return 3;
            }
            $empty = $suite ? $report['has_empty'] : ($report['empty'] || $report['stranded']);
            return $empty && $input->getOption('fail-on-empty') ? 2 : Command::SUCCESS;
        } catch (\Exception $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return Command::FAILURE;
        }
    }

    private function read(string $file): array
    {
        if (!stream_is_local($file) || !is_file($file) || !is_readable($file)) {
            throw new \InvalidArgumentException('Provide a readable local JSON file up to 300 KB.');
        }
        $json = @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
        if ($json === false || strlen($json) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Provide a readable local JSON file up to 300 KB.');
        }
        $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data) || array_is_list($data)) {
            throw new \InvalidArgumentException('Provide one JSON object per file.');
        }
        return $data;
    }
}
