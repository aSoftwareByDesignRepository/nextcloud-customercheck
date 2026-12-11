<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Command;

use OCA\CustomerCheck\Service\ImportService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `occ customercheck:mark-test-licences` — FM-03 backfill.
 *
 * Dry-run by default: prints counts only and writes nothing. Applying
 * requires `--confirm-reviewed` (the operator must have reviewed the
 * dry-run counts and supplied the OP-Q4 exclusion list first). Aborts
 * with an error when the LicenseOps sales-log facade returns zero rows.
 */
class MarkTestLicencesCommand extends Command
{
	public function __construct(
		private readonly ImportService $imports,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this
			->setName('customercheck:mark-test-licences')
			->setDescription('Mark imported test licences (Demo prefix + test-license note). Dry-run unless --confirm-reviewed is passed.')
			->addOption('confirm-reviewed', null, InputOption::VALUE_NONE, 'Actually apply the marking (requires prior dry-run review)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$io = new SymfonyStyle($input, $output);
		$apply = (bool)$input->getOption('confirm-reviewed');

		try {
			$result = $this->imports->markTestLicences($apply);
		} catch (\Throwable $e) {
			$io->error($e->getMessage());
			return self::FAILURE;
		}

		if (!empty($result['aborted'])) {
			$io->error('Aborted: ' . (string)($result['reason'] ?? 'unknown') . ' (facade rows: 0). Nothing was marked.');
			return self::FAILURE;
		}

		$io->writeln('facade rows: ' . (int)$result['facadeRows']);
		$io->writeln('test rows: ' . (int)$result['testRows']);
		$io->writeln('matched agreements: ' . (int)$result['matched']);
		if ($apply) {
			$io->writeln('marked: ' . (int)$result['marked']);
		} else {
			$io->writeln('would mark (dry-run): ' . (int)$result['wouldMark']);
		}
		$io->writeln('already marked: ' . (int)$result['alreadyMarked']);
		$io->writeln('skipped (filter gate / not imported): ' . (int)$result['skipped']);
		$io->writeln('errors: ' . (int)$result['errors']);

		if (!$apply) {
			$io->note('Dry-run only — nothing was written. Re-run with --confirm-reviewed after reviewing the counts (and setting test_license_exclusions).');
		}

		return (int)$result['errors'] > 0 ? self::FAILURE : self::SUCCESS;
	}
}
