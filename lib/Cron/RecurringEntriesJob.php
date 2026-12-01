<?php
namespace OCA\CoBudget\Cron;

use OCA\CoBudget\Service\RecurringPaymentService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

class RecurringEntriesJob extends TimedJob {
	private const JOB_INTERVAL_SECONDS = 5 * 60;

	public function __construct(ITimeFactory $timeFactory, private RecurringPaymentService $recurrences) {
		parent::__construct($timeFactory);
		$this->setInterval(self::JOB_INTERVAL_SECONDS);
	}

	protected function run($argument) {
		$access = \OCP\Server::get(\OCA\CoBudget\Service\AppDataLock::class);
		try {
			$access->enter();
		} catch (\OCA\CoBudget\Exception\AppBusyException) {
			return; // The next scheduled run retries without processing stale data.
		}
		try {
			$this->recurrences->processDue($this->time->getTime());
		} finally {
			$access->leave();
		}
	}
}
