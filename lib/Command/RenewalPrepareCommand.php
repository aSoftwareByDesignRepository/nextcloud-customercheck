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
 * `occ customercheck:renewal-prepare <agreementId>` — SU-FM-07 renewal
 * fulfilment preparation: LicenseOps chain-head link + humanOnly
 * invoice-draft checklist item. Key issue and invoice send stay human.
 */
class RenewalPrepareCommand extends Command
{
	public function __construct(
		private readonly PaymentChaseService $chase,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('customercheck:renewal-prepare')
			->setDescription('Prepare one agreement renewal (LicenseOps link + invoice-draft checklist item).')
			->addArgument('agreementId', InputArgument::REQUIRED, 'Agreement id')
			->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Acting user id', 'admin');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$agreementId = (int)$input->getArgument('agreementId');
		if ($agreementId <= 0) {
			$io->error('agreementId must be positive.');
			return self::FAILURE;
		}
		try {
			$result = $this->chase->prepareRenewal($agreementId, (string)$input->getOption('actor'));
		} catch (\Throwable $e) {
			$io->error($e->getMessage());
			return self::FAILURE;
		}
		$io->writeln('activity: #' . $result['activityId']);
		$io->writeln('checklist item: ' . ($result['checklistItemId'] !== null ? '#' . $result['checklistItemId'] : 'none (no linked deal)'));
		$io->writeln('LicenseOps: ' . ($result['licenseOpsUrl'] ?? 'unavailable'));
		$io->writeln('InvoiceCheck: ' . ($result['invoiceUrl'] ?? 'unavailable'));
		return self::SUCCESS;
	}
}
