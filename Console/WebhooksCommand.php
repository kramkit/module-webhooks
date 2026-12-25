<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Console;

use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\Queue;
use KramKit\Webhooks\Model\Monitor;
use KramKit\Webhooks\Model\Recovery;
use KramKit\Webhooks\Model\Audit;
use KramKit\Webhooks\Model\Worker;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class WebhooksCommand extends Command
{
    /**
     * Register the command with dependencies for queue administration and inspection.
     *
     * @param Management $management
     * @param Worker $worker
     * @param Queue $queue
     * @param Monitor $monitor
     * @param Recovery $recovery
     * @param Audit $audit
     */
    public function __construct(
        private readonly Management $management,
        private readonly Worker $worker,
        private readonly Queue $queue,
        private readonly Monitor $monitor,
        private readonly Recovery $recovery,
        private readonly Audit $audit
    ) {
        parent::__construct('kramkit:webhooks');
    }

    /**
     * Declare the supported queue actions, arguments and options.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setDescription('Inspect or process the KramKit webhook queue')
            ->addArgument(
                'action',
                InputArgument::OPTIONAL,
                'status, endpoints, history, attempts, test, retry, cancel, run, '
                    . 'health, analytics, audit, recover or clean',
                'status'
            )
            ->addArgument(
                'id',
                InputArgument::OPTIONAL,
                'Endpoint ID for test or history, delivery row ID for attempts, retry or cancel'
            )
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum deliveries for run (1–500)', '25')
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'History status filter', '')
            ->addOption('topic', null, InputOption::VALUE_REQUIRED, 'Event for test or recovery', '')
            ->addOption('mode', null, InputOption::VALUE_REQUIRED, 'Recovery mode (failed, missing or erp)', 'failed')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'First UTC day (YYYY-MM-DD)')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Last UTC day (YYYY-MM-DD)')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view ID')
            ->addOption('ids', null, InputOption::VALUE_REQUIRED, 'Comma-separated row or order entity IDs')
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Continue after this row or order ID')
            ->addOption('received', null, InputOption::VALUE_REQUIRED, 'ERP order numbers already received')
            ->addOption('confirm', null, InputOption::VALUE_REQUIRED, 'Digest from a recovery preview')
            ->addOption('page', null, InputOption::VALUE_REQUIRED, 'History page number', '1');
    }

    /**
     * Run the selected operation and write the result or validation error to the console.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $action = $input->getArgument('action');
            $id = $input->getArgument('id');
            if ($id !== null || in_array($action, ['attempts', 'test', 'retry', 'cancel', 'recover'], true)) {
                $id = $this->positive($id);
            }
            switch ($action) {
                case 'status':
                    $result = $this->management->counts();
                    break;
                case 'endpoints':
                    $result = $this->management->endpoints();
                    break;
                case 'history':
                    $result = $this->management->history(
                        $id ?? 0,
                        (string)$input->getOption('status'),
                        $this->positive($input->getOption('page'))
                    );
                    break;
                case 'attempts':
                    $result = $this->management->attempts($id);
                    break;
                case 'test':
                    $topic = (string)$input->getOption('topic') ?: 'webhook.test';
                    $result = ['queued' => $this->management->test($id, $topic)];
                    break;
                case 'retry':
                    $this->management->retry($id);
                    $result = ['queued' => $id];
                    break;
                case 'cancel':
                    $this->management->cancel($id);
                    $result = ['canceled' => $id];
                    break;
                case 'run':
                    $limit = $this->positive($input->getOption('limit'));
                    if ($limit > 500) {
                        throw new LocalizedException(__('Use a delivery limit from 1 to 500.'));
                    }
                    $result = ['processed' => $this->worker->run($limit, 300, $id)];
                    break;
                case 'health':
                    $result = ['endpoints' => $this->monitor->health(), 'heartbeats' => $this->monitor->heartbeats()];
                    break;
                case 'analytics':
                    $result = $this->monitor->analytics($id ?? 0);
                    break;
                case 'audit':
                    $result = $this->audit->recent($id ?? 0);
                    break;
                case 'recover':
                    $filters = ['endpoint_id' => $id];
                    foreach (['topic', 'mode', 'from', 'to', 'store', 'ids', 'after', 'received'] as $field) {
                        if ($input->getOption($field) !== null) {
                            $filters[$field === 'store' ? 'store_id' : $field] = $input->getOption($field);
                        }
                    }
                    $result = $this->recovery->run($filters, (string)$input->getOption('confirm'));
                    break;
                case 'clean':
                    $result = ['removed' => $this->queue->clean()];
                    break;
                default:
                    throw new LocalizedException(__('Unknown action. Run bin/magento help kramkit:webhooks.'));
            }
            $json = json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            $output->writeln($json, OutputInterface::OUTPUT_RAW);
            return Command::SUCCESS;
        } catch (LocalizedException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return Command::INVALID;
        } catch (\Throwable) {
            $output->writeln('Webhook operation failed. Check the module installation and database connection.');
            return Command::FAILURE;
        }
    }

    /**
     * Parse a CLI identifier, page number or limit as a positive integer.
     *
     * @param mixed $value
     * @return int
     * @throws LocalizedException
     */
    private function positive(mixed $value): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($number === false) {
            throw new LocalizedException(__('Provide a positive integer for the ID, page or limit.'));
        }
        return $number;
    }
}
