<?php

declare(strict_types=1);

namespace OCA\CoBudget\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;

class BackupService {
	private const DEFAULT_PERSONAL_EXPORT_FOLDER = 'CoBudget/Export';
	private const DEFAULT_FULL_BACKUP_FOLDER = 'CoBudget/Backups';
	private const DEFAULT_RETENTION_COUNT = 7;
	private const DEFAULT_BACKUP_SCHEDULE = 'none';
	private const MAX_RETENTION_COUNT = 100;
	private const FULL_BACKUP_STORAGE_USER_KEY = 'full_backup_storage_user';
	private const FULL_BACKUP_FOLDER_KEY = 'full_backup_storage_folder';
	private const FULL_BACKUP_RETENTION_COUNT_KEY = 'full_backup_retention_count';
	private const FULL_BACKUP_SCHEDULE_KEY = 'full_backup_schedule';
	private const RESTORE_LOCK_USER = '__cobudget_restore__';
	private const RESTORE_LOCK_KEY = 'restore_running_since';
	private const RESTORE_LOCK_TTL_SECONDS = 6 * 60 * 60;
	private const DEFAULT_RESTORE_MAX_ARCHIVE_BYTES = 32 * 1024 * 1024;
	private const DEFAULT_RESTORE_MAX_UNCOMPRESSED_BYTES = 64 * 1024 * 1024;
	private const DEFAULT_RESTORE_MAX_JSON_BYTES = 32 * 1024 * 1024;
	private const DEFAULT_RESTORE_MAX_COMPRESSION_RATIO = 200;
	private const RESTORE_MAX_ARCHIVE_BYTES_CONFIG_KEY = 'cobudget.restore_max_archive_bytes';
	private const RESTORE_MAX_UNCOMPRESSED_BYTES_CONFIG_KEY = 'cobudget.restore_max_uncompressed_bytes';
	private const RESTORE_MAX_JSON_BYTES_CONFIG_KEY = 'cobudget.restore_max_json_bytes';
	private const RESTORE_MAX_COMPRESSION_RATIO_CONFIG_KEY = 'cobudget.restore_max_compression_ratio';
	private const USER_EXPORT_FILE_PATTERN = '/^(?:cobudget-personal-export|cobudget-backup)-\d{8}-\d{6}(?:-\d+)?\.zip$/';
	private const FULL_BACKUP_FILE_PATTERN = '/^cobudget-full-backup-\d{8}-\d{6}(?:-\d+)?\.zip$/';
	private const BACKUP_FILE_PATTERN = '/^(?:cobudget-personal-export|cobudget(?:-full)?-backup)-\d{8}-\d{6}(?:-\d+)?\.zip$/';
	private const VALID_BACKUP_SCHEDULES = ['none', 'daily', 'weekly', 'monthly'];

	private const BACKUP_TABLES = [
		'cobudget_deleted_users',
		'cobudget_workspaces',
		'cobudget_projects',
		'cobudget_members',
		'cobudget_categories',
		'cobudget_payment_partners',
		'cobudget_entries',
		'cobudget_entry_shares',
		'cobudget_entry_history',
		'cobudget_hashtags',
		'cobudget_entry_hashtags',
		'cobudget_entry_attachments',
		'cobudget_settlements',
		'cobudget_settlement_balances',
		'cobudget_settlement_transfers',
		'cobudget_budget_goals',
		'cobudget_budget_snapshots',
		'cobudget_reminders',
		'cobudget_import_rules',
		'cobudget_import_files',
	];

	private const BACKUP_TABLE_COLUMNS = [
		'cobudget_import_rules' => [
			'id', 'user_id', 'workspace_id', 'project_id', 'folder', 'folder_id', 'active_folder_id',
			'timezone', 'interval_minutes', 'notify_mode', 'enabled', 'last_message', 'last_error', 'last_run', 'next_run', 'scan_from', 'report_after', 'report_etag', 'scan_batch',
		],
		'cobudget_import_files' => [
			'id', 'user_id', 'workspace_id', 'project_id', 'rule_id', 'commit_limit', 'imported_count',
			'scope_key', 'name_key', 'digest', 'content_hash', 'source_name', 'snapshot', 'state', 'next_row', 'detail', 'wait_message', 'last_retry', 'source_etag', 'currency', 'archive_name', 'archive_hash',
		],
		'cobudget_reminders' => ['id', 'user_id', 'entry_id', 'title', 'description', 'remind_at', 'due_date', 'labels', 'keep_open', 'completed_at', 'archived_at', 'dismissed', 'notified', 'email_notified', 'entry_signature', 'revision'],
		'cobudget_deleted_users' => [
			'id',
			'tombstone_id',
			'display_name',
			'deleted_at',
		],
		'cobudget_workspaces' => [
			'id',
			'name',
			'user_id',
			'is_default',
			'created_at',
		],
			'cobudget_projects' => [
				'id',
				'name',
				'owner_id',
				'created_at',
				'color',
				'is_archived',
				'workspace_id',
				'hidden_category_ids',
				'hidden_payment_partner_ids',
			],
		'cobudget_members' => [
			'id',
			'project_id',
			'user_id',
			'share_basis_points',
			'personal_workspace_id',
			'expense_rounding_units',
			'income_rounding_units',
			'show_in_payment_form',
		],
		'cobudget_categories' => [
			'id',
			'name',
			'code',
			'is_global',
			'user_id',
			'workspace_id',
			'icon',
			'type',
			'project_id',
			'is_hidden',
			'parent_category_id',
		],
		'cobudget_payment_partners' => [
			'id',
			'name',
			'parent_payment_partner_id',
			'number',
			'salutation',
			'title',
			'company_name',
			'additional',
			'vat_id',
			'first_name',
			'last_name',
			'street',
			'postal_code',
			'city',
			'country',
			'address_note',
			'email',
			'phone',
			'mobile',
			'fax',
			'web',
			'account_holder',
			'iban',
			'bic',
			'bank',
			'bank_code',
			'account_number',
			'note',
			'is_global',
			'user_id',
			'workspace_id',
			'type',
			'project_id',
			'is_hidden',
		],
		'cobudget_entries' => [
			'id',
			'user_id',
			'created_by',
			'project_id',
			'entry_kind',
			'source_entry_id',
			'is_locked',
			'allocation_basis_points',
			'type',
			'amount',
			'amount_cents',
			'currency',
			'date',
			'category_id',
			'payment_partner_id',
			'description',
			'split_mode',
			'split_user_id',
			'is_settled',
			'settled_at',
			'settlement_id',
			'recurrence_interval',
			'recurrence_multiplier',
			'recurrence_next_date',
			'recurrence_end_date',
			'recurrence_parent_id',
			'recurrence_series_id',
			'is_subscription',
			'is_fixed_cost',
			'is_child_related',
			'is_important',
			'needs_review',
			'is_tax_relevant',
			'is_insurance',
			'reminder_date',
			'planned_notified',
			'planned_delivery',
			'import_key',
			'reminder_notified',
			'reminder_text',
			'workspace_id',
		],
		'cobudget_entry_shares' => [
			'id',
			'entry_id',
			'user_id',
			'share_basis_points',
			'amount_cents',
			'personal_entry_id',
			'rounding_bucket',
			'rounding_residual_units',
		],
		'cobudget_entry_history' => [
			'id',
			'entry_id',
			'workspace_id',
			'project_id',
			'changed_by',
			'changed_by_display_name',
			'changed_at',
			'change_group',
			'field',
			'old_value',
			'new_value',
			'old_display',
			'new_display',
		],
		'cobudget_hashtags' => [
			'id',
			'workspace_id',
			'normalized_name',
			'display_name',
			'created_at',
			'updated_at',
		],
		'cobudget_entry_hashtags' => [
			'id',
			'entry_id',
			'hashtag_id',
			'workspace_id',
			'created_at',
		],
		'cobudget_entry_attachments' => [
			'id',
			'entry_id',
			'source_attachment_id',
			'workspace_id',
			'owner_user_id',
			'file_id',
			'file_path',
			'file_name',
			'mime_type',
			'file_size',
			'created_at',
		],
		'cobudget_settlements' => [
			'id',
			'project_id',
			'workspace_id',
			'created_by',
			'created_at',
			'currency',
		],
		'cobudget_settlement_balances' => [
			'id',
			'settlement_id',
			'user_id',
			'display_name',
			'paid_cents',
			'share_cents',
			'received_cents',
			'income_share_cents',
			'balance_cents',
			'share_basis_points',
			'transfer_sent_cents',
			'transfer_received_cents',
		],
		'cobudget_settlement_transfers' => [
			'id',
			'settlement_id',
			'from_user_id',
			'from_display_name',
			'to_user_id',
			'to_display_name',
			'amount_cents',
		],
		'cobudget_budget_goals' => [
			'id',
			'user_id',
			'workspace_id',
			'name',
			'amount_cents',
			'period',
			'mode',
			'criteria_json',
			'created_at',
			'updated_at',
		],
		'cobudget_budget_snapshots' => [
			'id',
			'budget_goal_id',
			'user_id',
			'workspace_id',
			'snapshot_reason',
			'goal_name',
			'amount_cents',
			'period',
			'mode',
			'criteria_json',
			'period_start',
			'period_end',
			'spent_cents',
			'planned_cents',
			'buffer_cents',
			'forecast_cents',
			'progress_tenths',
			'status',
			'created_at',
		],
	];

	private const USER_COLUMNS = [
		'cobudget_import_rules' => ['user_id'],
		'cobudget_import_files' => ['user_id'],
		'cobudget_workspaces' => ['user_id'],
		'cobudget_projects' => ['owner_id'],
		'cobudget_members' => ['user_id'],
		'cobudget_categories' => ['user_id'],
		'cobudget_payment_partners' => ['user_id'],
		'cobudget_reminders' => ['user_id'],
		'cobudget_entries' => ['user_id', 'created_by', 'split_user_id'],
		'cobudget_entry_shares' => ['user_id'],
		'cobudget_entry_history' => ['changed_by'],
		'cobudget_entry_attachments' => ['owner_user_id'],
		'cobudget_settlements' => ['created_by'],
		'cobudget_settlement_balances' => ['user_id'],
		'cobudget_settlement_transfers' => ['from_user_id', 'to_user_id'],
		'cobudget_budget_goals' => ['user_id'],
		'cobudget_budget_snapshots' => ['user_id'],
	];

	private const LOOKUP_PARENT_COLUMNS = [
		'cobudget_categories' => 'parent_category_id',
		'cobudget_payment_partners' => 'parent_payment_partner_id',
	];

	private const BACKUP_INTERNAL_REFERENCES = [
		['sourceTable' => 'cobudget_reminders', 'column' => 'entry_id', 'targetTable' => 'cobudget_entries'],
		['sourceTable' => 'cobudget_projects', 'column' => 'workspace_id', 'targetTable' => 'cobudget_workspaces'],
		['sourceTable' => 'cobudget_members', 'column' => 'project_id', 'targetTable' => 'cobudget_projects'],
		['sourceTable' => 'cobudget_members', 'column' => 'personal_workspace_id', 'targetTable' => 'cobudget_workspaces'],
		['sourceTable' => 'cobudget_categories', 'column' => 'workspace_id', 'targetTable' => 'cobudget_workspaces'],
		['sourceTable' => 'cobudget_categories', 'column' => 'project_id', 'targetTable' => 'cobudget_projects'],
		['sourceTable' => 'cobudget_categories', 'column' => 'parent_category_id', 'targetTable' => 'cobudget_categories'],
		['sourceTable' => 'cobudget_payment_partners', 'column' => 'parent_payment_partner_id', 'targetTable' => 'cobudget_payment_partners'],
		['sourceTable' => 'cobudget_payment_partners', 'column' => 'workspace_id', 'targetTable' => 'cobudget_workspaces'],
		['sourceTable' => 'cobudget_payment_partners', 'column' => 'project_id', 'targetTable' => 'cobudget_projects'],
		['sourceTable' => 'cobudget_entries', 'column' => 'workspace_id', 'targetTable' => 'cobudget_workspaces'],
		['sourceTable' => 'cobudget_entries', 'column' => 'category_id', 'targetTable' => 'cobudget_categories'],
		['sourceTable' => 'cobudget_entries', 'column' => 'payment_partner_id', 'targetTable' => 'cobudget_payment_partners'],
		['sourceTable' => 'cobudget_entries', 'column' => 'project_id', 'targetTable' => 'cobudget_projects'],
		['sourceTable' => 'cobudget_entries', 'column' => 'source_entry_id', 'targetTable' => 'cobudget_entries'],
		['sourceTable' => 'cobudget_entries', 'column' => 'settlement_id', 'targetTable' => 'cobudget_settlements'],
		['sourceTable' => 'cobudget_entries', 'column' => 'recurrence_parent_id', 'targetTable' => 'cobudget_entries'],
		['sourceTable' => 'cobudget_entries', 'column' => 'recurrence_series_id', 'targetTable' => 'cobudget_entries'],
		['sourceTable' => 'cobudget_entry_shares', 'column' => 'entry_id', 'targetTable' => 'cobudget_entries'],
		['sourceTable' => 'cobudget_entry_shares', 'column' => 'personal_entry_id', 'targetTable' => 'cobudget_entries'],
		['sourceTable' => 'cobudget_entry_history', 'column' => 'entry_id', 'targetTable' => 'cobudget_entries'],
		['sourceTable' => 'cobudget_entry_history', 'column' => 'workspace_id', 'targetTable' => 'cobudget_workspaces'],
		['sourceTable' => 'cobudget_entry_history', 'column' => 'project_id', 'targetTable' => 'cobudget_projects'],
		['sourceTable' => 'cobudget_hashtags', 'column' => 'workspace_id', 'targetTable' => 'cobudget_workspaces'],
		['sourceTable' => 'cobudget_entry_hashtags', 'column' => 'entry_id', 'targetTable' => 'cobudget_entries'],
		['sourceTable' => 'cobudget_entry_hashtags', 'column' => 'hashtag_id', 'targetTable' => 'cobudget_hashtags'],
		['sourceTable' => 'cobudget_entry_hashtags', 'column' => 'workspace_id', 'targetTable' => 'cobudget_workspaces'],
		['sourceTable' => 'cobudget_entry_attachments', 'column' => 'entry_id', 'targetTable' => 'cobudget_entries'],
		['sourceTable' => 'cobudget_entry_attachments', 'column' => 'source_attachment_id', 'targetTable' => 'cobudget_entry_attachments'],
		['sourceTable' => 'cobudget_entry_attachments', 'column' => 'workspace_id', 'targetTable' => 'cobudget_workspaces'],
		['sourceTable' => 'cobudget_settlements', 'column' => 'project_id', 'targetTable' => 'cobudget_projects'],
		['sourceTable' => 'cobudget_settlements', 'column' => 'workspace_id', 'targetTable' => 'cobudget_workspaces'],
		['sourceTable' => 'cobudget_settlement_balances', 'column' => 'settlement_id', 'targetTable' => 'cobudget_settlements'],
		['sourceTable' => 'cobudget_settlement_transfers', 'column' => 'settlement_id', 'targetTable' => 'cobudget_settlements'],
		['sourceTable' => 'cobudget_budget_goals', 'column' => 'workspace_id', 'targetTable' => 'cobudget_workspaces'],
		['sourceTable' => 'cobudget_budget_snapshots', 'column' => 'workspace_id', 'targetTable' => 'cobudget_workspaces'],
		['sourceTable' => 'cobudget_budget_snapshots', 'column' => 'budget_goal_id', 'targetTable' => 'cobudget_budget_goals'],
	];

	private const SETTINGS_KEYS = [
		'currency',
		'enable_subscriptions',
		'enable_fixed_costs',
		'enable_child_related',
		'enable_important_payments',
		'enable_review_payments',
		'enable_tax_relevant',
		'enable_insurance',
		'enable_future_payments',
		'enable_reminders',
		'enable_budget_goals',
		'enable_advanced_master_data',
		'enable_payment_imports',
		'enable_incomes',
		'enable_projects',
		'enable_shared_projects',
		'notify_planned_payments',
		'notify_automatic_imports',
		'notify_automatic_imports_email',
		'notify_automatic_imports_talk',
		'notify_planned_payments_talk',
		'notify_reminders_email',
		'notify_planned_payments_email',
		'notify_project_entries_email',
		'notify_project_settlements_email',
		'notify_reminders',
		'notify_reminders_talk',
		'notify_project_entries',
		'notify_project_entries_talk',
		'notify_project_settlements',
		'enable_workspaces',
		'show_workspace_switcher',
		'enable_receipts',
		'default_start_page',
		'entries_per_page',
		'theme_mode',
		'show_nextcloud_header_desktop',
		'show_nextcloud_header_mobile',
		'receipt_storage_folder',
		'receipt_folder_grouping',
		'delete_receipts_with_entry',
		'backup_storage_folder',
		'backup_retention_count',
		'backup_schedule',
		'hidden_categories',
		'hidden_payment_partners',
		'hidden_workspaces',
	];

	private const SETTINGS_DEFAULTS = [
		'currency' => 'EUR',
		'enable_subscriptions' => 'yes',
		'enable_fixed_costs' => 'yes',
		'enable_child_related' => 'yes',
		'enable_important_payments' => 'yes',
		'enable_review_payments' => 'yes',
		'enable_tax_relevant' => 'yes',
		'enable_insurance' => 'yes',
		'enable_future_payments' => 'yes',
		'enable_reminders' => 'yes',
		'enable_budget_goals' => 'yes',
		'enable_advanced_master_data' => 'no',
		'enable_payment_imports' => 'no',
		'enable_incomes' => 'yes',
		'enable_projects' => 'yes',
		'enable_shared_projects' => 'yes',
		'notify_planned_payments' => 'no',
		'notify_automatic_imports' => 'yes',
		'notify_automatic_imports_email' => 'no',
		'notify_automatic_imports_talk' => 'no',
		'notify_planned_payments_talk' => 'no',
		'notify_reminders_email' => 'no',
		'notify_planned_payments_email' => 'no',
		'notify_project_entries_email' => 'no',
		'notify_project_settlements_email' => 'no',
		'notify_reminders' => 'yes',
		'notify_reminders_talk' => 'no',
		'notify_project_entries' => 'yes',
		'notify_project_entries_talk' => 'no',
		'notify_project_settlements' => 'yes',
		'enable_workspaces' => 'no',
		'show_workspace_switcher' => 'yes',
		'enable_receipts' => 'yes',
		'default_start_page' => 'personal',
		'entries_per_page' => '25',
		'theme_mode' => 'auto',
		'show_nextcloud_header_desktop' => 'yes',
		'show_nextcloud_header_mobile' => 'yes',
		'receipt_storage_folder' => 'CoBudget/Belege',
		'receipt_folder_grouping' => 'year',
		'delete_receipts_with_entry' => 'no',
		'backup_storage_folder' => 'CoBudget/Export',
		'backup_retention_count' => '7',
		'backup_schedule' => 'none',
		'hidden_categories' => '[]',
		'hidden_payment_partners' => '[]',
		'hidden_workspaces' => '[]',
	];

	private ?string $activeRestoreLock = null;
	private bool $restoreShutdownRegistered = false;

	public function __construct(
		private IDBConnection $db,
		private IConfig $config,
		private IRootFolder $rootFolder,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private ParticipantService $participantService,
		private DataIntegrityService $dataIntegrityService,
		private IL10N $l10n,
		private CalendarReminderService $calendarReminders,
	) {
	}

	public function getBackupFolder(string $userId): string {
		return $this->normalizePersonalExportFolder(
			$this->config->getUserValue($userId, 'cobudget', 'backup_storage_folder', self::DEFAULT_PERSONAL_EXPORT_FOLDER)
		);
	}

	public function getRetentionCount(string $userId): int {
		return $this->normalizeRetentionCount($this->config->getUserValue($userId, 'cobudget', 'backup_retention_count', (string)self::DEFAULT_RETENTION_COUNT));
	}

	public function getBackupSchedule(string $userId): string {
		return $this->normalizeSchedule($this->config->getUserValue($userId, 'cobudget', 'backup_schedule', self::DEFAULT_BACKUP_SCHEDULE));
	}

	/**
	 * @return array{storage_user_id: string, storage_folder: string, retention_count: int, schedule: string, storage_user_exists: bool, storage_user_is_admin: bool}
	 */
	public function getFullBackupSettings(): array {
		$storageUserId = trim($this->config->getAppValue('cobudget', self::FULL_BACKUP_STORAGE_USER_KEY, ''));
		$storageFolder = $this->normalizeFolder($this->config->getAppValue('cobudget', self::FULL_BACKUP_FOLDER_KEY, self::DEFAULT_FULL_BACKUP_FOLDER));
		$retentionCount = $this->normalizeRetentionCount($this->config->getAppValue('cobudget', self::FULL_BACKUP_RETENTION_COUNT_KEY, (string)self::DEFAULT_RETENTION_COUNT));
		$schedule = $this->normalizeSchedule($this->config->getAppValue('cobudget', self::FULL_BACKUP_SCHEDULE_KEY, self::DEFAULT_BACKUP_SCHEDULE));

		$storageUserExists = $storageUserId !== '' && $this->userManager->userExists($storageUserId);

		return [
			'storage_user_id' => $storageUserId,
			'storage_folder' => $storageFolder,
			'retention_count' => $retentionCount,
			'schedule' => $schedule,
			'storage_user_exists' => $storageUserExists,
			'storage_user_is_admin' => $storageUserExists && $this->groupManager->isAdmin($storageUserId),
		];
	}

	/**
	 * @return array{storage_user_id: string, storage_folder: string, retention_count: int, schedule: string, storage_user_exists: bool, storage_user_is_admin: bool}
	 */
	public function saveFullBackupSettings(string $storageUserId, string $storageFolder, int|string $retentionCount, string $schedule): array {
		$storageUserId = trim($storageUserId);
		$storageFolder = $this->normalizeFolder($storageFolder);
		$retentionCount = $this->normalizeRetentionCount($retentionCount);
		$schedule = $this->normalizeSchedule($schedule);

		if ($storageUserId === '' && $schedule !== 'none') {
			throw new \InvalidArgumentException('Bitte Speicher-Benutzer angeben.');
		}
		if ($storageUserId !== '') {
			$this->assertFullBackupStorageAdmin($storageUserId);
		}

		$this->config->setAppValue('cobudget', self::FULL_BACKUP_STORAGE_USER_KEY, $storageUserId);
		$this->config->setAppValue('cobudget', self::FULL_BACKUP_FOLDER_KEY, $storageFolder);
		$this->config->setAppValue('cobudget', self::FULL_BACKUP_RETENTION_COUNT_KEY, (string)$retentionCount);
		$this->config->setAppValue('cobudget', self::FULL_BACKUP_SCHEDULE_KEY, $schedule);

		return $this->getFullBackupSettings();
	}

	public function createConfiguredFullBackup(): array {
		$settings = $this->getFullBackupSettings();
		$storageUserId = $settings['storage_user_id'];
		if ($storageUserId === '') {
			throw new \InvalidArgumentException('Bitte Speicher-Benutzer angeben.');
		}
		$this->assertFullBackupStorageAdmin($storageUserId);

		return $this->createFullBackup(
			$storageUserId,
			$settings['storage_folder'],
			$settings['retention_count']
		);
	}

	/**
	 * @return array<int, array{file_name: string, file_path: string, file_size: int, created_at: int}>
	 */
	public function listConfiguredFullBackups(): array {
		$settings = $this->getFullBackupSettings();
		$storageUserId = $settings['storage_user_id'];
		if (!$this->isFullBackupStorageAdmin($storageUserId)) {
			return [];
		}

		$userFolder = $this->rootFolder->getUserFolder($storageUserId);
		$folderPath = $settings['storage_folder'];
		if (!$userFolder->nodeExists($folderPath)) {
			return [];
		}

		$node = $userFolder->get($folderPath);
		if (!$node instanceof Folder) {
			return [];
		}

		$backups = array_map(
			fn(File $file): array => $this->formatBackupFile($file, $folderPath),
			$this->sortedBackupFiles($node, self::FULL_BACKUP_FILE_PATTERN)
		);

		return array_slice($backups, 0, $settings['retention_count']);
	}

	public function getConfiguredFullBackupFile(string $fileName): File {
		$settings = $this->getFullBackupSettings();
		$storageUserId = $settings['storage_user_id'];
		if ($storageUserId === '') {
			throw new \InvalidArgumentException('Bitte Speicher-Benutzer angeben.');
		}
		$this->assertFullBackupStorageAdmin($storageUserId);

		return $this->getBackupFileFromFolder($storageUserId, $fileName, $settings['storage_folder'], self::FULL_BACKUP_FILE_PATTERN);
	}

	public function deleteConfiguredFullBackup(string $fileName): void {
		$this->getConfiguredFullBackupFile($fileName)->delete();
	}

	public function restoreConfiguredFullBackup(string $fileName, string $confirmation): array {
		if ($confirmation !== 'RESTORE') {
			throw new \InvalidArgumentException('Bitte Wiederherstellung mit RESTORE bestätigen.');
		}
		if (preg_match(self::FULL_BACKUP_FILE_PATTERN, $fileName) !== 1) {
			throw new \InvalidArgumentException('Ungültiger Vollbackup-Dateiname');
		}

		$settings = $this->getFullBackupSettings();
		$storageUserId = $settings['storage_user_id'];
		if ($storageUserId === '') {
			throw new \InvalidArgumentException('Bitte Speicher-Benutzer angeben.');
		}
		$this->assertFullBackupStorageAdmin($storageUserId);

		return $this->restoreFullBackup($storageUserId, $fileName, $settings['storage_folder']);
	}

	public function normalizeFolder(string $folder): string {
		$folder = trim($folder);
		$folder = trim($folder, '/');
		if ($folder === '' || str_contains($folder, '\\') || preg_match('~(^|/)\.\.(/|$)~', $folder) === 1 || preg_match('/[\x00-\x1F]/', $folder) === 1) {
			throw new \InvalidArgumentException('Ungültiger Backup-Ordner');
		}
		if (mb_strlen($folder) > 180) {
			throw new \InvalidArgumentException('Backup-Ordner ist zu lang');
		}

		return $folder;
	}

	public function normalizePersonalExportFolder(string $folder): string {
		$folder = trim($folder);
		if ($folder === '' || $folder === self::DEFAULT_FULL_BACKUP_FOLDER) {
			return self::DEFAULT_PERSONAL_EXPORT_FOLDER;
		}

		return $this->normalizeFolder($folder);
	}

	public function normalizeRetentionCount(int|string $count): int {
		$count = (int)$count;
		if ($count < 1 || $count > self::MAX_RETENTION_COUNT) {
			throw new \InvalidArgumentException('Anzahl der Backups muss zwischen 1 und 100 liegen');
		}

		return $count;
	}

	public function normalizeSchedule(string $schedule): string {
		$schedule = trim($schedule);
		if (!in_array($schedule, self::VALID_BACKUP_SCHEDULES, true)) {
			throw new \InvalidArgumentException('Ungültiger Backup-Zeitraum');
		}

		return $schedule;
	}

	public function createBackup(string $userId, ?string $folderOverride = null, ?int $retentionOverride = null): array {
		$access = \OCP\Server::get(\OCA\CoBudget\Service\AppDataLock::class);
		$access->enter(true);
		try {
			if (!class_exists(\ZipArchive::class)) {
				throw new \RuntimeException('ZIP-Unterstützung ist auf diesem Server nicht verfügbar');
			}

			$folderPath = $folderOverride !== null ? $this->normalizeFolder($folderOverride) : $this->getBackupFolder($userId);
			$retentionCount = $retentionOverride !== null ? $this->normalizeRetentionCount($retentionOverride) : $this->getRetentionCount($userId);
			$createdAt = time();
			$fileName = 'cobudget-personal-export-' . date('Ymd-His', $createdAt) . '.zip';
			$tempFile = tempnam(sys_get_temp_dir(), 'cobudget-personal-export-');

			if ($tempFile === false) {
				throw new \RuntimeException('Temporäre Backup-Datei konnte nicht erstellt werden');
			}

			try {
				$this->writeBackupZip($tempFile, $userId, $createdAt);
				return $this->storeBackupFile($userId, $folderPath, $retentionCount, $fileName, $tempFile, self::USER_EXPORT_FILE_PATTERN);
			} finally {
				if (is_file($tempFile)) {
					@unlink($tempFile);
				}
			}
		} finally {
			$access->leave();
		}
	}

	public function createFullBackup(string $storageUserId, ?string $folderOverride = null, ?int $retentionOverride = null): array {
		$access = \OCP\Server::get(\OCA\CoBudget\Service\AppDataLock::class);
		$access->enter(true);
		try {
			if (!class_exists(\ZipArchive::class)) {
				throw new \RuntimeException('ZIP-Unterstützung ist auf diesem Server nicht verfügbar');
			}
			$this->assertFullBackupStorageAdmin($storageUserId);

			$settings = $this->getFullBackupSettings();
			$folderPath = $folderOverride !== null ? $this->normalizeFolder($folderOverride) : $settings['storage_folder'];
			$retentionCount = $retentionOverride !== null ? $this->normalizeRetentionCount($retentionOverride) : (int)$settings['retention_count'];
			$createdAt = time();
			$fileName = 'cobudget-full-backup-' . date('Ymd-His', $createdAt) . '.zip';
			$tempFile = tempnam(sys_get_temp_dir(), 'cobudget-full-backup-');

			if ($tempFile === false) {
				throw new \RuntimeException('Temporäre Backup-Datei konnte nicht erstellt werden');
			}

			try {
				$this->writeFullBackupZip($tempFile, $storageUserId, $createdAt);
				return $this->storeBackupFile($storageUserId, $folderPath, $retentionCount, $fileName, $tempFile, self::FULL_BACKUP_FILE_PATTERN);
			} finally {
				if (is_file($tempFile)) {
					@unlink($tempFile);
				}
			}
		} finally {
			$access->leave();
		}
	}

	public function listBackups(string $userId): array {
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$restoreState = $this->personalRestoreState($userId);
		$backups = [];
		foreach ($this->backupLookupFolders($userId) as $folderPath) {
			if (!$userFolder->nodeExists($folderPath)) {
				continue;
			}
			$node = $userFolder->get($folderPath);
			if (!$node instanceof Folder) {
				continue;
			}
			foreach ($this->sortedBackupFiles($node, self::USER_EXPORT_FILE_PATTERN) as $file) {
				$backups[] = $this->formatBackupFile($file, $folderPath) + $restoreState;
			}
		}

		usort($backups, static function (array $a, array $b): int {
			$timeCompare = ((int)($b['created_at'] ?? 0)) <=> ((int)($a['created_at'] ?? 0));
			return $timeCompare !== 0 ? $timeCompare : strcmp((string)($b['file_name'] ?? ''), (string)($a['file_name'] ?? ''));
		});

		return array_slice($backups, 0, $this->getRetentionCount($userId));
	}

	public function personalRestoreState(string $userId): array {
		$blockingTable = $this->personalImportBlockingTable($userId);
		if ($blockingTable === null) {
			return [
				'can_restore' => true,
				'restore_blocked_reason' => '',
				'restore_blocking_table' => '',
			];
		}

		return [
			'can_restore' => false,
			'restore_blocked_reason' => 'Wiederherstellen ist nur möglich, wenn dieser Benutzer noch keine CoBudget-Daten hat. Bitte zuerst alles löschen und zurücksetzen oder einen neuen Benutzer verwenden.',
			'restore_blocking_table' => $blockingTable,
		];
	}

	public function getBackupFile(string $userId, string $fileName): File {
		return $this->getBackupFileFromFolder($userId, $fileName, null, self::USER_EXPORT_FILE_PATTERN);
	}

	public function deleteBackup(string $userId, string $fileName): void {
		$this->getBackupFileFromFolder($userId, $fileName, null, self::USER_EXPORT_FILE_PATTERN)->delete();
	}

	public function inspectBackup(string $userId, string $fileName, ?string $folderOverride = null): array {
		$archive = $this->readBackupArchive($this->getBackupFileFromFolder($userId, $fileName, $folderOverride, self::USER_EXPORT_FILE_PATTERN));
		$manifest = $archive['manifest'];
		$scope = (string)($manifest['scope'] ?? '');
		if ($scope === 'user') {
			$this->assertBackupArchive($archive, 'user');
		} elseif ($scope === 'system') {
			$this->assertBackupArchive($archive, 'system');
		} else {
			throw new \InvalidArgumentException('Backup nutzt einen unbekannten Umfang');
		}

		$sourceUserId = $scope === 'user'
			? trim((string)($manifest['user_id'] ?? ($manifest['users'][0] ?? '')))
			: '';
		$userMap = $sourceUserId !== '' && $sourceUserId !== $userId ? [$sourceUserId => $userId] : [];
		$userIds = $this->collectUserIdsFromArchive($archive, $sourceUserId);
		$restoreInfo = $scope === 'user'
			? $this->personalArchiveRestoreInfo($archive, $sourceUserId, $userId)
			: [];

		return [
			'scope' => $scope,
			'file_name' => $fileName,
			'source_user_id' => $sourceUserId,
			'target_user_id' => $userId,
			'users' => $this->buildBackupUserRows($userIds, $userMap),
			'tables' => array_map('count', $archive['tables']),
			'restore' => $restoreInfo,
		];
	}

	public function restoreBackup(string $userId, string $fileName, ?string $folderOverride = null, array $userMap = []): array {
		$access = \OCP\Server::get(\OCA\CoBudget\Service\AppDataLock::class);
		$access->enter(true);
		try {
			if ($userMap !== []) {
				throw new \InvalidArgumentException('User-Mapping wird beim persönlichen Import nicht unterstützt.');
			}
			if (!$this->userManager->userExists($userId)) {
				throw new \InvalidArgumentException('Benutzer wurde nicht gefunden.');
			}

			$this->assertPersonalImportTargetIsEmpty($userId);

			$archive = $this->readBackupArchive($this->getBackupFileFromFolder($userId, $fileName, $folderOverride, self::USER_EXPORT_FILE_PATTERN));
			$this->assertBackupArchive($archive, 'user');

			$sourceUserId = trim((string)($archive['manifest']['user_id'] ?? ($archive['manifest']['users'][0] ?? '')));
			if ($sourceUserId === '') {
				throw new \InvalidArgumentException('Persönlicher Export enthält keinen Quellbenutzer.');
			}

			$userMap = $sourceUserId !== $userId ? [$sourceUserId => $userId] : [];
			$this->assertLookupHierarchyConsistency($archive['tables']);
			$tables = $this->preparePersonalImportTables($archive['tables'], $userId, $sourceUserId);
			$settings = [$userId => $this->normalizeUserSettings(
				$this->applyUserMapToSettings([$sourceUserId => is_array($archive['settings']) ? $archive['settings'] : []], $userMap)[$userId] ?? [],
				$tables,
				$userId
			)];

			$this->assertPersonalImportContainsOnlyUser($tables, $userId);
			$this->assertReferencedUsersExist($tables, [$userId]);
			$this->assertBackupInternalReferences($tables);
			$this->assertLookupHierarchyConsistency($tables);
			$this->assertProjectCategoryVisibilityConsistency($tables);
			$this->assertProjectMemberConsistency($tables);

			$restoreLock = $this->acquireRestoreLock();
			if ($restoreLock === null) {
				throw new \RuntimeException('Es läuft bereits eine CoBudget-Wiederherstellung. Bitte später erneut versuchen.');
			}

			try {
				$this->assertPersonalImportTargetIsEmpty($userId);

				$safetyBackup = $this->createBackup($userId, null, $this->getSafetyBackupRetentionCount($userId));

				$this->db->beginTransaction();
				try {
					$this->deletePersonalImportTarget($userId);
					$idMaps = $this->insertTablesWithGeneratedIds($tables);
					$settings[$userId] = $this->remapPersonalImportSettings($settings[$userId], $idMaps);
					$this->restoreUserSettings($userId, $settings[$userId]);
					$this->db->commit();
				} catch (\Throwable $e) {
					$this->db->rollBack();
					$this->clearRestoredSettingsCache();
					throw $e;
				}

				$this->calendarReminders->resetConnections($userId);
				return [
					'scope' => 'user',
					'user_id' => $userId,
					'file_name' => $fileName,
					'safety_backup' => $safetyBackup,
					'users' => [$userId],
					'tables' => array_map('count', $tables),
					'report' => $this->buildRestoreReport('user', $fileName, $tables, $settings, $userMap, []),
				];
			} finally {
				$this->releaseRestoreLock($restoreLock);
			}
		} finally {
			$access->leave();
		}
	}

	public function restoreFullBackup(string $storageUserId, string $fileName, ?string $folderOverride = null, array $userMap = []): array {
		$access = \OCP\Server::get(\OCA\CoBudget\Service\AppDataLock::class);
		$access->enter(true);
		try {
			$this->assertFullBackupStorageAdmin($storageUserId);

			$archive = $this->readBackupArchive($this->getBackupFileFromFolder($storageUserId, $fileName, $folderOverride, self::FULL_BACKUP_FILE_PATTERN));
			$this->assertBackupArchive($archive, 'system');

			$userMap = $this->normalizeUserMap($userMap);
			$tables = $this->applyUserMapToTables($archive['tables'], $userMap);
			$tables = $this->detachDeletedBudgetGoals($tables);
			$settings = $this->applyUserMapToSettings($this->normalizeFullSettings($archive['settings'], $tables), $userMap);
			$settings = $this->completeRestoreSettingsForTableUsers($settings, $tables);
			$this->assertReferencedUsersExist($tables, array_keys($settings));
			$this->assertBackupInternalReferences($tables);
			$this->assertLookupHierarchyConsistency($tables);
			$this->assertProjectCategoryVisibilityConsistency($tables);
			$this->assertProjectMemberConsistency($tables);

			$restoreLock = $this->acquireRestoreLock();
			if ($restoreLock === null) {
				throw new \RuntimeException('Es läuft bereits eine CoBudget-Wiederherstellung. Bitte später erneut versuchen.');
			}

			try {
				$safetyBackup = $this->createFullBackup($storageUserId, $folderOverride, $this->getSafetyBackupRetentionCount($storageUserId));

				$this->db->beginTransaction();
				try {
					$this->deleteAllBackupTables();
					$this->deleteAllCoBudgetSettings();
					$this->insertTables($tables);
					AutoImportRules::reservePausedFolders($this->db);
					$this->restoreAllSettings($settings);
					$this->synchronizeAutoincrementSequences($tables);
					$this->dataIntegrityService->assertProjectionIntegrity();
					$this->db->commit();
				} catch (\Throwable $e) {
					$this->db->rollBack();
					$this->clearRestoredSettingsCache();
					throw $e;
				}

				$this->calendarReminders->resetConnections();
				return [
					'scope' => 'system',
					'storage_user_id' => $storageUserId,
					'file_name' => $fileName,
					'safety_backup' => $safetyBackup,
					'users' => array_values(array_unique(array_merge($this->collectUserIdsFromTables($tables), array_keys($settings)))),
					'tables' => array_map('count', $tables),
					'report' => $this->buildRestoreReport('system', $fileName, $tables, $settings, $userMap, []),
				];
			} finally {
				$this->releaseRestoreLock($restoreLock);
			}
		} finally {
			$access->leave();
		}
	}

	private function getSafetyBackupRetentionCount(string $userId): int {
		return min(self::MAX_RETENTION_COUNT, $this->getRetentionCount($userId) + 1);
	}

	private function isFullBackupStorageAdmin(string $storageUserId): bool {
		$storageUserId = trim($storageUserId);
		return $storageUserId !== ''
			&& $this->userManager->userExists($storageUserId)
			&& $this->groupManager->isAdmin($storageUserId);
	}

	private function assertFullBackupStorageAdmin(string $storageUserId): void {
		$storageUserId = trim($storageUserId);
		if ($storageUserId === '' || !$this->userManager->userExists($storageUserId)) {
			throw new \InvalidArgumentException('Speicher-Benutzer wurde nicht gefunden.');
		}
		if (!$this->groupManager->isAdmin($storageUserId)) {
			throw new \InvalidArgumentException('Speicher-Benutzer muss ein Nextcloud-Administrator sein.');
		}
	}

	private function acquireRestoreLock(): ?string {
		$now = time();
		$this->deleteStaleRestoreLock($now);
		$lockValue = (string)$now;

		$qb = $this->db->getQueryBuilder();
		try {
			$qb->insert('preferences')
				->values([
					'userid' => $qb->createNamedParameter(self::RESTORE_LOCK_USER),
					'appid' => $qb->createNamedParameter('cobudget'),
					'configkey' => $qb->createNamedParameter(self::RESTORE_LOCK_KEY),
					'configvalue' => $qb->createNamedParameter($lockValue),
				]);
			$qb->executeStatement();
			$this->activeRestoreLock = $lockValue;
			$this->registerRestoreLockShutdownCleanup();

			return $lockValue;
		} catch (\Throwable $e) {
			return null;
		}
	}

	private function registerRestoreLockShutdownCleanup(): void {
		if ($this->restoreShutdownRegistered) {
			return;
		}
		$this->restoreShutdownRegistered = true;
		register_shutdown_function(function (): void {
			if ($this->activeRestoreLock === null) {
				return;
			}
			try {
				$this->releaseRestoreLock($this->activeRestoreLock);
			} catch (\Throwable) {
				// Best-effort cleanup; TTL remains as a fallback if DB connection is already gone.
			}
		});
	}

	private function deleteStaleRestoreLock(int $now): void {
		$staleBefore = (string)($now - self::RESTORE_LOCK_TTL_SECONDS);
		$qb = $this->db->getQueryBuilder();
		$qb->delete('preferences')
			->where($qb->expr()->eq('userid', $qb->createNamedParameter(self::RESTORE_LOCK_USER)))
			->andWhere($qb->expr()->eq('appid', $qb->createNamedParameter('cobudget')))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter(self::RESTORE_LOCK_KEY)))
			->andWhere($qb->expr()->lt('configvalue', $qb->createNamedParameter($staleBefore)));
		$qb->executeStatement();
	}

	private function releaseRestoreLock(string $lockValue): void {
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('preferences')
				->where($qb->expr()->eq('userid', $qb->createNamedParameter(self::RESTORE_LOCK_USER)))
				->andWhere($qb->expr()->eq('appid', $qb->createNamedParameter('cobudget')))
				->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter(self::RESTORE_LOCK_KEY)))
				->andWhere($qb->expr()->eq('configvalue', $qb->createNamedParameter($lockValue)));
			$qb->executeStatement();
		} finally {
			if ($this->activeRestoreLock === $lockValue) {
				$this->activeRestoreLock = null;
			}
		}
	}

	private function writeBackupZip(string $tempFile, string $userId, int $createdAt): void {
		$zip = new \ZipArchive();
		if ($zip->open($tempFile, \ZipArchive::OVERWRITE) !== true) {
			throw new \RuntimeException('Backup-ZIP konnte nicht erstellt werden');
		}

		try {
			$data = $this->collectBackupData($userId);
			$manifest = [
				'schema' => 'cobudget-backup/v1',
				'scope' => 'user',
				'type' => 'personal_export',
				'export_mode' => 'personal_share',
				'restore_supported' => true,
				'restore_mode' => 'empty_personal_import',
				'app' => 'cobudget',
				'created_at' => $createdAt,
				'created_at_iso' => gmdate('c', $createdAt),
				'user_id' => $userId,
				'users' => [$userId],
				'includes_attachments' => false,
				'attachment_paths_only' => true,
				'receipt_identity_mac' => $this->receiptIdentityMac($data['tables']['cobudget_entry_attachments']),
				'tables' => array_map('count', $data['tables']),
			];

			$this->addJson($zip, 'manifest.json', $manifest);
			$this->addJson($zip, 'settings.json', $data['settings']);
			foreach ($data['tables'] as $table => $rows) {
				$this->addJson($zip, 'data/' . $table . '.json', $rows);
			}
		} catch (\Throwable $e) {
			$zip->close();
			throw $e;
		}
		if (!$zip->close()) {
			throw new \RuntimeException('Backup-ZIP konnte nicht abgeschlossen werden');
		}
	}

	private function writeFullBackupZip(string $tempFile, string $storageUserId, int $createdAt): void {
		$zip = new \ZipArchive();
		if ($zip->open($tempFile, \ZipArchive::OVERWRITE) !== true) {
			throw new \RuntimeException('Backup-ZIP konnte nicht erstellt werden');
		}

		try {
			$data = $this->collectFullBackupData();
			$manifest = [
				'schema' => 'cobudget-backup/v1',
				'scope' => 'system',
				'app' => 'cobudget',
				'created_at' => $createdAt,
				'created_at_iso' => gmdate('c', $createdAt),
				'storage_user_id' => $storageUserId,
				'users' => $data['users'],
				'includes_attachments' => false,
				'attachment_paths_only' => true,
				'receipt_identity_mac' => $this->receiptIdentityMac($data['tables']['cobudget_entry_attachments']),
				'tables' => array_map('count', $data['tables']),
			];

			$this->addJson($zip, 'manifest.json', $manifest);
			$this->addJson($zip, 'settings.json', $data['settings']);
			foreach ($data['tables'] as $table => $rows) {
				$this->addJson($zip, 'data/' . $table . '.json', $rows);
			}
		} catch (\Throwable $e) {
			$zip->close();
			throw $e;
		}
		if (!$zip->close()) {
			throw new \RuntimeException('Backup-ZIP konnte nicht abgeschlossen werden');
		}
	}

	/** A Files ID belongs to one instance. Authenticate the attachment rows separately from portable payment data. */
	private function receiptIdentityMac(array $attachments): string {
		$digest = hash_init('sha256');
		foreach ($attachments as $row) {
			hash_update($digest, json_encode($row, JSON_THROW_ON_ERROR) . "\n");
		}
		return bin2hex(\OCP\Server::get(\OCP\Security\ICrypto::class)->calculateHMAC('cobudget-receipts-v1:' . hash_final($digest)));
	}

	private function readBackupArchive(File $file): array {
		if (!class_exists(\ZipArchive::class)) {
			throw new \RuntimeException('ZIP-Unterstützung ist auf diesem Server nicht verfügbar');
		}

		$tempFile = tempnam(sys_get_temp_dir(), 'cobudget-restore-');
		if ($tempFile === false) {
			throw new \RuntimeException('Temporäre Restore-Datei konnte nicht erstellt werden');
		}

		$limits = $this->backupRestoreLimits();
		try {
			$this->copyBackupFileToTemp($file, $tempFile, $limits['max_archive_bytes']);

			$zip = new \ZipArchive();
			if ($zip->open($tempFile) !== true) {
				throw new \InvalidArgumentException('Backup-ZIP konnte nicht geöffnet werden');
			}

			try {
				$this->assertBackupZipEntries($zip, $limits);
				$remainingUncompressedBytes = $limits['max_uncompressed_bytes'];
				$manifest = $this->readJson($zip, 'manifest.json', true, $limits['max_json_bytes'], $remainingUncompressedBytes);
				$this->assertBackupManifest($manifest, (string)($manifest['scope'] ?? ''));
				$settings = $this->readJson($zip, 'settings.json', true, $limits['max_json_bytes'], $remainingUncompressedBytes);
				$tables = [];
				foreach (self::BACKUP_TABLES as $table) {
					$tables[$table] = $this->normalizeTableRows($table, $this->readJson($zip, 'data/' . $table . '.json', array_key_exists($table, $manifest['tables']), $limits['max_json_bytes'], $remainingUncompressedBytes));
				}

				$mac = $manifest['receipt_identity_mac'] ?? null;
				if (!is_string($mac) || !hash_equals($this->receiptIdentityMac($tables['cobudget_entry_attachments']), $mac)) {
					// Older or foreign backups retain their receipt metadata without authorizing access to local files.
					foreach ($tables['cobudget_entry_attachments'] as &$attachment) {
						$attachment['file_id'] = null;
					}
					unset($attachment);
				}

				return [
					'manifest' => $manifest,
					'settings' => $settings,
					'tables' => $tables,
				];
			} finally {
				$zip->close();
			}
		} finally {
			if (is_file($tempFile)) {
				@unlink($tempFile);
			}
		}
	}

	private function copyBackupFileToTemp(File $file, string $tempFile, int $maxArchiveBytes): void {
		$fileSize = (int)$file->getSize();
		if ($fileSize < 0 || $fileSize > $maxArchiveBytes) {
			throw new \InvalidArgumentException('Backup-ZIP überschreitet die erlaubte Dateigröße');
		}

		$source = $file->fopen('r');
		$target = fopen($tempFile, 'wb');
		if (!is_resource($source) || !is_resource($target)) {
			if (is_resource($source)) {
				fclose($source);
			}
			if (is_resource($target)) {
				fclose($target);
			}
			throw new \RuntimeException('Backup konnte nicht vorbereitet werden');
		}

		try {
			$copiedBytes = stream_copy_to_stream($source, $target, $maxArchiveBytes + 1);
			if ($copiedBytes === false) {
				throw new \RuntimeException('Backup konnte nicht vorbereitet werden');
			}
			if ($copiedBytes > $maxArchiveBytes) {
				throw new \InvalidArgumentException('Backup-ZIP überschreitet die erlaubte Dateigröße');
			}
		} finally {
			fclose($source);
			fclose($target);
		}
	}

	private function readJson(\ZipArchive $zip, string $path, bool $required, int $maxJsonBytes, int &$remainingUncompressedBytes): array {
		if ($zip->locateName($path) === false) {
			if ($required) {
				throw new \InvalidArgumentException('Backup ist unvollständig: ' . $path . ' fehlt');
			}
			return [];
		}

		$stream = $zip->getStream($path);
		if (!is_resource($stream)) {
			throw new \InvalidArgumentException('Backup ist unvollständig: ' . $path . ' konnte nicht gelesen werden');
		}
		$readLimit = min($maxJsonBytes, max(0, $remainingUncompressedBytes));
		try {
			$content = stream_get_contents($stream, $readLimit + 1);
		} finally {
			fclose($stream);
		}
		if (!is_string($content)) {
			throw new \InvalidArgumentException('Backup ist unvollständig: ' . $path . ' konnte nicht gelesen werden');
		}
		$contentBytes = strlen($content);
		if ($contentBytes > $maxJsonBytes) {
			throw new \InvalidArgumentException('Backup enthält eine zu große JSON-Datei: ' . $path);
		}
		if ($contentBytes > $remainingUncompressedBytes) {
			throw new \InvalidArgumentException('Backup-ZIP überschreitet die erlaubte entpackte Gesamtgröße');
		}
		$remainingUncompressedBytes -= $contentBytes;

		try {
			$data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new \InvalidArgumentException('Backup enthält ungültige JSON-Daten in ' . $path);
		}

		if (!is_array($data)) {
			throw new \InvalidArgumentException('Backup enthält unerwartete Daten in ' . $path);
		}

		return $data;
	}

	/** @param array{max_archive_bytes: int, max_uncompressed_bytes: int, max_json_bytes: int, max_compression_ratio: int} $limits */
	private function assertBackupZipEntries(\ZipArchive $zip, array $limits): void {
		$allowedEntries = [
			'manifest.json' => true,
			'settings.json' => true,
		];
		foreach (self::BACKUP_TABLES as $table) {
			$allowedEntries['data/' . $table . '.json'] = true;
		}
		if ($zip->numFiles > count($allowedEntries)) {
			throw new \InvalidArgumentException('Backup-ZIP enthält zu viele Dateien');
		}

		$seenEntries = [];
		$totalUncompressedBytes = 0;
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$stat = $zip->statIndex($i);
			$name = is_array($stat) ? (string)($stat['name'] ?? '') : '';
			if (
				$name === ''
				|| str_starts_with($name, '/')
				|| str_contains($name, '\\')
				|| str_contains($name, '..')
				|| str_ends_with($name, '/')
				|| !isset($allowedEntries[$name])
			) {
				throw new \InvalidArgumentException('Backup-ZIP enthält unerwartete Dateien');
			}
			if (isset($seenEntries[$name])) {
				throw new \InvalidArgumentException('Backup-ZIP enthält doppelte Dateien');
			}
			$seenEntries[$name] = true;

			$uncompressedBytes = (int)($stat['size'] ?? -1);
			$compressedBytes = (int)($stat['comp_size'] ?? -1);
			if ($uncompressedBytes < 0 || $compressedBytes < 0 || $uncompressedBytes > $limits['max_json_bytes']) {
				throw new \InvalidArgumentException('Backup-ZIP enthält eine zu große Datei');
			}
			if ($totalUncompressedBytes > $limits['max_uncompressed_bytes'] - $uncompressedBytes) {
				throw new \InvalidArgumentException('Backup-ZIP überschreitet die erlaubte entpackte Gesamtgröße');
			}
			$totalUncompressedBytes += $uncompressedBytes;

			if ($uncompressedBytes > 0
				&& ($compressedBytes <= 0 || ($uncompressedBytes / $compressedBytes) > $limits['max_compression_ratio'])) {
				throw new \InvalidArgumentException('Backup-ZIP weist ein unsicheres Kompressionsverhältnis auf');
			}
		}
	}

	/** @return array{max_archive_bytes: int, max_uncompressed_bytes: int, max_json_bytes: int, max_compression_ratio: int} */
	private function backupRestoreLimits(): array {
		return [
			'max_archive_bytes' => $this->positiveSystemInt(self::RESTORE_MAX_ARCHIVE_BYTES_CONFIG_KEY, self::DEFAULT_RESTORE_MAX_ARCHIVE_BYTES),
			'max_uncompressed_bytes' => $this->positiveSystemInt(self::RESTORE_MAX_UNCOMPRESSED_BYTES_CONFIG_KEY, self::DEFAULT_RESTORE_MAX_UNCOMPRESSED_BYTES),
			'max_json_bytes' => $this->positiveSystemInt(self::RESTORE_MAX_JSON_BYTES_CONFIG_KEY, self::DEFAULT_RESTORE_MAX_JSON_BYTES),
			'max_compression_ratio' => $this->positiveSystemInt(self::RESTORE_MAX_COMPRESSION_RATIO_CONFIG_KEY, self::DEFAULT_RESTORE_MAX_COMPRESSION_RATIO),
		];
	}

	private function positiveSystemInt(string $key, int $default): int {
		if (method_exists($this->config, 'getSystemValueInt')) {
			$value = (int)$this->config->getSystemValueInt($key, $default);
		} else {
			$value = (int)$this->config->getSystemValue($key, $default);
		}

		return $value > 0 ? $value : $default;
	}

	private function assertBackupArchive(array $archive, string $expectedScope): void {
		$this->assertBackupManifest($archive['manifest'], $expectedScope);
		$this->assertManifestTableCounts($archive['manifest'], $archive['tables']);
	}

	private function assertBackupManifest(array $manifest, string $expectedScope): void {
		if (($manifest['schema'] ?? '') !== 'cobudget-backup/v1' || ($manifest['app'] ?? '') !== 'cobudget') {
			throw new \InvalidArgumentException('Backup gehört nicht zu CoBudget oder nutzt ein unbekanntes Format');
		}
		if (!in_array($expectedScope, ['user', 'system'], true) || ($manifest['scope'] ?? '') !== $expectedScope) {
			throw new \InvalidArgumentException($expectedScope === 'system'
				? 'Dieses Backup ist kein vollständiges CoBudget-Backup'
				: 'Dieses Backup ist kein Benutzer-Backup');
		}
		if (!is_array($manifest['tables'] ?? null)
			|| !array_key_exists('cobudget_entries', $manifest['tables'])
			|| !array_key_exists('cobudget_workspaces', $manifest['tables'])) {
			throw new \InvalidArgumentException('Backup enthält keine vollständige Tabellenübersicht');
		}

	}

	private function assertManifestTableCounts(array $manifest, array $tables): void {
		$manifestTables = $manifest['tables'] ?? null;
		if (!is_array($manifestTables)) {
			throw new \InvalidArgumentException('Backup enthält keine Tabellenübersicht');
		}

		$knownTables = array_flip(self::BACKUP_TABLES);
		foreach ($manifestTables as $table => $expectedCount) {
			if (!is_string($table) || !isset($knownTables[$table])) {
				throw new \InvalidArgumentException('Backup wurde mit einer neueren oder unbekannten CoBudget-Version erstellt');
			}
			if (!is_int($expectedCount) && !(is_string($expectedCount) && ctype_digit($expectedCount))) {
				throw new \InvalidArgumentException('Backup enthält ungültige Tabellenzähler');
			}
			if ((int)$expectedCount !== count($tables[$table] ?? [])) {
				throw new \InvalidArgumentException('Backup ist beschädigt: Tabellenzähler passt nicht zu ' . $table);
			}
		}
	}

	private function normalizeRows(array $rows): array {
		$normalized = [];
		foreach ($rows as $row) {
			if (!is_array($row)) {
				throw new \InvalidArgumentException('Backup enthält ungültige Tabellendaten');
			}
			$normalized[] = $row;
		}

		return $normalized;
	}

	private function normalizeTableRows(string $table, array $rows): array {
		$normalized = [];
		foreach ($this->normalizeRows($rows) as $row) {
			$normalized[] = $this->filterBackupRowColumns($table, $row);
		}

		return $normalized;
	}

	private function filterBackupRowColumns(string $table, array $row): array {
		$allowedColumns = self::BACKUP_TABLE_COLUMNS[$table] ?? null;
		if ($allowedColumns === null) {
			throw new \InvalidArgumentException('Backup enthält eine unbekannte Tabelle: ' . $table);
		}

		$allowedColumnMap = array_flip($allowedColumns);
		$filtered = [];
		foreach ($row as $column => $value) {
			if (!is_string($column) || $column === '') {
				throw new \InvalidArgumentException('Backup enthält eine ungültige Spalte');
			}
			if (!isset($allowedColumnMap[$column])) {
				throw new \InvalidArgumentException('Backup enthält eine nicht erlaubte Spalte "' . $column . '" in Tabelle "' . $table . '"');
			}
			$filtered[$column] = $value;
		}

		return $filtered;
	}

	private function normalizeUserSettings(array $settings, array $tables = [], ?string $userId = null): array {
		$validKeys = array_flip(self::SETTINGS_KEYS);
		$normalized = self::SETTINGS_DEFAULTS;
		foreach ($settings as $key => $value) {
			if (!is_string($key) || !isset($validKeys[$key]) || $value === null) {
				continue;
			}
			$normalized[$key] = (string)$value;
		}
		$normalized['backup_storage_folder'] = $this->normalizePersonalExportFolder(
			(string)($normalized['backup_storage_folder'] ?? self::DEFAULT_PERSONAL_EXPORT_FOLDER)
		);
		$normalized['backup_schedule'] = $this->normalizeSchedule(
			(string)($normalized['backup_schedule'] ?? self::DEFAULT_BACKUP_SCHEDULE)
		);
		$retentionRaw = trim((string)($normalized['backup_retention_count'] ?? (string)self::DEFAULT_RETENTION_COUNT));
		if ($retentionRaw === '' || preg_match('/^\d+$/', $retentionRaw) !== 1) {
			throw new \InvalidArgumentException('Anzahl der Backups muss zwischen 1 und 100 liegen');
		}
		$normalized['backup_retention_count'] = (string)$this->normalizeRetentionCount($retentionRaw);

		if (!array_key_exists('enable_workspaces', $settings) && $this->backupContainsUserManagedWorkspaces($tables, $userId)) {
			$normalized['enable_workspaces'] = 'yes';
		}

		return $normalized;
	}

	private function preparePersonalExportSettings(array $settings, array $tables, array $settingIdAliases): array {
		$workspaceAliases = $this->identityIdAliases($tables['cobudget_workspaces'] ?? []);
		$projectAliases = $this->identityIdAliases($tables['cobudget_projects'] ?? []);

		$settings['hidden_workspaces'] = $this->remapJsonIdSetting(
			$settings['hidden_workspaces'] ?? '[]',
			$workspaceAliases
		);
		$settings['hidden_categories'] = $this->remapJsonIdSetting(
			$settings['hidden_categories'] ?? '[]',
			$settingIdAliases['cobudget_categories'] ?? []
		);
		$settings['hidden_payment_partners'] = $this->remapJsonIdSetting(
			$settings['hidden_payment_partners'] ?? '[]',
			$settingIdAliases['cobudget_payment_partners'] ?? []
		);
		$settings['default_start_page'] = $this->remapDefaultStartPage(
			(string)($settings['default_start_page'] ?? 'personal'),
			$projectAliases
		);

		return $settings;
	}

	private function remapPersonalImportSettings(array $settings, array $idMaps): array {
		$settings['hidden_workspaces'] = $this->remapJsonIdSetting(
			$settings['hidden_workspaces'] ?? '[]',
			$idMaps['cobudget_workspaces'] ?? []
		);
		$settings['hidden_categories'] = $this->remapJsonIdSetting(
			$settings['hidden_categories'] ?? '[]',
			$idMaps['cobudget_categories'] ?? []
		);
		$settings['hidden_payment_partners'] = $this->remapJsonIdSetting(
			$settings['hidden_payment_partners'] ?? '[]',
			$idMaps['cobudget_payment_partners'] ?? []
		);
		$settings['default_start_page'] = $this->remapDefaultStartPage(
			(string)($settings['default_start_page'] ?? 'personal'),
			$idMaps['cobudget_projects'] ?? []
		);

		return $settings;
	}

	private function identityIdAliases(array $rows): array {
		$aliases = [];
		foreach ($rows as $row) {
			$id = $this->nullableId($row['id'] ?? null);
			if ($id !== null) {
				$aliases[$id] = [$id];
			}
		}

		return $aliases;
	}

	private function remapJsonIdSetting(mixed $value, array $idAliases): string {
		$sourceIds = json_decode((string)$value, true);
		if (!is_array($sourceIds)) {
			return '[]';
		}

		$mappedIds = [];
		foreach ($sourceIds as $sourceId) {
			$sourceId = $this->nullableId($sourceId);
			if ($sourceId === null || !array_key_exists($sourceId, $idAliases)) {
				continue;
			}
			$targets = is_array($idAliases[$sourceId]) ? $idAliases[$sourceId] : [$idAliases[$sourceId]];
			foreach ($targets as $targetId) {
				$targetId = $this->nullableId($targetId);
				if ($targetId !== null) {
					$mappedIds[$targetId] = true;
				}
			}
		}

		$ids = array_map('intval', array_keys($mappedIds));
		sort($ids, SORT_NUMERIC);

		return json_encode($ids, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
	}

	private function remapProjectHiddenCategorySetting(mixed $value, array $idAliases): string {
		return $this->remapJsonIdSetting($value, $idAliases);
	}

	private function remapDefaultStartPage(string $defaultStartPage, array $projectIdAliases): string {
		if (preg_match('/^project:([1-9]\d*)$/', $defaultStartPage, $matches) !== 1) {
			return $defaultStartPage;
		}

		$sourceProjectId = (int)$matches[1];
		if (!array_key_exists($sourceProjectId, $projectIdAliases)) {
			return 'personal';
		}
		$targets = is_array($projectIdAliases[$sourceProjectId])
			? $projectIdAliases[$sourceProjectId]
			: [$projectIdAliases[$sourceProjectId]];
		$targetProjectId = $this->nullableId($targets[0] ?? null);

		return $targetProjectId !== null ? 'project:' . $targetProjectId : 'personal';
	}

	private function normalizeFullSettings(array $settings, array $tables = []): array {
		$normalized = [];
		foreach ($settings as $userId => $userSettings) {
			if (!is_string($userId) || $userId === '' || !is_array($userSettings)) {
				continue;
			}
			$normalized[$userId] = $this->normalizeUserSettings($userSettings, $tables, $userId);
		}

		return $normalized;
	}

	private function collectUserIdsFromArchive(array $archive, string $sourceUserId = ''): array {
		$userIds = $this->collectUserIdsFromTables($archive['tables']);
		if ($sourceUserId !== '') {
			$userIds[] = $sourceUserId;
		}
		foreach (($archive['manifest']['users'] ?? []) as $userId) {
			$userId = trim((string)$userId);
			if ($userId !== '') {
				$userIds[] = $userId;
			}
		}
		if (($archive['manifest']['scope'] ?? '') === 'system') {
			foreach (array_keys($this->normalizeFullSettings($archive['settings'])) as $userId) {
				$userIds[] = (string)$userId;
			}
		}

		$userIds = array_values(array_unique($userIds));
		sort($userIds, SORT_STRING);

		return $userIds;
	}

	private function personalArchiveRestoreInfo(array $archive, string $sourceUserId, string $targetUserId): array {
		$userIds = $this->collectUserIdsFromArchive($archive, $sourceUserId);
		$otherUserIds = array_values(array_filter(
			$userIds,
			static fn (string $userId): bool => $sourceUserId !== '' && $userId !== $sourceUserId
		));
		$containsOtherUsers = $otherUserIds !== [];

		return [
			'can_restore_personally' => $sourceUserId !== '',
			'shared_data_restore_mode' => $containsOtherUsers ? 'personal_share' : 'direct',
			'source_user_id' => $sourceUserId,
			'target_user_id' => $targetUserId,
			'will_map_source_user' => $sourceUserId !== '' && $sourceUserId !== $targetUserId,
			'contains_other_users' => $containsOtherUsers,
			'other_users' => $this->buildBackupUserRows($otherUserIds, []),
			'blocked_reason' => '',
		];
	}

	private function buildBackupUserRows(array $userIds, array $suggestedMap): array {
		$rows = [];
		foreach ($userIds as $userId) {
			$userId = trim((string)$userId);
			if ($userId === '' || ParticipantService::isReservedFormerId($userId)) {
				continue;
			}
			$targetUserId = $suggestedMap[$userId] ?? $userId;
			$rows[] = [
				'id' => $userId,
				'display_name' => $this->displayNameForUser($userId),
				'exists' => $this->userManager->userExists($userId),
				'suggested_target_id' => $targetUserId,
				'suggested_target_display_name' => $this->displayNameForUser($targetUserId),
				'target_exists' => $targetUserId !== '' && $this->userManager->userExists($targetUserId),
				'is_auto_mapped' => isset($suggestedMap[$userId]) && $suggestedMap[$userId] !== $userId,
			];
		}

		return $rows;
	}

	private function displayNameForUser(string $userId): string {
		return $this->participantService->displayName($userId);
	}

	private function normalizeUserMap(array $userMap): array {
		$normalized = [];
		foreach ($userMap as $source => $target) {
			$source = trim((string)$source);
			$target = trim((string)$target);
			if ($source === '' || $target === '') {
				throw new \InvalidArgumentException('User-Mapping muss im Format alt:neu angegeben werden');
			}
			if (ParticipantService::isReservedFormerId($source) || ParticipantService::isReservedFormerId($target)) {
				throw new \InvalidArgumentException('Ehemalige Mitglieder dürfen nicht per User-Mapping verändert werden.');
			}
			$normalized[$source] = $target;
		}

		return $normalized;
	}

	private function applyUserMapToTables(array $tables, array $userMap): array {
		if ($userMap === []) {
			return $tables;
		}

		foreach ($tables as $table => &$rows) {
			foreach ($rows as &$row) {
				if ($table === 'cobudget_entries' && !empty($row['planned_delivery'])) {
					$delivery = json_decode($row['planned_delivery'], true, 512, JSON_THROW_ON_ERROR);
					$mapped = [];
					foreach ($userMap as $source => $target) $mapped[hash('sha256', $source)] = hash('sha256', $target);
					$state = [];
					foreach ($delivery as $key => $channels) $state[$mapped[$key] ?? $key] = $channels;
					$row['planned_delivery'] = json_encode($state, JSON_THROW_ON_ERROR);
				}
				foreach (self::USER_COLUMNS[$table] ?? [] as $column) {
					$value = (string)($row[$column] ?? '');
					if ($value !== '' && !ParticipantService::isReservedFormerId($value) && isset($userMap[$value])) {
						if ($table === 'cobudget_entry_attachments' && $value !== $userMap[$value]) {
							$row['file_id'] = null;
						}
						$row[$column] = $userMap[$value];
					}
				}
				if ($table === 'cobudget_import_files') {
					$row['scope_key'] = AutoImportLedger::scopeKey($row);
				}
			}
			unset($row);
		}
		unset($rows);

		return $tables;
	}

	private function applyUserMapToSettings(array $settings, array $userMap): array {
		if ($userMap === []) {
			return $settings;
		}

		$mapped = [];
		foreach ($settings as $userId => $userSettings) {
			$mapped[$userMap[$userId] ?? $userId] = $userSettings;
		}

		return $mapped;
	}

	private function completeRestoreSettingsForTableUsers(array $settings, array $tables): array {
		foreach ($this->collectUserIdsFromTables($tables) as $userId) {
			if (!isset($settings[$userId])) {
				$settings[$userId] = $this->normalizeUserSettings([], $tables, $userId);
			}
		}

		return $settings;
	}

	private function preparePersonalExportTables(array $tables, string $userId, ?array &$settingIdAliases = null): array {
		return $this->preparePersonalImportTables($tables, $userId, $userId, $settingIdAliases);
	}

	private function preparePersonalImportTables(array $tables, string $userId, ?string $sourceUserId = null, ?array &$settingIdAliases = null): array {
		$sourceUserId = trim((string)($sourceUserId ?? ''));
		if ($sourceUserId === '') {
			$sourceUserId = $userId;
		}
		$prepared = [];
		foreach (self::BACKUP_TABLES as $table) {
			$prepared[$table] = array_values(array_map(
				fn (array $row): array => $this->filterBackupRowColumns($table, $row),
				$this->normalizeRows($tables[$table] ?? [])
			));
		}

		// File node IDs and delivery checkpoints are local to the source account.
		$prepared['cobudget_import_rules'] = [];
		$prepared['cobudget_import_files'] = [];
		$prepared = $this->detachDeletedBudgetGoals($prepared);

		$memberSharesByProject = $this->projectMemberSharesByProject($prepared['cobudget_members'], $sourceUserId);
		$storedEntryShares = $this->entrySharesByEntry($prepared['cobudget_entry_shares']);
		$sharedProjectIds = $this->sharedProjectIdsForPersonalImport($prepared['cobudget_projects'], $memberSharesByProject, $sourceUserId);

		$workspaces = [];
		foreach ($prepared['cobudget_workspaces'] as $row) {
			if (trim((string)($row['user_id'] ?? '')) !== $sourceUserId) {
				continue;
			}
			$row['user_id'] = $userId;
			$workspaces[] = $row;
		}
		$prepared['cobudget_workspaces'] = $workspaces;
		$workspaceIds = $this->oldIdSet($workspaces);
		$primaryWorkspaceId = $this->defaultOldWorkspaceId($workspaces);
		$memberWorkspaceByProject = $this->memberPersonalWorkspaceByProject(
			$prepared['cobudget_members'],
			$sourceUserId,
			$workspaceIds
		);

		$projects = [];
		foreach ($prepared['cobudget_projects'] as $row) {
			$workspaceId = $this->nullableId($row['workspace_id'] ?? null);
			if ($workspaceId === null || !isset($workspaceIds[$workspaceId])) {
				continue;
			}
			$projectId = $this->nullableId($row['id'] ?? null);
			if ($projectId !== null && isset($sharedProjectIds[$projectId])) {
				continue;
			}
			$row['owner_id'] = $userId;
			$projects[] = $row;
		}
		$prepared['cobudget_projects'] = $projects;
		$projectIds = $this->oldIdSet($projects);
		$projectWorkspaceById = [];
		foreach ($projects as $project) {
			$projectId = $this->nullableId($project['id'] ?? null);
			$workspaceId = $this->nullableId($project['workspace_id'] ?? null);
			if ($projectId !== null && $workspaceId !== null && isset($workspaceIds[$workspaceId])) {
				$projectWorkspaceById[$projectId] = $workspaceId;
			}
		}

		$members = [];
		$memberProjectIds = [];
		foreach ($prepared['cobudget_members'] as $row) {
			$projectId = $this->nullableId($row['project_id'] ?? null);
			if ($projectId === null || !isset($projectIds[$projectId]) || isset($memberProjectIds[$projectId])) {
				continue;
			}
			$personalWorkspaceId = $this->nullableId($row['personal_workspace_id'] ?? null);
			$row['user_id'] = $userId;
			$row['share_basis_points'] = 10000;
			$row['personal_workspace_id'] = $personalWorkspaceId !== null && isset($workspaceIds[$personalWorkspaceId])
				? $personalWorkspaceId
				: ($projectWorkspaceById[$projectId] ?? $primaryWorkspaceId);
			$members[] = $row;
			$memberProjectIds[$projectId] = true;
		}
		$syntheticMemberId = -1;
		foreach ($projects as $project) {
			$projectId = (int)($project['id'] ?? 0);
			if ($projectId <= 0 || isset($memberProjectIds[$projectId])) {
				continue;
			}
			$members[] = [
				'id' => $syntheticMemberId--,
				'project_id' => $projectId,
				'user_id' => $userId,
				'share_basis_points' => 10000,
				'personal_workspace_id' => $projectWorkspaceById[$projectId] ?? $primaryWorkspaceId,
				'show_in_payment_form' => true,
			];
		}
		$prepared['cobudget_members'] = $members;

		$lookupWorkspaceUsage = $this->personalLookupWorkspaceUsage(
			$prepared,
			$sourceUserId,
			$workspaceIds,
			$sharedProjectIds,
			$memberWorkspaceByProject,
			$primaryWorkspaceId
		);
		$categoryPreparation = $this->preparePersonalLookupRows(
			'parent_category_id',
			$prepared['cobudget_categories'],
			$lookupWorkspaceUsage['cobudget_categories'],
			$sourceUserId,
			$userId,
			$workspaceIds,
			$projectIds,
			$sharedProjectIds,
			$primaryWorkspaceId
		);
		$paymentPartnerPreparation = $this->preparePersonalLookupRows(
			'parent_payment_partner_id',
			$prepared['cobudget_payment_partners'],
			$lookupWorkspaceUsage['cobudget_payment_partners'],
			$sourceUserId,
			$userId,
			$workspaceIds,
			$projectIds,
			$sharedProjectIds,
			$primaryWorkspaceId
		);
		$prepared['cobudget_categories'] = $categoryPreparation['rows'];
		$prepared['cobudget_payment_partners'] = $paymentPartnerPreparation['rows'];
		$categoryIdByWorkspace = $categoryPreparation['id_by_workspace'];
		$paymentPartnerIdByWorkspace = $paymentPartnerPreparation['id_by_workspace'];
		$settingIdAliases = [
			'cobudget_categories' => $categoryPreparation['aliases'],
			'cobudget_payment_partners' => $paymentPartnerPreparation['aliases'],
		];

		$entries = [];
		$convertedSharedEntryIds = [];
		foreach ($prepared['cobudget_entries'] as $row) {
			$workspaceId = $this->nullableId($row['workspace_id'] ?? null);
			$entryUserId = trim((string)($row['user_id'] ?? ''));
			$projectId = $this->nullableId($row['project_id'] ?? null);
			$categoryId = $this->nullableId($row['category_id'] ?? null);
			$paymentPartnerId = $this->nullableId($row['payment_partner_id'] ?? null);
			$isProjectedPersonalEntry = (string)($row['entry_kind'] ?? 'personal') === 'personal'
				&& $projectId !== null
				&& isset($sharedProjectIds[$projectId]);
			$isSharedProjectEntry = !$isProjectedPersonalEntry
				&& $projectId !== null
				&& isset($sharedProjectIds[$projectId]);

			if ($isProjectedPersonalEntry) {
				if ($entryUserId !== $sourceUserId) {
					continue;
				}
				$workspaceId = $workspaceId !== null && isset($workspaceIds[$workspaceId])
					? $workspaceId
					: ($memberWorkspaceByProject[$projectId] ?? $primaryWorkspaceId);
				if ($workspaceId === null) {
					continue;
				}
				$row['project_id'] = null;
				$row['split_mode'] = 'personal';
				$row['split_user_id'] = null;
				$row['recurrence_interval'] = null;
				$row['recurrence_multiplier'] = null;
				$row['recurrence_next_date'] = null;
				$row['recurrence_end_date'] = null;
				$row['recurrence_parent_id'] = null;
				$row['recurrence_series_id'] = null;
			} elseif ($isSharedProjectEntry) {
				$workspaceId = $memberWorkspaceByProject[$projectId] ?? $primaryWorkspaceId;
				if ($workspaceId === null) {
					continue;
				}
				$shareCents = $this->personalImportEntryShareCents($row, $sourceUserId, $memberSharesByProject, $storedEntryShares);
				if ($shareCents === null || $shareCents <= 0) {
					continue;
				}
				$oldEntryId = $this->nullableId($row['id'] ?? null);
				if ($oldEntryId !== null) {
					$convertedSharedEntryIds[$oldEntryId] = true;
				}
				$row['amount_cents'] = $shareCents;
				$row['amount'] = $this->decimalAmountFromCents($shareCents);
				$row['project_id'] = null;
				$row['split_mode'] = 'personal';
				$row['split_user_id'] = null;
				$row['recurrence_interval'] = null;
				$row['recurrence_multiplier'] = null;
				$row['recurrence_next_date'] = null;
				$row['recurrence_end_date'] = null;
				$row['recurrence_parent_id'] = null;
				$row['recurrence_series_id'] = null;
			} else {
				if ($entryUserId !== $sourceUserId) {
					continue;
				}
				if ($workspaceId === null || !isset($workspaceIds[$workspaceId])) {
					$workspaceId = $primaryWorkspaceId;
				}
				if ($workspaceId === null) {
					continue;
				}
			}

			$row['user_id'] = $userId;
			$row['created_by'] = $userId;
			$row['workspace_id'] = $workspaceId;
			if (!$isSharedProjectEntry && !$isProjectedPersonalEntry) {
				$row['project_id'] = $projectId !== null && isset($projectIds[$projectId]) ? $projectId : null;
			}
			$row['category_id'] = $this->personalLookupIdForWorkspace($categoryId, $workspaceId, $categoryIdByWorkspace);
			$row['payment_partner_id'] = $this->personalLookupIdForWorkspace($paymentPartnerId, $workspaceId, $paymentPartnerIdByWorkspace);
			$row['split_mode'] = 'personal';
			$row['split_user_id'] = null;
			$row['is_settled'] = false;
			$row['settled_at'] = null;
			$row['settlement_id'] = null;
			unset($row['import_key']); // Import identities belong to the original account and workspace.
			// Personal exports carry only this account's pending delivery progress.
			if ($isSharedProjectEntry || $isProjectedPersonalEntry) {
				$row['planned_notified'] = true;
				$row['planned_delivery'] = null;
			} elseif (!empty($row['planned_delivery'])) {
				$delivery = json_decode($row['planned_delivery'], true, 512, JSON_THROW_ON_ERROR);
				$key = hash('sha256', $sourceUserId);
				$row['planned_delivery'] = json_encode(isset($delivery[$key]) ? [hash('sha256', $userId) => $delivery[$key]] : [], JSON_THROW_ON_ERROR);
			}
			$row['entry_kind'] = 'personal';
			$row['source_entry_id'] = null;
			$row['is_locked'] = false;
			$row['allocation_basis_points'] = null;
			$entries[] = $row;
		}
		$prepared['cobudget_entries'] = $entries;
		$entryIds = $this->oldIdSet($entries);
		$entryWorkspaceById = [];
		foreach ($entries as $entry) {
			$entryId = $this->nullableId($entry['id'] ?? null);
			$entryWorkspaceId = $this->nullableId($entry['workspace_id'] ?? null);
			if ($entryId !== null && $entryWorkspaceId !== null) {
				$entryWorkspaceById[$entryId] = $entryWorkspaceId;
			}
		}

		// Imported personal payments are independent records. Allocation snapshots belong
		// exclusively to their shared source and must not cross server boundaries.
		$prepared['cobudget_entry_shares'] = [];

		$history = [];
		foreach ($prepared['cobudget_entry_history'] as $row) {
			$entryId = $this->nullableId($row['entry_id'] ?? null);
			$workspaceId = $this->nullableId($row['workspace_id'] ?? null);
			if ($entryId === null || !isset($entryIds[$entryId]) || isset($convertedSharedEntryIds[$entryId])) {
				continue;
			}
			if ($workspaceId === null || !isset($workspaceIds[$workspaceId])) {
				$workspaceId = $entryWorkspaceById[$entryId] ?? null;
			}
			if ($workspaceId === null) {
				continue;
			}
			$projectId = $this->nullableId($row['project_id'] ?? null);
			$row['entry_id'] = $entryId;
			$row['workspace_id'] = $workspaceId;
			$row['project_id'] = $projectId !== null && isset($projectIds[$projectId]) ? $projectId : null;
			$row['changed_by'] = $userId;
			$row['changed_by_display_name'] = $this->displayNameForUser($userId);
			$history[] = $row;
		}
		$prepared['cobudget_entry_history'] = $history;

		$hashtags = [];
		foreach ($prepared['cobudget_hashtags'] as $row) {
			$workspaceId = $this->nullableId($row['workspace_id'] ?? null);
			if ($workspaceId === null || !isset($workspaceIds[$workspaceId])) {
				if ($primaryWorkspaceId === null) {
					continue;
				}
				$workspaceId = $primaryWorkspaceId;
			}
			$row['workspace_id'] = $workspaceId;
			$hashtags[] = $row;
		}
		$prepared['cobudget_hashtags'] = $hashtags;
		$hashtagIds = $this->oldIdSet($hashtags);

		$entryHashtags = [];
		foreach ($prepared['cobudget_entry_hashtags'] as $row) {
			$entryId = $this->nullableId($row['entry_id'] ?? null);
			$hashtagId = $this->nullableId($row['hashtag_id'] ?? null);
			$workspaceId = $this->nullableId($row['workspace_id'] ?? null);
			if (
				$entryId === null || !isset($entryIds[$entryId])
				|| $hashtagId === null || !isset($hashtagIds[$hashtagId])
			) {
				continue;
			}
			if ($workspaceId === null || !isset($workspaceIds[$workspaceId])) {
				$workspaceId = $entryWorkspaceById[$entryId] ?? $primaryWorkspaceId;
				if ($workspaceId === null) {
					continue;
				}
			}
			$row['entry_id'] = $entryId;
			$row['hashtag_id'] = $hashtagId;
			$row['workspace_id'] = $workspaceId;
			$entryHashtags[] = $row;
		}
		$prepared['cobudget_entry_hashtags'] = $entryHashtags;

		$attachments = [];
		foreach ($prepared['cobudget_entry_attachments'] as $row) {
			$entryId = $this->nullableId($row['entry_id'] ?? null);
			$workspaceId = $this->nullableId($row['workspace_id'] ?? null);
			if ($entryId === null || !isset($entryIds[$entryId]) || isset($convertedSharedEntryIds[$entryId])) {
				continue;
			}
			if ($workspaceId === null || !isset($workspaceIds[$workspaceId])) {
				$workspaceId = $entryWorkspaceById[$entryId] ?? null;
			}
			if ($workspaceId === null) {
				continue;
			}
			$row['entry_id'] = $entryId;
			$row['workspace_id'] = $workspaceId;
			if (($row['owner_user_id'] ?? '') !== $userId || $sourceUserId !== $userId) {
				$row['file_id'] = null;
			}
			$row['owner_user_id'] = $userId;
			$row['source_attachment_id'] = null;
			$attachments[] = $row;
		}
		$prepared['cobudget_entry_attachments'] = $attachments;

		$prepared['cobudget_settlements'] = [];
		$prepared['cobudget_settlement_balances'] = [];
		$prepared['cobudget_settlement_transfers'] = [];

		$budgetGoals = [];
		foreach ($prepared['cobudget_budget_goals'] as $row) {
			if (trim((string)($row['user_id'] ?? '')) !== $sourceUserId) {
				continue;
			}
			$workspaceId = $this->nullableId($row['workspace_id'] ?? null);
			if ($workspaceId === null || !isset($workspaceIds[$workspaceId])) {
				$workspaceId = $primaryWorkspaceId;
			}
			if ($workspaceId === null) {
				continue;
			}
			$row['user_id'] = $userId;
			$row['workspace_id'] = $workspaceId;
			$row['criteria_json'] = $this->sanitizePersonalBudgetCriteriaJson(
				$row['criteria_json'] ?? '{}',
				$projectIds,
				$categoryIdByWorkspace,
				$workspaceId
			);
			$budgetGoals[] = $row;
		}
		$prepared['cobudget_budget_goals'] = $budgetGoals;
		$budgetGoalIds = $this->oldIdSet($budgetGoals);
		$budgetGoalWorkspaceById = [];
		foreach ($budgetGoals as $goal) {
			$goalId = $this->nullableId($goal['id'] ?? null);
			$goalWorkspaceId = $this->nullableId($goal['workspace_id'] ?? null);
			if ($goalId !== null && $goalWorkspaceId !== null) {
				$budgetGoalWorkspaceById[$goalId] = $goalWorkspaceId;
			}
		}

		$budgetSnapshots = [];
		foreach ($prepared['cobudget_budget_snapshots'] as $row) {
			if ((string)($row['user_id'] ?? '') !== $sourceUserId) {
				continue;
			}
			$budgetGoalId = $this->nullableId($row['budget_goal_id'] ?? null);
			$workspaceId = $this->nullableId($row['workspace_id'] ?? null);
			if ($budgetGoalId !== null && !isset($budgetGoalIds[$budgetGoalId])) {
				continue;
			}
			if ($workspaceId === null || !isset($workspaceIds[$workspaceId])) {
				$workspaceId = $budgetGoalWorkspaceById[$budgetGoalId] ?? $primaryWorkspaceId;
			}
			if ($workspaceId === null) {
				continue;
			}
			$row['user_id'] = $userId;
			$row['workspace_id'] = $workspaceId;
			$row['budget_goal_id'] = $budgetGoalId ?? 0;
			$row['criteria_json'] = $this->sanitizePersonalBudgetCriteriaJson(
				$row['criteria_json'] ?? '{}',
				$projectIds,
				$categoryIdByWorkspace,
				$workspaceId
			);
			$budgetSnapshots[] = $row;
		}
		$prepared['cobudget_budget_snapshots'] = $budgetSnapshots;
        $entryIds = array_fill_keys($this->ids($prepared['cobudget_entries']), true);
        $prepared['cobudget_reminders'] = array_values(array_filter($prepared['cobudget_reminders'], fn(array $r): bool => ($r['user_id'] ?? '') === $sourceUserId));
        foreach ($prepared['cobudget_reminders'] as &$reminder) {
            $reminder['user_id'] = $userId;
            // Shared sources do not belong to a personal financial export. Keep
            // this user's reminder as an independent item instead of dropping it.
            if (!isset($entryIds[$reminder['entry_id'] ?? 0])) {
                $reminder['entry_id'] = null;
                $reminder['entry_signature'] = '';
            }
        }
        unset($reminder);

		return $prepared;
	}

	private function personalLookupWorkspaceUsage(
		array $tables,
		string $sourceUserId,
		array $workspaceIds,
		array $sharedProjectIds,
		array $memberWorkspaceByProject,
		?int $primaryWorkspaceId,
	): array {
		$usage = [
			'cobudget_categories' => [],
			'cobudget_payment_partners' => [],
		];
		$record = static function (array &$target, ?int $lookupId, ?int $workspaceId): void {
			if ($lookupId === null || $workspaceId === null) {
				return;
			}
			$target[$lookupId][$workspaceId] = true;
		};

		foreach ($tables['cobudget_entries'] ?? [] as $row) {
			$projectId = $this->nullableId($row['project_id'] ?? null);
			$entryKind = (string)($row['entry_kind'] ?? 'personal');
			$entryUserId = trim((string)($row['user_id'] ?? ''));
			$isSharedSource = $projectId !== null && isset($sharedProjectIds[$projectId]) && $entryKind !== 'personal';
			if (!$isSharedSource && ($entryKind !== 'personal' || $entryUserId !== $sourceUserId)) {
				continue;
			}

			$workspaceId = $this->nullableId($row['workspace_id'] ?? null);
			if ($workspaceId === null || !isset($workspaceIds[$workspaceId])) {
				$workspaceId = $projectId !== null
					? ($memberWorkspaceByProject[$projectId] ?? $primaryWorkspaceId)
					: $primaryWorkspaceId;
			}
			$record($usage['cobudget_categories'], $this->nullableId($row['category_id'] ?? null), $workspaceId);
			$record($usage['cobudget_payment_partners'], $this->nullableId($row['payment_partner_id'] ?? null), $workspaceId);
		}

		foreach ($tables['cobudget_budget_goals'] ?? [] as $row) {
			if (trim((string)($row['user_id'] ?? '')) !== $sourceUserId) {
				continue;
			}
			$workspaceId = $this->nullableId($row['workspace_id'] ?? null);
			if ($workspaceId === null || !isset($workspaceIds[$workspaceId])) {
				$workspaceId = $primaryWorkspaceId;
			}
			$criteria = json_decode((string)($row['criteria_json'] ?? '{}'), true);
			if (!is_array($criteria)) {
				continue;
			}
			$rules = isset($criteria['rules']) && is_array($criteria['rules']) ? $criteria['rules'] : [$criteria];
			foreach ($rules as $rule) {
				if (is_array($rule)) {
					$record(
						$usage['cobudget_categories'],
						$this->nullableId($rule['categoryId'] ?? $rule['category_id'] ?? null),
						$workspaceId
					);
				}
			}
		}

		// Every imported child needs a copy of its root in the same destination
		// workspace, even if no payment directly references that root.
		foreach (self::LOOKUP_PARENT_COLUMNS as $table => $parentColumn) {
			foreach ($tables[$table] ?? [] as $row) {
				$parentId = $this->nullableId($row[$parentColumn] ?? null);
				if ($parentId === null) {
					continue;
				}
				$destinations = $usage[$table][(int)$row['id']] ?? [];
				$workspaceId = $this->nullableId($row['workspace_id'] ?? null);
				if (isset($workspaceIds[$workspaceId]) && ($row['user_id'] ?? null) === $sourceUserId) {
					$destinations[$workspaceId] = true;
				}
				if ($destinations === [] && $primaryWorkspaceId !== null) {
					$destinations[$primaryWorkspaceId] = true;
				}
				foreach (array_keys($destinations) as $destinationId) {
					$record($usage[$table], $parentId, (int)$destinationId);
				}
			}
		}

		return $usage;
	}

	private function preparePersonalLookupRows(
		string $parentColumn,
		array $rows,
		array $workspaceUsage,
		string $sourceUserId,
		string $targetUserId,
		array $workspaceIds,
		array $projectIds,
		array $sharedProjectIds,
		?int $primaryWorkspaceId,
	): array {
		$preparedRows = [];
		$idByWorkspace = [];
		$aliases = [];
		$sourceParentByPreparedId = [];
		$nextSyntheticId = 1;
		foreach ($rows as $row) {
			$nextSyntheticId = max($nextSyntheticId, (int)($row['id'] ?? 0) + 1);
		}

		foreach ($rows as $row) {
			$oldId = $this->nullableId($row['id'] ?? null);
			if ($oldId === null) {
				continue;
			}
			$rowUserId = trim((string)($row['user_id'] ?? ''));
			$workspaceId = $this->nullableId($row['workspace_id'] ?? null);
			$projectId = $this->nullableId($row['project_id'] ?? null);
			$isGlobal = (bool)($row['is_global'] ?? false);
			$isSharedProjectLookup = $projectId !== null && isset($sharedProjectIds[$projectId]);
			$isRetainedPersonalLookup = !$isGlobal
				&& $rowUserId === $sourceUserId
				&& $workspaceId !== null
				&& isset($workspaceIds[$workspaceId])
				&& ($projectId === null || isset($projectIds[$projectId]));

			if (!$isGlobal && !$isSharedProjectLookup && !$isRetainedPersonalLookup) {
				continue;
			}

			$targetWorkspaceIds = array_map('intval', array_keys($workspaceUsage[$oldId] ?? []));
			if ($isRetainedPersonalLookup && $workspaceId !== null) {
				array_unshift($targetWorkspaceIds, $workspaceId);
			} elseif ($targetWorkspaceIds === [] && $primaryWorkspaceId !== null) {
				array_unshift($targetWorkspaceIds, $primaryWorkspaceId);
			}
			$targetWorkspaceIds = array_values(array_unique(array_filter(
				$targetWorkspaceIds,
				static fn (int $candidate): bool => isset($workspaceIds[$candidate])
			)));
			if ($targetWorkspaceIds === []) {
				continue;
			}

			$first = true;
			foreach ($targetWorkspaceIds as $targetWorkspaceId) {
				$preparedId = $first ? $oldId : $nextSyntheticId++;
				$first = false;
				$copy = $row;
				$copy['id'] = $preparedId;
				$copy['user_id'] = $targetUserId;
				$copy['workspace_id'] = $targetWorkspaceId;
				// Keep the source scope as a portable marker. During personal restore an
				// existing visible global row with the same normalized name and type is
				// reused; only missing globals are converted into private rows.
				$copy['is_global'] = $isGlobal;
				$copy['project_id'] = $isRetainedPersonalLookup
					&& $projectId !== null
					&& $targetWorkspaceId === $workspaceId
					? $projectId
					: null;
				$preparedRows[] = $copy;
				$idByWorkspace[$oldId][$targetWorkspaceId] = $preparedId;
				$aliases[$oldId][] = $preparedId;
				if (array_key_exists($parentColumn, $row)) {
					$sourceParentByPreparedId[$preparedId] = $this->nullableId($row[$parentColumn]);
				}
			}
		}

		foreach ($preparedRows as &$preparedRow) {
			$preparedId = (int)($preparedRow['id'] ?? 0);
			if (!array_key_exists($preparedId, $sourceParentByPreparedId)) {
				continue;
			}
			$oldParentId = $sourceParentByPreparedId[$preparedId];
			$targetWorkspaceId = $this->nullableId($preparedRow['workspace_id'] ?? null);
			$preparedRow[$parentColumn] = $oldParentId !== null && $targetWorkspaceId !== null
				? ($idByWorkspace[$oldParentId][$targetWorkspaceId] ?? null)
				: null;
		}
		unset($preparedRow);

		return [
			'rows' => $preparedRows,
			'id_by_workspace' => $idByWorkspace,
			'aliases' => $aliases,
		];
	}

	private function personalLookupIdForWorkspace(?int $oldId, ?int $workspaceId, array $idByWorkspace): ?int {
		if ($oldId === null || $workspaceId === null) {
			return null;
		}

		return isset($idByWorkspace[$oldId][$workspaceId])
			? (int)$idByWorkspace[$oldId][$workspaceId]
			: null;
	}

	private function sanitizePersonalBudgetCriteriaJson(
		mixed $criteriaJson,
		array $projectIds,
		array $categoryIdByWorkspace,
		int $workspaceId,
	): string {
		$criteria = json_decode((string)($criteriaJson ?: '{}'), true);
		if (!is_array($criteria)) {
			return '{"rules":[]}';
		}

		$rules = [];
		$sourceRules = isset($criteria['rules']) && is_array($criteria['rules']) ? $criteria['rules'] : [$criteria];
		foreach ($sourceRules as $rule) {
			if (!is_array($rule)) {
				continue;
			}
			$rawProjectId = $rule['projectId'] ?? $rule['project_id'] ?? null;
			// Preserve the Without area sentinel through export and restore.
			$projectId = $rawProjectId === 0 || $rawProjectId === '0' ? 0 : $this->nullableId($rawProjectId);
			$categoryId = $this->nullableId($rule['categoryId'] ?? $rule['category_id'] ?? null);
			$tag = trim((string)($rule['tag'] ?? ''));
			$projectId = $projectId === 0 ? 0 : ($projectId !== null && isset($projectIds[$projectId]) ? $projectId : null);
			$categoryId = $this->personalLookupIdForWorkspace($categoryId, $workspaceId, $categoryIdByWorkspace);
			if ($projectId === null && $categoryId === null && $tag === '') {
				continue;
			}
			$rules[] = [
				'projectId' => $projectId,
				'categoryId' => $categoryId,
				'tag' => $tag,
			];
		}

		return json_encode(['rules' => array_values($rules)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"rules":[]}';
	}

	private function projectMemberSharesByProject(array $memberRows, string $sourceUserId): array {
		$sharesByProject = [];
		foreach ($memberRows as $row) {
			$projectId = $this->nullableId($row['project_id'] ?? null);
			$memberUserId = trim((string)($row['user_id'] ?? ''));
			if ($projectId === null || $memberUserId === '') {
				continue;
			}
			$sharesByProject[$projectId][$memberUserId] = max(0, (int)($row['share_basis_points'] ?? 0));
		}

		foreach ($sharesByProject as $projectId => $shares) {
			if (!array_key_exists($sourceUserId, $shares)) {
				continue;
			}
			$totalShare = array_sum($shares);
			if ($totalShare > 0) {
				continue;
			}
			$equalShare = intdiv(10000, max(1, count($shares)));
			foreach (array_keys($shares) as $memberUserId) {
				$sharesByProject[$projectId][$memberUserId] = $equalShare;
			}
		}

		return $sharesByProject;
	}

	private function sharedProjectIdsForPersonalImport(array $projectRows, array $memberSharesByProject, string $sourceUserId): array {
		$sharedProjectIds = [];
		foreach ($projectRows as $row) {
			$projectId = $this->nullableId($row['id'] ?? null);
			if ($projectId === null) {
				continue;
			}
			$members = array_keys($memberSharesByProject[$projectId] ?? []);
			$foreignMembers = array_values(array_filter(
				$members,
				static fn (string $memberUserId): bool => $memberUserId !== $sourceUserId
			));
			$ownerId = trim((string)($row['owner_id'] ?? ''));
			if (count($members) > 1 || $foreignMembers !== [] || ($ownerId !== '' && $ownerId !== $sourceUserId)) {
				$sharedProjectIds[$projectId] = true;
			}
		}

		return $sharedProjectIds;
	}

	private function personalImportEntryShareCents(array $entry, string $sourceUserId, array $memberSharesByProject, array $storedEntryShares = []): ?int {
		if ((string)($entry['type'] ?? '') === 'transfer') {
			return null;
		}
		$amountCents = $this->backupAmountCents($entry);
		if ($amountCents <= 0) {
			return null;
		}

		$entryUserId = trim((string)($entry['user_id'] ?? ''));
		$projectId = $this->nullableId($entry['project_id'] ?? null);
		if ($projectId === null) {
			return $entryUserId === $sourceUserId ? $amountCents : null;
		}

		$entryId = $this->nullableId($entry['id'] ?? null);
		if ($entryId !== null && isset($storedEntryShares[$entryId][$sourceUserId])) {
			return max(0, (int)$storedEntryShares[$entryId][$sourceUserId]['amount_cents']);
		}

		if ((string)($entry['split_mode'] ?? '') === 'single_user') {
			$splitTargetUserId = trim((string)($entry['split_user_id'] ?? ''));
			if ($splitTargetUserId === '') {
				$splitTargetUserId = $entryUserId;
			}
			return $splitTargetUserId === $sourceUserId ? $amountCents : null;
		}

		$shares = $memberSharesByProject[$projectId] ?? [];
		if (!array_key_exists($sourceUserId, $shares)) {
			return null;
		}

		$sourceShare = max(0, (int)$shares[$sourceUserId]);
		$totalShare = array_sum(array_map(static fn ($share): int => max(0, (int)$share), $shares));
		if ($sourceShare <= 0 || $totalShare <= 0) {
			return null;
		}

		return $this->roundPersonalImportShareCents($amountCents, $sourceShare, $totalShare);
	}

	private function entrySharesByEntry(array $rows): array {
		$shares = [];
		foreach ($rows as $row) {
			$entryId = $this->nullableId($row['entry_id'] ?? null);
			$userId = trim((string)($row['user_id'] ?? ''));
			if ($entryId === null || $userId === '') {
				continue;
			}
			$shares[$entryId][$userId] = [
				'share_basis_points' => max(0, (int)($row['share_basis_points'] ?? 0)),
				'amount_cents' => max(0, (int)($row['amount_cents'] ?? 0)),
			];
		}

		return $shares;
	}

	private function roundPersonalImportShareCents(int $amountCents, int $share, int $totalShare): int {
		if ($amountCents <= 0 || $share <= 0 || $totalShare <= 0) {
			return 0;
		}

		return intdiv(($amountCents * $share * 2) + $totalShare, $totalShare * 2);
	}

	private function backupAmountCents(array $row): int {
		if (isset($row['amount_cents']) && is_numeric($row['amount_cents'])) {
			return abs((int)$row['amount_cents']);
		}

		return abs((int)round(((float)($row['amount'] ?? 0)) * 100));
	}

	private function decimalAmountFromCents(int $amountCents): string {
		return number_format($amountCents / 100, 2, '.', '');
	}

	private function sanitizeBudgetCriteriaJson(mixed $criteriaJson, array $projectIds, array $categoryIds): string {
		$criteria = json_decode((string)($criteriaJson ?: '{}'), true);
		if (!is_array($criteria)) {
			return json_encode(['rules' => []]) ?: '{"rules":[]}';
		}

		$rules = [];
		$sourceRules = isset($criteria['rules']) && is_array($criteria['rules']) ? $criteria['rules'] : [$criteria];
		foreach ($sourceRules as $rule) {
			if (!is_array($rule)) {
				continue;
			}
			$rawProjectId = $rule['projectId'] ?? $rule['project_id'] ?? null;
			// Preserve the Without area sentinel through export and restore.
			$projectId = $rawProjectId === 0 || $rawProjectId === '0' ? 0 : $this->nullableId($rawProjectId);
			$categoryId = $this->nullableId($rule['categoryId'] ?? $rule['category_id'] ?? null);
			$tag = trim((string)($rule['tag'] ?? ''));
			$projectId = $projectId === 0 ? 0 : ($projectId !== null && isset($projectIds[$projectId]) ? $projectId : null);
			$categoryId = $categoryId !== null && isset($categoryIds[$categoryId]) ? $categoryId : null;
			if ($projectId === null && $categoryId === null && $tag === '') {
				continue;
			}
			$rules[] = [
				'projectId' => $projectId,
				'categoryId' => $categoryId,
				'tag' => $tag,
			];
		}

		return json_encode(['rules' => array_values($rules)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"rules":[]}';
	}

	private function assertPersonalImportContainsOnlyUser(array $tables, string $userId): void {
		foreach (self::USER_COLUMNS as $table => $columns) {
			foreach ($tables[$table] ?? [] as $row) {
				foreach ($columns as $column) {
					$value = trim((string)($row[$column] ?? ''));
					if ($value !== '' && $value !== $userId) {
						throw new \InvalidArgumentException('Persönlicher Import enthält Daten eines anderen Benutzers.');
					}
				}
			}
		}
	}

	private function assertPersonalImportTargetIsEmpty(string $userId): void {
		$blockingTable = $this->personalImportBlockingTable($userId);
		if ($blockingTable !== null) {
			throw new \RuntimeException('Persönlicher Import ist nur möglich, wenn dieser Benutzer noch keine CoBudget-Daten hat. Bitte zuerst zurücksetzen oder einen neuen Benutzer verwenden.');
		}
	}

	private function personalImportBlockingTable(string $userId): ?string {
		foreach (self::USER_COLUMNS as $table => $columns) {
			// A first app open or reset creates an empty default workspace. Real user data
			// in the remaining tables still blocks a personal import.
			if ($table === 'cobudget_workspaces') {
				continue;
			}
			if ($this->countRowsWhereUserColumns($table, $columns, $userId) > 0) {
				return $table;
			}
		}

		return null;
	}

	private function deletePersonalImportTarget(string $userId): void {
		foreach (array_reverse(self::BACKUP_TABLES) as $table) {
			$columns = self::USER_COLUMNS[$table] ?? [];
			if ($columns === []) {
				continue;
			}
			$this->deleteRowsWhereUserColumns($table, $columns, $userId);
		}
		$this->deleteRowsWhereUserColumns('cobudget_api_tokens', ['user_id'], $userId);
		$this->deleteSettingsForUsers([$userId]);
	}

	private function insertTablesWithGeneratedIds(array $tables): array {
		$idMaps = array_fill_keys(self::BACKUP_TABLES, []);
		$pendingProjectCategoryVisibility = [];
		$pendingEntryReferences = [];
		$pendingAttachmentReferences = [];
		$existingGlobalLookupIds = $this->existingVisibleGlobalLookupIds();

		foreach (self::BACKUP_TABLES as $table) {
			$rows = $tables[$table] ?? [];
			$parentColumn = self::LOOKUP_PARENT_COLUMNS[$table] ?? null;
			if ($parentColumn !== null) {
				// A child can precede its parent in the archive (older child, newer parent).
				usort($rows, static fn (array $a, array $b): int => !empty($a[$parentColumn]) <=> !empty($b[$parentColumn]));
			}
			$missingGlobalRoots = [];
			$areaRootIds = [];
			foreach ($rows as $row) {
				$oldId = $this->nullableId($row['id'] ?? null);
				$oldLookupParentId = $parentColumn === null ? null : $this->nullableId($row[$parentColumn] ?? null);
				$lookupParentId = $oldLookupParentId === null ? null : $idMaps[$table][$oldLookupParentId];
				$sourceGlobal = $parentColumn !== null && $this->backupBool($row['is_global'] ?? false);
				if ($oldId !== null && $sourceGlobal) {
					$globalKey = $this->globalLookupKey((string)($row['name'] ?? ''), (string)($row['type'] ?? ''));
					$existingGlobalId = $existingGlobalLookupIds[$table][$lookupParentId ?? 0][$globalKey] ?? null;
					if ($existingGlobalId !== null) {
						$idMaps[$table][$oldId] = (int)$existingGlobalId;
						continue;
					}

					// Preserve missing target globals as private rows without changing target catalogues.
					$row['is_global'] = false;
				}
				$oldParentId = $table === 'cobudget_entries' ? $this->nullableId($row['recurrence_parent_id'] ?? null) : null;
				$oldHiddenCategoryIds = $table === 'cobudget_projects'
					? (string)($row['hidden_category_ids'] ?? '[]')
					: '[]';
				$oldHiddenPartnerIds = $table === 'cobudget_projects' ? (string)($row['hidden_payment_partner_ids'] ?? '[]') : '[]';
				$oldSeriesId = $table === 'cobudget_entries' ? $this->nullableId($row['recurrence_series_id'] ?? null) : null;
				$oldSourceEntryId = $table === 'cobudget_entries' ? $this->nullableId($row['source_entry_id'] ?? null) : null;
				$oldSourceAttachmentId = $table === 'cobudget_entry_attachments' ? $this->nullableId($row['source_attachment_id'] ?? null) : null;
				$row = $this->remapGeneratedRowReferences($table, $row, $idMaps);
				if ($table === 'cobudget_entries') {
					$row['recurrence_parent_id'] = null;
					$row['recurrence_series_id'] = null;
					$row['source_entry_id'] = null;
				}
				if ($parentColumn !== null) {
					$areaId = $this->nullableId($row['project_id'] ?? null);
					if ($areaId !== null && isset($missingGlobalRoots[$oldLookupParentId])) {
						// A missing global root became personal. Give each retained area
						// its own root rather than linking an area child to a private row.
						$areaRootIds[$oldLookupParentId][$areaId] ??= $this->insertRowGenerated(
							$table,
							array_replace($missingGlobalRoots[$oldLookupParentId], ['project_id' => $areaId])
						);
						$lookupParentId = $areaRootIds[$oldLookupParentId][$areaId];
					}
					$row[$parentColumn] = $lookupParentId;
					if ($sourceGlobal && $oldId !== null && $oldLookupParentId === null) {
						$missingGlobalRoots[$oldId] = $row;
					}
				}
				if ($table === 'cobudget_projects') {
					$row['hidden_category_ids'] = '[]';
					$row['hidden_payment_partner_ids'] = '[]';
				}
				if ($table === 'cobudget_entry_attachments') {
					$row['source_attachment_id'] = null;
				}

				$newId = $this->insertRowGenerated($table, $row);
				if ($oldId !== null && $newId > 0) {
					$idMaps[$table][$oldId] = $newId;
				}
				if ($table === 'cobudget_entries' && $newId > 0 && ($oldParentId !== null || $oldSeriesId !== null || $oldSourceEntryId !== null)) {
					$pendingEntryReferences[] = [
						'new_id' => $newId,
						'old_parent_id' => $oldParentId,
						'old_series_id' => $oldSeriesId,
						'old_source_id' => $oldSourceEntryId,
					];
				}
				if ($table === 'cobudget_projects' && $newId > 0 && ($oldHiddenCategoryIds !== '[]' || $oldHiddenPartnerIds !== '[]')) {
					$pendingProjectCategoryVisibility[] = [
						'new_id' => $newId,
						'old_hidden_category_ids' => $oldHiddenCategoryIds,
						'old_hidden_partner_ids' => $oldHiddenPartnerIds,
					];
				}
				if ($table === 'cobudget_entry_attachments' && $newId > 0 && $oldSourceAttachmentId !== null) {
					$pendingAttachmentReferences[] = [
						'new_id' => $newId,
						'old_source_id' => $oldSourceAttachmentId,
					];
				}
			}
		}

		$categoryMap = $idMaps['cobudget_categories'];
		foreach ($pendingProjectCategoryVisibility as $reference) {
			$hiddenCategoryIds = $this->remapProjectHiddenCategorySetting(
				$reference['old_hidden_category_ids'],
				$categoryMap
			);
			$qb = $this->db->getQueryBuilder();
			$qb->update('cobudget_projects')
				->set('hidden_category_ids', $qb->createNamedParameter($hiddenCategoryIds))
				->set('hidden_payment_partner_ids', $qb->createNamedParameter($this->remapJsonIdSetting($reference['old_hidden_partner_ids'], $idMaps['cobudget_payment_partners'])))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$reference['new_id'], \PDO::PARAM_INT)));
			$qb->executeStatement();
		}

		$entryMap = $idMaps['cobudget_entries'];
		foreach ($pendingEntryReferences as $reference) {
			$parentId = $reference['old_parent_id'] !== null ? ($entryMap[$reference['old_parent_id']] ?? null) : null;
			$seriesId = $reference['old_series_id'] !== null ? ($entryMap[$reference['old_series_id']] ?? null) : null;
			$sourceId = $reference['old_source_id'] !== null ? ($entryMap[$reference['old_source_id']] ?? null) : null;
			if ($parentId === null && $seriesId === null && $sourceId === null) {
				continue;
			}

			$qb = $this->db->getQueryBuilder();
			$qb->update('cobudget_entries')
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$reference['new_id'], \PDO::PARAM_INT)));
			if ($parentId !== null) {
				$qb->set('recurrence_parent_id', $qb->createNamedParameter((int)$parentId, \PDO::PARAM_INT));
			}
			if ($seriesId !== null) {
				$qb->set('recurrence_series_id', $qb->createNamedParameter((int)$seriesId, \PDO::PARAM_INT));
			}
			if ($sourceId !== null) {
				$qb->set('source_entry_id', $qb->createNamedParameter((int)$sourceId, \PDO::PARAM_INT));
			}
			$qb->executeStatement();
		}

		$attachmentMap = $idMaps['cobudget_entry_attachments'];
		foreach ($pendingAttachmentReferences as $reference) {
			$sourceId = $attachmentMap[$reference['old_source_id']] ?? null;
			if ($sourceId === null) {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->update('cobudget_entry_attachments')
				->set('source_attachment_id', $qb->createNamedParameter((int)$sourceId, \PDO::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$reference['new_id'], \PDO::PARAM_INT)));
			$qb->executeStatement();
		}

		return $idMaps;
	}

	private function existingVisibleGlobalLookupIds(): array {
		$lookupIds = [
			'cobudget_categories' => [],
			'cobudget_payment_partners' => [],
		];

		foreach (self::LOOKUP_PARENT_COLUMNS as $table => $parentColumn) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'name', 'type', $parentColumn)
				->from($table)
				->where($qb->expr()->eq('is_global', $qb->createNamedParameter(true, \PDO::PARAM_BOOL)))
				->andWhere($qb->expr()->eq('is_hidden', $qb->createNamedParameter(false, \PDO::PARAM_BOOL)))
				->orderBy('id', 'ASC');

			$result = $qb->executeQuery();
			try {
				while ($row = $result->fetch()) {
					$key = $this->globalLookupKey(
						(string)($row['name'] ?? ''),
						(string)($row['type'] ?? '')
					);
					$parentId = (int)($row[$parentColumn] ?? 0);
					if ($key !== '|' && !isset($lookupIds[$table][$parentId][$key])) {
						$lookupIds[$table][$parentId][$key] = (int)$row['id'];
					}
				}
			} finally {
				$result->closeCursor();
			}
		}

		return $lookupIds;
	}

	private function globalLookupKey(string $name, string $type): string {
		$name = trim((string)preg_replace('/\s+/u', ' ', $name));
		$name = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);

		return strtolower(trim($type)) . '|' . $name;
	}

	private function remapGeneratedRowReferences(string $table, array $row, array $idMaps): array {
		$row = $this->filterBackupRowColumns($table, $row);
		if ($table === 'cobudget_members' && !array_key_exists('show_in_payment_form', $row)) {
			$row['show_in_payment_form'] = true;
		}
		if ($table === 'cobudget_reminders' && !array_key_exists('email_notified', $row)) $row['email_notified'] = (bool)($row['notified'] ?? true);
		if ($table === 'cobudget_entries' && !array_key_exists('planned_notified', $row)) {
			// Old archives have no delivery state: arm future originals, never past payments.
			$row['planned_notified'] = (int)($row['date'] ?? 0) <= time() || !empty($row['source_entry_id']) || !empty($row['settlement_id']) || !empty($row['is_settled']);
		}
		unset($row['id']);

		$mapColumn = function (string $column, string $targetTable) use (&$row, $idMaps): void {
			if (!array_key_exists($column, $row)) {
				return;
			}
			$oldId = $this->nullableId($row[$column]);
			$row[$column] = $oldId !== null ? ($idMaps[$targetTable][$oldId] ?? null) : null;
		};

		match ($table) {
			'cobudget_projects' => $mapColumn('workspace_id', 'cobudget_workspaces'),
			'cobudget_members' => (function () use ($mapColumn): void {
				$mapColumn('project_id', 'cobudget_projects');
				$mapColumn('personal_workspace_id', 'cobudget_workspaces');
			})(),
			'cobudget_categories', 'cobudget_payment_partners' => (function () use ($mapColumn): void {
				$mapColumn('workspace_id', 'cobudget_workspaces');
				$mapColumn('project_id', 'cobudget_projects');
			})(),
			'cobudget_reminders' => $mapColumn('entry_id', 'cobudget_entries'),
			'cobudget_entries' => (function () use ($mapColumn): void {
				$mapColumn('workspace_id', 'cobudget_workspaces');
				$mapColumn('category_id', 'cobudget_categories');
				$mapColumn('payment_partner_id', 'cobudget_payment_partners');
				$mapColumn('project_id', 'cobudget_projects');
				$mapColumn('settlement_id', 'cobudget_settlements');
			})(),
			'cobudget_entry_shares' => (function () use ($mapColumn): void {
				$mapColumn('entry_id', 'cobudget_entries');
				$mapColumn('personal_entry_id', 'cobudget_entries');
			})(),
			'cobudget_entry_history' => (function () use ($mapColumn): void {
				$mapColumn('entry_id', 'cobudget_entries');
				$mapColumn('workspace_id', 'cobudget_workspaces');
				$mapColumn('project_id', 'cobudget_projects');
			})(),
			'cobudget_hashtags' => $mapColumn('workspace_id', 'cobudget_workspaces'),
			'cobudget_entry_hashtags' => (function () use ($mapColumn): void {
				$mapColumn('entry_id', 'cobudget_entries');
				$mapColumn('hashtag_id', 'cobudget_hashtags');
				$mapColumn('workspace_id', 'cobudget_workspaces');
			})(),
			'cobudget_entry_attachments' => (function () use ($mapColumn): void {
				$mapColumn('entry_id', 'cobudget_entries');
				$mapColumn('workspace_id', 'cobudget_workspaces');
			})(),
			'cobudget_settlements' => (function () use ($mapColumn): void {
				$mapColumn('project_id', 'cobudget_projects');
				$mapColumn('workspace_id', 'cobudget_workspaces');
			})(),
			'cobudget_settlement_balances' => (function () use (&$row, $mapColumn): void {
				$mapColumn('settlement_id', 'cobudget_settlements');
				$row['transfer_sent_cents'] ??= 0;
				$row['transfer_received_cents'] ??= 0;
			})(),
			'cobudget_settlement_transfers' => $mapColumn('settlement_id', 'cobudget_settlements'),
			'cobudget_budget_goals' => (function () use (&$row, $mapColumn, $idMaps): void {
				$mapColumn('workspace_id', 'cobudget_workspaces');
				$row['criteria_json'] = $this->remapBudgetCriteriaJson($row['criteria_json'] ?? '{}', $idMaps['cobudget_projects'], $idMaps['cobudget_categories']);
			})(),
			'cobudget_budget_snapshots' => (function () use (&$row, $mapColumn, $idMaps): void {
				$mapColumn('budget_goal_id', 'cobudget_budget_goals');
				$row['budget_goal_id'] ??= 0;
				$mapColumn('workspace_id', 'cobudget_workspaces');
				$row['criteria_json'] = $this->remapBudgetCriteriaJson($row['criteria_json'] ?? '{}', $idMaps['cobudget_projects'], $idMaps['cobudget_categories']);
			})(),
			default => null,
		};

		return $row;
	}

	private function remapBudgetCriteriaJson(mixed $criteriaJson, array $projectIdMap, array $categoryIdMap): string {
		$criteria = json_decode((string)($criteriaJson ?: '{}'), true);
		if (!is_array($criteria)) {
			return '{"rules":[]}';
		}

		$rules = [];
		foreach (($criteria['rules'] ?? []) as $rule) {
			if (!is_array($rule)) {
				continue;
			}
			$rawProjectId = $rule['projectId'] ?? $rule['project_id'] ?? null;
			// Preserve the Without area sentinel through export and restore.
			$projectId = $rawProjectId === 0 || $rawProjectId === '0' ? 0 : $this->nullableId($rawProjectId);
			$categoryId = $this->nullableId($rule['categoryId'] ?? $rule['category_id'] ?? null);
			$tag = trim((string)($rule['tag'] ?? ''));
			$projectId = $projectId === 0 ? 0 : ($projectId !== null ? ($projectIdMap[$projectId] ?? null) : null);
			$categoryId = $categoryId !== null ? ($categoryIdMap[$categoryId] ?? null) : null;
			if ($projectId === null && $categoryId === null && $tag === '') {
				continue;
			}
			$rules[] = [
				'projectId' => $projectId,
				'categoryId' => $categoryId,
				'tag' => $tag,
			];
		}

		return json_encode(['rules' => array_values($rules)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"rules":[]}';
	}

	private function insertRowGenerated(string $table, array $row): int {
		$row = $this->filterBackupRowColumns($table, $row);
		if ($table === 'cobudget_members' && !array_key_exists('show_in_payment_form', $row)) {
			$row['show_in_payment_form'] = true;
		}
		if ($table === 'cobudget_reminders' && !array_key_exists('email_notified', $row)) $row['email_notified'] = (bool)($row['notified'] ?? true);
		if ($table === 'cobudget_entries' && !array_key_exists('planned_notified', $row)) {
			// Old archives have no delivery state: arm future originals, never past payments.
			$row['planned_notified'] = (int)($row['date'] ?? 0) <= time() || !empty($row['source_entry_id']) || !empty($row['settlement_id']) || !empty($row['is_settled']);
		}
		unset($row['id']);
		if ($row === []) {
			return 0;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->insert($table);
		foreach ($row as $column => $value) {
			$qb->setValue($column, $qb->createNamedParameter($value, $this->parameterType($value)));
		}
		$qb->executeStatement();

		return $this->latestInsertedId($table);
	}

	private function latestInsertedId(string $table): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($table)
			->orderBy('id', 'DESC')
			->setMaxResults(1);

		return (int)$qb->executeQuery()->fetchOne();
	}

	private function countRowsWhereUserColumns(string $table, array $columns, string $userId): int {
		$columns = array_values(array_filter($columns, static fn (string $column): bool => $column !== ''));
		if ($columns === []) {
			return 0;
		}

		$qb = $this->db->getQueryBuilder();
		$or = $qb->expr()->orX();
		foreach ($columns as $column) {
			$or->add($qb->expr()->eq($column, $qb->createNamedParameter($userId)));
		}
		$qb->selectAlias($qb->func()->count('*'), 'count')
			->from($table)
			->where($or);

		return (int)$qb->executeQuery()->fetchOne();
	}

	private function deleteRowsWhereUserColumns(string $table, array $columns, string $userId): void {
		$columns = array_values(array_filter($columns, static fn (string $column): bool => $column !== ''));
		if ($columns === []) {
			return;
		}

		$qb = $this->db->getQueryBuilder();
		$or = $qb->expr()->orX();
		foreach ($columns as $column) {
			$or->add($qb->expr()->eq($column, $qb->createNamedParameter($userId)));
		}
		$qb->delete($table)->where($or);
		$qb->executeStatement();
	}

	private function oldIdSet(array $rows): array {
		$ids = [];
		foreach ($rows as $row) {
			$id = $this->nullableId($row['id'] ?? null);
			if ($id !== null) {
				$ids[$id] = true;
			}
		}

		return $ids;
	}

	private function defaultOldWorkspaceId(array $rows): ?int {
		foreach ($rows as $row) {
			if (!(bool)($row['is_default'] ?? false)) {
				continue;
			}
			$id = $this->nullableId($row['id'] ?? null);
			if ($id !== null) {
				return $id;
			}
		}

		foreach ($rows as $row) {
			$id = $this->nullableId($row['id'] ?? null);
			if ($id !== null) {
				return $id;
			}
		}

		return null;
	}

	private function memberPersonalWorkspaceByProject(array $memberRows, string $userId, array $workspaceIds): array {
		$workspaceByProject = [];
		foreach ($memberRows as $row) {
			if (trim((string)($row['user_id'] ?? '')) !== $userId) {
				continue;
			}
			$projectId = $this->nullableId($row['project_id'] ?? null);
			$workspaceId = $this->nullableId($row['personal_workspace_id'] ?? null);
			if ($projectId === null || $workspaceId === null || !isset($workspaceIds[$workspaceId])) {
				continue;
			}
			$workspaceByProject[$projectId] = $workspaceId;
		}

		return $workspaceByProject;
	}

	private function backupContainsUserManagedWorkspaces(array $tables, ?string $userId = null): bool {
		$count = 0;
		foreach ($tables['cobudget_workspaces'] ?? [] as $workspace) {
			if ($userId !== null && (string)($workspace['user_id'] ?? '') !== $userId) {
				continue;
			}
			$count++;
			if (!(bool)($workspace['is_default'] ?? false)) {
				return true;
			}
		}

		return $count > 1;
	}

	private function memberUsersByProject(array $tables): array {
		$membersByProject = [];
		foreach ($tables['cobudget_members'] ?? [] as $member) {
			$projectId = (int)($member['project_id'] ?? 0);
			$memberUserId = trim((string)($member['user_id'] ?? ''));
			if ($projectId <= 0 || $memberUserId === '') {
				continue;
			}
			$membersByProject[$projectId][$memberUserId] = true;
		}

		return $membersByProject;
	}

	private function buildRestoreReport(string $scope, string $fileName, array $tables, array $settings, array $userMap, array $skippedRows): array {
		$tableRows = $this->restoreReportTableRows($tables);
		$settingsRows = $this->restoreReportSettingsRows($settings);
		$attachmentCount = count($tables['cobudget_entry_attachments'] ?? []);

		return [
			'scope' => $scope,
			'file_name' => $fileName,
			'imported_total' => array_sum(array_map(static fn (array $row): int => (int)$row['count'], $tableRows)),
			'imported_tables' => $tableRows,
			'settings_total' => array_sum(array_map(static fn (array $row): int => (int)$row['count'], $settingsRows)),
			'settings' => $settingsRows,
			'user_mappings' => $this->restoreReportUserMappings($userMap),
			'skipped' => array_values($skippedRows),
			'attachment_paths' => [
				'count' => $attachmentCount,
				'files_copied' => false,
				'message' => $attachmentCount > 0
					? $this->l10n->t('Receipt files were not copied; the stored file paths were imported.')
					: '',
			],
			'workspaces' => [
				'count' => count($tables['cobudget_workspaces'] ?? []),
			],
		];
	}

	private function restoreReportTableRows(array $tables): array {
		$rows = [];
		foreach (self::BACKUP_TABLES as $table) {
			$count = count($tables[$table] ?? []);
			if ($count === 0) {
				continue;
			}
			$rows[] = [
				'table' => $table,
				'label' => $this->backupTableLabel($table),
				'count' => $count,
			];
		}

		return $rows;
	}

	private function restoreReportSettingsRows(array $settings): array {
		$rows = [];
		foreach ($settings as $userId => $userSettings) {
			if (!is_array($userSettings)) {
				continue;
			}
			$userId = (string)$userId;
			$rows[] = [
				'user_id' => $userId,
				'display_name' => $this->displayNameForUser($userId),
				'count' => count($userSettings),
				'keys' => array_values(array_keys($userSettings)),
			];
		}

		usort($rows, static fn (array $a, array $b): int => strcmp((string)$a['user_id'], (string)$b['user_id']));

		return $rows;
	}

	private function restoreReportUserMappings(array $userMap): array {
		$rows = [];
		foreach ($userMap as $sourceUserId => $targetUserId) {
			$sourceUserId = (string)$sourceUserId;
			$targetUserId = (string)$targetUserId;
			$rows[] = [
				'source_user_id' => $sourceUserId,
				'source_display_name' => $this->displayNameForUser($sourceUserId),
				'target_user_id' => $targetUserId,
				'target_display_name' => $this->displayNameForUser($targetUserId),
				'changed' => $sourceUserId !== $targetUserId,
			];
		}

		usort($rows, static fn (array $a, array $b): int => strcmp((string)$a['source_user_id'], (string)$b['source_user_id']));

		return $rows;
	}

	private function backupTableLabel(string $table): string {
		return match ($table) {
			'cobudget_workspaces' => $this->l10n->t('Workspaces'),
			'cobudget_projects' => $this->l10n->t('Areas'),
			'cobudget_members' => $this->l10n->t('Area members'),
			'cobudget_categories' => $this->l10n->t('Categories'),
			'cobudget_payment_partners' => $this->l10n->t('Payment partners'),
			'cobudget_reminders' => $this->l10n->t('Reminders'),
			'cobudget_entries' => $this->l10n->t('Payments'),
			'cobudget_entry_shares' => $this->l10n->t('Stored payment shares'),
			'cobudget_entry_history' => $this->l10n->t('Payment history'),
			'cobudget_hashtags' => $this->l10n->t('Hashtags'),
			'cobudget_entry_hashtags' => $this->l10n->t('Hashtag assignments'),
			'cobudget_entry_attachments' => $this->l10n->t('Receipt paths'),
			'cobudget_settlements' => $this->l10n->t('Settlements'),
			'cobudget_settlement_balances' => $this->l10n->t('Settlement balances'),
			'cobudget_settlement_transfers' => $this->l10n->t('Repayments'),
			'cobudget_budget_goals' => $this->l10n->t('Budget goals'),
			'cobudget_budget_snapshots' => $this->l10n->t('Budget history'),
			default => $table,
		};
	}

	/** Keep self-contained history after goal deletion without reusing a live goal ID. */
	private function detachDeletedBudgetGoals(array $tables): array {
		$goals = array_column($tables['cobudget_budget_goals'] ?? [], null, 'id');
		foreach ($tables['cobudget_budget_snapshots'] ?? [] as $index => $snapshot) {
			$goalId = (int)($snapshot['budget_goal_id'] ?? 0);
			if (!isset($goals[$goalId])) {
				// The historical schema requires a non-null integer. Zero cannot be
				// generated for a new goal, including after sequence reset on restore.
				$tables['cobudget_budget_snapshots'][$index]['budget_goal_id'] = 0;
			}
		}
		return $tables;
	}

	private function assertBackupInternalReferences(array $tables): void {
        $entries = array_column($tables['cobudget_entries'] ?? [], null, 'id');
        $members = [];
        foreach ($tables['cobudget_members'] ?? [] as $m) $members[$m['project_id']][$m['user_id']] = true;
        foreach ($tables['cobudget_reminders'] ?? [] as $r) {
            $labels = json_decode((string)($r['labels'] ?? '[]'), true);
            if (!is_array($labels) || array_filter($labels, fn($v) => !is_string($v) || !in_array($v, ReminderService::LABELS, true)) || (int)($r['remind_at'] ?? 0) <= 0 || mb_strlen((string)($r['title'] ?? '')) > 255 || mb_strlen((string)($r['description'] ?? '')) > 10000) throw new \InvalidArgumentException('Invalid reminder data');
            if (empty($r['entry_id'])) continue;
            $e = $entries[$r['entry_id']] ?? null;
            $allowed = $e && empty($e['source_entry_id']) && (($e['entry_kind'] === 'personal' && $e['user_id'] === $r['user_id']) || ($e['entry_kind'] === 'shared' && isset($members[$e['project_id']][$r['user_id']])));
            if (!$allowed) throw new \InvalidArgumentException('Invalid reminder payment scope');
        }
		$idMaps = [];
		foreach (self::BACKUP_TABLES as $table) {
			$idMaps[$table] = array_fill_keys($this->ids($tables[$table] ?? []), true);
		}

		foreach (self::BACKUP_INTERNAL_REFERENCES as $reference) {
			$sourceTable = (string)$reference['sourceTable'];
			$column = (string)$reference['column'];
			$targetTable = (string)$reference['targetTable'];
			$targetIds = $idMaps[$targetTable] ?? [];

			foreach ($tables[$sourceTable] ?? [] as $row) {
				$value = $row[$column] ?? null;
				if ($this->nullableId($value) === null) {
					continue;
				}

				$targetId = (int)$value;
				if (!isset($targetIds[$targetId])) {
					$sourceId = (int)($row['id'] ?? 0);
					throw new \InvalidArgumentException(
						'Backup enthält verwaiste Referenzen: '
						. $sourceTable . '.' . $column . ' -> ' . $targetTable
						. ' (Zeile ' . $sourceId . ', Ziel-ID ' . $targetId . ').'
					);
				}
			}
		}
	}

	private function assertLookupHierarchyConsistency(array $tables): void {
		foreach (self::LOOKUP_PARENT_COLUMNS as $table => $parentColumn) {
			if ($this->dataIntegrityService->invalidLookupParentIds($tables[$table] ?? [], $parentColumn) !== []) {
				throw new \InvalidArgumentException("Backup enthält eine ungültige Hierarchie in $table.");
			}
		}
	}

	private function backupBool(mixed $value): bool {
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value)) {
			return $value !== 0;
		}

		return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
	}

	private function assertProjectCategoryVisibilityConsistency(array $tables): void {
		foreach (['categories' => 'hidden_category_ids', 'payment_partners' => 'hidden_payment_partner_ids'] as $kind => $field) {
			$records = [];
			foreach ($tables['cobudget_' . $kind] ?? [] as $record) { $records[(int)$record['id']] = $record; }
			foreach ($tables['cobudget_projects'] ?? [] as $project) {
				$ids = json_decode((string)($project[$field] ?? '[]'), true);
				if (!is_array($ids)) { throw new \InvalidArgumentException('Invalid area visibility in backup.'); }
				foreach ($ids as $id) {
					$record = $records[(int)$id] ?? null;
					if ($record === null || (!$this->backupBool($record['is_global'] ?? false)
						&& ((int)($record['project_id'] ?? 0) !== (int)$project['id']
						|| (int)($record['workspace_id'] ?? 0) !== (int)$project['workspace_id']))) {
						throw new \InvalidArgumentException('Invalid area visibility reference in backup.');
					}
				}
			}
		}
	}

	private function assertProjectMemberConsistency(array $tables): void {
		$projectWorkspaces = [];
		$projectOwners = [];
		foreach ($tables['cobudget_projects'] ?? [] as $project) {
			$projectId = (int)($project['id'] ?? 0);
			if ($projectId <= 0) {
				continue;
			}
			$projectWorkspaces[$projectId] = (int)($project['workspace_id'] ?? 0);
			$projectOwners[$projectId] = trim((string)($project['owner_id'] ?? ''));
		}

		$membersByProject = $this->memberUsersByProject($tables);
		foreach ($projectOwners as $projectId => $ownerId) {
			if ($ownerId !== '' && !isset($membersByProject[$projectId][$ownerId])) {
				throw new \InvalidArgumentException('Backup enthält einen Bereich, dessen Ersteller nicht als Mitglied hinterlegt ist.');
			}
		}

		foreach (['cobudget_categories', 'cobudget_payment_partners'] as $table) {
			foreach ($tables[$table] ?? [] as $row) {
				$this->assertProjectWorkspaceMatches($row, $projectWorkspaces, $table);
			}
		}

		foreach ($tables['cobudget_entries'] ?? [] as $entry) {
			$projectId = $this->nullableId($entry['project_id'] ?? null);
			if ($projectId === null) {
				continue;
			}
			$entryKind = (string)($entry['entry_kind'] ?? 'personal');
			if ($entryKind === 'shared') {
				$this->assertProjectWorkspaceMatches($entry, $projectWorkspaces, 'cobudget_entries');
			}
			$userId = trim((string)($entry['user_id'] ?? ''));
			$allowsFormerPayer = $entryKind === 'shared' && (bool)($entry['is_settled'] ?? false);
			if (!$allowsFormerPayer && ($userId === '' || !isset($membersByProject[$projectId][$userId]))) {
				throw new \InvalidArgumentException('Backup enthält eine Bereichszahlung für einen Benutzer, der kein Mitglied des Bereichs ist.');
			}
		}

		$workspaceIds = array_fill_keys($this->ids($tables['cobudget_workspaces'] ?? []), true);
		$entryIds = array_fill_keys($this->ids($tables['cobudget_entries'] ?? []), true);
			foreach ($tables['cobudget_entry_history'] ?? [] as $history) {
				$entryId = (int)($history['entry_id'] ?? 0);
				$workspaceId = (int)($history['workspace_id'] ?? 0);
				if ($entryId <= 0 || !isset($entryIds[$entryId]) || $workspaceId <= 0 || !isset($workspaceIds[$workspaceId])) {
					throw new \InvalidArgumentException('Backup enthält Zahlungshistorie ohne passende Zahlung oder Workspace.');
				}
				$projectId = $this->nullableId($history['project_id'] ?? null);
				if ($projectId !== null && !isset($projectWorkspaces[$projectId])) {
					throw new \InvalidArgumentException('Backup enthält Zahlungshistorie für einen unbekannten Bereich.');
				}
			}

		foreach ($tables['cobudget_settlements'] ?? [] as $settlement) {
			$projectId = $this->nullableId($settlement['project_id'] ?? null);
			if ($projectId === null) {
				continue;
			}
			$this->assertProjectWorkspaceMatches($settlement, $projectWorkspaces, 'cobudget_settlements');
		}

		ProjectionGraphValidator::assertValid($tables);
	}

	private function assertProjectWorkspaceMatches(array $row, array $projectWorkspaces, string $table): void {
		$projectId = $this->nullableId($row['project_id'] ?? null);
		if ($projectId === null) {
			return;
		}

		$rowWorkspaceId = $this->nullableId($row['workspace_id'] ?? null);
		$projectWorkspaceId = $projectWorkspaces[$projectId] ?? null;
		if ($rowWorkspaceId !== null && $projectWorkspaceId !== null && $rowWorkspaceId !== $projectWorkspaceId) {
			throw new \InvalidArgumentException('Backup enthält Bereichsdaten mit falschem Workspace in ' . $table . '.');
		}
	}

	private function assertReferencedUsersExist(array $tables, array $settingsUserIds): void {
		$referencedFormerIds = [];
		foreach ($tables as $table => $rows) {
			foreach ($rows as $row) {
				foreach (self::USER_COLUMNS[$table] ?? [] as $column) {
					$userId = trim((string)($row[$column] ?? ''));
					if (ParticipantService::isReservedFormerId($userId)) {
						$referencedFormerIds[] = $userId;
					}
				}
			}
		}
		$knownFormerIds = array_fill_keys(array_values(array_filter(array_map(
			static fn (array $row): string => trim((string)($row['tombstone_id'] ?? '')),
			$tables['cobudget_deleted_users'] ?? []
		))), true);
		foreach (array_values(array_unique($referencedFormerIds)) as $formerId) {
			if (!isset($knownFormerIds[$formerId])) {
				throw new \InvalidArgumentException('Backup references an unknown former member.');
			}
		}

		$userIds = array_values(array_unique(array_merge($this->collectUserIdsFromTables($tables), $settingsUserIds)));
		sort($userIds, SORT_STRING);
		foreach ($userIds as $userId) {
			if ($userId === '' || ParticipantService::isReservedFormerId($userId)) {
				continue;
			}
			if (!$this->userManager->userExists($userId)) {
				throw new \InvalidArgumentException('Benutzer "' . $userId . '" existiert nicht. Bitte vor dem Restore anlegen oder per OCC --map-user zuordnen.');
			}
		}
	}

	private function deleteRowsByBackupData(array $tables): void {
		foreach (array_reverse(self::BACKUP_TABLES) as $table) {
			$this->deleteRowsByIds($table, $this->ids($tables[$table] ?? []));
		}
	}

	private function deleteRowsByIds(string $table, array $ids): void {
		$ids = array_values(array_unique(array_map('intval', $ids)));
		foreach (array_chunk($ids, 500) as $chunk) {
			if ($chunk === []) {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$qb->executeStatement();
		}
	}

	private function deleteAllBackupTables(): void {
		foreach (array_reverse(self::BACKUP_TABLES) as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table);
			$qb->executeStatement();
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('cobudget_api_tokens');
		$qb->executeStatement();
	}

	private function deleteSettingsForUsers(array $userIds): void {
		$userIds = array_values(array_filter(array_unique(array_map('strval', $userIds)), static fn (string $userId): bool => $userId !== ''));
		foreach ($userIds as $userId) {
			foreach (array_merge(self::SETTINGS_KEYS, ['notify_reminders_calendar', 'reminder_calendar_id', 'reminder_calendar_sync_error', 'enable_api_access']) as $key) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete('preferences')
					->where($qb->expr()->eq('appid', $qb->createNamedParameter('cobudget')))
					->andWhere($qb->expr()->eq('userid', $qb->createNamedParameter($userId)))
					->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter($key)));
				$qb->executeStatement();
			}
		}
		$this->clearRestoredSettingsCache();
	}

	private function deleteAllCoBudgetSettings(): void {
		foreach (array_merge(self::SETTINGS_KEYS, ['notify_reminders_calendar', 'reminder_calendar_id', 'reminder_calendar_sync_error', 'enable_api_access']) as $key) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('preferences')
				->where($qb->expr()->eq('appid', $qb->createNamedParameter('cobudget')))
				->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter($key)));
			$qb->executeStatement();
		}
		$this->clearRestoredSettingsCache();
	}

	private function clearRestoredSettingsCache(): void {
		// Direct transactional preference replacement bypasses Nextcloud's cache.
		// Also clear after rollback: cached imported values must not outlive it.
		\OCP\Server::get(\OCP\Config\IUserConfig::class)->clearCacheAll();
	}

	private function insertTables(array $tables): void {
		foreach (self::BACKUP_TABLES as $table) {
			foreach ($tables[$table] ?? [] as $row) {
				$this->insertRow($table, $row);
			}
		}
	}

	private function insertRow(string $table, array $row): void {
		$row = $this->filterBackupRowColumns($table, $row);
		if ($table === 'cobudget_import_rules') {
			// Reconcile every pending report against the newly confirmed inbox on this instance.
			$row['scan_from'] = null;
			$row['report_after'] = 0;
			$row['report_etag'] = null;
			$row['scan_batch'] = null;
			// File IDs from the source instance cannot identify a restored result's document.
			$row['last_message'] = AutoImportResult::unpack($row['last_message'] ?? null)['message'];
			// The user must confirm the folder on this instance before importing again.
			$row['active_folder_id'] = $this->backupBool($row['enabled'] ?? false) ? ((int)$row['folder_id'] ?: null) : null;
			$row['enabled'] = false;
		}
		if ($table === 'cobudget_import_files' && isset($row['wait_message'])) {
			$row['wait_message'] = AutoImportResult::unpack($row['wait_message'])['message'];
		}
		if ($table === 'cobudget_members' && !array_key_exists('show_in_payment_form', $row)) {
			$row['show_in_payment_form'] = true;
		}
		if ($table === 'cobudget_reminders' && !array_key_exists('email_notified', $row)) $row['email_notified'] = (bool)($row['notified'] ?? true);
		if ($table === 'cobudget_entries' && !array_key_exists('planned_notified', $row)) {
			// Old archives have no delivery state: arm future originals, never past payments.
			$row['planned_notified'] = (int)($row['date'] ?? 0) <= time() || !empty($row['source_entry_id']) || !empty($row['settlement_id']) || !empty($row['is_settled']);
		}
		if ($row === []) {
			return;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->insert($table);
		foreach ($row as $column => $value) {
			if (!is_string($column) || $column === '') {
				throw new \InvalidArgumentException('Backup enthält eine ungültige Spalte');
			}
			$qb->setValue($column, $qb->createNamedParameter($value, $this->parameterType($value)));
		}
		$qb->executeStatement();
	}

	private function parameterType(mixed $value): int {
		if ($value === null) {
			return \PDO::PARAM_NULL;
		}
		if (is_bool($value)) {
			return \PDO::PARAM_BOOL;
		}
		if (is_int($value)) {
			return \PDO::PARAM_INT;
		}

		return \PDO::PARAM_STR;
	}

	private function restoreUserSettings(string $userId, array $settings): void {
		foreach ($settings as $key => $value) {
			$this->config->setUserValue($userId, 'cobudget', $key, (string)$value);
		}
	}

	private function restoreAllSettings(array $settings): void {
		foreach ($settings as $userId => $userSettings) {
			$this->restoreUserSettings((string)$userId, $userSettings);
		}
	}

	private function synchronizeAutoincrementSequences(array $tables): void {
		$dbType = strtolower($this->systemValueString('dbtype', ''));
		if ($dbType !== 'pgsql' || !method_exists($this->db, 'executeStatement')) {
			return;
		}

		$prefix = $this->systemValueString('dbtableprefix', 'oc_');
		if (preg_match('/^[A-Za-z0-9_]*$/', $prefix) !== 1) {
			return;
		}

		foreach (self::BACKUP_TABLES as $table) {
			$ids = $this->ids($tables[$table] ?? []);
			if ($ids === []) {
				continue;
			}
			$fullTableName = $prefix . $table;
			// PostgreSQL sequence changes survive transaction rollback/SIGKILL.
			// Never rewind: a failed restore must not reuse IDs of restored live rows.
			// Advancing once may leave a harmless gap. Errors must abort the restore.
			$this->db->executeStatement(
				"SELECT setval(pg_get_serial_sequence('" . $fullTableName . "', 'id'), GREATEST((SELECT COALESCE(MAX(id), 0) FROM " . $fullTableName . "), nextval(pg_get_serial_sequence('" . $fullTableName . "', 'id')), 1))"
			);
		}
	}

	private function systemValueString(string $key, string $default): string {
		if (method_exists($this->config, 'getSystemValueString')) {
			return (string)$this->config->getSystemValueString($key, $default);
		}

		return (string)$this->config->getSystemValue($key, $default);
	}

	private function collectBackupData(string $userId): array {
		$ownedWorkspaces = $this->fetchRowsByUser('cobudget_workspaces', $userId);
		$projectIds = $this->fetchProjectIdsForUser($userId);
		$projects = $this->fetchRowsByIds('cobudget_projects', 'id', $projectIds);
		$workspaceIds = array_values(array_unique(array_merge(
			$this->ids($ownedWorkspaces),
			$this->idsFromColumn($projects, 'workspace_id')
		)));
		$workspaces = $this->fetchRowsByIds('cobudget_workspaces', 'id', $workspaceIds);
		$entries = $this->fetchEntries($userId, $workspaceIds, $projectIds);
		$entryIds = $this->ids($entries);
		$entryHashtags = $this->fetchRowsByIds('cobudget_entry_hashtags', 'entry_id', $entryIds);
		$hashtagIds = $this->idsFromColumn($entryHashtags, 'hashtag_id');

		$tables = [
			'cobudget_deleted_users' => [],
			'cobudget_workspaces' => $workspaces,
			'cobudget_projects' => $projects,
			'cobudget_members' => $this->fetchRowsByIds('cobudget_members', 'project_id', $projectIds),
			'cobudget_categories' => $this->fetchCategories($userId, $workspaceIds, $projectIds),
			'cobudget_payment_partners' => $this->fetchPaymentPartners($userId, $workspaceIds, $projectIds),
			'cobudget_reminders' => $this->fetchRowsByUser('cobudget_reminders', $userId),
			'cobudget_entries' => $entries,
			'cobudget_entry_shares' => $this->fetchRowsByIds('cobudget_entry_shares', 'entry_id', $entryIds),
			'cobudget_entry_history' => $this->fetchRowsByIds('cobudget_entry_history', 'entry_id', $entryIds),
			'cobudget_hashtags' => $this->fetchRowsByIds('cobudget_hashtags', 'id', $hashtagIds),
			'cobudget_entry_hashtags' => $entryHashtags,
			'cobudget_entry_attachments' => $this->fetchRowsByIds('cobudget_entry_attachments', 'entry_id', $entryIds),
			'cobudget_settlements' => [],
			'cobudget_settlement_balances' => [],
			'cobudget_settlement_transfers' => [],
			'cobudget_budget_goals' => $this->fetchBudgetGoals($userId, $workspaceIds),
			'cobudget_budget_snapshots' => $this->fetchBudgetSnapshots($userId, $workspaceIds),
		];
		$settingIdAliases = [];
		$tables = $this->preparePersonalExportTables($tables, $userId, $settingIdAliases);
		$settings = $this->preparePersonalExportSettings(
			$this->fetchSettings($userId),
			$tables,
			$settingIdAliases
		);

		return [
			'settings' => $settings,
			'tables' => $tables,
		];
	}

	private function collectFullBackupData(): array {
		$tables = [];
		foreach (self::BACKUP_TABLES as $table) {
			$tables[$table] = $this->fetchAllRows($table);
		}

        $entries = array_column($tables['cobudget_entries'], null, 'id');
        $members = [];
        foreach ($tables['cobudget_members'] as $m) $members[$m['project_id']][$m['user_id']] = true;
        $tables['cobudget_reminders'] = array_values(array_filter($tables['cobudget_reminders'], static function(array $r) use ($entries, $members): bool {
            if (empty($r['entry_id'])) return true;
            $e = $entries[$r['entry_id']] ?? null;
            return $e && !empty($e['reminder_date']) && empty($e['source_entry_id']) && (($e['entry_kind'] === 'personal' && $e['user_id'] === $r['user_id']) || ($e['entry_kind'] === 'shared' && isset($members[$e['project_id']][$r['user_id']])));
        }));
		$tables = $this->detachDeletedBudgetGoals($tables);
		$storedSettings = $this->fetchStoredSettings();
		$userIds = $this->collectUserIdsFromTables($tables);
		$userIds = array_values(array_unique(array_merge($userIds, array_keys($storedSettings))));
		sort($userIds, SORT_STRING);
		$settings = $this->fetchAllSettings($userIds);

		return [
			'users' => $userIds,
			'settings' => $settings,
			'tables' => $tables,
		];
	}

	private function fetchSettings(string $userId): array {
		$settings = [];
		foreach (self::SETTINGS_KEYS as $key) {
			if ($key === 'backup_storage_folder') {
				$settings[$key] = $this->getBackupFolder($userId);
				continue;
			}
			$settings[$key] = $this->config->getUserValue($userId, 'cobudget', $key, $this->settingsDefaultForUser($userId, $key));
		}

		return $settings;
	}

	private function settingsDefaultForUser(string $userId, string $key): string {
		if ($key === 'enable_workspaces' && $this->userHasManagedWorkspaces($userId)) {
			return 'yes';
		}

		return self::SETTINGS_DEFAULTS[$key] ?? '';
	}

	private function userHasManagedWorkspaces(string $userId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('cobudget_workspaces')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('is_default', $qb->createNamedParameter(false, \PDO::PARAM_BOOL)))
			->setMaxResults(1);

		$result = $qb->executeQuery();
		try {
			return $result->fetch() !== false;
		} finally {
			$result->closeCursor();
		}
	}

	private function fetchAllSettings(array $userIds = []): array {
		$storedSettings = $this->fetchStoredSettings();
		$userIds = array_values(array_unique(array_merge($userIds, array_keys($storedSettings))));
		sort($userIds, SORT_STRING);

		$settings = [];
		foreach ($userIds as $userId) {
			$settings[$userId] = $this->fetchSettings((string)$userId);
		}

		return $settings;
	}

	private function fetchStoredSettings(): array {
		$validKeys = array_flip(self::SETTINGS_KEYS);
		$qb = $this->db->getQueryBuilder();
		$qb->select('userid', 'configkey', 'configvalue')
			->from('preferences')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter('cobudget')))
			->orderBy('userid', 'ASC')
			->addOrderBy('configkey', 'ASC');

		$result = $qb->executeQuery();
		try {
			$settings = [];
			while ($row = $result->fetch()) {
				$key = (string)($row['configkey'] ?? '');
				if (!isset($validKeys[$key])) {
					continue;
				}
				$userId = (string)($row['userid'] ?? '');
				if ($userId === '') {
					continue;
				}
				$settings[$userId][$key] = $row['configvalue'];
			}

			return $settings;
		} finally {
			$result->closeCursor();
		}
	}

	private function fetchProjectIdsForUser(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('cobudget_projects')
			->where($qb->expr()->eq('owner_id', $qb->createNamedParameter($userId)))
			->orderBy('id', 'ASC');

		$projectIds = array_map('intval', $qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));

		$memberQb = $this->db->getQueryBuilder();
		$memberQb->select('project_id')
			->from('cobudget_members')
			->where($memberQb->expr()->eq('user_id', $memberQb->createNamedParameter($userId)))
			->orderBy('project_id', 'ASC');
		$memberProjectIds = array_map('intval', $memberQb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));

		return array_values(array_unique(array_merge($projectIds, $memberProjectIds)));
	}

	private function fetchEntries(string $userId, array $workspaceIds, array $projectIds): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('cobudget_entries')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('entry_kind', $qb->createNamedParameter('personal')))
			->orderBy('id', 'ASC');

		return $qb->executeQuery()->fetchAll();
	}

	private function fetchCategories(string $userId, array $workspaceIds, array $projectIds): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('cobudget_categories');
		$or = $qb->expr()->orX(
			$qb->expr()->andX(
				$qb->expr()->eq('user_id', $qb->createNamedParameter($userId)),
				$qb->expr()->isNull('project_id')
			),
			$qb->expr()->eq('is_global', $qb->createNamedParameter(1, \PDO::PARAM_INT))
		);
		if ($projectIds !== []) {
			$or->add($qb->expr()->in('project_id', $qb->createNamedParameter($projectIds, IQueryBuilder::PARAM_INT_ARRAY)));
		}
		$qb->where($or)->orderBy('id', 'ASC');

		return $qb->executeQuery()->fetchAll();
	}

	private function fetchPaymentPartners(string $userId, array $workspaceIds, array $projectIds): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('cobudget_payment_partners');
		$or = $qb->expr()->orX(
			$qb->expr()->andX(
				$qb->expr()->eq('user_id', $qb->createNamedParameter($userId)),
				$qb->expr()->isNull('project_id')
			),
			$qb->expr()->eq('is_global', $qb->createNamedParameter(1, \PDO::PARAM_INT))
		);
		if ($projectIds !== []) {
			$or->add($qb->expr()->in('project_id', $qb->createNamedParameter($projectIds, IQueryBuilder::PARAM_INT_ARRAY)));
		}
		$qb->where($or)->orderBy('id', 'ASC');

		return $qb->executeQuery()->fetchAll();
	}

	private function fetchBudgetGoals(string $userId, array $workspaceIds): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('cobudget_budget_goals');
		$qb->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('id', 'ASC');

		return $qb->executeQuery()->fetchAll();
	}

	private function fetchBudgetSnapshots(string $userId, array $workspaceIds): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('cobudget_budget_snapshots');
		$qb->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('id', 'ASC');

		return $qb->executeQuery()->fetchAll();
	}

	private function fetchRowsByUser(string $table, string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($table)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('id', 'ASC');

		return $qb->executeQuery()->fetchAll();
	}

	private function fetchRowsByIds(string $table, string $column, array $ids): array {
		if ($ids === []) {
			return [];
		}
		$ids = array_values(array_unique(array_map('intval', $ids)));
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($table)
			->where($qb->expr()->in($column, $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('id', 'ASC');

		return $qb->executeQuery()->fetchAll();
	}

	private function fetchAllRows(string $table): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($table)
			->orderBy('id', 'ASC');

		return $qb->executeQuery()->fetchAll();
	}

	private function collectUserIdsFromTables(array $tables): array {
		$userIds = [];

		foreach ($tables as $table => $rows) {
			foreach ($rows as $row) {
				foreach (self::USER_COLUMNS[$table] ?? [] as $column) {
					$userId = trim((string)($row[$column] ?? ''));
					if ($userId !== '' && !ParticipantService::isReservedFormerId($userId)) {
						$userIds[] = $userId;
					}
				}
			}
		}

		return array_values(array_unique($userIds));
	}

	private function ids(array $rows): array {
		return array_values(array_unique(array_map(static fn (array $row): int => (int)$row['id'], $rows)));
	}

	private function idsFromColumn(array $rows, string $column): array {
		return array_values(array_unique(array_map(static fn (array $row): int => (int)($row[$column] ?? 0), $rows)));
	}

	private function idsFromRowsMatching(array $rows, callable $matches): array {
		$ids = [];
		foreach ($rows as $row) {
			if (!$matches($row)) {
				continue;
			}
			$id = (int)($row['id'] ?? 0);
			if ($id > 0) {
				$ids[] = $id;
			}
		}

		return array_values(array_unique($ids));
	}

	private function nullableId($value): ?int {
		if ($value === null || $value === '' || (int)$value <= 0) {
			return null;
		}

		return (int)$value;
	}

	private function addJson(\ZipArchive $zip, string $path, array $data): void {
		$json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if ($json === false) {
			throw new \RuntimeException('Backup-Daten konnten nicht serialisiert werden');
		}
		if (!$zip->addFromString($path, $json . "\n")) {
			throw new \RuntimeException('Backup-Datei konnte nicht zum ZIP hinzugefügt werden');
		}
	}

	private function getBackupFileFromFolder(string $userId, string $fileName, ?string $folderOverride, string $pattern = self::BACKUP_FILE_PATTERN): File {
		$this->assertBackupFileName($fileName, $pattern);
		$userFolder = $this->rootFolder->getUserFolder($userId);
		foreach ($this->backupLookupFolders($userId, $folderOverride) as $folderPath) {
			$path = trim($folderPath . '/' . $fileName, '/');
			if (!$userFolder->nodeExists($path)) {
				continue;
			}

			$node = $userFolder->get($path);
			if ($node instanceof File) {
				return $node;
			}
		}

		throw new \RuntimeException('Backup wurde nicht gefunden');
	}

	private function backupLookupFolders(string $userId, ?string $folderOverride = null): array {
		if ($folderOverride !== null) {
			return [$this->normalizeFolder($folderOverride)];
		}

		return array_values(array_unique(array_map(
			fn (string $folder): string => $this->normalizeFolder($folder),
			[
				$this->getBackupFolder($userId),
				self::DEFAULT_PERSONAL_EXPORT_FOLDER,
			]
		)));
	}

	private function ensureFolderPath(Folder $root, string $relativePath): Folder {
		$current = $root;
		foreach (array_filter(explode('/', trim($relativePath, '/'))) as $segment) {
			if ($current->nodeExists($segment)) {
				$node = $current->get($segment);
				if (!$node instanceof Folder) {
					throw new \RuntimeException('Backup-Ordner kann nicht erstellt werden');
				}
				$current = $node;
				continue;
			}
			$current = $current->newFolder($segment);
		}

		return $current;
	}

	private function resolveUniqueNameInFolder(Folder $folder, string $fileName): string {
		if (!$folder->nodeExists($fileName)) {
			return $fileName;
		}

		$baseName = pathinfo($fileName, PATHINFO_FILENAME);
		$extension = '.' . pathinfo($fileName, PATHINFO_EXTENSION);
		for ($i = 1; $i < 100; $i++) {
			$candidate = $baseName . '-' . $i . $extension;
			if (!$folder->nodeExists($candidate)) {
				return $candidate;
			}
		}

		throw new \RuntimeException('Eindeutiger Backup-Dateiname konnte nicht erstellt werden');
	}

	private function storeBackupFile(string $storageUserId, string $folderPath, int $retentionCount, string $fileName, string $tempFile, string $prunePattern): array {
		$userFolder = $this->rootFolder->getUserFolder($storageUserId);
		$targetFolder = $this->ensureFolderPath($userFolder, $folderPath);
		$fileName = $this->resolveUniqueNameInFolder($targetFolder, $fileName);
		$file = $targetFolder->newFile($fileName);
		$stream = fopen($tempFile, 'rb');
		if (!is_resource($stream)) {
			$file->delete();
			throw new \RuntimeException('Backup-Datei konnte nicht gelesen werden');
		}
		try {
			$file->putContent($stream);
			if ($file->getSize() !== filesize($tempFile)) {
				throw new \RuntimeException('Backup-Datei wurde nicht vollständig gespeichert');
			}
		} catch (\Throwable $e) {
			$file->delete();
			throw $e;
		} finally {
			// Nextcloud storage adapters may consume and close the input stream.
			if (is_resource($stream)) {
				fclose($stream);
			}
		}
		$this->pruneBackups($targetFolder, $retentionCount, $prunePattern);

		return $this->formatBackupFile($file, $folderPath);
	}

	private function pruneBackups(Folder $folder, int $retentionCount, string $pattern): void {
		$files = $this->sortedBackupFiles($folder, $pattern);
		foreach (array_slice($files, $retentionCount) as $file) {
			$file->delete();
		}
	}

	/**
	 * @return File[]
	 */
	private function sortedBackupFiles(Folder $folder, string $pattern = self::BACKUP_FILE_PATTERN): array {
		$files = [];
		foreach ($folder->getDirectoryListing() as $node) {
			if ($node instanceof File && preg_match($pattern, $node->getName()) === 1) {
				$files[] = $node;
			}
		}
		usort($files, static function (File $a, File $b): int {
			$timeCompare = $b->getMTime() <=> $a->getMTime();
			return $timeCompare !== 0 ? $timeCompare : strcmp($b->getName(), $a->getName());
		});

		return $files;
	}

	private function formatBackupFile(File $file, string $folderPath): array {
		return [
			'file_name' => $file->getName(),
			'file_path' => trim($folderPath . '/' . $file->getName(), '/'),
			'file_size' => $file->getSize(),
			'created_at' => $file->getMTime(),
		];
	}

	private function assertBackupFileName(string $fileName, string $pattern = self::BACKUP_FILE_PATTERN): void {
		if (preg_match($pattern, $fileName) !== 1) {
			throw new \InvalidArgumentException('Ungültiger Export- oder Backup-Dateiname');
		}
	}
}
