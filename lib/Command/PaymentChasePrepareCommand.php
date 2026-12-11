<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Command;

use OCA\CustomerCheck\Service\PaymentChaseService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `occ customercheck:payment-chase-prepare <workspaceId>` — SU-FM-07
 * Level-A preparation only: creates reminder-draft activities for the
 * operator to review and send by hand from Mail compose. Never sends.
 */
class PaymentChasePrepareCommand extends Command
{
	public function __construct(
		private readonly PaymentChaseService $chase,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('customercheck:payment-chase-prepare')
			->setDescription('Prepare payment-reminder drafts (step-capped) for overdue customers. Never sends mail.')
			->addArgument('workspaceId', InputArgument::REQUIRED, 'Workspace id')
			->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Acting user id for the drafts', 'admin');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$wsId = (int)$input->getArgument('workspaceId');
		if ($wsId <= 0) {
			$io->error('workspaceId must be positive.');
			return self::FAILURE;
		}
		try {
			$result = $this->chase->prepareForWorkspace($wsId, (string)$input->getOption('actor'));
		} catch (\Throwable $e) {
			$io->error($e->getMessage());
			return self::FAILURE;
		}
		$io->writeln('prepared: ' . $result['prepared']);
		$io->writeln('skipped (open draft exists): ' . $result['skippedOpen']);
		$io->writeln('stopped at step cap (human/legal): ' . $result['stoppedAtCap']);
		foreach ($result['drafts'] as $draft) {
			$io->writeln(sprintf('draft #%d company %d step %d', $draft['id'], $draft['companyId'], $draft['step']));
		}
		return self::SUCCESS;
	}
}
