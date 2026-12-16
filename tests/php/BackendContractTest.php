<?php

declare(strict_types=1);

namespace CoBudget\Tests;

use CoBudget\Tests\Support\TestRunner;

return [
	'Payment area multi-selection applies to lists, summaries and exports without replacing access scope' => function(TestRunner $t): void {
		foreach (['index', 'dashboard', 'exportCsv'] as $method) {
			$body = $t->methodBody('lib/Controller/EntryController.php', $method);
			$t->assertContains('$this->paymentProjectIds = $this->parseAnnualIdList($projects, true)', $body, 'Parse area selections in ' . $method);
			$t->assertContains('$this->normalizeEntryScope($entryScope, $projectId)', $body, 'The original explicit scope remains mandatory in ' . $method);
		}
		$filters = $t->methodBody('lib/Controller/EntryController.php', 'applyFilters');
		$t->assertContains('$this->applyAnnualIdChoice($qb, $this->paymentProjectIds, \'e.project_id\', \'e.project_id\', null, $areaParts)', $filters, 'Area choices narrow the already authorized query');
		$t->assertContains("isNotNull('e.project_id')", $filters, 'The assigned-area group matches payments with an area');
	},

	'Payment filter availability uses authorized unpaginated rows and excludes its own toggles' => function(TestRunner $t): void {
		$body = $t->methodBody('lib/Controller/EntryController.php', 'fetchEntryListPayload');
		$start = strpos($body, '$availabilityQuery =');
		$end = strpos($body, '$payload =', $start);
		$query = substr($body, $start, $end - $start);
		$t->assertContains('$this->buildVisibleEntriesQuery($workspaceId, $isFuture)', $query, 'Availability must retain personal/shared visibility');
		$t->assertContains('$dateFrom, $dateTo, $type, $projectId, $isSettled', $query, 'Availability uses the requested period and area context');
		$t->assertContains('$isTaxRelevant, null, null, $hashtagId', $query, 'Reminder and receipt choices must not suppress each other');
		$t->assertNotContains('setMaxResults', $query, 'Availability must not depend on the current page');
		$t->assertNotContains('setFirstResult', $query, 'Availability must not depend on the current offset');
		$t->assertContains('MAX(CASE WHEN e.reminder_date IS NOT NULL', $query, 'Only actual reminders enable the choice');
		$t->assertContains('MAX(CASE WHEN available_attachment.id IS NOT NULL', $query, 'Only actual receipt links enable the choice, without duplicate counting');
	},

	'Routes point to existing controller methods and have unique verb/url pairs' => function(TestRunner $t): void {
		$config = require $t->path('appinfo/routes.php');
		$t->assertTrue(isset($config['routes']) && is_array($config['routes']), 'routes.php should return a routes array');

		$controllerClassName = static fn(string $controller): string => str_replace(' ', '', ucwords(str_replace('_', ' ', $controller)));
		$seen = [];
		foreach ($config['routes'] as $route) {
			$t->assertTrue(isset($route['name'], $route['url'], $route['verb']), 'Every route should declare name, url, and verb');
			$t->assertMatches('/^[a-z0-9_]+#[A-Za-z][A-Za-z0-9_]*$/', $route['name'], 'Route names should use controller#method format');
			$t->assertTrue(in_array($route['verb'], ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true), 'Route verb should be supported: ' . $route['name']);

			$key = $route['verb'] . ' ' . $route['url'];
			$t->assertFalse(isset($seen[$key]), 'Route verb/url should be unique: ' . $key);
			$seen[$key] = true;

			[$controller, $method] = explode('#', $route['name'], 2);
			$controllerFile = 'lib/Controller/' . $controllerClassName($controller) . 'Controller.php';
			$source = $t->read($controllerFile);
			$t->assertMatches('/function\s+' . preg_quote($method, '/') . '\s*\(/', $source, 'Route should target an existing method: ' . $route['name']);
		}
	},

	'Category suggestions use only clear personal habits from the exact payment context' => function(TestRunner $t): void {
		$config = require $t->path('appinfo/routes.php');
		$routeNames = array_column($config['routes'], 'url', 'name');
		$t->assertSame(
			'/api/entries/category-suggestion',
			$routeNames['entry#suggestCategory'] ?? null,
			'Category suggestion route should exist'
		);

		$body = $t->methodBody('lib/Controller/EntryController.php', 'suggestCategory');
		$t->assertContains("eq('e.user_id',", $body, 'Category suggestions should be scoped to the current user');
		$t->assertContains("eq('e.workspace_id',", $body, 'Category suggestions should be scoped to the active workspace');
		$t->assertContains("eq('e.entry_kind',", $body, 'Category suggestions should use personal payment projections only');
		$t->assertContains("createNamedParameter('personal')", $body, 'Category suggestions should explicitly require personal entries');
		$t->assertContains("eq('e.type',", $body, 'Category suggestions should keep income and expenses separate');
		$t->assertContains("eq('e.payment_partner_id',", $body, 'Category suggestions should require the exact payment partner');
		$t->assertContains("isNull('e.project_id')", $body, 'Personal-finance suggestions should not mix in area payments');
		$t->assertContains("eq('e.project_id',", $body, 'Area suggestions should require the exact area');
		$t->assertContains('if ($total < 3)', $body, 'Category suggestions should require at least three matching payments');
		$t->assertContains('$top[\'usage_count\'] / $total < 0.8', $body, 'Category suggestions should require at least 80 percent confidence');
		$t->assertContains('$candidates[1][\'usage_count\']', $body, 'Category suggestions should reject tied winners');
		$t->assertContains('categoryAvailableInActiveWorkspace($categoryId, $projectId)', $body, 'Category suggestions should only return categories valid in the current context');
	},

	'Category numbers are optional, searchable, and preserved across data copies' => function(TestRunner $t): void {
		$migration = $t->read('lib/Migration/Version000002Date20260726000000.php');
		$t->assertContains("hasTable('cobudget_categories')", $migration, 'Category number migration should guard the category table');
		$t->assertContains("hasColumn('code')", $migration, 'Category number migration should be idempotent');
		$t->assertContains("addColumn('code', 'string'", $migration, 'Category numbers should use a free-text database column');
		$t->assertContains("'notnull' => false", $migration, 'Category numbers should remain optional');

		$categorySource = $t->read('lib/Controller/CategoryController.php');
		$t->assertContains("function update(int \$id, string \$name = '', ?string \$code = null, ?int \$parentCategoryId = null)", $categorySource, 'Personal and area category updates should accept an optional number');
		$t->assertContains("function adminUpdate(int \$id, string \$name = '', ?string \$code = null, ?int \$parentCategoryId = null)", $categorySource, 'Global category updates should accept an optional number');
		foreach (['update', 'adminUpdate'] as $method) {
			$body = $t->methodBody('lib/Controller/CategoryController.php', $method);
			$t->assertContains('normalizeOptionalString($code, 128)', $body, $method . ' should treat the category number as bounded free text');
			$t->assertContains("set('code'", $body, $method . ' should persist the category number');
			$t->assertContains('if ($code !== null)', $body, $method . ' should preserve a number when an older client omits the field');
		}

		$entryFilters = $t->methodBody('lib/Controller/EntryController.php', 'applyFilters');
		$t->assertContains("iLike('c.code'", $t->methodBody('lib/Controller/EntryController.php', 'applyEntrySearch'), 'Payment list search should match category numbers');
		$t->assertContains("'code',", $t->read('lib/Service/BackupService.php'), 'Backups should preserve category numbers');
		$t->assertContains("'code' => \$insert->createNamedParameter(", $t->read('lib/Service/EntryProjectionService.php'), 'Personal payment projections should copy area category numbers');
		$t->assertContains("\$values['code'] = \$insert->createNamedParameter(", $t->read('lib/Service/UserResetService.php'), 'Category transfers should preserve category numbers');
	},

	'Payment partners preserve optional internal master data without changing payment search' => function(TestRunner $t): void {
		$migration = $t->read('lib/Migration/Version000005Date20260727000000.php');
		$t->assertContains("hasTable('cobudget_payment_partners')", $migration, 'Payment partner details migration should guard the payment partner table');
		$t->assertContains("'number' => 128", $migration, 'Payment partner numbers should use bounded free text');
		$t->assertContains("'company_name' => 255", $migration, 'Payment partner company names should be optional text');
		$t->assertContains("foreach (['address_note', 'note'] as \$column)", $migration, 'Long payment partner notes should use optional text columns');
		$t->assertContains("if (!\$table->hasColumn(\$column))", $migration, 'Payment partner detail columns should be added idempotently');

		$controller = $t->read('lib/Controller/PaymentPartnerController.php');
		foreach ([
			"'number' => ['column' => 'number'",
			"'companyName' => ['column' => 'company_name'",
			"'addressNote' => ['column' => 'address_note'",
			"'accountNumber' => ['column' => 'account_number'",
			"'note' => ['column' => 'note'",
		] as $fieldMapping) {
			$t->assertContains($fieldMapping, $controller, 'Payment partner API should map detail field ' . $fieldMapping);
		}
		foreach (['update', 'adminUpdate'] as $method) {
			$body = $t->methodBody('lib/Controller/PaymentPartnerController.php', $method);
			$t->assertContains('paymentPartnerDetailsFromRequest($paymentPartner, $details)', $body, $method . ' should normalize optional payment partner details');
			$t->assertContains('validatePaymentPartnerEmail($details, $validateEmail)', $body, $method . ' should reject an explicitly submitted invalid email address');
			$t->assertContains('applyPaymentPartnerDetails($qb, $details)', $body, $method . ' should persist optional payment partner details');
			$t->assertContains('paymentPartnerResponse([', $body, $method . ' should return the saved detail values');
		}
		$emailValidation = $t->methodBody('lib/Controller/PaymentPartnerController.php', 'validatePaymentPartnerEmail');
		$t->assertContains('if (!$validateEmail)', $emailValidation, 'Email validation should leave omitted legacy values untouched');
		$t->assertContains('filter_var($email, FILTER_VALIDATE_EMAIL)', $emailValidation, 'Payment partner emails should use PHP email-format validation');
		$t->assertContains('Http::STATUS_BAD_REQUEST', $emailValidation, 'Invalid payment partner emails should return a client error');
		$t->assertNotContains('paymentPartnerDetailsFromRequest', $t->methodBody('lib/Controller/PaymentPartnerController.php', 'create'), 'Payment partner creation should remain name-only');
		$t->assertNotContains('paymentPartnerDetailsFromRequest', $t->methodBody('lib/Controller/PaymentPartnerController.php', 'adminCreate'), 'Global payment partner creation should remain name-only');

		$backup = $t->read('lib/Service/BackupService.php');
		foreach (['number', 'company_name', 'address_note', 'email', 'iban', 'account_number', 'note'] as $column) {
			$t->assertContains("'" . $column . "',", $backup, 'Backups should preserve payment partner column ' . $column);
		}
		$projection = $t->read('lib/Service/EntryProjectionService.php');
		$t->assertContains('PAYMENT_PARTNER_DETAIL_COLUMNS', $projection, 'Area payment partner conversion should define all copied master-data columns');
		$t->assertContains('$values[$column] = $insert->createNamedParameter(', $projection, 'Area payment partner conversion should copy optional master data');
		$reset = $t->read('lib/Service/UserResetService.php');
		$t->assertContains('PAYMENT_PARTNER_DETAIL_COLUMNS', $reset, 'User reset transfers should define all copied payment partner master-data columns');
		$t->assertContains('$value = $source[$column] ?? null;', $reset, 'User reset transfers should copy optional payment partner master data');

		$entryFilters = $t->methodBody('lib/Controller/EntryController.php', 'applyFilters');
		$t->assertNotContains("iLike('p.number'", $entryFilters, 'Payment partner numbers should not affect payment search yet');
	},

	'Advanced personal master-data editing is a disabled-by-default user preference' => function(TestRunner $t): void {
		$userController = $t->read('lib/Controller/UserController.php');
		$getSettings = $t->methodBody('lib/Controller/UserController.php', 'getSettings');
		$t->assertContains("'enable_advanced_master_data'", $getSettings, 'User settings should expose the advanced master-data preference');
		$t->assertContains("'enable_advanced_master_data', 'no'", $getSettings, 'Advanced personal master-data editing should default to disabled');

		$saveSettings = $t->methodBody('lib/Controller/UserController.php', 'saveSettings');
		$t->assertContains('?bool $enable_advanced_master_data = null', $userController, 'User settings should accept the advanced master-data preference');
		$t->assertContains("'enable_advanced_master_data', \$enable_advanced_master_data ? 'yes' : 'no'", $saveSettings, 'User settings should persist the advanced master-data preference');

		$backupService = $t->read('lib/Service/BackupService.php');
		$t->assertContains("'enable_advanced_master_data',", $backupService, 'Personal exports should preserve the advanced master-data preference');
		$t->assertContains("'enable_advanced_master_data' => 'no'", $backupService, 'Older personal exports should restore the preference as disabled');
		$t->assertContains("'enable_advanced_master_data',", $t->read('lib/Service/UserResetService.php'), 'A personal reset should remove the advanced master-data preference');
	},

	'Categories support exactly one optional subcategory level across scopes, copies, backups, and analytics' => function(TestRunner $t): void {
		$migration = $t->read('lib/Migration/Version000003Date20260726010000.php');
		$t->assertContains("hasTable('cobudget_categories')", $migration, 'Category hierarchy migration should guard the category table');
		$t->assertContains("hasColumn('parent_category_id')", $migration, 'Category hierarchy migration should be idempotent');
		$t->assertContains("addColumn('parent_category_id', 'integer'", $migration, 'Category hierarchy should store an optional parent id');
		$t->assertContains("'notnull' => false", $migration, 'Categories without a parent should remain main categories');
		$t->assertContains("addIndex(['parent_category_id'], 'cb_cat_parent')", $migration, 'Parent category lookups should be indexed');

		$categorySource = $t->read('lib/Controller/CategoryController.php');
		$validateParent = $t->methodBody('lib/Controller/CategoryController.php', 'validateParentCategory');
		$t->assertContains('$parentCategoryId === $categoryId', $validateParent, 'A category should not be its own parent');
		$t->assertContains('$this->categoryHasChildren($categoryId)', $validateParent, 'A main category with children should not become a subcategory');
		$t->assertContains('parentMatchesCategoryScope($parent, $category)', $validateParent, 'Parent categories should be constrained to the same visible scope');
		$t->assertContains("\$parent['parent_category_id']", $validateParent, 'Only main categories should be accepted as parents');
		$t->assertContains("\$parent['type']", $validateParent, 'Parent and child should retain the same income or expense type');
		$t->assertContains('$parentId === $currentParentId', $t->methodBody('lib/Controller/CategoryController.php', 'parentMatchesCategoryScope'), 'A hidden global parent should remain retainable by an existing child');

		foreach (['update', 'adminUpdate'] as $method) {
			$body = $t->methodBody('lib/Controller/CategoryController.php', $method);
			$t->assertContains('validateParentCategory($storedParentCategoryId, $category, $id)', $body, $method . ' should validate hierarchy changes');
			$t->assertContains("set(\n\t\t\t\t\t'parent_category_id'", $body, $method . ' should persist hierarchy changes');
			$t->assertContains('if ($parentCategoryId !== null)', $body, $method . ' should preserve the parent for older clients that omit the field');
		}
		$t->assertContains('attachCategoryHierarchy($categories)', $t->methodBody('lib/Controller/CategoryController.php', 'index'), 'Payment category choices should expose hierarchy metadata');
		$t->assertContains('attachCategoryHierarchy($categories)', $t->methodBody('lib/Controller/CategoryController.php', 'settingsData'), 'Personal and area settings should expose hierarchy metadata');
		$t->assertContains('attachCategoryHierarchy($categories)', $t->methodBody('lib/Controller/CategoryController.php', 'adminIndex'), 'Admin settings should expose hierarchy metadata');
		$t->assertContains('$this->categoryHasChildren($id)', $t->methodBody('lib/Controller/CategoryController.php', 'destroy'), 'A local main category with children should not be deletable');
		$t->assertContains('$this->categoryHasChildren($id)', $t->methodBody('lib/Controller/CategoryController.php', 'adminDestroy'), 'A global main category with children should not be deletable');
		$t->assertContains("'parent_category_id'", $t->methodBody('lib/Controller/WorkspaceAwareTrait.php', 'editableCategoryInActiveWorkspace'), 'Category edits should retain an existing parent when older clients omit it');

		$projection = $t->read('lib/Service/EntryProjectionService.php');
		$t->assertContains('personalCategoryId($sourceParentId', $projection, 'Area category projections should map the main category before a subcategory');
		$t->assertContains("'parent_category_id' => \$insert->createNamedParameter(", $projection, 'Area category projections should preserve the mapped parent');
		$reset = $t->read('lib/Service/UserResetService.php');
		$t->assertContains('personalReferenceIdForTransfer(', $reset, 'Category transfers should map hierarchy references recursively');
		$t->assertContains("\$parentColumn => \$insert->createNamedParameter(\$parentId", $reset, 'Category transfers should preserve the mapped parent');

		$backup = $t->read('lib/Service/BackupService.php');
		$t->assertContains("'parent_category_id',", $backup, 'Backups should include category parents');
		$t->assertContains("'column' => 'parent_category_id'", $backup, 'Backups should validate category self-references');
		$t->assertContains('$row[$parentColumn] = $lookupParentId;', $backup, 'Generated-id restores should connect lookups to their regenerated parent');
		$t->assertContains('assertLookupHierarchyConsistency($tables)', $backup, 'Restores should reject invalid hierarchy depth or scope');

		$integrity = $t->read('lib/Service/DataIntegrityService.php');
		$t->assertContains("'column' => 'parent_category_id'", $integrity, 'Integrity checks should detect orphaned category parents');
		$t->assertContains("replaceReferences('cobudget_categories', 'parent_category_id'", $integrity, 'Duplicate merges should repoint subcategories');
		$t->assertContains("if (\$table === 'cobudget_categories')", $t->methodBody('lib/Service/DataIntegrityService.php', 'nameRows'), 'Payment partner integrity checks should not query the category-only parent column');

		$analytics = $t->read('lib/Controller/AnalyticsController.php');
		$t->assertContains("'c.parent_category_id AS category_parent_id'", $analytics, 'Analytics should load category parent ids');
		$t->assertContains("'parent_category.name AS category_parent_name'", $analytics, 'Analytics should load visible main category names');
		$t->assertContains("'p.parent_payment_partner_id AS payment_partner_parent_id'", $analytics, 'Analytics should load payment partner parent ids');
		$t->assertContains("'parent_partner.name AS payment_partner_parent_name'", $analytics, 'Analytics should load payment partner group names');
	},

	'Legacy analytics keeps main bookings, child bookings and complete group drilldowns distinct' => function(TestRunner $t): void {
		$analytics = localizedTestObject(\OCA\CoBudget\Controller\AnalyticsController::class, []);
		$day = strtotime('2026-11-15');
		$period = ['start' => $day, 'end' => strtotime('+1 day', $day), 'granularity' => 'day'];
		foreach (['category', 'paymentPartner'] as $dimension) {
			$id = $dimension . 'Id';
			$name = $dimension . 'Name';
			$prefix = $dimension === 'category' ? 'category' : 'payment-partner';
			$mainKey = $dimension === 'category' ? 'category:main:streaming' : 'name:streaming';
			$childKey = $prefix . ':child:streaming:netflix';
			$totalKey = $prefix . ':total:streaming';
			$payment = ['type' => 'expense', 'date' => $day, 'personalCents' => 1100];
			$entries = [
				[$id => 2, $name => 'Netflix', $dimension . 'ParentId' => 1, $dimension . 'ParentName' => 'Streaming'] + $payment,
				[$id => 1, $name => 'Streaming', 'personalCents' => 350] + $payment,
				[$id => 3, $name => 'Sky', $dimension . 'ParentId' => 1, $dimension . 'ParentName' => 'Streaming'] + $payment,
				[$id => 4, $name => 'Netflix', $dimension . 'ParentId' => 5, $dimension . 'ParentName' => 'Family'] + $payment,
				[$id => 6, $name => 'Netflix'] + $payment,
				['type' => 'income', 'personalCents' => 4200] + $payment,
			];
			$breakdown = (new \ReflectionMethod($analytics, 'buildBreakdown'))->invoke($analytics, $entries, $id, $name, 'Missing', 'expense', [$entries[1]]);
			$rows = array_column($breakdown, null, 'key');
			$t->assertSame(350, $rows[$mainKey]['amountCents'], 'Main row counts only direct bookings');
			$t->assertSame(true, $rows[$mainKey][$dimension === 'category' ? 'hasSubcategories' : 'hasSubpartners'], 'Parent row exposes children');
			$t->assertSame(1100, $rows[$childKey]['amountCents'], 'Child is separate from a flat or differently grouped namesake');
			$t->assertSame(2550, $rows[$totalKey]['amountCents'], 'Total adds all direct and child bookings exactly once');
			$t->assertSame(3, $rows[$totalKey]['count'], 'Total excludes other groups and income');
			if ($dimension === 'paymentPartner') {
				$t->assertSame(350, $rows[$totalKey]['comparison']['previousCents'], 'Total comparison includes a previous window with only direct bookings');
			}
			$method = $dimension === 'category' ? 'buildCategoryDrilldowns' : 'buildPaymentPartnerDrilldowns';
			$details = (new \ReflectionMethod($analytics, $method))->invoke($analytics, $entries, $period)['expense'];
			foreach ([$mainKey => 350, $childKey => 1100, $totalKey => 2550] as $key => $amount) {
				$t->assertSame($amount, $details[$key]['series'][0]['expenseCents'], 'The drilldown matches its direct, child or total row');
			}
			$t->assertSame('Streaming', $details[$childKey]['parentName'], 'Drilldown identifies its group');
		}
		$partners = [];
		for ($i = 1; $i <= 10; $i++) {
			$partners[] = ['paymentPartnerId' => $i, 'paymentPartnerName' => 'Partner ' . $i, 'personalCents' => $i * 100] + $payment;
		}
		$partners[] = ['paymentPartnerId' => 19, 'paymentPartnerName' => 'partner   10', 'personalCents' => 17] + $payment;
		$flat = (new \ReflectionMethod($analytics, 'buildBreakdown'))->invoke($analytics, $partners, 'paymentPartnerId', 'paymentPartnerName', 'Missing', 'expense');
		$t->assertSame(9, count($flat), 'Flat payment partner breakdown keeps the top eight and Other');
		$t->assertSame(['name:partner 10', 1017], [$flat[0]['key'], $flat[0]['amountCents']], 'Flat partner names still merge case and whitespace variants');
		$t->assertSame(['rest', 300, 2], [$flat[8]['key'], $flat[8]['amountCents'], $flat[8]['count']], 'Other retains the exact tail value and count');
	},

	'Area owners can manage shared visibility of global categories' => function(TestRunner $t): void {
		$migration = $t->read('lib/Migration/Version000004Date20260726020000.php');
		$t->assertContains("hasTable('cobudget_projects')", $migration, 'Area category visibility migration should guard the project table');
		$t->assertContains("hasColumn('hidden_category_ids')", $migration, 'Area category visibility migration should be idempotent');
		$t->assertContains("addColumn('hidden_category_ids', 'text'", $migration, 'Hidden global category ids should be stored with the area');
		$t->assertContains("'default' => '[]'", $migration, 'Areas should show every available global category by default');

		$trait = $t->methodBody('lib/Controller/WorkspaceAwareTrait.php', 'projectHiddenCategoryIds');
		$t->assertContains('projectVisibleForCurrentUser($projectId)', $trait, 'Area category visibility should only be read for visible areas');
		$t->assertContains("project['hidden_category_ids']", $trait, 'Area category visibility should be read from the shared area record');

		$categorySource = $t->read('lib/Controller/CategoryController.php');
		$t->assertContains('function hide(int $id, ?int $projectId = null)', $categorySource, 'Category hiding should accept an optional area scope');
		$t->assertContains('function unhide(int $id, ?int $projectId = null)', $categorySource, 'Category showing should accept an optional area scope');
		$settingsData = $t->methodBody('lib/Controller/CategoryController.php', 'settingsData');
		$t->assertContains('$globalScope', $settingsData, 'Area settings should include visible global categories');
		$t->assertContains('$this->hiddenCategoryIdsForScope($projectId)', $settingsData, 'Area settings should mark categories using shared area visibility');
		foreach (['hide', 'unhide'] as $method) {
			$body = $t->methodBody('lib/Controller/CategoryController.php', $method);
			$t->assertContains('projectOwnerInActiveWorkspace($projectId)', $body, $method . ' should require the current area owner');
			$t->assertContains('saveProjectHiddenCategoryIds($projectId', $body, $method . ' should persist visibility on the area');
		}

		$suggestion = $t->methodBody('lib/Controller/EntryController.php', 'suggestCategory');
		$t->assertContains('$this->projectHiddenCategoryIds($projectId)', $suggestion, 'Area category suggestions should respect shared hidden categories');

		$backup = $t->read('lib/Service/BackupService.php');
		$t->assertContains("'hidden_category_ids',", $backup, 'Backups should preserve area category visibility');
		$t->assertContains('pendingProjectCategoryVisibility', $backup, 'Generated-id restores should reconnect hidden category ids after category insertion');
		$t->assertContains('remapProjectHiddenCategorySetting(', $backup, 'Personal restores should remap global and local category visibility');
		$t->assertContains("update('cobudget_projects')", $backup, 'Generated-id restores should write remapped category visibility back to the area');
		$t->assertContains('assertProjectCategoryVisibilityConsistency($tables)', $backup, 'Restores should reject invalid area category visibility');

		$t->assertContains('removeProjectHiddenCategoryReference($id)', $t->methodBody('lib/Controller/CategoryController.php', 'adminDestroy'), 'Deleting a global category should remove stale area visibility references');
		$integrity = $t->methodBody('lib/Service/DataIntegrityService.php', 'mergeDuplicate');
		$t->assertContains("replaceProjectHiddenLookupReferences('hidden_category_ids', \$keepId, \$mergeIds)", $integrity, 'Merging global category duplicates should remap shared area visibility');
	},

	'User-data API route methods check authentication and workspace header errors' => function(TestRunner $t): void {
		$config = require $t->path('appinfo/routes.php');
		$skip = [
			'page#index' => true,
			'category#adminIndex' => true,
			'category#adminCreate' => true,
			'category#adminUpdate' => true,
			'category#adminDestroy' => true,
			'category#adminUpdateIcon' => true,
			'category#adminHide' => true,
			'category#adminUnhide' => true,
			'payment_partner#adminIndex' => true,
			'payment_partner#adminCreate' => true,
			'payment_partner#adminUpdate' => true,
			'payment_partner#adminHide' => true,
			'payment_partner#adminUnhide' => true,
			'master_data#adminSave' => true,
			'payment_partner#adminDestroy' => true,
			'integrity#inspect' => true,
			'integrity#repair' => true,
			'integrity#merge' => true,
			'admin_backup#settings' => true,
			'admin_backup#saveSettings' => true,
			'admin_backup#create' => true,
			'admin_backup#destroy' => true,
			'admin_backup#download' => true,
			'admin_backup#restore' => true,
			'admin_api#settings' => true,
			'admin_api#saveSettings' => true,
		];

		$controllerClassName = static fn(string $controller): string => str_replace(' ', '', ucwords(str_replace('_', ' ', $controller)));
		foreach ($config['routes'] as $route) {
			if (isset($skip[$route['name']])) {
				continue;
			}

			[$controller, $method] = explode('#', $route['name'], 2);
			$body = $t->methodBody('lib/Controller/' . $controllerClassName($controller) . 'Controller.php', $method);
			if ($controller === 'auto_import') {
				$path = 'lib/Controller/AutoImportController.php';
				if (in_array($method, ['create', 'update'], true)) {
					$t->assertContains('$this->save(', $body, 'Rule changes use the common save method');
					$body = $t->methodBody($path, 'save');
				}
				$t->assertContains('$this->inWorkspace(', $body, 'Rule endpoints enter the authenticated workspace');
				$body = $t->methodBody($path, 'inWorkspace');
			}
			if ($controller === 'master_data') { $body .= $t->methodBody('lib/Controller/MasterDataController.php', 'apply'); }
			if (in_array($controller, ['talk', 'calendar', 'reminder'], true)) {
				$t->assertContains('$this->userSession->getUser()', $body, 'Personal Talk settings use only the authenticated account');
				$t->assertContains('$user === null', $body, 'Personal Talk settings reject unauthenticated requests');
				$t->assertContains('401', $body, 'Personal Talk settings return unauthorized');
				$t->assertFalse(str_contains($body, 'workspace'), 'Personal Talk settings are independent of workspace selection');
				continue;
			}
			if ($controller === 'api_v1') {
				$t->assertContains('$this->runEndpoint(', $body, 'API v1 endpoints delegate to the central stateless auth wrapper: ' . $route['name']);
				$runEndpoint = $t->methodBody('lib/Controller/ApiV1Controller.php', 'runEndpoint');
				$t->assertContains('$this->auth->authenticate(', $runEndpoint, 'API v1 wrapper enforces stateless bearer/token authentication');
				$t->assertContains('$this->auth->errorResponse(', $runEndpoint, 'API v1 wrapper returns sanitized JSON errors');
				continue;
			}
			$t->assertContains('authErrorResponse()', $body, 'User-data route should check auth/workspace errors: ' . $route['name']);
			$t->assertTrue(
				strpos($body, "['error' =>") !== false || strpos($body, 'errorResponse(') !== false || strpos($body, 'loggedErrorResponse(') !== false,
				'User-data route should return JSON error responses: ' . $route['name']
			);
		}
	},

	'Admin API route methods require explicit administrator checks' => function(TestRunner $t): void {
		foreach ([
			'CategoryController.php' => ['adminIndex', 'adminCreate', 'adminUpdate', 'adminUpdateIcon', 'adminHide', 'adminUnhide', 'adminDestroy'],
			'PaymentPartnerController.php' => ['adminIndex', 'adminCreate', 'adminUpdate', 'adminHide', 'adminUnhide', 'adminDestroy'],
			'MasterDataController.php' => ['adminSave'],
			'IntegrityController.php' => ['inspect', 'repair', 'merge'],
			'AdminBackupController.php' => ['settings', 'saveSettings', 'create', 'destroy', 'download', 'restore'],
			'AdminApiController.php' => ['settings', 'saveSettings'],
		] as $file => $methods) {
			$source = $t->read('lib/Controller/' . $file);
			$t->assertContains('IGroupManager', $source, $file . ' should inject the Nextcloud admin group manager');
			$t->assertMatches('/function\s+requireAdmin\s*\(/', $source, $file . ' should define requireAdmin()');
			$t->assertContains('requireAdmin()', $source, $file . ' should use an explicit admin guard');
			$t->assertContains('isAdmin(', $source, $file . ' should check Nextcloud admin status');

			foreach ($methods as $method) {
				$body = $t->methodBody('lib/Controller/' . $file, $method);
				$t->assertContains('requireAdmin()', $body, $file . '::' . $method . ' should require admin rights');
			}
		}
	},

	'Controller $this method calls resolve to defined methods' => function(TestRunner $t): void {
		$traitSource = $t->read('lib/Controller/WorkspaceAwareTrait.php');
		preg_match_all('/function\s+([a-zA-Z0-9_]+)\s*\(/', $traitSource, $traitMatches);
		$traitMethods = array_flip($traitMatches[1]);
		$inheritedMethods = array_flip(['__construct']);

		foreach (glob($t->path('lib/Controller/*.php')) ?: [] as $file) {
			$source = (string)file_get_contents($file);
			$name = basename($file);
			if (preg_match('/^\s*trait\s+/m', $source) === 1) {
				continue;
			}
			preg_match_all('/function\s+([a-zA-Z0-9_]+)\s*\(/', $source, $definedMatches);
			$defined = array_flip($definedMatches[1]) + $inheritedMethods;
			if (str_contains($source, 'use WorkspaceAwareTrait')) {
				$defined += $traitMethods;
			}

			$tokens = token_get_all($source);
			$count = count($tokens);
			for ($i = 0; $i < $count; $i++) {
				if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_VARIABLE || $tokens[$i][1] !== '$this') {
					continue;
				}
				$j = $i + 1;
				while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
					$j++;
				}
				if ($j >= $count || !is_array($tokens[$j]) || $tokens[$j][0] !== T_OBJECT_OPERATOR) {
					continue;
				}
				$k = $j + 1;
				while ($k < $count && is_array($tokens[$k]) && $tokens[$k][0] === T_WHITESPACE) {
					$k++;
				}
				if ($k >= $count || !is_array($tokens[$k]) || $tokens[$k][0] !== T_STRING) {
					continue;
				}
				$m = $k + 1;
				while ($m < $count && is_array($tokens[$m]) && $tokens[$m][0] === T_WHITESPACE) {
					$m++;
				}
				if ($m >= $count || $tokens[$m] !== '(') {
					continue;
				}
				$called = $tokens[$k][1];
				$t->assertTrue(isset($defined[$called]), sprintf('%s calls undefined $this->%s()', $name, $called));
			}
		}
	},

	'Personal settings endpoints are available to normal users' => function(TestRunner $t): void {
		foreach ([
			'CategoryController.php' => 'settingsData',
			'PaymentPartnerController.php' => 'settingsData',
		] as $file => $method) {
			$source = $t->read('lib/Controller/' . $file);
			$t->assertMatches(
				'/#\[NoAdminRequired\]\s*public function\s+' . preg_quote($method, '/') . '\s*\(/',
				$source,
				$file . '::' . $method . ' should not be treated as an admin-only settings endpoint'
			);
		}
	},

	'Internal controller exceptions are logged without exposing raw messages' => function(TestRunner $t): void {
		$trait = $t->read('lib/Controller/WorkspaceAwareTrait.php');
		$t->assertContains('protected function loggedErrorResponse(', $trait, 'Workspace-aware controllers should share a logged generic error helper');
		$t->assertContains('$logger->error(', $trait, 'Internal exception details should be logged');
		$t->assertContains("'exception' => \$e", $trait, 'Internal exception logs should include the exception object');
		$t->assertContains("return \$this->errorResponse(\$message, \$status)", $trait, 'Logged errors should return generic JSON client messages');

		foreach (glob($t->path('lib/Controller/*.php')) ?: [] as $file) {
			$source = (string)file_get_contents($file);
			$name = basename($file);
			$t->assertNotContains(
				"['error' => \$e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR",
				$source,
				$name . ' should not expose raw exception messages for 500 JSON responses'
			);
			$t->assertNotContains(
				'errorResponse($e->getMessage(), Http::STATUS_INTERNAL_SERVER_ERROR',
				$source,
				$name . ' should not expose raw exception messages through errorResponse for 500 responses'
			);
		}
	},

	'Only scheduler boot checks background jobs and a repair step normalizes them on upgrade' => function(TestRunner $t): void {
		$source = $t->read('lib/AppInfo/Application.php');
		$register = $t->methodBody('lib/AppInfo/Application.php', 'register');
		$boot = $t->methodBody('lib/AppInfo/Application.php', 'boot');
		$backgroundJobRepair = $t->read('lib/Migration/NormalizeBackgroundJobs.php');
		$backgroundJobRepairRun = $t->methodBody('lib/Migration/NormalizeBackgroundJobs.php', 'run');
		$infoXml = $t->read('appinfo/info.xml');
		$legacyCommandRegister = $t->read('appinfo/register_command.php');

		$t->assertContains('use OCA\\CoBudget\\Notification\\Notifier;', $source, 'Application should import the notification notifier');
		$t->assertContains("method_exists(\$context, 'registerNotifierService')", $register, 'Application should guard notifier registration for Nextcloud API compatibility');
		$t->assertContains('registerNotifierService(Notifier::class)', $register, 'Application should use the supported Nextcloud notifier registration API');
		$t->assertNotContains('registerCommand(', $register, 'Application should not use Nextcloud 34 incompatible command bootstrap registration');
		$t->assertContains("basename(\$_SERVER['SCRIPT_FILENAME'] ?? '') === 'cron.php'", $boot, 'Only the Nextcloud scheduler should check registrations');
		$t->assertNotContains('IJobList', $source, 'Application boot should not resolve the background job list');
		$t->assertNotContains('IDBConnection', $source, 'Application boot should not resolve the database connection');
		$t->assertNotContains('IConfig', $source, 'Application boot should not query app config');
		$t->assertNotContains('getServerContainer', $boot, 'Application boot should not resolve request-time services');
		$t->assertNotContains('catch (\\Throwable', $source, 'Application should not silently swallow boot failures');
		foreach ([
			'CreateBackupCommand::class',
			'CreateFullBackupCommand::class',
			'CheckDataIntegrityCommand::class',
			'ResetAllCommand::class',
			'RestoreBackupCommand::class',
			'RestoreFullBackupCommand::class',
		] as $commandClass) {
			$t->assertContains($commandClass, $legacyCommandRegister, 'Legacy OCC registration should include ' . $commandClass);
		}
		$t->assertContains('new CoBudgetApplication()', $legacyCommandRegister, 'Legacy OCC registration should boot the app container');
		$t->assertContains('$application->add($container->query($commandClass))', $legacyCommandRegister, 'Legacy OCC registration should add commands to Symfony console');
		foreach ([
			'OCA\\CoBudget\\Cron\\RecurringEntriesJob',
			'OCA\\CoBudget\\Cron\\RemindersJob',
			'OCA\\CoBudget\\Cron\\BackupJob',
			'OCA\\CoBudget\\Cron\\BudgetSnapshotJob',
		] as $jobClass) {
			$t->assertContains('<job>' . $jobClass . '</job>', $infoXml, 'Nextcloud metadata should register ' . $jobClass);
		}
		$t->assertContains('<step>OCA\\CoBudget\\Migration\\NormalizeBackgroundJobs</step>', $infoXml, 'App updates should normalize legacy background jobs once');
		$t->assertNotContains('RefreshThemingIconCache', $infoXml, 'CoBudget should not mutate Nextcloud theming internals during app repairs');
		$t->assertContains('implements IRepairStep', $backgroundJobRepair, 'Background job normalization should use the Nextcloud repair lifecycle');
		$t->assertContains('use OCA\\CoBudget\\Cron\\RecurringEntriesJob;', $backgroundJobRepair, 'Background job repair should include the recurring job');
		$t->assertContains('use OCA\\CoBudget\\Cron\\RemindersJob;', $backgroundJobRepair, 'Background job repair should include the reminders job');
		$t->assertContains('use OCA\\CoBudget\\Cron\\BackupJob;', $backgroundJobRepair, 'Background job repair should include the backup job');
		$t->assertContains('use OCA\\CoBudget\\Cron\\BudgetSnapshotJob;', $backgroundJobRepair, 'Background job repair should include the budget snapshot job');
		$t->assertContains('$this->jobList->has($jobClass, null)', $backgroundJobRepairRun, 'Background job repair should preserve the canonical null job');
		$t->assertContains('$this->jobList->add($jobClass);', $backgroundJobRepairRun, 'Background job repair should restore missing canonical jobs with null arguments');
		$t->assertContains('$this->jobList->remove($jobClass, []);', $backgroundJobRepairRun, 'Background job repair should remove legacy empty-array duplicates');
		$t->assertContains('$this->db->beginTransaction()', $backgroundJobRepairRun, 'Background job normalization should be atomic');
		$t->assertContains('$this->db->commit()', $backgroundJobRepairRun, 'Background job normalization should commit atomically');
		$t->assertContains('$this->db->rollBack()', $backgroundJobRepairRun, 'Background job normalization should roll back on failure');
		$t->assertContains('$this->logger->error(', $backgroundJobRepairRun, 'Background job normalization should log failures');
		$t->assertContains("'exception' => \$e", $backgroundJobRepairRun, 'Background job normalization logs should retain exception details');
		$t->assertContains('throw $e;', $backgroundJobRepairRun, 'Background job normalization should propagate failures to the updater');
		$t->assertNotContains("update('jobs')", $backgroundJobRepair, 'CoBudget should not manipulate internal queue metadata directly');
	},

	'Global reset OCC command requires explicit confirmation and uses transactional deletes' => function(TestRunner $t): void {
		$command = $t->read('lib/Command/ResetAllCommand.php');

		$t->assertContains("setName('cobudget:reset-all')", $command, 'Reset command should expose the expected OCC name');
		$t->assertContains("private const CONFIRMATION_TEXT = 'RESET-COBUDGET';", $command, 'Reset command should require an explicit confirmation token');
		$t->assertContains("'confirm'", $command, 'Reset command should expose a confirmation option');
		$t->assertContains("Command::FAILURE", $command, 'Reset command should fail without confirmation or on rollback');
		$t->assertContains('$this->db->beginTransaction();', $command, 'Reset command should run inside a database transaction');
		$t->assertContains('$this->db->commit();', $command, 'Reset command should commit only after all deletes succeeded');
		$t->assertContains('$this->db->rollBack();', $command, 'Reset command should roll back failed resets');
		$t->assertContains('array_reverse(self::TABLES)', $command, 'Reset command should delete tables in dependency-safe reverse order');
		$t->assertContains("delete('preferences')", $command, 'Reset command should clear CoBudget user preferences');
		$t->assertContains("deleteAppValue(self::APP_ID, \$key)", $command, 'Reset command should clear explicitly owned global CoBudget app settings');
		foreach ([
			'default_categories_seeded',
			'default_payment_partners_seeded',
			'full_backup_storage_user',
			'full_backup_storage_folder',
			'full_backup_retention_count',
			'full_backup_schedule',
			'full_backup_last_auto_at',
			'theming_icon_cache_version',
			'enable_api_access',
		] as $appValueKey) {
			$t->assertContains("'" . $appValueKey . "'", $command, 'Global reset should clear CoBudget app value: ' . $appValueKey);
		}
		$t->assertNotContains('deleteAppValues(', $command, 'Global reset must not delete Nextcloud-owned app metadata such as enabled state or installed version');
		$t->assertContains("'cobudget_entries'", $command, 'Reset command should include entries');
		$t->assertContains("'cobudget_entry_history'", $command, 'Reset command should erase sensitive payment history');
		$t->assertContains("'cobudget_hashtags'", $command, 'Reset command should erase hashtag names');
		$t->assertContains("'cobudget_entry_hashtags'", $command, 'Reset command should erase payment-to-hashtag links');
		$t->assertContains("'cobudget_entry_attachments'", $command, 'Reset command should include attachment references');
		$t->assertContains("'cobudget_settlements'", $command, 'Reset command should include settlements');
		$t->assertContains("'cobudget_budget_goals'", $command, 'Reset command should include budget goals');

		$migrationTables = [];
		foreach (glob(dirname(__DIR__, 2) . '/lib/Migration/*.php') ?: [] as $migrationFile) {
			$migrationSource = (string)file_get_contents($migrationFile);
			preg_match_all("/createTable\\('([^']+)'\\)/", $migrationSource, $matches);
			$migrationTables = array_merge($migrationTables, $matches[1] ?? []);
		}
		foreach (array_values(array_unique($migrationTables)) as $table) {
			if ($table === 'cobudget_calendar_links') {
				$t->assertContains('calendarReminders->resetConnections()', $command, 'Calendar cleanup retains failed external deletions for retry');
				continue;
			}
			$t->assertContains("'" . $table . "'", $command, 'Global reset should include every migrated CoBudget table: ' . $table);
		}

		$entriesPosition = strpos($command, "'cobudget_entries'");
		$historyPosition = strpos($command, "'cobudget_entry_history'");
		$hashtagsPosition = strpos($command, "'cobudget_hashtags'");
		$entryHashtagsPosition = strpos($command, "'cobudget_entry_hashtags'");
		$t->assertTrue($entriesPosition !== false && $historyPosition !== false && $entriesPosition < $historyPosition, 'Reverse deletion should erase payment history before payments');
		$t->assertTrue($entriesPosition !== false && $entryHashtagsPosition !== false && $entriesPosition < $entryHashtagsPosition, 'Reverse deletion should erase hashtag links before payments');
		$t->assertTrue($hashtagsPosition !== false && $entryHashtagsPosition !== false && $hashtagsPosition < $entryHashtagsPosition, 'Reverse deletion should erase hashtag links before hashtag names');
		$t->assertNotContains('dropTable', $command, 'Reset command should not drop tables');
		$t->assertNotContains('TRUNCATE', $command, 'Reset command should use portable deletes instead of truncate');
	},

	'Personal restore OCC command prints the structured restore report correctly' => function(TestRunner $t): void {
		$command = $t->read('lib/Command/RestoreBackupCommand.php');

		$t->assertContains("setName('cobudget:backup:restore')", $command, 'Personal restore command should expose the expected OCC name');
		$t->assertContains("(int)(\$row['count'] ?? 0)", $command, 'Personal restore should read the report count field emitted by BackupService');
		$t->assertNotContains("\$row['rows']", $command, 'Personal restore should not read the obsolete rows field');
		$t->assertContains("\$row['label'] ?? \$row['table']", $command, 'Personal restore should print human-readable table labels');
		$t->assertContains("\$result['report']['user_mappings']", $command, 'Personal restore should report source-to-target account mapping');
		$t->assertContains("\$result['report']['attachment_paths']", $command, 'Personal restore should disclose that only receipt paths were imported');
	},

	'Entry mutations validate foreign references and scope writes to active workspace' => function(TestRunner $t): void {
			$create = $t->methodBody('lib/Controller/EntryController.php', 'create');
			$t->assertContains('validateEntryPayload(', $create, 'Entry create should use centralized validation');
			$t->assertContains('validateEntryUserId($projectId, $entryUserId)', $create, 'Entry create should validate project payer membership');
			$t->assertContains("'user_id' => \$qb->createNamedParameter(\$entryUserId)", $create, 'Entry create should write the selected project payer');
			$t->assertContains("if (\$type !== 'expense')", $create, 'Entry create should keep subscription/fixed-cost expense-only');
			$t->assertContains("'amount_cents'", $create, 'Entry create should write amount_cents');
			$t->assertContains("'split_mode'", $create, 'Entry create should write split_mode');
			$t->assertContains('validateSplitMode($splitMode)', $create, 'Entry create should validate split mode');
			$t->assertContains('$workspaceId = $this->workspaceIdForEntryScope($projectId)', $create, 'Entry create should derive workspace from the selected area instead of trusting the active header alone');
			$t->assertContains("'workspace_id'", $create, 'Entry create should write active workspace_id');
			foreach (["'is_child_related'", "'is_important'", "'needs_review'", "'is_tax_relevant'"] as $column) {
				$t->assertContains($column, $create, 'Entry create should write Kennzeichen column ' . $column);
			}

			$validation = $t->methodBody('lib/Controller/WorkspaceAwareTrait.php', 'validateEntryPayload');
			foreach ([
				'validateEntryType($type)',
				'validateAmountCents($amount, $amountCents)',
				'validateRequiredTimestamp($date',
				'validateEntryReferences($projectId, $categoryId, $paymentPartnerId, $recurrenceParentId)',
				'validateRecurrencePayload(',
			] as $requiredGuard) {
				$t->assertContains($requiredGuard, $validation, 'Entry payload validation should guard ' . $requiredGuard);
			}

		$update = $t->methodBody('lib/Controller/EntryController.php', 'update');
		$t->assertContains('entryVisibleInActiveWorkspace($id)', $update, 'Entry update should allow visible active-workspace project entries');
		$t->assertContains('validateEntryUserId($projectId, $entryUserId,', $update, 'Entry update should validate selected project payer membership while preserving an unchanged former payer');
		$t->assertContains("set('user_id'", $update, 'Entry update should write the selected project payer');
		$t->assertContains("if (\$type !== 'expense')", $update, 'Entry update should keep subscription/fixed-cost expense-only');
		$t->assertContains("'amount_cents'", $update, 'Entry update should write amount_cents');
		$t->assertContains("set('split_mode'", $update, 'Entry update should update split_mode');
		$t->assertContains('validateSplitMode($splitMode)', $update, 'Entry update should validate split mode');
		$t->assertContains('$targetWorkspaceId !== $currentWorkspaceId', $update, 'Entry update should reject workspace changes');
		$t->assertContains('$workspaceId = $currentWorkspaceId', $update, 'Entry update should keep the stored workspace immutable');
		$t->assertContains("eq('workspace_id'", $update, 'Entry update should scope by workspace_id');
		$t->assertNotContains("andWhere(\$qb->expr()->eq('user_id'", $update, 'Entry update should not block project members by the previous payer');
		foreach (["set('is_child_related'", "set('is_important'", "set('needs_review'", "set('is_tax_relevant'"] as $setter) {
			$t->assertContains($setter, $update, 'Entry update should update Kennzeichen field ' . $setter);
		}

		$destroy = $t->methodBody('lib/Controller/EntryController.php', 'destroy');
		$t->assertContains('entryVisibleInActiveWorkspace($id)', $destroy, 'Entry delete should allow visible active-workspace project entries');
		$t->assertContains('$this->entryProjectionService->prepareEntryDeletion([$id])', $destroy, 'Entry delete should derive every cross-workspace projection id on the server');
		$t->assertContains('$this->deleteEntryRowsByIds($entryIds)', $destroy, 'Entry delete should remove the complete authorized payment graph');
		$t->assertNotContains("andWhere(\$qb->expr()->eq('user_id'", $destroy, 'Entry delete should not block project members by the previous payer');

		$stopRecurrence = $t->methodBody('lib/Controller/EntryController.php', 'stopRecurrence');
		$t->assertContains('entryVisibleInActiveWorkspace($id)', $stopRecurrence, 'Stop recurrence should only allow visible active-workspace entries');
		$t->assertContains("eq('workspace_id'", $stopRecurrence, 'Stop recurrence should scope update by workspace_id');

		$entryUserValidation = $t->methodBody('lib/Controller/EntryController.php', 'validateEntryUserId');
		$t->assertContains('projectUserMemberInActiveWorkspace($projectId, $entryUserId)', $entryUserValidation, 'Entry payer validation should only allow project members');

		$trait = $t->methodBody('lib/Controller/WorkspaceAwareTrait.php', 'projectUserMemberInActiveWorkspace');
		$t->assertContains("eq('m.user_id'", $trait, 'Workspace guard should check the selected member user id');
		$t->assertContains('projectVisibleForCurrentUser($projectId)', $trait, 'Project member checks should first require current-user project visibility');
		$t->assertNotContains("eq('p.workspace_id'", $trait, 'Shared project member checks must not depend on the currently selected workspace');
	},

	'Dashboard endpoint bundles entries metrics and lookups in the active workspace' => function(TestRunner $t): void {
		$routes = require $t->path('appinfo/routes.php');
		$routeNames = array_column($routes['routes'], 'url', 'name');
		$t->assertTrue(($routeNames['entry#dashboard'] ?? null) === '/api/dashboard', 'Dashboard route should expose /api/dashboard');

		$dashboard = $t->methodBody('lib/Controller/EntryController.php', 'dashboard');
		$t->assertContains('fetchEntryListPayload($workspaceId', $dashboard, 'Dashboard should reuse the entries list payload');
		$t->assertContains('fetchDashboardProjects($workspaceId)', $dashboard, 'Dashboard should include project lookups');
		$t->assertContains('fetchDashboardCategories($workspaceId)', $dashboard, 'Dashboard should include category lookups');
		$t->assertContains('fetchDashboardPaymentPartners($workspaceId)', $dashboard, 'Dashboard should include paymentPartner lookups');
		$t->assertContains('buildDashboardMetricsFromAggregates(', $dashboard, 'Dashboard should return server-side aggregate metrics');
		$t->assertContains('$currentYearStart', $dashboard, 'Dashboard should aggregate the current calendar year');
		$t->assertContains('summaryOnly', $dashboard, 'Dashboard should support lightweight summary-only requests');
		$t->assertContains('dashboardTagCountsFromAggregates(', $dashboard, 'Dashboard should return aggregate Kennzeichen counts');

		$metrics = $t->methodBody('lib/Controller/EntryController.php', 'buildDashboardMetricsFromAggregates');
		foreach (['total', 'average', 'currentMonth', 'currentYear', 'future', 'future30Days'] as $bucket) {
			$t->assertContains("'" . $bucket . "'", $metrics, 'Dashboard metrics should include ' . $bucket);
		}
		$t->assertContains("\$main['monthlyMetrics'][\$this->calendarDate()->format('Y-m')]", $metrics, 'Dashboard should derive the browser-local current month from the filtered aggregate');

		$summarize = $t->methodBody('lib/Controller/EntryController.php', 'accumulateDashboardMetrics');
		$t->assertContains('$signedAmount = $amount;', $summarize, 'Dashboard Kennzeichen metrics should treat income as positive');
		$t->assertContains('$signedAmount = -$amount;', $summarize, 'Dashboard Kennzeichen metrics should treat expenses as negative');
		foreach (['important', 'review', 'childRelated', 'taxRelevant'] as $metric) {
			$t->assertContains("\$summary['" . $metric . "'] += \$signedAmount", $summarize, 'Dashboard metric should be signed for ' . $metric);
		}

		$zeroMetrics = $t->methodBody('lib/Controller/EntryController.php', 'zeroDashboardMetrics');
		foreach (['important', 'review', 'fixedCosts', 'childRelated', 'subscriptions', 'taxRelevant'] as $metric) {
			$t->assertContains("'" . $metric . "'", $zeroMetrics, 'Dashboard metrics should include Kennzeichen metric ' . $metric);
		}

		$zeroCounts = $t->methodBody('lib/Controller/EntryController.php', 'zeroDashboardTagCounts');
		foreach (['income', 'future', 'important', 'review', 'fixedCosts', 'childRelated', 'subscriptions', 'taxRelevant'] as $count) {
			$t->assertContains("'" . $count . "'", $zeroCounts, 'Dashboard tag counts should include count ' . $count);
		}

		$tagCounts = $t->methodBody('lib/Controller/EntryController.php', 'accumulateDashboardTagCounts');
		foreach (['income', 'is_important', 'needs_review', 'is_fixed_cost', 'is_child_related', 'is_subscription', 'is_tax_relevant'] as $column) {
			$t->assertContains($column, $tagCounts, 'Dashboard tag counts should inspect ' . $column);
		}
		$combinedTagCounts = $t->methodBody('lib/Controller/EntryController.php', 'dashboardTagCountsFromAggregates');
		$t->assertContains("\$future['count']", $combinedTagCounts, 'Dashboard tag counts should count planned payments separately');

		$listPayload = $t->methodBody('lib/Controller/EntryController.php', 'fetchEntryListPayload');
		$t->assertContains('normalizePagination(', $listPayload, 'Entry list payload should normalize untrusted pagination parameters');
		$t->assertContains('fetchEntryAggregateData(', $listPayload, 'Entry list payload should use the streaming aggregate helper');
		$t->assertNotContains('fetchEntryTotalsData(', $listPayload, 'Entry list payload should not materialize every filtered payment');
		$t->assertContains('fetchEntryRows(', $listPayload, 'Entry list payload should keep a single row query helper');
		$aggregate = $t->methodBody('lib/Controller/EntryController.php', 'fetchEntryAggregateData');
		$t->assertContains('while ($entry = $result->fetch())', $aggregate, 'Entry summaries should stream filtered rows instead of fetchAll');
		$t->assertContains('personal_share.amount_cents AS snapshot_share_cents', $aggregate, 'Entry summaries should use immutable personal share snapshots');
		$t->assertContains('entryAggregateAmountCents($entry, $projectShareBasisPoints)', $aggregate, 'Entry summaries should select totals according to the requested personal or shared scope');
		$t->assertContains("\$this->entryScope === 'shared'", $t->methodBody('lib/Controller/EntryController.php', 'entryAggregateAmountCents'), 'Shared area summaries should use the complete shared payment amount');
		$pagination = $t->methodBody('lib/Controller/EntryController.php', 'normalizePagination');
		$t->assertContains('self::MAX_PAGE_SIZE', $pagination, 'Entry page size should have a server-side maximum');
		$t->assertContains('self::MAX_PAGE_OFFSET', $pagination, 'Entry page offset should have a server-side maximum');

		$normalizeEntryRow = $t->methodBody('lib/Controller/EntryController.php', 'normalizeEntryRow');
		$t->assertContains('user_display_name', $normalizeEntryRow, 'Entry rows should expose payer display names for shared-project tooltips');
		$t->assertContains('$this->participantService->participant($userId)', $normalizeEntryRow, 'Entry rows should resolve active and former payer display names through the participant service');
		$t->assertContains("\$entry['paid_by_user_id']", $normalizeEntryRow, 'Personal projection rows should expose the shared source payer ID');
		$t->assertContains("\$entry['paid_by_display_name']", $normalizeEntryRow, 'Personal projection rows should expose the shared source payer display name');
		$t->assertContains("\$entry['area_is_settled']", $normalizeEntryRow, 'Entry rows should expose their effective area-settlement status');
		$areaIsSettled = $t->methodBody('lib/Controller/EntryController.php', 'areaIsSettled');
		$t->assertContains("\$entry['settlement_id']", $areaIsSettled, 'Released personal rows should retain their settled display state through the settlement group');
		$t->assertContains("\$entry['settled_at']", $areaIsSettled, 'Released personal rows should retain their settled display state through the settlement timestamp');

		$show = $t->methodBody('lib/Controller/EntryController.php', 'show');
		$t->assertContains('source_e.user_id AS source_user_id', $show, 'Single-entry responses should retain the payer of their shared source entry');

		$applyFilters = $t->methodBody('lib/Controller/EntryController.php', 'applyFilters');
		foreach (['is_child_related', 'is_important', 'needs_review', 'is_tax_relevant'] as $column) {
			$t->assertContains("eq('e." . $column . "'", $applyFilters, 'Entry filters should support Kennzeichen column ' . $column);
		}
	},

	'Entry CSV export reuses entry filters and returns a download response' => function(TestRunner $t): void {
		$routes = require $t->path('appinfo/routes.php');
		$routeNames = array_column($routes['routes'], 'url', 'name');
		$t->assertTrue(($routeNames['entry#exportCsv'] ?? null) === '/api/entries/export', 'Entry CSV export route should expose /api/entries/export');

		$entrySource = $t->read('lib/Controller/EntryController.php');
		$t->assertContains('use OCP\\AppFramework\\Http\\DataDownloadResponse;', $entrySource, 'Entry CSV export should use a download response');

		$export = $t->methodBody('lib/Controller/EntryController.php', 'exportCsv');
		$t->assertContains('authErrorResponse()', $export, 'Entry CSV export should check auth and workspace headers');
		$t->assertContains('$this->getWorkspaceId()', $export, 'Entry CSV export should use the active workspace');
		$t->assertContains('fetchEntryRows($workspaceId, self::EXPORT_LIMIT, 0', $export, 'Entry CSV export should reuse the filtered entry row query without page offset');
		$t->assertContains('fetchEntryRows($workspaceId, self::CLIPBOARD_EXPORT_LIMIT + 1, 0', $export, 'Entry clipboard export should bound row fetching to CLIPBOARD_EXPORT_LIMIT + 1');
		$t->assertContains('if ($clipboard && count($entries) > self::CLIPBOARD_EXPORT_LIMIT)', $export, 'Entry clipboard export should reject results exceeding CLIPBOARD_EXPORT_LIMIT');
		$t->assertContains('$this->settlementBelongsToProject($settlementId, (int)$projectId, $workspaceId)', $export, 'Settlement CSV export should verify that the settlement belongs to the authorized area');
		$t->assertContains('buildEntriesCsv($entries, $projectShareBasisPoints)', $export, 'Entry CSV export should build a CSV from filtered rows');
		$t->assertContains('new DataDownloadResponse($csv, $filename, \'text/csv; charset=UTF-8\')', $export, 'Entry CSV export should return a CSV download');

		$csv = $t->methodBody('lib/Controller/EntryController.php', 'buildEntriesCsv');
		foreach (['ID', 'Type key', 'Amount cents', 'Personal share cents', 'Category ID', 'Payment partner ID', 'Area ID', 'Paid/received by ID', 'Labels', 'Important', 'Review', 'Settlement ID', 'Receipt names', 'Receipt paths'] as $column) {
			$t->assertContains($column, $csv, 'Entry CSV export should include column ' . $column);
		}
		$t->assertContains('array_map(fn(string $header): string => $this->l10n->t($header), $headers)', $csv, 'Entry CSV export should translate headers at the app boundary');
		$l10nDe = $t->read('l10n/de.js');
		foreach (['Type key' => 'Typ-Key', 'Amount cents' => 'Betrag Cent', 'Personal share cents' => 'Persönlicher Anteil Cent', 'Receipt paths' => 'Belegpfade'] as $key => $translation) {
			$t->assertContains('"' . $key . '": "' . $translation . '"', $l10nDe, 'German l10n should translate CSV header ' . $key);
		}
		$t->assertContains('fputcsv($handle', $csv, 'Entry CSV export should use a CSV writer');
		$t->assertContains("';'", $csv, 'Entry CSV export should use semicolon-separated CSV');
		$t->assertContains('entryPersonalAmountCents($entry, $projectShareBasisPoints)', $csv, 'Entry CSV export should include the personal project share');
		$t->assertContains('exportTagLabels($entry)', $csv, 'Entry CSV export should include Kennzeichen labels');
		$t->assertContains('attachment_names', $csv, 'Entry CSV export should include attachment names');
		$t->assertContains('attachment_paths', $csv, 'Entry CSV export should include attachment paths');
		foreach ([
			"\$this->exportText(\$entry['description'] ?? '')",
			"\$this->exportText(\$entry['category_name'] ?? '')",
			"\$this->exportText(\$entry['paymentPartner'] ?? '')",
			"\$this->exportText(\$entry['project_name'] ?? '')",
			"\$this->exportText(implode(', ', \$entry['attachment_paths'] ?? []))",
		] as $safeTextExport) {
			$t->assertContains($safeTextExport, $csv, 'User-controlled CSV text should use formula-injection protection');
		}
		$exportText = $t->methodBody('lib/Controller/EntryController.php', 'exportText');
		$t->assertContains('CsvCellSanitizer::sanitize((string)$value)', $exportText, 'CSV text sanitization should use the central sanitizer');
		$t->assertNotContains('exportText($this->exportAmountFromCents', $csv, 'CSV amount fields should remain numeric instead of being converted to text');

		$amountFormat = $t->methodBody('lib/Controller/EntryController.php', 'exportAmountFromCents');
		$t->assertContains("number_format(\$amountCents / 100, 2, '.', '')", $amountFormat, 'Entry CSV export should use the same decimal point format as the app');

		$dateFormat = $t->methodBody('lib/Controller/EntryController.php', 'exportDate');
		$t->assertContains("date('Y-m-d'", $dateFormat, 'Entry CSV export should use neutral ISO dates');
	},

	'Analytics endpoint summarizes visible workspace entries with personal project shares' => function(TestRunner $t): void {
		$routes = require $t->path('appinfo/routes.php');
		$routeNames = array_column($routes['routes'], 'url', 'name');
		$t->assertTrue(($routeNames['analytics#summary'] ?? null) === '/api/analytics/summary', 'Analytics route should expose /api/analytics/summary');

		$summary = $t->methodBody('lib/Controller/AnalyticsController.php', 'summary');
		$t->assertContains('authErrorResponse()', $summary, 'Analytics should check auth and workspace headers');
		$t->assertContains('$this->getWorkspaceId()', $summary, 'Analytics should use the active workspace');
		$t->assertContains('loadProjectShares($workspaceId)', $summary, 'Analytics should load project share configuration');
		$t->assertContains('buildPeriodOptions($this->loadAnalyticsEntryDates($workspaceId))', $summary, 'Analytics should expose dynamic year periods without loading all entry payloads');
		$t->assertContains('loadAnalyticsEntries($workspaceId, (int)$selectedPeriod[\'start\'], (int)$selectedPeriod[\'end\'])', $summary, 'Analytics should load personal entries only for the selected period');
		$t->assertContains('attachAnalyticsAttachmentFlags($periodEntries, $workspaceId)', $summary, 'Analytics should attach receipt flags after period filtering');
		$t->assertContains('comparisonPeriodFor($selectedPeriod)', $summary, 'Analytics should derive a matching previous period for trend comparisons');
		$t->assertContains('entriesForAnalyticsRange($workspaceId, $periodEntries, $selectedPeriod, (int)$comparisonPeriod[\'start\'], (int)$comparisonPeriod[\'end\'])', $summary, 'Analytics should reuse loaded personal entries or query a bounded comparison range');
		$t->assertContains('directionWindowsFor($selectedPeriod)', $summary, 'Analytics should derive recent direction windows for visible trend badges');
		$t->assertContains('entriesForAnalyticsRange($workspaceId, $periodEntries, $selectedPeriod, (int)$directionWindows[\'recentStart\'], (int)$directionWindows[\'recentEnd\'])', $summary, 'Analytics should reuse loaded personal entries or query a bounded recent range');
		$t->assertContains('entriesForAnalyticsRange($workspaceId, $periodEntries, $selectedPeriod, (int)$directionWindows[\'baselineStart\'], (int)$directionWindows[\'baselineEnd\'])', $summary, 'Analytics should reuse loaded personal entries or query a bounded baseline range');
		$t->assertContains('previousFullMonthPeriodFor($selectedPeriod)', $summary, 'Analytics should load current-month comparison data with an explicit previous-month range');
		$t->assertContains('buildProjection(', $summary, 'Analytics should include a projection section');
		$t->assertContains('$projection = $this->buildProjection($periodEntries, $selectedPeriod, $summary)', $summary, 'Analytics should calculate projections once');
		$t->assertContains("'availableForecast' => \$this->buildAvailableForecast(\$selectedPeriod, \$summary, \$projection)", $summary, 'Analytics should include an available-money forecast');
		$t->assertContains('buildBreakdowns($periodEntries, $comparisonEntries, $directionRecentEntries, $directionBaselineEntries)', $summary, 'Analytics should include grouped breakdowns with trend comparisons and recent direction');
		$t->assertContains('buildCategoryDrilldowns($periodEntries, $selectedPeriod, $comparisonEntries, $directionRecentEntries, $directionBaselineEntries)', $summary, 'Analytics should include category drilldowns with a selected-period series');
		$t->assertContains('buildPaymentPartnerDrilldowns($periodEntries, $selectedPeriod, $comparisonEntries, $directionRecentEntries, $directionBaselineEntries)', $summary, 'Analytics should include payment-partner drilldowns with a selected-period series');
		$t->assertContains('buildTagDrilldowns($periodEntries, $selectedPeriod, $comparisonEntries, $directionRecentEntries, $directionBaselineEntries)', $summary, 'Analytics should include Kennzeichen drilldowns with trend comparisons, recent direction, and a selected-period series');
		$t->assertContains('buildHashtagDrilldowns($periodEntries, $selectedPeriod, $comparisonEntries, $directionRecentEntries, $directionBaselineEntries)', $summary, 'Analytics should include free #tag drilldowns with trend comparisons, recent direction, and a selected-period series');
		$t->assertContains('buildProjectDrilldowns($periodEntries, $selectedPeriod, $comparisonEntries, $directionRecentEntries, $directionBaselineEntries)', $summary, 'Analytics should include area drilldowns with a selected-period series');
		$t->assertContains('buildOutliers($periodEntries)', $summary, 'Analytics should include high amount detection');
		$t->assertContains('loadSharedProjectEntries($workspaceId, $sharesByProject', $summary, 'Analytics should load shared Bereich entries independently from personal totals');
		$t->assertContains('buildSharedProjects($sharedProjectEntries, $sharesByProject)', $summary, 'Analytics should include compact shared Bereich summaries');
		$t->assertContains('loadUpcomingEntries($workspaceId, $sharesByProject)', $summary, 'Analytics should load reminders and planned payments separately');
		$t->assertContains('buildUpcoming($upcomingEntries)', $summary, 'Analytics should include active reminders and planned payments');
		$t->assertContains("'receiptChecks' => \$this->receiptsEnabled() ? \$this->buildReceiptChecks(\$periodEntries) : []", $summary, 'Analytics should expose missing-receipt checks when receipts are enabled');
		$t->assertContains('BudgetSnapshotService', $t->read('lib/Controller/AnalyticsController.php'), 'Analytics should inject budget snapshots');
		$t->assertContains('HashtagService', $t->read('lib/Controller/AnalyticsController.php'), 'Analytics should inject free hashtag service');
		$t->assertNotContains('ICacheFactory', $t->read('lib/Controller/AnalyticsController.php'), 'Analytics should not return stale cached summaries');
		$t->assertNotContains('readAnalyticsCache(', $summary, 'Analytics should compute live summaries');
		$t->assertNotContains('cacheAnalyticsResponse(', $summary, 'Analytics should compute live summaries');
		$t->assertContains('budgetHistory', $summary, 'Analytics should expose budget goal history snapshots');
		$t->assertContains('budgetSnapshotService->history', $summary, 'Analytics should load budget history for the selected range');

		$attachmentFlags = $t->methodBody('lib/Controller/AnalyticsController.php', 'attachAnalyticsAttachmentFlags');
		$t->assertContains("'cobudget_entry_attachments'", $attachmentFlags, 'Analytics receipt checks should read entry attachment rows');
		$t->assertContains('IQueryBuilder::PARAM_INT_ARRAY', $attachmentFlags, 'Analytics receipt checks should use typed array parameters for attachment lookups');
		$t->assertContains("'hasAttachment'", $attachmentFlags, 'Analytics receipt checks should mark entries with files');
		$t->assertContains("'attachmentCount'", $attachmentFlags, 'Analytics receipt checks should expose attachment counts internally');

		$receiptChecks = $t->methodBody('lib/Controller/AnalyticsController.php', 'buildReceiptChecks');
		$t->assertContains("'taxRelevantMissingReceipt'", $receiptChecks, 'Analytics should detect tax-relevant entries without receipts');
		$t->assertContains("'reviewMissingReceipt'", $receiptChecks, 'Analytics should detect review entries without receipts');
		$t->assertContains("!empty(\$entry['hasAttachment'])", $receiptChecks, 'Analytics missing-receipt checks should ignore entries with files');

		$breakdowns = $t->methodBody('lib/Controller/AnalyticsController.php', 'buildBreakdowns');
		$t->assertContains("'tags'", $breakdowns, 'Analytics breakdowns should include Kennzeichen');
		$t->assertContains("'hashtags'", $breakdowns, 'Analytics breakdowns should include free #tags from descriptions');
		$t->assertContains('buildTagBreakdown($entries, \'expense\', $comparisonEntries, $directionRecentEntries, $directionBaselineEntries)', $breakdowns, 'Analytics should aggregate expense Kennzeichen with trend comparisons and direction windows');
		$t->assertContains('buildTagBreakdown($entries, \'income\', $comparisonEntries, $directionRecentEntries, $directionBaselineEntries)', $breakdowns, 'Analytics should aggregate income Kennzeichen with trend comparisons and direction windows');
		$t->assertContains('buildHashtagBreakdown($entries, \'expense\', $comparisonEntries, $directionRecentEntries, $directionBaselineEntries)', $breakdowns, 'Analytics should aggregate expense #tags with trend comparisons and direction windows');
		$t->assertContains('buildHashtagBreakdown($entries, \'income\', $comparisonEntries, $directionRecentEntries, $directionBaselineEntries)', $breakdowns, 'Analytics should aggregate income #tags with trend comparisons and direction windows');

		$tagBreakdown = $t->methodBody('lib/Controller/AnalyticsController.php', 'buildTagBreakdown');
		$t->assertContains('buildTagBreakdownRows($entries, $type)', $tagBreakdown, 'Analytics Kennzeichen breakdown should use reusable row aggregation');
		$t->assertContains('withBreakdownTrends($rows, $comparisonRows, $directionRecentRows, $directionBaselineRows, $type)', $tagBreakdown, 'Analytics Kennzeichen breakdown should attach recent direction and comparison metadata');

		$tagBreakdownRows = $t->methodBody('lib/Controller/AnalyticsController.php', 'buildTagBreakdownRows');
		$t->assertContains('self::TAG_LABELS[$key]', $tagBreakdownRows, 'Analytics Kennzeichen breakdown should use stable labels');
		$t->assertContains('$entry[\'personalCents\']', $tagBreakdownRows, 'Analytics Kennzeichen breakdown should use the personal share');

		$hashtagBreakdown = $t->methodBody('lib/Controller/AnalyticsController.php', 'buildHashtagBreakdown');
		$t->assertContains('buildHashtagBreakdownRows($entries, $type)', $hashtagBreakdown, 'Analytics #tag breakdown should use reusable row aggregation');
		$t->assertContains('withBreakdownTrends($rows, $comparisonRows, $directionRecentRows, $directionBaselineRows, $type)', $hashtagBreakdown, 'Analytics #tag breakdown should attach recent direction and comparison metadata');
		$t->assertContains('withRestBucket($rows, 8)', $hashtagBreakdown, 'Analytics #tag breakdown should collapse long tails');

		$hashtagBreakdownRows = $t->methodBody('lib/Controller/AnalyticsController.php', 'buildHashtagBreakdownRows');
		$t->assertContains('$entry[\'hashtags\']', $hashtagBreakdownRows, 'Analytics #tag breakdown should read parsed hashtags from entries');
		$t->assertContains("'name' => '#' . \$name", $hashtagBreakdownRows, 'Analytics #tag breakdown should expose names with a visible hash prefix');
		$t->assertContains('$entry[\'personalCents\']', $hashtagBreakdownRows, 'Analytics #tag breakdown should use the personal share');

		$normalizeEntry = $t->methodBody('lib/Controller/AnalyticsController.php', 'normalizeAnalyticsEntry');
		$t->assertContains('$categoryName === \'\' ? null', $normalizeEntry, 'Analytics should treat orphaned category ids without a joined name as uncategorized');
		$t->assertContains('$paymentPartnerName === \'\' ? null', $normalizeEntry, 'Analytics should treat orphaned contact ids without a joined name as unset');
		$t->assertContains('$projectName === \'\' ? null', $normalizeEntry, 'Analytics should treat orphaned Bereich ids without a joined name as personal');

		$breakdownRows = $t->methodBody('lib/Controller/AnalyticsController.php', 'buildBreakdownRows');
		$t->assertContains('$id = null;', $breakdownRows, 'Analytics fallback rows should collapse into one technical none bucket');
		$t->assertContains('$key = $this->breakdownEntryKey($entry, $idKey, $nameKey)', $breakdownRows, 'Analytics breakdowns should use one grouping key for rows and drilldowns');

		$filterBreakdownEntries = $t->methodBody('lib/Controller/AnalyticsController.php', 'filterBreakdownEntries');
		$t->assertContains('breakdownEntryKey($entry, $idKey, $nameKey) === $key', $filterBreakdownEntries, 'Analytics drilldowns should use the same grouping key as the visible rows');

		$breakdownEntryKey = $t->methodBody('lib/Controller/AnalyticsController.php', 'breakdownEntryKey');
		$t->assertContains("return 'none'", $breakdownEntryKey, 'Analytics entry keys should collapse missing visible names into one bucket');
		$t->assertContains('breakdownKey($entry[$idKey] ?? null)', $breakdownEntryKey, 'Analytics should keep Bereich breakdowns ID-based');

		$normalizeBreakdownName = $t->methodBody('lib/Controller/AnalyticsController.php', 'normalizeBreakdownName');
		$t->assertContains("preg_replace('/\\s+/u'", $normalizeBreakdownName, 'Analytics should normalize duplicate names before grouping');

		$breakdownKey = $t->methodBody('lib/Controller/AnalyticsController.php', 'breakdownKey');
		$t->assertContains("return 'none'", $breakdownKey, 'Analytics breakdown keys should use one stable bucket for missing values');
		$t->assertContains('(int)$id <= 0', $breakdownKey, 'Analytics breakdown keys should normalize zero-like ids');

		$trend = $t->methodBody('lib/Controller/AnalyticsController.php', 'breakdownTrend');
		$t->assertContains('$absoluteDeltaCents < 1000 || $absoluteDeltaPercent < 15', $trend, 'Analytics trend comparisons should hide tiny changes');
		$t->assertContains('$absoluteDeltaCents >= 2500 && $absoluteDeltaPercent >= 30', $trend, 'Analytics trend comparisons should distinguish strong changes');
		$t->assertContains('formatBreakdownTrend', $trend, 'Analytics trend comparisons should expose compact trend metadata');

		$directionWindows = $t->methodBody('lib/Controller/AnalyticsController.php', 'directionWindowsFor');
		$t->assertContains("if (\$key === 'current-month' || \$kind === 'month')", $directionWindows, 'Analytics direction should use a short recent window for month periods');
		$t->assertContains("if (\$key === 'current-year' || \$kind === 'last-12-months')", $directionWindows, 'Analytics direction should use recent months for year-like periods');
		$t->assertContains("strtotime('+6 months', \$start)", $directionWindows, 'Analytics direction should compare half-years for completed year periods');

		$comparisonPeriod = $t->methodBody('lib/Controller/AnalyticsController.php', 'comparisonPeriodFor');
		$t->assertContains("if (\$kind === 'month')", $comparisonPeriod, 'Analytics should compare the previous month with the month before it');
		$t->assertContains("'end' => \$start", $comparisonPeriod, 'Completed-month comparisons should end exactly where the selected month begins');

		$availableForecast = $t->methodBody('lib/Controller/AnalyticsController.php', 'buildAvailableForecast');
		$t->assertContains("\$key !== 'current-year' && \$kind !== 'current-month'", $availableForecast, 'Analytics available forecast should only show for active current periods');
		$t->assertContains("'forecastCents'", $availableForecast, 'Analytics available forecast should expose the expected end balance');
		$t->assertContains("'remainingChangeCents'", $availableForecast, 'Analytics available forecast should expose the remaining change from today');
		$t->assertContains("'rangeLowCents'", $availableForecast, 'Analytics available forecast should expose a cautious low range');
		$t->assertContains("'rangeHighCents'", $availableForecast, 'Analytics available forecast should expose a cautious high range');
		$t->assertContains("'confidenceLabel'", $availableForecast, 'Analytics available forecast should explain the data basis');

		$withTrends = $t->methodBody('lib/Controller/AnalyticsController.php', 'withBreakdownTrends');
		$t->assertContains('$row[\'trend\'] = $trend', $withTrends, 'Analytics visible trend should represent the recent direction');
		$t->assertContains('$row[\'comparison\'] = $comparison', $withTrends, 'Analytics tooltip should retain the previous-period comparison');

		$categoryDrilldowns = $t->methodBody('lib/Controller/AnalyticsController.php', 'buildCategoryDrilldowns');
		$t->assertContains("'series' => \$this->buildSeries(\$categoryEntries, \$period)", $categoryDrilldowns, 'Analytics category drilldowns should expose daily or monthly period values');

		$paymentPartnerDrilldowns = $t->methodBody('lib/Controller/AnalyticsController.php', 'buildPaymentPartnerDrilldowns');
		$t->assertContains("'series' => \$this->buildSeries(\$paymentPartnerEntries, \$period)", $paymentPartnerDrilldowns, 'Analytics payment-partner drilldowns should expose daily or monthly period values');

		$tagDrilldowns = $t->methodBody('lib/Controller/AnalyticsController.php', 'buildTagDrilldowns');
		$t->assertContains("'series' => \$this->buildSeries(\$tagEntries, \$period)", $tagDrilldowns, 'Analytics Kennzeichen drilldowns should expose daily or monthly period values');
		$t->assertContains("'categories' => \$this->buildBreakdown", $tagDrilldowns, 'Analytics Kennzeichen drilldowns should include category details');
		$t->assertContains("'paymentPartners' => \$this->buildBreakdown", $tagDrilldowns, 'Analytics Kennzeichen drilldowns should include contact details');
		$t->assertContains("'hashtags' => \$this->buildHashtagBreakdown", $tagDrilldowns, 'Analytics Kennzeichen drilldowns should include free #tag details');
		$t->assertContains("'projects' => \$this->buildBreakdown", $tagDrilldowns, 'Analytics Kennzeichen drilldowns should include Bereich details');

		$hashtagDrilldowns = $t->methodBody('lib/Controller/AnalyticsController.php', 'buildHashtagDrilldowns');
		$t->assertContains("'series' => \$this->buildSeries(\$hashtagEntries, \$period)", $hashtagDrilldowns, 'Analytics #tag drilldowns should expose daily or monthly period values');
		$t->assertContains('filterHashtagEntries', $hashtagDrilldowns, 'Analytics #tag drilldowns should filter entries by the selected #tag');
		$t->assertContains("'categories' => \$this->buildBreakdown", $hashtagDrilldowns, 'Analytics #tag drilldowns should include category details');
		$t->assertContains("'paymentPartners' => \$this->buildBreakdown", $hashtagDrilldowns, 'Analytics #tag drilldowns should include payment partner details');
		$t->assertContains("'tags' => \$this->buildTagBreakdown", $hashtagDrilldowns, 'Analytics #tag drilldowns should include label details');
		$t->assertContains("'projects' => \$this->buildBreakdown", $hashtagDrilldowns, 'Analytics #tag drilldowns should include Bereich details');

		$projectDrilldowns = $t->methodBody('lib/Controller/AnalyticsController.php', 'buildProjectDrilldowns');
		$t->assertContains("'series' => \$this->buildSeries(\$projectEntries, \$period)", $projectDrilldowns, 'Analytics area drilldowns should expose daily or monthly period values');

		$loadEntries = $t->methodBody('lib/Controller/AnalyticsController.php', 'loadAnalyticsEntries');
		$t->assertContains('attachHashtagsToEntries($entries)', $loadEntries, 'Analytics entries should be enriched with free #tags before summary aggregation');
		$t->assertContains("eq('e.workspace_id'", $loadEntries, 'Analytics entries should be workspace-scoped');
		$t->assertContains("lte('e.date'", $loadEntries, 'Analytics should ignore future-planned entries');
		$t->assertContains("gte('e.date'", $loadEntries, 'Analytics entries should support bounded period start queries');
		$t->assertContains("lt('e.date'", $loadEntries, 'Analytics entries should support bounded period end queries');
		$t->assertContains("eq('e.entry_kind'", $loadEntries, 'Analytics should count only materialized personal payments');
		$t->assertContains("eq('e.user_id'", $loadEntries, 'Analytics personal payments should belong to the current user');
		$t->assertNotContains("cobudget_members", $loadEntries, 'Analytics totals must not count shared source payments through membership');
		$t->assertContains("'e.is_settled'", $loadEntries, 'Analytics should expose settlement state for shared Bereich summaries');
		$t->assertContains("'e.split_user_id'", $loadEntries, 'Analytics entries should expose explicit single-user split targets');

		$entriesForRange = $t->methodBody('lib/Controller/AnalyticsController.php', 'entriesForAnalyticsRange');
		$t->assertContains('filterEntriesByRange($loadedEntries, $start, $end)', $entriesForRange, 'Analytics should avoid duplicate DB reads when a range is inside already loaded entries');
		$t->assertContains('loadAnalyticsEntries($workspaceId, $start, $end)', $entriesForRange, 'Analytics should query bounded personal ranges when extra data is needed');

		$loadShared = $t->methodBody('lib/Controller/AnalyticsController.php', 'loadSharedProjectEntries');
		$t->assertContains("eq('e.type'", $loadShared, 'Shared Bereich analytics should load expenses only');
		$t->assertContains("gte('e.date'", $loadShared, 'Shared Bereich analytics should respect the selected period start');
		$t->assertContains("lt('e.date'", $loadShared, 'Shared Bereich analytics should respect the selected period end');
		$t->assertContains('storedOrCalculatedShareCents($row', $loadShared, 'Shared Bereich analytics should prefer the stored current-user share even when it is zero');
		$t->assertContains("'e.split_user_id'", $loadShared, 'Shared Bereich analytics should expose explicit single-user split targets');
		$t->assertContains("eq('m.personal_workspace_id'", $loadShared, 'Shared collaboration analytics should stay in the members active personal workspace');

		$sharedProjects = $t->methodBody('lib/Controller/AnalyticsController.php', 'buildSharedProjects');
		$t->assertContains("(\$entry['type'] ?? '') !== 'expense'", $sharedProjects, 'Shared Bereich analytics should focus on expenses paid in shared areas');
		$t->assertContains('count($sharesByProject[$projectId] ?? []) < 2', $sharedProjects, 'Shared Bereich analytics should only include areas with multiple members');
		$t->assertContains("'totalPaidCents'", $sharedProjects, 'Shared Bereich analytics should expose total paid');
		$t->assertContains("'personalShareCents'", $sharedProjects, 'Shared Bereich analytics should expose the current user share');
		$t->assertContains("'currentUserPaidCents'", $sharedProjects, 'Shared Bereich analytics should expose how much the current user paid');
		$t->assertContains("'currentUserBalanceCents'", $sharedProjects, 'Shared Bereich analytics should expose the current user settlement balance');
		$t->assertContains("'openCents'", $sharedProjects, 'Shared Bereich analytics should expose open totals');
		$t->assertContains("'settledCents'", $sharedProjects, 'Shared Bereich analytics should expose settled totals');
		$t->assertContains("'members'", $sharedProjects, 'Shared Bereich analytics should expose who paid how much');

		$personalCents = $t->methodBody('lib/Controller/AnalyticsController.php', 'entryPersonalCents');
		$t->assertContains('storedOrCalculatedShareCents(', $personalCents, 'Analytics should prefer stored payment allocations and retain the legacy split fallback');
		$t->assertContains("(string)(\$entry['user_id'] ?? '') === (string)\$this->userId", $personalCents, 'Analytics should only count personal entries for the current user');

		$upcoming = $t->methodBody('lib/Controller/AnalyticsController.php', 'loadUpcomingEntries');
		$t->assertContains("gt('e.date'", $upcoming, 'Analytics upcoming entries should include future-dated payments');
		$t->assertContains("isNotNull('e.recurrence_next_date')", $upcoming, 'Analytics upcoming entries should include recurring next dates');
		$t->assertContains("isNotNull('e.reminder_date')", $upcoming, 'Analytics upcoming entries should include reminders');
		$t->assertContains("eq('e.reminder_notified'", $upcoming, 'Analytics upcoming reminders should be active only');
		$t->assertContains("isNull('e.source_entry_id')", $upcoming, 'Analytics upcoming entries should exclude linked personal projections');
		$t->assertContains("eq('e.entry_kind', \$qb->createNamedParameter('shared'))", $upcoming, 'Analytics upcoming entries should derive shared recurrences from their shared source');
		$t->assertContains("eq('m.personal_workspace_id'", $upcoming, 'Shared upcoming entries should be scoped through the members personal workspace');
		$t->assertContains("gt('future_share.amount_cents'", $upcoming, 'A zero-percent shared allocation should not appear as a planned personal payment');

		$periods = $t->methodBody('lib/Controller/AnalyticsController.php', 'buildPeriodOptions');
		$t->assertContains("'current-year'", $periods, 'Analytics should include current year period first');
		$t->assertContains("'current-month'", $periods, 'Analytics should include current month period');
		$t->assertContains("'last-month'", $periods, 'Analytics should include the previous month period');
		$t->assertContains("'last-12-months'", $periods, 'Analytics should include last 12 months period');
		$t->assertContains("'last-year'", $periods, 'Analytics should include the previous year period');
		$t->assertContains('in_array((int)$year, [$currentYear, $lastYear], true)', $periods, 'Analytics should not duplicate current or previous year in numeric year options');
		$t->assertContains("'year:' . \$year", $periods, 'Analytics should include years with bookings');

		$resolvePeriod = $t->methodBody('lib/Controller/AnalyticsController.php', 'resolvePeriod');
		$t->assertContains("\$period = 'current-year'", $resolvePeriod, 'Analytics should fall back to current year');
		$t->assertContains("'label' => \$this->l10n->t('Current year')", $resolvePeriod, 'Analytics current year period should use a clear label');
		$t->assertContains("if (\$period === 'last-month')", $resolvePeriod, 'Analytics should resolve the previous calendar month');
		$t->assertContains("'label' => \$this->l10n->t('Last month')", $resolvePeriod, 'Analytics previous month should use a clear label');
		$t->assertContains("if (\$period === 'last-year')", $resolvePeriod, 'Analytics should resolve the previous calendar year');
		$t->assertContains("'label' => \$this->l10n->t('Last year')", $resolvePeriod, 'Analytics previous year should use a clear label');

		$summarize = $t->methodBody('lib/Controller/AnalyticsController.php', 'summarizeEntries');
		$t->assertContains('completedMonthsForAverage($period)', $summarize, 'Analytics monthly averages should use completed months only');
		$t->assertContains('$currentMonthStart', $summarize, 'Analytics monthly averages should exclude the current partial month');
		$t->assertContains("'averageIncomePerWeekCents'", $summarize, 'Analytics summary should expose income average per week');
		$t->assertContains("'averageExpensePerWeekCents'", $summarize, 'Analytics summary should expose expense average per week');
		$t->assertContains("'averageIncomePerDayCents'", $summarize, 'Analytics summary should expose income average per day');
		$t->assertContains("'averageExpensePerDayCents'", $summarize, 'Analytics summary should expose expense average per day');
		$t->assertContains("'averageMonthCount'", $summarize, 'Analytics summary should expose the completed month divisor');
		$t->assertContains("'averageDayCount'", $summarize, 'Analytics summary should expose the elapsed day divisor');

		$completedMonths = $t->methodBody('lib/Controller/AnalyticsController.php', 'completedMonthsForAverage');
		$t->assertContains('min($end, $currentMonthStart)', $completedMonths, 'Analytics should cap monthly averages before the current month');
		$t->assertContains('return $months', $completedMonths, 'Analytics should count completed months for average calculations');
	},

	'Initial migration includes tax relevant labels for entries' => function(TestRunner $t): void {
		$migration = $t->read('lib/Migration/Version000001Date20260713000000.php');
		$t->assertContains("'cobudget_entries'", $migration, 'Initial migration should create entries');
		$t->assertNotContains("'cobudget_templates'", $migration, 'Fresh installs should not create the removed templates table');
		$t->assertContains("'is_tax_relevant'", $migration, 'Initial migration should add is_tax_relevant');
	},

	'Category, paymentPartner, and project lookups include recent six-month usage counts' => function(TestRunner $t): void {
		$usage = $t->methodBody('lib/Controller/WorkspaceAwareTrait.php', 'addRecentUsageCounts');
		$t->assertContains("modify('-6 months')", $usage, 'Recent usage should use a six-month window');
		$t->assertContains("from('cobudget_entries', 'e')", $usage, 'Recent usage should count entries');
		$t->assertContains("eq('e.user_id'", $usage, 'Recent usage should be user-specific');
		$t->assertContains("eq('e.workspace_id'", $usage, 'Recent usage should be workspace-specific');
		$t->assertContains("'project_id'", $usage, 'Recent usage should allow project_id');
		$t->assertContains('recent_usage_count', $usage, 'Recent usage should expose recent_usage_count');

		$projectFile = $t->read('lib/Controller/ProjectController.php');
		$t->assertContains('public function index(bool $includeUsage = false): DataResponse', $projectFile, 'Project index should gate usage counts behind includeUsage');
		$t->assertContains('public function updatePaymentFormVisibility(int $id, bool $showInPaymentForm = true): DataResponse', $projectFile, 'ProjectController should expose updatePaymentFormVisibility');
		$projectIndex = $t->methodBody('lib/Controller/ProjectController.php', 'index');
		$t->assertContains('if ($includeUsage)', $projectIndex, 'Project index should guard usage query with includeUsage');
		$t->assertContains("addRecentUsageCounts(\$projects, 'project_id', \$workspaceId)", $projectIndex, 'Project index should include recent area usage counts when requested');
		$t->assertContains("'m.show_in_payment_form'", $projectIndex, 'Project index should return per-member payment-form visibility');

		$routes = $t->read('appinfo/routes.php');
		$t->assertContains("'project#updatePaymentFormVisibility'", $routes, 'Routes should register payment-form visibility action');
		$t->assertContains("'/api/projects/{id}/payment-form-visibility'", $routes, 'Routes should expose payment-form visibility endpoint');

		$migration = $t->read('lib/Migration/Version000028Date20261216000000.php');
		$t->assertContains("'cobudget_members'", $migration, 'Migration 28 should update cobudget_members');
		$t->assertContains("'show_in_payment_form'", $migration, 'Migration 28 should add show_in_payment_form column');

		$categoryIndex = $t->methodBody('lib/Controller/CategoryController.php', 'index');
		$t->assertContains("addRecentUsageCounts(array_values(\$filtered), 'category_id', \$this->getWorkspaceId(), \$includeLabelUsage)", $categoryIndex, 'Category lookup should include recent usage counts');

		$paymentPartnerIndex = $t->methodBody('lib/Controller/PaymentPartnerController.php', 'index');
		$t->assertContains("addRecentUsageCounts(array_values(\$filtered), 'payment_partner_id', \$this->getWorkspaceId(), \$includeLabelUsage)", $paymentPartnerIndex, 'PaymentPartner lookup should include recent usage counts');

		$dashboardCategories = $t->methodBody('lib/Controller/EntryController.php', 'fetchDashboardCategories');
		$t->assertContains("addRecentUsageCounts(\$categories, 'category_id', \$workspaceId)", $dashboardCategories, 'Dashboard category lookups should include recent usage counts');

		$dashboardPaymentPartners = $t->methodBody('lib/Controller/EntryController.php', 'fetchDashboardPaymentPartners');
		$t->assertContains("addRecentUsageCounts(\$paymentPartners, 'payment_partner_id', \$workspaceId)", $dashboardPaymentPartners, 'Dashboard paymentPartner lookups should include recent usage counts');
	},

	'Performance migration adds compound indexes and dashboard bulk loads project data' => function(TestRunner $t): void {
		$migration = $t->read('lib/Migration/Version000001Date20260713000000.php');
		foreach ([
			'cb_ent_ws_date_id',
			'cb_ent_ws_type_dt',
			'cb_ent_ws_pr_set_dt',
			'cb_ent_ws_user_dt',
			'cb_ent_ws_cat_dt',
			'cb_ent_ws_pp_dt',
			'cb_ent_ws_recur',
			'cb_ent_ws_remind',
			'cb_mem_user_proj',
			'cb_mem_proj_user',
			'cb_proj_ws_arch',
			'cb_cat_ws_type_user',
			'cb_pp_ws_type_user',
			'cb_att_ws_entry',
			'cb_set_ws_proj_time',
			'cb_budget_ws_user_upd',
		] as $indexName) {
			$t->assertContains($indexName, $migration, 'Performance migration should add compound index ' . $indexName);
		}
		$t->assertContains('addIndexIfMissing', $migration, 'Initial migration index setup should be safe to rerun');
		$t->assertContains("addUniqueIndex(['project_id', 'user_id'], 'cb_mem_proj_user')", $migration, 'Fresh installs should prevent duplicate area memberships');

		$dashboardProjects = $t->methodBody('lib/Controller/EntryController.php', 'fetchDashboardProjects');
		$t->assertContains('fetchProjectMembersByProjectIds($projectIds)', $dashboardProjects, 'Dashboard projects should bulk-load members');
		$t->assertContains('fetchOpenSharedEntriesByProjectIds($projectIds)', $dashboardProjects, 'Dashboard projects should bulk-load open shared source payments');
		$t->assertNotContains("from('cobudget_entries')", $dashboardProjects, 'Dashboard project loop should not query entries per project');
		$t->assertNotContains("from('cobudget_members')", $dashboardProjects, 'Dashboard project loop should not query members per project');

		$bulkMembers = $t->methodBody('lib/Controller/EntryController.php', 'fetchProjectMembersByProjectIds');
		$t->assertContains('PARAM_INT_ARRAY', $bulkMembers, 'Bulk project member lookup should use integer array parameters');
		$t->assertContains('array_chunk($projectIds, 500)', $bulkMembers, 'Bulk project member lookup should chunk large project sets');

		$bulkEntries = $t->methodBody('lib/Controller/EntryController.php', 'fetchOpenSharedEntriesByProjectIds');
		$t->assertContains('PARAM_INT_ARRAY', $bulkEntries, 'Bulk project entry lookup should use integer array parameters');
		$t->assertContains("in('project_id'", $bulkEntries, 'Bulk shared project entry lookup should be scoped by visible project ids');
		$t->assertNotContains("eq('workspace_id'", $bulkEntries, 'Bulk shared project entry lookup must not hide member-visible projects from other workspaces');
		$t->assertNotContains("eq('type'", $bulkEntries, 'Bulk project balance lookup should include both shared expenses and shared income');
		$t->assertContains("eq('is_settled'", $bulkEntries, 'Bulk project entry lookup should only load open entries');
	},

	'Description hashtags are synced, filtered, exported and cleaned up' => function(TestRunner $t): void {
		$migration = $t->read('lib/Migration/Version000001Date20260713000000.php');
		foreach ([
			"'cobudget_hashtags'",
			"'cobudget_entry_hashtags'",
			'cb_hash_ws_name',
			'cb_ehash_entry_hash',
			'workspace_id',
			'normalized_name',
			'display_name',
			'hashtag_id',
		] as $needle) {
			$t->assertContains($needle, $migration, 'Initial migration should include hashtag schema item ' . $needle);
		}

		$service = $t->read('lib/Service/HashtagService.php');
		foreach ([
			'extractFromText',
			'syncEntryHashtags',
			'deleteEntryHashtags',
			'deleteHashtagsForEntries',
			'deleteWorkspaceHashtags',
			'attachHashtagsToEntries',
			'fetchVisibleHashtagsForUser',
			'cleanupUnusedHashtags',
		] as $needle) {
			$t->assertContains($needle, $service, 'HashtagService should provide ' . $needle);
		}
		$t->assertContains("delete('cobudget_entry_hashtags')", $service, 'HashtagService should delete old entry links before syncing edited descriptions');
		$t->assertContains("delete('cobudget_hashtags')", $service, 'HashtagService should remove unused hashtag rows');
		$t->assertContains('entryHashtagUsageCount($id)', $service, 'HashtagService should keep hashtag rows while other entries still use them');
		$t->assertContains("eq('eh.workspace_id', 'h.workspace_id')", $service, 'Visible hashtag lookup should keep link rows workspace-scoped');
		$t->assertContains("eq('e.workspace_id', 'h.workspace_id')", $service, 'Visible hashtag lookup should keep entry rows workspace-scoped');

		$entry = $t->read('lib/Controller/EntryController.php');
		$t->assertContains('syncEntryHashtags($id, $workspaceId', $entry, 'Entry creates and updates should resync description hashtags');
		$t->assertContains('deleteHashtagsForEntries($entryIds)', $entry, 'Entry deletes should remove hashtag links for the complete payment graph');
		$t->assertContains('attachHashtagsToEntries($entries)', $entry, 'Entry payloads should include hashtags');
		$t->assertContains('fetchVisibleHashtagsForUser($workspaceId', $entry, 'Entry list lookups should include visible hashtag filters');
		$t->assertContains('exportHashtagLabels($entry)', $entry, 'CSV export should include hashtag labels');
		$t->assertContains('hashtag_filter.workspace_id', $entry, 'Hashtag filters should stay workspace-scoped');

			$backup = $t->read('lib/Service/BackupService.php');
			$t->assertContains("'cobudget_hashtags'", $backup, 'BackupService should export hashtags');
			$t->assertContains("'cobudget_entry_hashtags'", $backup, 'BackupService should export hashtag links');
			$t->assertContains("'restore_supported' => true", $backup, 'Personal exports should advertise the guarded empty-state import');
			$t->assertContains("'restore_mode' => 'empty_personal_import'", $backup, 'Personal exports should document the empty-state restore mode');

		$reset = $t->read('lib/Service/UserResetService.php');
		$t->assertContains('deleteHashtagsForEntries', $reset, 'User reset should clean hashtag links for deleted entries');
		$t->assertContains('deleteWorkspaceHashtags', $reset, 'User reset should clean workspace hashtags');

		$cron = $t->read('lib/Service/RecurringPaymentService.php');
		$t->assertContains('syncEntryHashtags($newEntryId', $cron, 'Recurring entries should copy description hashtags to the generated entry');
	},

	'Project operations enforce membership or owner visibility and keep critical actions transactional' => function(TestRunner $t): void {
		foreach (['create', 'settle'] as $method) {
			$body = $t->methodBody('lib/Controller/ProjectController.php', $method);
			$t->assertContains('beginTransaction()', $body, 'Project ' . $method . ' should start a transaction');
			$t->assertContains('commit()', $body, 'Project ' . $method . ' should commit transaction');
			$t->assertContains('rollBack()', $body, 'Project ' . $method . ' should roll back transaction');
		}

		foreach (['update', 'destroy', 'archive', 'unarchive', 'show', 'addMember', 'removeMember', 'transferOwnership', 'settle'] as $method) {
			$body = $t->methodBody('lib/Controller/ProjectController.php', $method);
			$hasGuard = strpos($body, 'projectMemberInActiveWorkspace(') !== false
				|| strpos($body, 'projectOwnerInActiveWorkspace(') !== false
				|| strpos($body, 'projectVisibleForCurrentUser(') !== false
				|| strpos($body, 'projectOwnerForCurrentUser(') !== false
				|| strpos($body, 'requireProjectOwner(') !== false;
			$t->assertTrue($hasGuard, 'Project ' . $method . ' should verify membership/ownership visibility');
		}

		foreach (['destroy', 'archive', 'unarchive', 'addMember', 'removeMember', 'updateShares', 'transferOwnership', 'settle'] as $method) {
			$body = $t->methodBody('lib/Controller/ProjectController.php', $method);
			$t->assertContains('requireProjectOwner($id)', $body, 'Project ' . $method . ' should require the area creator');
		}
		$update = $t->methodBody('lib/Controller/ProjectController.php', 'update');
		$t->assertContains('projectOwnerForCurrentUser($id)', $update, 'Project update should require the area creator');
		$destroy = $t->methodBody('lib/Controller/ProjectController.php', 'destroy');
		$t->assertContains('projectHasPayments($id)', $destroy, 'Project delete should reject areas that still contain payments');
		$t->assertContains('projectHasLifecycleHistory($id)', $destroy, 'Project delete should reject areas with settlement or audit history');
		$t->assertContains('budgetGoalsReferenceProject($id, $workspaceId, $categoryIds)', $destroy, 'Project delete should reject referenced budget criteria');
		$t->assertContains("delete('cobudget_projects')", $destroy, 'A genuinely empty project should be permanently removed');
		$t->assertNotContains("set('is_archived'", $destroy, 'Permanent deletion must remain distinct from archive');

		foreach (['show', 'settlements'] as $method) {
			$body = $t->methodBody('lib/Controller/ProjectController.php', $method);
			$t->assertContains('projectVisibleForCurrentUser($id)', $body, 'Project ' . $method . ' should remain readable for area members');
		}

		$settle = $t->methodBody('lib/Controller/ProjectController.php', 'settle');
		$t->assertContains("update('cobudget_entries')", $settle, 'Project settle should update entries');
		$t->assertContains('$workspaceId = (int)$project[\'workspace_id\']', $settle, 'Project settle should resolve the workspace from the owner-visible area');
		$t->assertContains("eq('is_settled'", $settle, 'Project settle should only update unsettled entries');
		$t->assertContains("set('settlement_id'", $settle, 'Project settle should link entries to a settlement snapshot');
	},

	'Area settlements store snapshots and repayment suggestions' => function(TestRunner $t): void {
		$migration = $t->read('lib/Migration/Version000001Date20260713000000.php');
		foreach ([
			"'settlement_id'",
			"'cobudget_settlements'",
			"'cobudget_settlement_balances'",
			"'cobudget_settlement_transfers'",
			"'paid_cents'",
			"'share_cents'",
			"'balance_cents'",
			"'amount_cents'",
		] as $needle) {
			$t->assertContains($needle, $migration, 'Settlement migration should include ' . $needle);
		}

		$show = $t->methodBody('lib/Controller/ProjectController.php', 'show');
		$t->assertContains("\$project['repaymentTransfers']", $show, 'Project detail response should include repayment suggestions');
		$t->assertContains("\$project['settings_actions']", $show, 'Area settings expose action eligibility after membership validation');
		$t->assertNotContains("\$project['settings_actions']", $t->methodBody('lib/Controller/ProjectController.php', 'index'), 'Action previews are scoped to the individual project detail, not the list');
		$t->assertContains('projectHasLifecycleHistory($id)', $show, 'Delete preview includes retained history');
		$t->assertContains('budgetGoalsReferenceProject($id, $workspaceId', $show, 'Delete preview includes budget references');
		$t->assertContains('projectHasOpenSharedPayments($id, $workspaceId)', $show, 'Archive preview checks open shared sources, not solo payments');

		$t->assertFalse(strpos($show, "\$project['settlements']") !== false, 'Project detail response should keep settlement history off the start page');

		$routes = require $t->path('appinfo/routes.php');
		$routeNames = array_column($routes['routes'], 'url', 'name');
		$t->assertTrue(($routeNames['project#settlements'] ?? null) === '/api/projects/{id}/settlements', 'Project settlement history route should exist');
		$t->assertTrue(($routeNames['project#settlementEntries'] ?? null) === '/api/projects/{id}/settlements/{settlementId}/entries', 'Paginated settlement payment route should exist');

		$settlements = $t->methodBody('lib/Controller/ProjectController.php', 'settlements');
		$t->assertContains('projectVisibleForCurrentUser($id)', $settlements, 'Settlement history should require project membership');
		$t->assertContains('normalizeSettlementPagination($limit, $offset)', $settlements, 'Settlement history should normalize untrusted pagination parameters');
		$t->assertContains('settlementHistory($id, $workspaceId, $limit, $offset)', $settlements, 'Settlement history endpoint should include only the requested settlement page');
		$t->assertContains("'total' => \$this->settlementCount(\$id, \$workspaceId)", $settlements, 'Settlement history endpoint should report the total settlement count');

		$settlementEntries = $t->methodBody('lib/Controller/ProjectController.php', 'settlementEntries');
		$t->assertContains('projectVisibleForCurrentUser($id)', $settlementEntries, 'Settlement payments should require area membership');
		$t->assertContains('settlementBelongsToProject($settlementId, $id, $workspaceId)', $settlementEntries, 'Settlement payments should verify their settlement belongs to the visible area');
		$t->assertContains('normalizeSettlementEntryPagination($limit, $offset)', $settlementEntries, 'Settlement payments should normalize untrusted pagination parameters');
		$t->assertContains('loadSettlementEntries($settlementId, $id, $workspaceId, $limit, $offset)', $settlementEntries, 'Settlement payments should load only their requested server-side page');

		$settle = $t->methodBody('lib/Controller/ProjectController.php', 'settle');
		$t->assertContains("insert('cobudget_settlements')", $settle, 'Settlement should create a settlement header');
		$t->assertContains("insert('cobudget_settlement_balances')", $settle, 'Settlement should store balance snapshots');
		$t->assertContains("insert('cobudget_settlement_transfers')", $settle, 'Settlement should store repayment transfers');
		$t->assertContains('unsettledProjectEntryIds($id, $workspaceId)', $settle, 'Settlement should capture the affected entry set');

		$repayments = $t->methodBody('lib/Controller/ProjectController.php', 'calculateRepaymentTransfers');
		$t->assertContains("'fromUserId'", $repayments, 'Repayment suggestions should identify the debtor');
		$t->assertContains("'toUserId'", $repayments, 'Repayment suggestions should identify the creditor');
		$t->assertContains("'amountCents'", $repayments, 'Repayment suggestions should stay in cents');

		$history = $t->methodBody('lib/Controller/ProjectController.php', 'settlementHistory');
		$t->assertContains('setMaxResults($limit)', $history, 'Settlement history should limit each page');
		$t->assertContains('setFirstResult($offset)', $history, 'Settlement history should load the requested page offset');
		$t->assertContains('loadSettlementBalances($settlementId)', $history, 'Settlement history should include balance snapshots');
		$t->assertContains('loadSettlementTransfers($settlementId)', $history, 'Settlement history should include repayment transfers');
		$t->assertFalse(strpos($history, 'loadSettlementEntries(') !== false, 'Settlement history should defer payment rows until a settlement is opened');

		$entryPage = $t->methodBody('lib/Controller/ProjectController.php', 'loadSettlementEntries');
		$t->assertContains('setMaxResults($limit)', $entryPage, 'Settlement payments should limit each page');
		$t->assertContains('setFirstResult($offset)', $entryPage, 'Settlement payments should load the requested page offset');

		$infoXml = $t->read('appinfo/info.xml');
		$packageJson = json_decode($t->read('package.json'), true);
		$packageVersion = is_array($packageJson) ? ($packageJson['version'] ?? null) : null;
		if (!$packageVersion || preg_match('/<version>([^<]+)<\/version>/', $infoXml, $versionMatch) !== 1 || $versionMatch[1] !== $packageVersion) {
			throw new \RuntimeException('appinfo/info.xml version should match package.json');
		}
	},

	'Category and paymentPartner settings stay workspace-scoped and protect in-use deletes' => function(TestRunner $t): void {
		$trait = $t->read('lib/Controller/WorkspaceAwareTrait.php');
		$t->assertContains("preg_replace('/\\s+/u'", $trait, 'Name normalization should collapse duplicate whitespace before storing and comparing');
		$t->assertContains('normalizeVisibleName($name)', $trait, 'Visible name comparisons should use normalized names');
		$t->assertContains('findGlobalNameMatches', $trait, 'Global category/paymentPartner duplicate detection should be centralized');
		$t->assertContains('firstVisibleGlobalNameMatch', $trait, 'Global duplicate detection should distinguish visible rows');
		$t->assertContains('firstHiddenGlobalNameMatch', $trait, 'Global duplicate detection should reuse hidden rows instead of inserting duplicates');

		$categorySource = $t->read('lib/Controller/CategoryController.php');
		$l10nDe = $t->read('l10n/de.js');
		$t->assertContains('DEFAULT_GLOBAL_CATEGORIES', $categorySource, 'CategoryController should define global starter categories');
		foreach ([
			'Salary' => 'Gehalt',
			'Refunds' => 'Rückerstattungen',
			'Groceries' => 'Lebensmittel',
			'Rent and utilities' => 'Miete & Nebenkosten',
			'Other expenses' => 'Sonstige Ausgaben',
			'Other income' => 'Sonstige Einnahmen',
		] as $key => $translation) {
			$t->assertContains("'" . $key . "'", $categorySource, 'Global starter categories should include l10n key ' . $key);
			$t->assertContains('"' . $key . '": "' . $translation . '"', $l10nDe, 'German l10n should translate starter category ' . $key);
		}
		$t->assertContains('DEFAULT_CATEGORIES_SEEDED_KEY', $categorySource, 'Global starter category seeding should be remembered app-wide');
		$t->assertContains('seedGlobalCategory', $categorySource, 'Global starter category seeding should use a dedicated insert helper');
		$t->assertContains("findGlobalNameMatches('cobudget_categories', \$name, \$type)", $categorySource, 'Global starter category seeding should avoid duplicate visible names');
		foreach (['index', 'settingsData', 'adminIndex'] as $method) {
			$body = $t->methodBody('lib/Controller/CategoryController.php', $method);
			$t->assertContains('$this->ensureDefaultGlobalCategories();', $body, 'Category ' . $method . ' should seed starter categories before listing rows');
		}

		$paymentPartnerSource = $t->read('lib/Controller/PaymentPartnerController.php');
		$t->assertContains('DEFAULT_GLOBAL_PAYMENT_PARTNERS', $paymentPartnerSource, 'PaymentPartnerController should define global starter payment partners');
		foreach ([
			'Employer' => 'Arbeitgeber',
			'Family and friends' => 'Familie & Freunde',
			'Supermarket and bakery' => 'Supermarkt & Bäcker',
			'Landlord and property management' => 'Vermieter & Hausverwaltung',
			'Online shops' => 'Online-Shops',
			'Pharmacy and doctor' => 'Apotheke & Arzt',
		] as $key => $translation) {
			$t->assertContains("'" . $key . "'", $paymentPartnerSource, 'Global starter payment partners should include l10n key ' . $key);
			$t->assertContains('"' . $key . '": "' . $translation . '"', $l10nDe, 'German l10n should translate starter payment partner ' . $key);
		}
		$t->assertContains('DEFAULT_PAYMENT_PARTNERS_SEEDED_KEY', $paymentPartnerSource, 'Global starter payment partner seeding should be remembered app-wide');
		$t->assertContains('seedGlobalPaymentPartner', $paymentPartnerSource, 'Global starter payment partner seeding should use a dedicated insert helper');
		$t->assertContains("findGlobalNameMatches('cobudget_payment_partners', \$name, \$type)", $paymentPartnerSource, 'Global starter payment partner seeding should avoid duplicate visible names');
		foreach (['index', 'settingsData', 'adminIndex'] as $method) {
			$body = $t->methodBody('lib/Controller/PaymentPartnerController.php', $method);
			$t->assertContains('$this->ensureDefaultGlobalPaymentPartners();', $body, 'PaymentPartner ' . $method . ' should seed starter payment partners before listing rows');
		}

		foreach ([
			'CategoryController.php' => [
				'entity' => 'Category',
				'editableGuard' => 'editableCategoryInActiveWorkspace($id)',
					'availableGuard' => 'categoryAvailableInActiveWorkspace($id, $projectId)',
				'table' => 'cobudget_categories',
				'globalError' => 'A global category with this name already exists.',
			],
			'PaymentPartnerController.php' => [
				'entity' => 'PaymentPartner',
				'editableGuard' => 'editablePaymentPartnerInActiveWorkspace($id)',
				'availableGuard' => 'paymentPartnerAvailableInActiveWorkspace($id, $projectId)',
				'table' => 'cobudget_payment_partners',
				'globalError' => 'A global payment partner with this name already exists.',
			],
			] as $file => $expectation) {
				$source = $t->read('lib/Controller/' . $file);
				$t->assertNotContains('adminGlobalNameExists', $source, $expectation['entity'] . ' should not keep a second admin-only duplicate checker');

				$create = $t->methodBody('lib/Controller/' . $file, 'create');
				$t->assertContains('validateTypedNamePayload($name, $type)', $create, $expectation['entity'] . ' create should validate name and type centrally');
				$t->assertContains('findVisibleScopedNameMatch(', $create, $expectation['entity'] . ' create should check duplicates centrally');
				$t->assertContains("'workspace_id'", $create, $expectation['entity'] . ' create should write active workspace_id');
				$t->assertContains("'project_id'", $create, $expectation['entity'] . ' create should support project-scoped rows');
				$t->assertContains('requireProjectOwnerForScopedMutation($projectId)', $create, $expectation['entity'] . ' create should require the area creator for project-scoped rows');

				$update = $t->methodBody('lib/Controller/' . $file, 'update');
				$t->assertContains('validateRequiredName($name)', $update, $expectation['entity'] . ' update should validate name centrally');
				$t->assertContains('findVisibleScopedNameMatch(', $update, $expectation['entity'] . ' update should check duplicates centrally');
				$t->assertContains('requireProjectOwnerForScopedMutation($projectId)', $update, $expectation['entity'] . ' update should require the area creator for project-scoped rows');
				$t->assertContains("update('" . $expectation['table'] . "')", $update, $expectation['entity'] . ' update should update own table');
				$t->assertContains("eq('user_id'", $update, $expectation['entity'] . ' update should scope by user_id');
				$t->assertContains("eq('workspace_id'", $update, $expectation['entity'] . ' update should scope by workspace_id');
				$t->assertContains("eq('project_id'", $update, $expectation['entity'] . ' update should scope project rows by project_id');
			$t->assertContains("eq('is_global'", $update, $expectation['entity'] . ' update should not edit global rows');
			$t->assertContains('STATUS_CONFLICT', $update, $expectation['entity'] . ' update should reject duplicates');

			$destroy = $t->methodBody('lib/Controller/' . $file, 'destroy');
				$t->assertContains($expectation['editableGuard'], $destroy, $expectation['entity'] . ' delete should only allow personal or project-member active-workspace rows');
				$t->assertContains('requireProjectOwnerForScopedMutation($projectId)', $destroy, $expectation['entity'] . ' delete should require the area creator for project-scoped rows');
				$t->assertContains("from('cobudget_entries')", $destroy, $expectation['entity'] . ' delete should detect entry usage');
				$t->assertNotContains('cobudget_templates', $destroy, $expectation['entity'] . ' delete should not query the removed templates table');
				$t->assertContains('STATUS_CONFLICT', $destroy, $expectation['entity'] . ' delete should block rows still in use');
			$t->assertContains("delete('" . $expectation['table'] . "')", $destroy, $expectation['entity'] . ' delete should delete own table');
			$t->assertContains("eq('user_id'", $destroy, $expectation['entity'] . ' delete should scope by user_id');
			$t->assertContains("eq('workspace_id'", $destroy, $expectation['entity'] . ' delete should scope by workspace_id');
			$t->assertContains("eq('project_id'", $destroy, $expectation['entity'] . ' delete should scope project rows by project_id');

			$adminCreate = $t->methodBody('lib/Controller/' . $file, 'adminCreate');
			$t->assertContains("findGlobalNameMatches('" . $expectation['table'] . "'", $adminCreate, $expectation['entity'] . ' admin create should use centralized normalized duplicate detection');
			$t->assertContains('firstVisibleGlobalNameMatch($matches)', $adminCreate, $expectation['entity'] . ' admin create should reject visible global duplicates');
			$t->assertContains('firstHiddenGlobalNameMatch($matches)', $adminCreate, $expectation['entity'] . ' admin create should reactivate hidden duplicates');
			$t->assertContains("set('is_hidden'", $adminCreate, $expectation['entity'] . ' admin create should unhide existing hidden duplicate rows');
			$t->assertContains($expectation['globalError'], $adminCreate, $expectation['entity'] . ' admin create should return a duplicate conflict');

			$adminUpdate = $t->methodBody('lib/Controller/' . $file, 'adminUpdate');
			$t->assertContains("findGlobalNameMatches('" . $expectation['table'] . "'", $adminUpdate, $expectation['entity'] . ' admin update should use centralized normalized duplicate detection');
			$t->assertContains('STATUS_CONFLICT', $adminUpdate, $expectation['entity'] . ' admin update should reject visible or hidden duplicates');

			$adminUnhide = $t->methodBody('lib/Controller/' . $file, 'adminUnhide');
			$t->assertContains("findGlobalNameMatches('" . $expectation['table'] . "'", $adminUnhide, $expectation['entity'] . ' admin unhide should verify no visible duplicate exists');
			$t->assertContains('firstVisibleGlobalNameMatch($matches)', $adminUnhide, $expectation['entity'] . ' admin unhide should reject visible duplicates');
			$t->assertContains('STATUS_CONFLICT', $adminUnhide, $expectation['entity'] . ' admin unhide should fail clearly when a duplicate is visible');

			foreach (['hide', 'unhide'] as $method) {
				$body = $t->methodBody('lib/Controller/' . $file, $method);
				if ($file === 'PaymentPartnerController.php') { $body .= $t->methodBody('lib/Controller/' . $file, 'setVisibility'); }
				$t->assertContains($expectation['availableGuard'], $body, $expectation['entity'] . ' ' . $method . ' should only allow visible active-workspace rows');
			}
		}
	},

	'Payment templates are fully removed and existing data is dropped on upgrade' => function(TestRunner $t): void {
		$routes = require $t->path('appinfo/routes.php');
		$templateRoutes = [];
		foreach ($routes['routes'] as $route) {
			if (str_starts_with((string)$route['name'], 'template#')) {
				$templateRoutes[] = $route['verb'] . ' ' . $route['url'] . ' ' . $route['name'];
			}
		}
		$t->assertSame([], $templateRoutes, 'The removed template API should expose no routes');
		$t->assertFalse(is_file($t->path('lib/Controller/TemplateController.php')), 'The template controller should be deleted');

		$migration = $t->read('lib/Migration/Version000001Date20260713000000.php');
		$t->assertNotContains('cobudget_templates', $migration, 'Fresh installs should omit the templates table');
		$removalMigration = $t->read('lib/Migration/Version000006Date20260801000000.php');
		$t->assertContains("hasTable('cobudget_templates')", $removalMigration, 'The removal migration should safely detect old installations');
		$t->assertContains("dropTable('cobudget_templates')", $removalMigration, 'The removal migration should delete existing template data');
		$t->assertContains("delete('preferences')", $removalMigration, 'The removal migration should clear the obsolete user preference');
		$t->assertContains("'enable_templates'", $removalMigration, 'The removal migration should target only the obsolete template preference');
	},

	'Workspace delete removes personal workspace data and blocks shared areas' => function(TestRunner $t): void {
		$source = $t->read('lib/Controller/WorkspaceController.php');
		$destroy = $t->methodBody('lib/Controller/WorkspaceController.php', 'destroy');
		$t->assertContains("from('cobudget_workspaces')", $destroy, 'Workspace delete should verify workspace row first');
		$t->assertContains("eq('user_id'", $destroy, 'Workspace delete should verify workspace belongs to user');
		$t->assertContains('Cannot delete the default workspace', $destroy, 'Workspace delete should protect default workspace');
		$t->assertContains('beginTransaction()', $destroy, 'Workspace delete should start transaction');
		$t->assertContains('commit()', $destroy, 'Workspace delete should commit transaction');
		$t->assertContains('rollBack()', $destroy, 'Workspace delete should roll back transaction');

		foreach (['create', 'update'] as $method) {
			$body = $t->methodBody('lib/Controller/WorkspaceController.php', $method);
			$t->assertContains('validateRequiredName($name', $body, 'Workspace ' . $method . ' should validate name centrally');
			$t->assertContains('workspaceNameExists(', $body, 'Workspace ' . $method . ' should reject duplicate names');
			$t->assertContains('STATUS_CONFLICT', $body, 'Workspace ' . $method . ' should report duplicate names as conflict');
		}

		foreach (['cobudget_entries', 'cobudget_categories', 'cobudget_payment_partners', 'cobudget_budget_goals', 'cobudget_budget_snapshots', 'cobudget_projects', 'cobudget_workspaces'] as $table) {
			$t->assertContains($table, $source, 'Workspace delete should handle ' . $table);
		}
		foreach (['cobudget_entry_attachments', 'cobudget_settlements', 'cobudget_settlement_balances', 'cobudget_settlement_transfers', 'cobudget_members'] as $table) {
			$t->assertContains($table, $source, 'Workspace delete should handle dependent area rows from ' . $table);
		}
		$t->assertContains('projectIdsInWorkspace($id)', $destroy, 'Workspace delete should inspect every area attached to the workspace');
		$t->assertContains('projectIdsOwnedByOtherUsers($projectIds)', $destroy, 'Workspace delete should block areas whose ownership has moved to another user');
		$t->assertContains('workspaceHasExternalMemberReferences($id, $projectIds)', $destroy, 'Workspace delete should preserve member workspaces used by areas outside the deletion graph');
		$t->assertContains('workspaceDeleteHasSharedProjectData($projectIds)', $destroy, 'Workspace delete should block shared areas before deleting project data');
		$t->assertContains('STATUS_CONFLICT', $destroy, 'Workspace delete should report shared areas as a conflict instead of deleting them');
		$t->assertContains('projectIdsWithOtherMembers', $source, 'Workspace delete should detect owned areas with other members');
		$t->assertContains('projectIdsWithOtherUserEntries', $source, 'Workspace delete should detect stale entries from other users in owned areas');
		$t->assertContains("neq('user_id'", $source, 'Workspace delete should identify other users before deleting area rows');
		$t->assertContains('entryProjectionService->prepareEntryDeletion(', $destroy, 'Workspace delete should expand entry removal to the complete projection graph');
		$t->assertContains('entryIdsForWorkspaceDelete($id, $projectIds)', $destroy, 'Workspace delete should collect current-user entries only after shared-area checks pass');
		$t->assertContains('dataIntegrityService->assertProjectionIntegrity()', $destroy, 'Workspace delete should verify the remaining projection graph before commit');
		$t->assertContains("deleteRowsByColumnValues('cobudget_entry_attachments', 'entry_id', \$entryIds)", $destroy, 'Workspace delete should remove attachments before entries');
		$t->assertContains('deleteHashtagsForEntries($entryIds)', $destroy, 'Workspace delete should remove hashtag links for deleted entries');
		$t->assertContains('deleteWorkspaceHashtags($id)', $destroy, 'Workspace delete should remove remaining hashtags through the hashtag service');
		$t->assertContains("deleteRowsByColumnValues('cobudget_settlement_balances', 'settlement_id', \$settlementIds)", $destroy, 'Workspace delete should remove settlement balances');
		$t->assertContains("deleteRowsByColumnValues('cobudget_settlement_transfers', 'settlement_id', \$settlementIds)", $destroy, 'Workspace delete should remove settlement transfers');
		$t->assertContains("deleteRowsByColumnValues(\$table, 'project_id', \$projectIds)", $destroy, 'Workspace delete should remove project-scoped settings regardless of row user_id');
		$t->assertContains("deleteRowsByWorkspaceAndUser(\$table, 'user_id', \$id)", $destroy, 'Workspace delete should keep personal settings scoped to the current user');
		$t->assertContains("deleteRowsByColumnValues('cobudget_members', 'project_id', \$projectIds)", $destroy, 'Workspace delete should remove project members before deleting projects');
		$t->assertContains("deleteRowsByIds('cobudget_projects', \$projectIds)", $destroy, 'Workspace delete should delete only projects that passed all ownership and sharing guards');
		$t->assertContains('owner_id', $source, 'Workspace delete should scope projects by owner_id');
		$t->assertContains('user_id', $source, 'Workspace delete should scope user-owned rows by user_id');
		$t->assertContains('IQueryBuilder::PARAM_INT_ARRAY', $source, 'Workspace delete should use typed array parameters for id lists');
	},

		'Recurring job transfers the active recurrence series head atomically' => function(TestRunner $t): void {
		$source = $t->read('lib/Cron/RecurringEntriesJob.php');
		$t->assertContains('private const JOB_INTERVAL_SECONDS = 5 * 60', $source, 'Recurring job should match the 5-minute web cron cadence');
		$t->assertContains('setInterval(self::JOB_INTERVAL_SECONDS)', $source, 'Recurring job should use the shared 5-minute interval constant');

		$t->assertContains('->processDue(', $source, 'The scheduled job uses the shared recurrence processor');
		$process = $t->methodBody('lib/Service/RecurringPaymentService.php', 'processDue');
		$run = $t->methodBody('lib/Service/RecurringPaymentService.php', 'advanceHead');
		$t->assertContains('beginTransaction()', $process, 'Recurring job should start transaction for new entry and series-head handoff');
		$t->assertContains('commit()', $process, 'Recurring job should commit transaction');
		$t->assertContains('rollBack()', $process, 'Recurring job should roll back transaction');
		$t->assertContains("'amount_cents'", $run, 'Recurring job should preserve amount_cents');
		$t->assertContains("'split_mode'", $run, 'Recurring job should preserve split_mode');
		$t->assertContains("'split_user_id'", $run, 'Recurring job should preserve split target user');
		$t->assertContains("'workspace_id'", $run, 'Recurring job should preserve workspace_id');
		foreach (["'is_child_related'", "'is_important'", "'needs_review'", "'is_tax_relevant'"] as $column) {
			$t->assertContains($column, $run, 'Recurring job should preserve Kennzeichen column ' . $column);
		}
		$t->assertContains("'recurrence_parent_id'", $run, 'Recurring job should link generated child entry to parent');
		$t->assertContains("'recurrence_series_id'", $run, 'Recurring job should preserve the recurrence series id');
		$t->assertContains('recurrenceSeriesIdFromRow($entry)', $run, 'Recurring job should determine the series id before inserting the next entry');
		$t->assertContains('deactivateCurrentSeriesHead($entry)', $run, 'Recurring job should deactivate the previous active series head');
		$t->assertContains('$hasNextRun', $run, 'Recurring job should only transfer active recurrence fields while the series still has a next run');
		$t->assertContains('recurrenceDueCutoff($now)', $process, 'Recurring job should use the current due cutoff');
		$t->assertContains('normalizeToRecurrenceTime((int)$entry', $run, 'Recurring job should generate child entries at the fixed recurrence time');

			$deactivate = $t->methodBody('lib/Service/RecurringPaymentService.php', 'deactivateCurrentSeriesHead');
			$t->assertContains("update('cobudget_entries')", $deactivate, 'Recurring job should update the previous series head');
			$t->assertContains("set('recurrence_interval'", $deactivate, 'Recurring job should clear the previous active interval');
			$t->assertContains("set('recurrence_next_date'", $deactivate, 'Recurring job should clear the previous next recurrence date');
			$t->assertContains("set('recurrence_end_date'", $deactivate, 'Recurring job should clear the previous end date from the old head');
			$t->assertContains("set('recurrence_series_id'", $deactivate, 'Recurring job should keep the previous head linked to its series');

			$dueCutoff = $t->methodBody('lib/Service/RecurringPaymentService.php', 'recurrenceDueCutoff');
			$t->assertContains("setTime(23, 59, 59)", $dueCutoff, 'Recurring job includes legacy times only on the due day');

			$normalize = $t->methodBody('lib/Service/RecurringPaymentService.php', 'normalizeToRecurrenceTime');
			$t->assertContains('setTime(self::RECURRENCE_HOUR, self::RECURRENCE_MINUTE, 0)', $normalize, 'Recurring job should normalize recurrence timestamps to 06:00');
		},

		'Reminder job runs on the same 5-minute cadence as the web cron' => function(TestRunner $t): void {
			$source = $t->read('lib/Cron/RemindersJob.php');
			$t->assertContains('private const JOB_INTERVAL_SECONDS = 5 * 60', $source, 'Reminder job should match the 5-minute web cron cadence');
			$t->assertContains('setInterval(self::JOB_INTERVAL_SECONDS)', $source, 'Reminder job should use the shared 5-minute interval constant');

			$run = $t->methodBody('lib/Cron/RemindersJob.php', 'run');
			foreach ([
				"'title'",
				"'amount'",
				"'currency'",
				"'category'",
				"'paymentPartner'",
				"'entryDate'",
				"'reminderDate'",
			] as $notificationParam) {
				$t->assertContains($notificationParam, $run, 'Reminder notification should include ' . $notificationParam);
			}
			$t->assertContains("eq('user_id'", $run, 'Reminder update should scope by user_id');
			$t->assertContains("eq('workspace_id'", $run, 'Reminder update should scope by workspace_id');

			$notifier = $t->read('lib/Notification/Notifier.php');
			$l10nDe = $t->read('l10n/de.js');
			$t->assertContains('CoBudget reminder: %s', $notifier, 'Notifier should use a clear reminder subject l10n key');
			$t->assertContains('"CoBudget reminder: %s": "CoBudget-Erinnerung: %s"', $l10nDe, 'German l10n should translate the reminder subject');
			$t->assertContains('buildReminderMessage', $notifier, 'Notifier should build a useful reminder message');
			$t->assertContains('Reminder due since %s', $notifier, 'Reminder message should include the due timestamp l10n key');
			$t->assertContains('"Reminder due since %s": "Erinnerung fällig seit %s"', $l10nDe, 'German l10n should translate the reminder due timestamp');
			$t->assertContains('UnknownNotificationException', $notifier, 'Notifier should use the current Nextcloud exception for notifications from other apps');
			$t->assertContains('setParsedMessageWhenPresent', $notifier, 'Notifier should not submit empty parsed messages to Nextcloud');
			$t->assertContains('CoBudget notification', $notifier, 'Notifier should render obsolete CoBudget notifications with a safe fallback');
			$t->assertNotContains('\\OC::$server', $notifier, 'Notifier should use injected public Nextcloud APIs');
		},

		'Backup job runs after 03:00 and prevents overlapping user backups' => function(TestRunner $t): void {
			$source = $t->read('lib/Cron/BackupJob.php');
			$t->assertContains('private const JOB_INTERVAL_SECONDS = 5 * 60', $source, 'Backup job should check frequently enough for WebCron catch-up');
			$t->assertContains('private const BACKUP_HOUR = 3', $source, 'Backup job should use the fixed 03:00 backup hour');
			$t->assertContains('private const BACKUP_MINUTE = 0', $source, 'Backup job should use the fixed 03:00 backup minute');
			$t->assertContains('private const BACKUP_LOCK_KEY', $source, 'Backup job should define a per-user running lock key');
			$t->assertContains('private const BACKUP_LOCK_TTL_SECONDS = 6 * 60 * 60', $source, 'Backup job should recover stale locks after a generous TTL');
			$t->assertContains('setInterval(self::JOB_INTERVAL_SECONDS)', $source, 'Backup job should use the shared interval constant');

			$run = $t->methodBody('lib/Cron/BackupJob.php', 'run');
			$t->assertContains('isDue($schedule, $lastRun, $now)', $run, 'Backup job should only create due backups');
			$t->assertContains('acquireUserBackupLock($userId, time())', $run, 'Backup job should acquire a per-user backup lock before creating files');
			$t->assertContains('createBackup($userId)', $run, 'Backup job should create the automatic backup');
			$t->assertContains('LAST_AUTO_BACKUP_KEY', $run, 'Backup job should record successful automatic backup time');
			$t->assertContains('finally', $run, 'Backup job should release locks in a finally block');
			$t->assertContains('releaseUserBackupLock($userId, $backupLock)', $run, 'Backup job should release the matching backup lock');

			$isDue = $t->methodBody('lib/Cron/BackupJob.php', 'isDue');
			$t->assertContains('currentScheduleSlot($now)', $isDue, 'Backup due check should use the fixed daily 03:00 slot');
			$t->assertContains('$lastRun >= $currentSlot', $isDue, 'Backup due check should avoid duplicate backups in the same slot');
			$t->assertContains('nextDueSlot($schedule, $lastRun)', $isDue, 'Backup due check should respect daily, weekly, and monthly intervals');

			$currentSlot = $t->methodBody('lib/Cron/BackupJob.php', 'currentScheduleSlot');
			$t->assertContains('setTime(self::BACKUP_HOUR, self::BACKUP_MINUTE, 0)', $currentSlot, 'Backup slot should be normalized to 03:00');
			$t->assertContains('return null;', $currentSlot, 'Backup job should wait until 03:00 before the daily window opens');

			$lock = $t->methodBody('lib/Cron/BackupJob.php', 'acquireUserBackupLock');
			$t->assertContains('deleteStaleUserBackupLock($userId, $now)', $lock, 'Backup lock should clear stale locks before acquiring');
			$t->assertContains('acquireBackupLock($userId, self::BACKUP_LOCK_KEY, $now)', $lock, 'User backup lock should use the shared atomic lock helper');

			$sharedLock = $t->methodBody('lib/Cron/BackupJob.php', 'acquireBackupLock');
			$t->assertContains("insert('preferences')", $sharedLock, 'Backup lock should be acquired atomically through the preferences unique key');
			$t->assertContains('return null;', $sharedLock, 'Backup lock should skip when another backup is already running');

			$release = $t->methodBody('lib/Cron/BackupJob.php', 'releaseUserBackupLock');
			$t->assertContains('releaseBackupLock($userId, self::BACKUP_LOCK_KEY, $lockValue)', $release, 'User backup lock release should use the shared lock helper');

			$sharedRelease = $t->methodBody('lib/Cron/BackupJob.php', 'releaseBackupLock');
			$t->assertContains("delete('preferences')", $sharedRelease, 'Backup lock release should remove the preferences lock row');
			$t->assertContains("eq('configvalue'", $sharedRelease, 'Backup lock release should only remove the matching lock token');
		},

		'Backup service and OCC commands distinguish backup and restore scopes' => function(TestRunner $t): void {
			$service = $t->read('lib/Service/BackupService.php');
			$t->assertContains('private const USER_EXPORT_FILE_PATTERN', $service, 'Backup service should keep a personal-export filename family');
			$t->assertContains('private const FULL_BACKUP_FILE_PATTERN', $service, 'Backup service should keep a full-backup filename family');
			$t->assertNotContains('LEGACY_BACKUP_FOLDER', $service, 'Technical reset should not keep old backup folder compatibility');
			$t->assertContains("private const USER_EXPORT_FILE_PATTERN = '/^(?:cobudget-personal-export|cobudget-backup)-", $service, 'Backup service should accept new personal-export names and legacy user-backup names for download/list compatibility');
			$t->assertContains('private const BACKUP_TABLES', $service, 'Backup service should keep an explicit list of exported CoBudget tables');
			$t->assertContains('private const USER_COLUMNS', $service, 'Backup service should know all user reference columns for restore mapping');
			$t->assertContains('private const RESTORE_LOCK_KEY', $service, 'Backup service should define a restore lock key');
			$t->assertContains('private const RESTORE_LOCK_TTL_SECONDS', $service, 'Backup service should recover stale restore locks');
			$t->assertContains('private const SETTINGS_DEFAULTS', $service, 'Backup service should export effective settings, not only stored preferences');
			$t->assertContains("'enable_workspaces' => 'no'", $service, 'Backup settings defaults should include the workspace feature flag');
			$t->assertContains("'show_workspace_switcher' => 'yes'", $service, 'Backup settings defaults should include the workspace switcher flag');
			$t->assertContains("'show_nextcloud_header_desktop' => 'yes'", $service, 'Backup settings defaults should show the Nextcloud header on desktop');
			$t->assertContains("'show_nextcloud_header_mobile' => 'yes'", $service, 'Backup settings defaults should show the Nextcloud header on mobile');
			$t->assertContains("'hidden_workspaces' => '[]'", $service, 'Backup settings defaults should include hidden workspace ids');
			$t->assertContains('settingsDefaultForUser($userId, $key)', $service, 'Personal export should export effective per-user settings defaults');
			$t->assertContains("if (\$key === 'enable_workspaces' && \$this->userHasManagedWorkspaces(\$userId))", $service, 'Workspace backup default should stay enabled when extra workspaces exist');
			$t->assertContains('backupContainsUserManagedWorkspaces($tables, $userId)', $service, 'Restore should recover workspace-enabled state when extra workspaces exist even if older backups stored the default no');
			$t->assertContains('public function createBackup(string $userId', $service, 'Backup service should expose personal exports');
			$t->assertContains('public function createFullBackup(string $storageUserId', $service, 'Backup service should expose system-scoped backups');
			$t->assertContains('public function createConfiguredFullBackup(): array', $service, 'Backup service should create full backups from admin settings');
			$t->assertContains('private IGroupManager $groupManager', $service, 'Backup service should resolve Nextcloud administrators for full-backup storage');
			$t->assertContains('assertFullBackupStorageAdmin($storageUserId)', $service, 'All full-backup paths should enforce an administrator Files owner');
			$t->assertContains("'storage_user_is_admin' =>", $service, 'Full-backup settings should expose whether the configured Files owner remains an administrator');
			$t->assertContains('public function listConfiguredFullBackups(): array', $service, 'Backup service should list configured full backups for the admin UI');
			$t->assertContains('public function restoreConfiguredFullBackup(string $fileName, string $confirmation): array', $service, 'Backup service should restore configured full backups from the admin UI');
			$t->assertContains("if (\$confirmation !== 'RESTORE')", $service, 'Admin full backup restore should require explicit RESTORE confirmation');
			$t->assertContains('preg_match(self::FULL_BACKUP_FILE_PATTERN, $fileName)', $service, 'Admin full backup restore should only accept full-backup filenames');
			$t->assertContains('public function listBackups(string $userId', $service, 'Backup service should expose backup listing');
			$t->assertContains('backupLookupFolders($userId)', $service, 'Backup listing should use the configured CoBudget backup folder');
			$t->assertContains('public function deleteBackup(string $userId', $service, 'Backup service should expose personal export deletion');
			$t->assertContains('public function inspectBackup(string $userId', $service, 'Backup service should expose restore inspection');
			$t->assertContains('public function restoreBackup(string $userId', $service, 'Backup service should expose guarded personal export restore');
			$t->assertContains('public function restoreFullBackup(string $storageUserId', $service, 'Backup service should expose system-scoped restores');
			$t->assertContains("'scope' => 'user'", $service, 'Personal export manifest should declare scope user');
			$t->assertContains("'type' => 'personal_export'", $service, 'Personal export manifest should declare the export type');
			$t->assertContains("'export_mode' => 'personal_share'", $service, 'Personal export manifest should clarify its reduced user perspective');
			$t->assertContains("'restore_supported' => true", $service, 'Personal export manifest should mark guarded restore as supported');
			$t->assertContains("'restore_mode' => 'empty_personal_import'", $service, 'Personal export manifest should document the empty-state restore mode');
			$t->assertContains("'scope' => 'system'", $service, 'Full backup manifest should declare scope system');
			$t->assertContains("'storage_user_id' => \$storageUserId", $service, 'Full backup manifest should record the storage user');
			$t->assertContains('collectFullBackupData()', $service, 'Full backup should collect all app data');
			$t->assertContains('fetchAllSettings($userIds)', $service, 'Full backup should export all effective CoBudget user settings');
			$t->assertContains('self::SETTINGS_DEFAULTS[$key]', $service, 'Personal export should include defaulted settings values');
			$t->assertContains('fetchAllSettings($userIds)', $service, 'Full backup should include effective settings for every exported user');
			$t->assertContains('backupContainsUserManagedWorkspaces(', $service, 'Restore should infer workspace-enabled state only for older backups that omit the setting and contain managed workspaces');
			$t->assertContains('normalizeFullSettings($archive[\'settings\'], $tables)', $service, 'Full restore should normalize workspace settings with table context');
			$t->assertContains('deleteAllBackupTables()', $service, 'Full restore should wipe existing app tables before import');
			$t->assertContains('deleteAllCoBudgetSettings()', $service, 'Full restore should wipe existing app settings before import');
			$t->assertContains('applyUserMapToTables(', $service, 'Full restore should support user ID mapping for moved servers');
			$t->assertContains('buildBackupUserRows(', $service, 'Restore inspection should expose user mapping rows');
			$t->assertContains('buildRestoreReport(', $service, 'Restore should build a visible import protocol');
			$t->assertContains('restoreReportUserMappings(', $service, 'Restore report should list applied user mappings');
			$t->assertContains('restoreReportTableRows(', $service, 'Restore report should list imported table rows');
			$t->assertContains('restoreReportSettingsRows(', $service, 'Restore report should list imported settings');
			$t->assertContains('backupTableLabel(', $service, 'Restore report should expose readable table labels');
			$t->assertContains('assertPersonalImportTargetIsEmpty($userId)', $service, 'Personal export restore should reject non-empty target users');
			$t->assertContains('preparePersonalImportTables(', $service, 'Personal export restore should sanitize the reduced personal export before import');
			$t->assertContains('personalImportEntryShareCents(', $service, 'Personal export restore should calculate the importing user share for shared entries');
			$t->assertContains('roundPersonalImportShareCents(', $service, 'Personal export restore should round the importing user share directly');
			$t->assertContains('intdiv(($amountCents * $share * 2) + $totalShare, $totalShare * 2)', $service, 'Personal export restore should round half cents up, e.g. 52.87 at 50% to 26.44');
			$t->assertContains("'shared_data_restore_mode' => \$containsOtherUsers ? 'personal_share' : 'direct'", $service, 'Personal export inspect should announce personal-share restore mode for shared data');
			$t->assertContains('insertTablesWithGeneratedIds($tables)', $service, 'Personal export restore should insert imported rows with generated local IDs');
			$t->assertNotContains('filterUserRestoreTables(', $service, 'Personal export restore should not keep partial user restore filtering');
			$t->assertNotContains('assertUserRestoreScope(', $service, 'Personal export restore should not keep partial user restore scope checks');
			$t->assertNotContains('assertRowsBelongToUser(', $service, 'Personal export restore should not keep partial user restore row checks');
			$t->assertContains("'report' => \$this->buildRestoreReport('user'", $service, 'Personal export restore should return an import protocol');
			$t->assertContains('assertProjectMemberConsistency($tables)', $service, 'Full restore should reject manipulated shared-area user assignments before deleting current data');
			$t->assertContains("'report' => \$this->buildRestoreReport('system'", $service, 'Full restore response should include the restore report');
			$t->assertContains("'cobudget_entry_attachments' => \$this->l10n->t('Receipt paths')", $service, 'Restore report should identify attachment rows as receipt paths');
			$t->assertContains("'files_copied' => false", $service, 'Restore report should clarify that receipt files are not copied');
			$t->assertContains("'workspaces' => [", $service, 'Restore report should expose imported workspace counts');
			$t->assertContains('assertReferencedUsersExist(', $service, 'Restore should fail clearly when referenced users are missing');
			$t->assertContains('assertBackupZipEntries(', $service, 'Restore should reject unexpected files inside backup ZIPs');
			$t->assertContains('assertManifestTableCounts(', $service, 'Restore should verify manifest table counts before importing');
			$t->assertContains('private const BACKUP_TABLE_COLUMNS', $service, 'Backup restore should keep a strict per-table column allowlist');
			$t->assertContains('normalizeTableRows($table', $service, 'Backup restore should validate imported row columns per table while reading the archive');
			$t->assertContains('filterBackupRowColumns($table, $row)', $service, 'Backup restore should not insert raw backup JSON columns');
			$t->assertContains('assertBackupArchive($archive, \'user\')', $service, 'Personal export inspection should validate the whole export archive');
			$t->assertContains('assertBackupArchive($archive, \'system\')', $service, 'Full restore should validate the whole backup archive');
			$t->assertContains('synchronizeAutoincrementSequences(', $service, 'Restore should synchronize PostgreSQL sequences after explicit IDs');
			$t->assertContains('$safetyBackup = $this->createBackup($userId, null, $this->getSafetyBackupRetentionCount($userId))', $service, 'Personal export restore should create a personal safety export before importing');
			$t->assertContains('$safetyBackup = $this->createFullBackup(', $service, 'Full restore should create a safety backup before replacing data');
			$t->assertContains("'safety_backup' => \$safetyBackup", $service, 'Restore responses should expose the safety backup');
			$t->assertContains('acquireRestoreLock()', $service, 'Restore should acquire a lock before replacing data');
			$t->assertContains('releaseRestoreLock($restoreLock)', $service, 'Restore should release the lock in a finally block');
			$columnFilter = $t->methodBody('lib/Service/BackupService.php', 'filterBackupRowColumns');
			$t->assertContains('self::BACKUP_TABLE_COLUMNS[$table]', $columnFilter, 'Backup row filtering should resolve the allowlist by table');
			$t->assertContains('nicht erlaubte Spalte', $columnFilter, 'Backup row filtering should reject unknown columns explicitly');
			$insertRow = $t->methodBody('lib/Service/BackupService.php', 'insertRow');
			$t->assertContains('$row = $this->filterBackupRowColumns($table, $row);', $insertRow, 'Backup insert should re-check the allowlist before writing rows');
			$userProjectScope = $t->methodBody('lib/Service/BackupService.php', 'fetchProjectIdsForUser');
			$t->assertContains("eq('owner_id'", $userProjectScope, 'Personal exports should include areas owned by the user');
			$t->assertContains('cobudget_members', $userProjectScope, 'Personal exports should include shared areas where the user is a member');
			$t->assertNotContains('workspace_id', $userProjectScope, 'Personal exports must not include foreign-owned areas through workspace scope');
					$userEntriesScope = $t->methodBody('lib/Service/BackupService.php', 'fetchEntries');
					$t->assertContains("eq('user_id'", $userEntriesScope, 'Personal exports should include only payments owned by the exporting user');
					$t->assertContains("eq('entry_kind'", $userEntriesScope, 'Personal exports should include only materialized personal payments');
					$t->assertNotContains("in('project_id'", $userEntriesScope, 'Personal exports must not include shared source payments through area membership');
					$collectPersonalExport = $t->methodBody('lib/Service/BackupService.php', 'collectBackupData');
					$t->assertContains('$tables = $this->preparePersonalExportTables($tables, $userId, $settingIdAliases)', $collectPersonalExport, 'Personal exports must reduce shared-area raw rows before the archive is written');
					$preparePersonalExport = $t->methodBody('lib/Service/BackupService.php', 'preparePersonalExportTables');
					$t->assertContains('preparePersonalImportTables($tables, $userId, $userId, $settingIdAliases)', $preparePersonalExport, 'Personal exports should use the same personal-share sanitizer as restore, with the exporting user as source');
					foreach (['fetchCategories', 'fetchPaymentPartners', 'fetchBudgetGoals', 'fetchBudgetSnapshots'] as $method) {
						$methodScope = $t->methodBody('lib/Service/BackupService.php', $method);
						$t->assertNotContains("in('workspace_id'", $methodScope, 'Personal exports must not include ' . $method . ' rows through workspace scope');
					}
					foreach (['fetchBudgetGoals', 'fetchBudgetSnapshots'] as $method) {
						$methodScope = $t->methodBody('lib/Service/BackupService.php', $method);
						$t->assertContains("eq('user_id'", $methodScope, 'Personal export ' . $method . ' rows should stay user-scoped');
					}
				foreach ([
				'cobudget_workspaces',
				'cobudget_projects',
				'cobudget_members',
				'cobudget_categories',
				'cobudget_payment_partners',
				'cobudget_entries',
				'cobudget_entry_attachments',
				'cobudget_settlements',
				'cobudget_settlement_balances',
				'cobudget_settlement_transfers',
				'cobudget_budget_goals',
				'cobudget_budget_snapshots',
				'cobudget_hashtags',
				'cobudget_entry_hashtags',
			] as $table) {
				$t->assertContains("'" . $table . "'", $service, 'Full backup should export table ' . $table);
			}

			$userCommand = $t->read('lib/Command/CreateBackupCommand.php');
			$t->assertContains("setName('cobudget:backup:create')", $userCommand, 'Personal export command should keep its OCC name');
			$t->assertContains('addArgument(\'user\'', $userCommand, 'Personal export command should require a user argument');
			$t->assertContains('createBackup(', $userCommand, 'Personal export command should call createBackup');

			$fullCommand = $t->read('lib/Command/CreateFullBackupCommand.php');
			$t->assertContains("setName('cobudget:backup:create-full')", $fullCommand, 'Full backup command should expose the requested OCC name');
			$t->assertContains("addOption('user'", $fullCommand, 'Full backup command should require a storage user option');
			$t->assertContains('Bitte Speicher-Benutzer mit --user angeben.', $fullCommand, 'Full backup command should fail clearly without storage user');
			$t->assertContains('createFullBackup(', $fullCommand, 'Full backup command should call createFullBackup');

			$userRestoreCommand = $t->read('lib/Command/RestoreBackupCommand.php');
			$t->assertContains("setName('cobudget:backup:restore')", $userRestoreCommand, 'Personal restore command should keep the expected OCC name');
			$t->assertContains('addArgument(\'user\'', $userRestoreCommand, 'Personal restore command should require the target user argument');
			$t->assertContains('addArgument(\'file\'', $userRestoreCommand, 'Personal restore command should require the export file argument');
			$t->assertContains("addOption('folder'", $userRestoreCommand, 'Personal restore command should support a custom export folder');
			$t->assertContains("addOption('force'", $userRestoreCommand, 'Personal restore command should require explicit confirmation');
			$t->assertContains('Bestehende CoBudget-Daten blockieren den Import.', $userRestoreCommand, 'Personal restore command should explain that imports require an empty target');
			$t->assertContains('restoreBackup(', $userRestoreCommand, 'Personal restore command should call the guarded restore service');
			$t->assertContains('Sicherheitsexport:', $userRestoreCommand, 'Personal restore command should print the safety export');
			$t->assertContains('Importierte Daten:', $userRestoreCommand, 'Personal restore command should print imported table counts');
			$t->assertContains('User-Mapping:', $userRestoreCommand, 'Personal restore command should print source-to-target account mapping');
			$t->assertContains('Beleg-Pfade:', $userRestoreCommand, 'Personal restore command should print receipt path import notes');

			$fullRestoreCommand = $t->read('lib/Command/RestoreFullBackupCommand.php');
			$t->assertContains("setName('cobudget:backup:restore-full')", $fullRestoreCommand, 'Full restore command should expose the expected OCC name');
			$t->assertContains("addOption('file'", $fullRestoreCommand, 'Full restore command should require a backup file option');
			$t->assertContains("addOption('map-user'", $fullRestoreCommand, 'Full restore command should support user mapping');
			$t->assertContains("addOption('force'", $fullRestoreCommand, 'Full restore command should require an explicit force option');
			$t->assertContains('restoreFullBackup(', $fullRestoreCommand, 'Full restore command should call restoreFullBackup');
			$t->assertContains('Sicherheitsbackup:', $fullRestoreCommand, 'Full restore command should print the safety backup file');
			$t->assertContains('Restore-Protokoll:', $fullRestoreCommand, 'Full restore command should print the restore report');
			$t->assertContains('User-Mapping:', $fullRestoreCommand, 'Full restore command should print mapped users');
			$t->assertContains('Beleg-Pfade:', $fullRestoreCommand, 'Full restore command should print receipt path import notes');

			$routes = $t->read('appinfo/routes.php');
			$t->assertContains("'backup#inspect'", $routes, 'Backup inspect API route should be registered');
			$t->assertContains("'/api/backups/{fileName}/inspect'", $routes, 'Backup inspect API route should target a selected backup file');
			$t->assertContains("'backup#restore'", $routes, 'Backup restore API route should be registered');
			$t->assertContains("'/api/backups/{fileName}/restore'", $routes, 'Backup restore API route should target a selected backup file');
			$t->assertContains("'backup#destroy'", $routes, 'Backup delete API route should be registered');
			$t->assertContains("'verb' => 'DELETE'", $routes, 'Backup delete API route should use DELETE');

			$backupController = $t->read('lib/Controller/BackupController.php');
			$backupDownload = $t->methodBody('lib/Controller/BackupController.php', 'download');
			$t->assertContains('#[NoCSRFRequired]', $backupController, 'Backup download may be opened directly by the browser');
			$t->assertContains('authErrorResponse()', $backupDownload, 'Backup download should still require an authenticated user');
			$t->assertContains('getBackupFile((string)$this->userId, $fileName)', $backupDownload, 'Backup download should be scoped to the current user backup folder');
			$t->assertContains('Personal export could not be downloaded.', $backupDownload, 'Personal export download should return a generic validation error');
			$t->assertContains('Personal export not found.', $backupDownload, 'Personal export download should return a generic not-found error');
			$t->assertContains("getParam('confirmation', '')", $backupController, 'Personal export restore API should require explicit RESTORE confirmation');
			$t->assertContains("!== 'RESTORE'", $backupController, 'Personal export restore API should validate the RESTORE confirmation');
			$t->assertContains('restoreBackup((string)$this->userId, $fileName)', $backupController, 'Personal export restore API should call the guarded restore service');
			$t->assertContains('Personal export could not be restored.', $backupController, 'Personal export restore API should return generic restore errors');
			$t->assertContains('use Psr\\Log\\LoggerInterface;', $backupController, 'Backup controller should use the Nextcloud logger abstraction');
			$t->assertContains('private LoggerInterface $logger', $backupController, 'Backup controller should inject a logger for internal exception details');
			$t->assertContains('loggedErrorResponse(', $backupController, 'Backup controller should centralize logged generic API errors');
			$t->assertContains('$this->logger->error(', $backupController, 'Backup controller should log internal exception details');
			$t->assertContains('Personal export could not be created.', $backupController, 'Personal export create errors should return a generic client message');
			$t->assertNotContains('errorResponse($e->getMessage()', $backupController, 'Backup controller should not expose raw exception messages to clients');
			$t->assertNotContains("['error' => \$e->getMessage()", $backupController, 'Backup controller should not expose raw exception messages in JSON responses');

			$adminBackupController = $t->read('lib/Controller/AdminBackupController.php');
			$t->assertContains('private LoggerInterface $logger', $adminBackupController, 'Admin backup controller should inject a logger for internal exception details');
			$t->assertContains('loggedErrorResponse(', $adminBackupController, 'Admin backup controller should centralize logged generic API errors');
			$t->assertContains('int $status = Http::STATUS_INTERNAL_SERVER_ERROR', $adminBackupController, 'Admin backup controller should preserve validation status codes while returning generic messages');
			$t->assertContains('Http::STATUS_BAD_REQUEST)', $adminBackupController, 'Admin backup validation errors should keep HTTP 400');
			$t->assertNotContains('errorResponse($e->getMessage()', $adminBackupController, 'Admin backup controller should not expose raw exception messages to clients');
			$t->assertNotContains("['error' => \$e->getMessage()", $adminBackupController, 'Admin backup controller should not expose raw exception messages in JSON responses');

			$backupService = $t->read('lib/Service/BackupService.php');
			$t->assertContains('private const BACKUP_TABLE_COLUMNS', $backupService, 'Backup restore should define strict table-column allow-lists');
			$t->assertContains('filterBackupRowColumns($table, $row)', $backupService, 'Backup restore should filter every imported row through the allow-list');
			$t->assertContains('Backup enthält eine nicht erlaubte Spalte', $backupService, 'Backup restore should reject unexpected backup columns');
			$t->assertContains('$row = $this->filterBackupRowColumns($table, $row)', $backupService, 'Backup restore should re-check columns before inserting rows');
			$t->assertContains('public function personalRestoreState(string $userId)', $backupService, 'Personal export list should expose whether restore is possible before opening the modal');
			$t->assertContains("'can_restore' => false", $backupService, 'Personal export list should disable restore for non-empty target users');
			$t->assertContains('$tables = $this->preparePersonalImportTables($archive[\'tables\'], $userId, $sourceUserId)', $backupService, 'Personal restore should normalize multi-user exports before importing rows');
			$t->assertContains('personalImportEntryShareCents(', $backupService, 'Personal restore should import shared entries only with the source user share');
			$t->assertContains('roundPersonalImportShareCents(', $backupService, 'Personal restore should use direct half-up rounding for personal shares');
			$t->assertContains('personalArchiveRestoreInfo($archive, $sourceUserId, $userId)', $backupService, 'Personal export inspect should expose shared-data restore warnings');

			$settingsView = $t->read('src/views/SettingsView.vue');
			$texts = $t->read('src/l10n/texts.js');
			$t->assertContains("confirmation: 'RESTORE'", $settingsView, 'Personal export settings should send explicit restore confirmation');
			$t->assertContains('backup.can_restore === false', $settingsView, 'Personal export settings should disable restore when the target user is not empty');
			$t->assertContains("/inspect`),", $settingsView, 'Personal export settings should inspect the archive before confirming restore');
			$t->assertContains('restoreBackupSharedDataImportMode', $texts, 'Personal export settings should explain personal-share restore mode for shared data');
			$t->assertNotContains('RESTORE_REPORT_STORAGE_KEY', $settingsView, 'Personal export settings should not keep a restore report state');
			$t->assertNotContains('restoreReport = response.data?.restore?.report', $settingsView, 'Personal export settings should not read user restore reports');
			$t->assertNotContains('storeRestoreReport(this.restoreReport)', $settingsView, 'Personal export settings should not store user restore reports');
			$t->assertNotContains('restoreUserMappings', $settingsView, 'Personal export settings should not show user mappings');
			$t->assertNotContains('restoreSkippedRows', $settingsView, 'Personal export settings should not show skipped rows');
			$t->assertContains('$texts.settings.createBackupNow()', $settingsView, 'Settings should expose manual personal export creation');
			$t->assertContains('$texts.settings.latestBackups()', $settingsView, 'Settings should list personal exports');
			$t->assertContains("backups: () => tx('Personal export')", $texts, 'Settings personal export title should be centralized in l10n texts');
		},

		'User reset creates a safety backup and protects shared areas' => function(TestRunner $t): void {
			$routes = require $t->path('appinfo/routes.php');
			$routeNames = array_column($routes['routes'], 'url', 'name');
			$t->assertSame('/api/settings/reset-preview', $routeNames['user#resetPreview'] ?? null, 'User reset preview route should exist');
			$t->assertSame('/api/settings/reset', $routeNames['user#resetAll'] ?? null, 'User reset route should exist');

			$controller = $t->read('lib/Controller/UserController.php');
			$t->assertContains('UserResetService', $controller, 'User controller should use the reset service');
			$t->assertContains('resetPreview(): DataResponse', $controller, 'User controller should expose a reset preview');
			$t->assertContains('resetAll(): DataResponse', $controller, 'User controller should expose the destructive reset endpoint');
			$t->assertContains("getParam('confirmation', '')", $controller, 'User reset should require a server-side confirmation token');
			$t->assertContains('ResetBlockedException', $controller, 'User reset should return structured blockers for open shared areas');

			$resetService = $t->read('lib/Service/UserResetService.php');
			$t->assertContains("CONFIRMATION_TEXT = 'RESET'", $resetService, 'User reset should require the exact RESET confirmation text');
			$t->assertContains("SAFETY_BACKUP_FOLDER = 'CoBudget/Export'", $resetService, 'User reset should write safety exports to the personal export folder');
			$t->assertContains('SAFETY_BACKUP_RETENTION = 8', $resetService, 'User reset should keep a conservative safety-backup retention');
			$t->assertContains('createBackup($userId, self::SAFETY_BACKUP_FOLDER', $resetService, 'User reset should create a safety backup before deleting data');
			$t->assertContains('blocking_shared_projects', $resetService, 'User reset preview should expose shared areas that block the reset');
			$t->assertContains('countUnsettledProjectEntries', $resetService, 'User reset should block shared areas with open entries');
			$t->assertContains('transferable_shared_projects', $resetService, 'User reset preview should report owned settled shared areas whose member shares will be preserved');
				$t->assertContains('entryProjectionService->detachSettledMember($projectId', $resetService, 'User reset should detach already-materialized personal payments before deleting an owned shared area');
				$t->assertContains('transferred_personal_entries', $resetService, 'User reset should report preserved personal payments for other members');
				$t->assertContains('transferred_attachments', $resetService, 'User reset should report preserved personal receipt copies for other members');
			$t->assertContains('leaveSettledSharedProject', $resetService, 'User reset should leave settled shared areas created by another member');
			$t->assertContains('$fileOwnerUserId !== null', $resetService, 'User reset should never delete another members receipt file');
			$t->assertContains("getUserValue(\$userId, self::APP_ID, 'delete_receipts_with_entry'", $resetService, 'User reset should respect the receipt file deletion setting');
			$t->assertContains('resetUserSettings', $resetService, 'User reset should reset all user settings to defaults');
			$t->assertContains('createDefaultWorkspaceForUser', $resetService, 'User reset should recreate a default main workspace');

			$settingsView = $t->read('src/views/SettingsView.vue');
			$texts = $t->read('src/l10n/texts.js');
			$t->assertContains('resetTitle()', $settingsView, 'Settings should expose the reset section as the final danger action');
			$t->assertContains("resetTitle: () => tx('Delete everything and reset')", $texts, 'Reset section title should be centralized in l10n texts');
			$t->assertContains('/apps/cobudget/api/settings/reset-preview', $settingsView, 'Settings reset UI should load the reset preview');
			$t->assertContains('/apps/cobudget/api/settings/reset', $settingsView, 'Settings reset UI should call the reset endpoint');
			$t->assertContains("requiredText: 'RESET'", $settingsView, 'Settings reset UI should require explicit RESET entry');
			$t->assertContains('clearWorkspaceId()', $settingsView, 'Settings reset UI should clear stale active workspace selection through the shared storage helper');
		},

		'Data integrity command reports orphan references and duplicate visible names' => function(TestRunner $t): void {
			$command = $t->read('lib/Command/CheckDataIntegrityCommand.php');
			$t->assertContains("setName('cobudget:integrity:check')", $command, 'Data integrity command should expose a stable OCC name');
			$t->assertContains("addOption('repair'", $command, 'Data integrity command should offer an explicit repair option');
			$t->assertContains("addOption('merge-category'", $command, 'Data integrity command should offer an explicit category merge option');
			$t->assertContains("addOption('merge-payment-partner'", $command, 'Data integrity command should offer an explicit payment partner merge option');
			$t->assertContains('dataIntegrityService->inspect()', $command, 'Data integrity command should inspect without modifying data by default');
			$t->assertContains('dataIntegrityService->repair($report)', $command, 'Data integrity command should repair only after inspection');
			$t->assertContains("mergeDuplicate('category'", $command, 'Data integrity command should merge category duplicates only when requested');
			$t->assertContains("mergeDuplicate('payment_partner'", $command, 'Data integrity command should merge payment partner duplicates only when requested');
			$t->assertContains('Zum Reparieren: occ cobudget:integrity:check --repair', $command, 'Data integrity command should print the repair command');
			$t->assertContains('Merge-Vorschlag: occ cobudget:integrity:check --%s=%d:%s', $command, 'Data integrity command should print duplicate merge suggestions');
			$t->assertContains('Sichtbare Namens-Dubletten', $command, 'Data integrity command should report visible duplicate names');
			$t->assertContains('Dubletten werden nur mit explizitem Merge-Befehl zusammengefuehrt', $command, 'Data integrity command should avoid risky automatic merges');

			$service = $t->read('lib/Service/DataIntegrityService.php');
			$t->assertContains('orphanReferences', $service, 'Data integrity service should report orphan references');
			$t->assertContains('duplicateVisibleNames', $service, 'Data integrity service should report duplicate visible names');
			$t->assertContains('MERGE_TARGETS', $service, 'Data integrity service should define safe merge targets');
			$t->assertContains('public function mergeDuplicate', $service, 'Data integrity service should support explicit duplicate merges');
			$t->assertContains('assertRowsCanBeMerged', $service, 'Data integrity service should validate duplicate rows before merging');
			$t->assertContains('replaceReferences(\'cobudget_entries\'', $service, 'Data integrity service should update entry references while merging');
			$t->assertContains('replaceBudgetCriteriaReferences', $service, 'Data integrity service should update budget criteria for category merges');
			$t->assertContains('deleteRows($table, $mergeIds)', $service, 'Data integrity service should remove merged duplicate rows');
			foreach ([
				'cobudget_entries',
				'cobudget_categories',
				'cobudget_payment_partners',
				'cobudget_projects',
			] as $table) {
				$t->assertContains("'" . $table . "'", $service, 'Data integrity service should inspect table ' . $table);
			}

			$repair = $t->methodBody('lib/Service/DataIntegrityService.php', 'repair');
			$t->assertContains('beginTransaction()', $repair, 'Data integrity repair should run in a transaction');
			$t->assertContains('commit()', $repair, 'Data integrity repair should commit successful repairs');
			$t->assertContains('rollBack()', $repair, 'Data integrity repair should roll back failed repairs');
			$t->assertContains('clearReference(', $repair, 'Data integrity repair should clear orphan references');

			$clearReference = $t->methodBody('lib/Service/DataIntegrityService.php', 'clearReference');
			$t->assertContains("set(\$column, \$qb->createNamedParameter(null, \\PDO::PARAM_NULL))", $clearReference, 'Data integrity repair should null invalid references');

				$duplicates = $t->methodBody('lib/Service/DataIntegrityService.php', 'duplicateVisibleNames');
				$t->assertContains('normalizeVisibleName($name)', $duplicates, 'Data integrity duplicate detection should normalize names');
				$t->assertContains('duplicateScopeKey($row)', $duplicates, 'Data integrity duplicate detection should include user/workspace/project/global scope');
				$t->assertContains('isVisibleNameRow($row)', $duplicates, 'Data integrity duplicate detection should skip hidden rows');
				$t->assertContains("'repairable' => false", $duplicates, 'Visible name duplicates should be reported but not auto-repaired');

				$duplicateScopeKey = $t->methodBody('lib/Service/DataIntegrityService.php', 'duplicateScopeKey');
				foreach (['user_id', 'workspace_id', 'project_id', 'is_global'] as $scopeColumn) {
					$t->assertContains("'" . $scopeColumn . "'", $duplicateScopeKey, 'Duplicate merge scope should include ' . $scopeColumn);
				}

				$mergeGuard = $t->methodBody('lib/Service/DataIntegrityService.php', 'assertRowsCanBeMerged');
				$t->assertContains('rowsHaveSameDuplicateScope($keepRow, $mergeRow)', $mergeGuard, 'Explicit duplicate merges should reject rows from different scopes');

			$routes = require $t->path('appinfo/routes.php');
			$routeNames = array_column($routes['routes'], 'url', 'name');
			$t->assertTrue(($routeNames['integrity#inspect'] ?? null) === '/api/admin/integrity', 'Integrity inspect route should exist in the admin API');
			$t->assertTrue(($routeNames['integrity#repair'] ?? null) === '/api/admin/integrity/repair', 'Integrity repair route should exist in the admin API');
			$t->assertTrue(($routeNames['integrity#merge'] ?? null) === '/api/admin/integrity/merge', 'Integrity merge route should exist in the admin API');

			$controller = $t->read('lib/Controller/IntegrityController.php');
			$t->assertContains('DataIntegrityService', $controller, 'Integrity controller should use the shared integrity service');
			$t->assertContains('IGroupManager', $controller, 'Integrity controller should inject the Nextcloud admin group manager');
			$t->assertContains('IUserSession', $controller, 'Integrity controller should check the current user');
			$t->assertContains('requireAdmin()', $controller, 'Integrity controller should use an explicit admin guard');
			$t->assertContains('groupManager->isAdmin', $controller, 'Integrity controller should check Nextcloud admin status');
			$t->assertContains('dataIntegrityService->inspect()', $controller, 'Integrity controller should expose inspect without modifying data');
			$t->assertContains('dataIntegrityService->repair($report)', $controller, 'Integrity controller should repair from a fresh report');
			$t->assertContains('dataIntegrityService->mergeDuplicate($type, $keepId, $mergeIds)', $controller, 'Integrity controller should expose explicit duplicate merges');
			$t->assertContains("['error' => \$this->l10n->t(\$message)]", $controller, 'Integrity controller should return JSON errors');

			$adminSettings = $t->read('src/components/AdminSettings.vue');
			$texts = $t->read('src/l10n/texts.js');
			$t->assertContains('/apps/cobudget/api/admin/integrity', $adminSettings, 'Admin settings should load the integrity report');
			$t->assertContains('/apps/cobudget/api/admin/integrity/repair', $adminSettings, 'Admin settings should trigger orphan-reference repair');
			$t->assertContains('/apps/cobudget/api/admin/integrity/merge', $adminSettings, 'Admin settings should trigger explicit duplicate merges');
			$t->assertContains('dataQuality()', $adminSettings, 'Admin settings should show a data quality section');
			$t->assertContains("dataQuality: () => tx('Data quality')", $texts, 'Admin data quality title should be centralized in l10n texts');
			$t->assertContains('keepId(id)', $adminSettings, 'Admin settings should require choosing the duplicate row to keep');
		},

		'Budget goals are workspace-scoped and evaluated with personal shares' => function(TestRunner $t): void {
			$routes = require $t->path('appinfo/routes.php');
			$routeNames = array_column($routes['routes'], 'url', 'name');
			$t->assertTrue(($routeNames['budget#index'] ?? null) === '/api/budgets', 'Budget list route should exist');
			$t->assertTrue(($routeNames['budget#create'] ?? null) === '/api/budgets', 'Budget create route should exist');
			$t->assertTrue(($routeNames['budget#update'] ?? null) === '/api/budgets/{id}', 'Budget update route should exist');
			$t->assertTrue(($routeNames['budget#destroy'] ?? null) === '/api/budgets/{id}', 'Budget delete route should exist');

			$migration = $t->read('lib/Migration/Version000001Date20260713000000.php');
			$t->assertContains('cobudget_budget_goals', $migration, 'Budget migration should create the goals table');
			$t->assertContains("'amount_cents'", $migration, 'Budget migration should store amounts as integer cents');
			$t->assertContains("'criteria_json'", $migration, 'Budget migration should store flexible criteria JSON');
			$t->assertContains("['user_id', 'workspace_id']", $migration, 'Budget migration should index user/workspace lookups');

			$snapshotMigration = $t->read('lib/Migration/Version000001Date20260713000000.php');
			$t->assertContains('cobudget_budget_snapshots', $snapshotMigration, 'Budget snapshot migration should create the history table');
			foreach (["'snapshot_reason'", "'goal_name'", "'spent_cents'", "'planned_cents'", "'buffer_cents'", "'forecast_cents'", "'progress_tenths'", "'status'"] as $column) {
				$t->assertContains($column, $snapshotMigration, 'Budget snapshot migration should include ' . $column);
			}

			$create = $t->methodBody('lib/Controller/BudgetController.php', 'create');
			$t->assertContains('validateBudgetPayload($name, $amount, $period, $mode, $criteria, $workspaceId)', $create, 'Budget create should validate through one payload helper');
			$t->assertContains("insert('cobudget_budget_goals')", $create, 'Budget create should insert into the budget table');
			foreach (["'user_id'", "'workspace_id'", "'amount_cents'", "'criteria_json'"] as $column) {
				$t->assertContains($column, $create, 'Budget create should write ' . $column);
			}

			$update = $t->methodBody('lib/Controller/BudgetController.php', 'update');
			$t->assertContains('BudgetSnapshotService', $t->read('lib/Controller/BudgetController.php'), 'Budget controller should inject snapshot service');
			$t->assertContains('loadBudgetGoal($id, $workspaceId)', $update, 'Budget update should load only current user/workspace goals');
			$t->assertContains("snapshotGoalForCurrentPeriod((string)\$this->userId, \$currentGoal, 'changed')", $update, 'Budget update should snapshot the previous goal state');
			$t->assertContains("update('cobudget_budget_goals')", $update, 'Budget update should update the budget table');
			$t->assertContains("set('amount_cents'", $update, 'Budget update should preserve integer cents');
			$t->assertContains("set('criteria_json'", $update, 'Budget update should persist normalized criteria');
			$t->assertContains("eq('user_id'", $update, 'Budget update should scope by user');
			$t->assertContains("eq('workspace_id'", $update, 'Budget update should scope by workspace');

			$destroy = $t->methodBody('lib/Controller/BudgetController.php', 'destroy');
			$t->assertContains('loadBudgetGoal($id, $workspaceId)', $destroy, 'Budget delete should load the current goal before deleting');
			$t->assertContains("snapshotGoalForCurrentPeriod((string)\$this->userId, \$currentGoal, 'deleted')", $destroy, 'Budget delete should snapshot the final goal state');
			$t->assertContains("delete('cobudget_budget_goals')", $destroy, 'Budget delete should delete from the budget table');
			$t->assertContains("eq('user_id'", $destroy, 'Budget delete should scope by user');
			$t->assertContains("eq('workspace_id'", $destroy, 'Budget delete should scope by workspace');

			$validation = $t->methodBody('lib/Controller/BudgetController.php', 'validateBudgetPayload');
			$t->assertContains('validateRequiredName($name', $validation, 'Budget validation should reject empty names');
			$t->assertContains("validateAmountCents(\$amount, \$amountCents, false, 'Invalid budget')", $validation, 'Budget validation should use the shared cents validator');
			$t->assertContains("in_array(\$period, ['month', 'year'], true)", $validation, 'Budget validation should allow only supported periods');
			$t->assertContains("in_array(\$mode, ['flexible', 'hard'], true)", $validation, 'Budget validation should allow only supported modes');
			$t->assertContains('normalizeCriteria($criteria)', $validation, 'Budget validation should normalize criteria');
			$t->assertContains('validateCriteria($criteria, $workspaceId)', $validation, 'Budget validation should verify referenced ids');

			$validateCriteria = $t->methodBody('lib/Controller/BudgetController.php', 'validateCriteria');
			$t->assertContains('projectMemberInActiveWorkspace($rule[\'projectId\'])', $validateCriteria, 'Budget project criteria should require membership in the active workspace');
			$t->assertContains('categorySelectableForBudget($rule[\'categoryId\'], $workspaceId)', $validateCriteria, 'Budget category criteria should be checked for selectable active-workspace categories');

			$entries = $t->methodBody('lib/Controller/BudgetController.php', 'loadVisibleExpenseEntries');
			$t->assertContains("eq('e.workspace_id'", $entries, 'Budget entries should be scoped to the active workspace');
			$t->assertContains("eq('e.type'", $entries, 'Budget entries should include only expenses');
			$t->assertContains("eq('e.user_id'", $entries, 'Budget personal entries should be scoped to the current user');
			$t->assertContains("eq('e.entry_kind'", $entries, 'Budget evaluation should count only materialized personal payments');
			$t->assertNotContains('cobudget_members', $entries, 'Budget evaluation must not count shared source payments a second time');
			$t->assertContains("'e.split_user_id'", $entries, 'Budget entries should expose explicit single-user split targets');

			$evaluateGoal = $t->methodBody('lib/Controller/BudgetController.php', 'evaluateGoal');
			$t->assertContains('$spentCents += max(0, $this->amountCentsFromRow($entry) ?? 0)', $evaluateGoal, 'Budget evaluation should sum the exact materialized personal cents');
			$t->assertNotContains('entryPersonalCents', $evaluateGoal, 'Budget evaluation must not recalculate a materialized share from current area defaults');

			$entryMatchesCriteria = $t->methodBody('lib/Controller/BudgetController.php', 'entryMatchesCriteria');
			$t->assertContains("if (\$rules === []) {\n\t\t\treturn true;", $entryMatchesCriteria, 'Budget goals without criteria should match all visible expenses');
			$t->assertContains("(\$rule['projectId'] ?? null) !== null", $entryMatchesCriteria, 'Budget criteria rows should support project matching');
			$t->assertContains("(\$rule['categoryId'] ?? null) !== null", $entryMatchesCriteria, 'Budget criteria rows should support category matching');
			$t->assertContains('self::TAG_COLUMNS[$tag]', $entryMatchesCriteria, 'Budget criteria rows should support Kennzeichen matching');
			$t->assertContains('return true;', $entryMatchesCriteria, 'Budget criteria rows should match when all chosen values in one row fit');

			$snapshotService = $t->read('lib/Service/BudgetSnapshotService.php');
			$t->assertContains('public function snapshotGoalForCurrentPeriod', $snapshotService, 'Budget snapshot service should snapshot changed goals');
			$t->assertContains('public function createDueSnapshots', $snapshotService, 'Budget snapshot service should create period close snapshots');
			$t->assertContains('public function history', $snapshotService, 'Budget snapshot service should expose history for analytics');
			$t->assertContains("cobudget_budget_snapshots", $snapshotService, 'Budget snapshot service should write the snapshot table');
			$t->assertContains("'period_closed'", $snapshotService, 'Budget snapshot service should distinguish closed periods');
			$t->assertContains('$spentCents += max(0, $this->amountCentsFromRow($entry) ?? 0)', $snapshotService, 'Budget snapshots should sum exact materialized personal cents');
			$t->assertNotContains('entryShareCentsForUser', $snapshotService, 'Budget snapshots must not recalculate materialized shares');
			$t->assertContains("'e.split_user_id'", $snapshotService, 'Budget snapshots should include explicit single-user split targets');
			$t->assertContains('snapshotExists', $snapshotService, 'Budget snapshot cron should avoid duplicate closed-period snapshots');

			$snapshotHistory = $t->methodBody('lib/Service/BudgetSnapshotService.php', 'history');
			$t->assertContains("innerJoin('s', 'cobudget_budget_goals'", $snapshotHistory, 'Budget snapshot history should only show snapshots for existing goals');
			$t->assertContains("eq('g.id', 's.budget_goal_id')", $snapshotHistory, 'Budget snapshot history should hide deleted budget goals');

			$snapshotJob = $t->read('lib/Cron/BudgetSnapshotJob.php');
			$t->assertContains('createDueSnapshots()', $snapshotJob, 'Budget snapshot job should create due snapshots');

			$infoXml = $t->read('appinfo/info.xml');
			$t->assertContains('OCA\\CoBudget\\Cron\\BudgetSnapshotJob', $infoXml, 'Budget snapshot job should be listed in app metadata');
			$packageJson = json_decode($t->read('package.json'), true);
			$packageVersion = is_array($packageJson) ? ($packageJson['version'] ?? null) : null;
			if (!$packageVersion || preg_match('/<version>([^<]+)<\/version>/', $infoXml, $versionMatch) !== 1 || $versionMatch[1] !== $packageVersion) {
				throw new \RuntimeException('appinfo/info.xml version should match package.json');
			}
		},

		'Entry attachments are feature-gated and workspace-scoped' => function(TestRunner $t): void {
			$routes = require $t->path('appinfo/routes.php');
			$routeNames = array_column($routes['routes'], 'url', 'name');
			$t->assertTrue(($routeNames['entry#attachments'] ?? null) === '/api/entries/{id}/attachments', 'Entry attachment list route should exist');
			$t->assertTrue(($routeNames['entry#uploadAttachment'] ?? null) === '/api/entries/{id}/attachments', 'Entry attachment upload route should exist');
			$t->assertTrue(($routeNames['entry#downloadAttachment'] ?? null) === '/api/entries/{id}/attachments/{attachmentId}/download', 'Entry attachment display route should exist');
			$t->assertTrue(($routeNames['entry#destroyAttachment'] ?? null) === '/api/entries/{id}/attachments/{attachmentId}', 'Entry attachment delete route should exist');

			$migration = $t->read('lib/Migration/Version000001Date20260713000000.php');
			foreach (["'cobudget_entry_attachments'", "'entry_id'", "'workspace_id'", "'owner_user_id'", "'file_path'", "'file_name'"] as $needle) {
				$t->assertContains($needle, $migration, 'Attachment migration should include ' . $needle);
			}

			$entrySource = $t->read('lib/Controller/EntryController.php');
			$t->assertContains('StreamResponse', $entrySource, 'Attachment downloads should render files inline where possible');
			$t->assertContains('#[NoCSRFRequired]', $entrySource, 'Attachment display route should allow direct browser opening without CSRF failure');

			foreach (['attachments', 'uploadAttachment', 'downloadAttachment', 'destroyAttachment'] as $method) {
				$body = $t->methodBody('lib/Controller/EntryController.php', $method);
				$t->assertContains('receiptsEnabled()', $body, 'Attachment ' . $method . ' should respect the receipts feature flag');
				$t->assertContains('validatePositiveId($id)', $body, 'Attachment ' . $method . ' should validate entry ids');
				$t->assertContains('entryVisibleInActiveWorkspace($id)', $body, 'Attachment ' . $method . ' should require a visible active-workspace entry');
			}

			$download = $t->methodBody('lib/Controller/EntryController.php', 'downloadAttachment');
			$t->assertContains('$workspaceId !== null && (int)$workspaceId !== $activeWorkspaceId', $download, 'Attachment display with explicit workspace should reject mismatched workspaces');
			$t->assertContains('fetchEntryAttachment($attachmentId, $id, (int)$activeWorkspaceId)', $download, 'Attachment display should load the exact entry/workspace attachment row');
			$t->assertContains('Content-Disposition\' => "inline;', $download, 'Attachment display should use inline file responses');

			$fetchList = $t->methodBody('lib/Controller/EntryController.php', 'fetchEntryAttachments');
			$t->assertContains("eq('entry_id'", $fetchList, 'Attachment lists should scope by entry id');
			$t->assertContains("eq('workspace_id'", $fetchList, 'Attachment lists should scope by workspace id');

			$fetchOne = $t->methodBody('lib/Controller/EntryController.php', 'fetchEntryAttachment');
			$t->assertContains("eq('id'", $fetchOne, 'Single attachment lookup should scope by attachment id');
			$t->assertContains("eq('entry_id'", $fetchOne, 'Single attachment lookup should scope by entry id');
			$t->assertContains("eq('workspace_id'", $fetchOne, 'Single attachment lookup should scope by workspace id');

			$destroyAttachment = $t->methodBody('lib/Controller/EntryController.php', 'destroyAttachment');
			$t->assertContains('attachmentOwnerUserId($attachment)', $destroyAttachment, 'Direct receipt deletion should resolve the Nextcloud Files owner');
			$t->assertContains('$ownerUserId !== (string)$this->userId', $destroyAttachment, 'Direct receipt deletion should reject other area members');
			$t->assertContains('Http::STATUS_FORBIDDEN', $destroyAttachment, 'Foreign receipt deletion should return forbidden');
			$t->assertContains('deleteAttachmentRow($attachmentId, $id, (int)$workspaceId, $ownerUserId)', $destroyAttachment, 'Direct receipt row deletion should carry the verified owner scope');

			$deleteAttachmentRow = $t->methodBody('lib/Controller/EntryController.php', 'deleteAttachmentRow');
			$t->assertContains("eq('owner_user_id'", $deleteAttachmentRow, 'Receipt row deletion should include the verified owner in the SQL scope');

			$folderPath = $t->methodBody('lib/Controller/EntryController.php', 'attachmentFolderPath');
			$t->assertContains("'receipt_storage_folder'", $folderPath, 'Attachment folders should use the configurable base path');
			$t->assertContains("'receipt_folder_grouping'", $folderPath, 'Attachment folders should use the configurable grouping');
			$t->assertContains("date('Y'", $folderPath, 'Attachment folders should support yearly grouping');
			$t->assertContains("date('m'", $folderPath, 'Attachment folders should support monthly grouping');

			$normalizeFolder = $t->methodBody('lib/Controller/EntryController.php', 'normalizedReceiptStorageFolder');
			$t->assertContains("str_contains(\$folder, '\\\\')", $normalizeFolder, 'Attachment folder normalization should reject backslashes');
			$t->assertContains("preg_match('~(^|/)\\.\\.(/|$)~'", $normalizeFolder, 'Attachment folder normalization should reject path traversal');
			$t->assertContains("return 'CoBudget/Belege';", $normalizeFolder, 'Attachment folder normalization should fall back to the default path');

			$deleteEntryRows = $t->methodBody('lib/Controller/EntryController.php', 'deleteEntryAttachmentRows');
			$deleteEntryFiles = $t->methodBody('lib/Controller/EntryController.php', 'deleteEntryAttachmentFilesAfterCommit');
			$t->assertContains("delete('cobudget_entry_attachments')", $deleteEntryRows, 'Entry deletion should remove attachment rows transactionally');
			$t->assertContains("eq('workspace_id'", $deleteEntryRows, 'Entry attachment row cleanup should stay workspace-scoped');
			$t->assertContains('ownerWantsAttachmentFileDeletedWithEntry($attachment)', $deleteEntryFiles, 'Entry deletion should evaluate automatic file cleanup per receipt owner after commit');
			$t->assertContains('deleteAttachmentFileAfterCommit($attachment)', $deleteEntryFiles, 'Entry deletion should defer physical receipt cleanup until after commit');

			$ownerPreference = $t->methodBody('lib/Controller/EntryController.php', 'ownerWantsAttachmentFileDeletedWithEntry');
			$t->assertContains('attachmentOwnerUserId($attachment)', $ownerPreference, 'Automatic file cleanup should resolve the stored file owner');
			$t->assertContains("getUserValue(\$ownerUserId, 'cobudget', 'delete_receipts_with_entry'", $ownerPreference, 'Automatic file cleanup should use the file owner setting rather than the deleting member setting');
		},

		'User settings validate values through shared helpers' => function(TestRunner $t): void {
			$currencyDefaults = $t->read('lib/Controller/WorkspaceAwareTrait.php');
			$t->assertContains('CURRENCY_BY_COUNTRY', $currencyDefaults, 'User settings should map common locales to currencies');
			$t->assertContains("'AT' => 'EUR'", $currencyDefaults, 'Austrian locale should default to EUR');
			$t->assertContains("'CH' => 'CHF'", $currencyDefaults, 'Swiss locale should default to CHF');
			$t->assertContains("'US' => 'USD'", $currencyDefaults, 'US locale should default to USD');

			$getSettings = $t->methodBody('lib/Controller/UserController.php', 'getSettings');
			foreach (['enable_child_related', 'enable_important_payments', 'enable_review_payments', 'enable_tax_relevant', 'enable_budget_goals', 'enable_advanced_master_data', 'enable_projects', 'enable_shared_projects', 'notify_project_entries', 'notify_project_settlements', 'enable_receipts', 'show_nextcloud_header_desktop', 'show_nextcloud_header_mobile', 'receipt_storage_folder', 'receipt_folder_grouping', 'delete_receipts_with_entry'] as $setting) {
				$t->assertContains("'" . $setting . "'", $getSettings, 'Settings should expose ' . $setting);
			}
			$t->assertContains('effectiveCurrency()', $getSettings, 'Settings should expose an effective currency even before the user saves settings');

			$saveSettings = $t->methodBody('lib/Controller/UserController.php', 'saveSettings');
			$t->assertContains('validateCurrencySetting($currency)', $saveSettings, 'Settings should validate currency centrally');
			$t->assertContains('detectCurrencyFromLocale()', $saveSettings, 'Settings should auto-fill empty currency settings from the Nextcloud locale');
			$t->assertContains('validateDefaultStartPage($default_start_page)', $saveSettings, 'Settings should validate default start page centrally');
			$t->assertContains('validateEntriesPerPage($entries_per_page)', $saveSettings, 'Settings should validate entry page size centrally');
			$t->assertContains('validateReceiptStorageFolder($receipt_storage_folder)', $saveSettings, 'Settings should validate receipt storage folders');
			$t->assertContains('validateReceiptFolderGrouping($receipt_folder_grouping)', $saveSettings, 'Settings should validate receipt folder grouping');
			foreach (['enable_child_related', 'enable_important_payments', 'enable_review_payments', 'enable_tax_relevant', 'enable_budget_goals', 'enable_advanced_master_data', 'enable_projects', 'enable_shared_projects', 'notify_project_entries', 'notify_project_settlements', 'enable_receipts', 'show_nextcloud_header_desktop', 'show_nextcloud_header_mobile', 'receipt_storage_folder', 'receipt_folder_grouping', 'delete_receipts_with_entry'] as $setting) {
				$t->assertContains($setting, $saveSettings, 'Settings should persist ' . $setting);
			}

			$projectCreate = $t->methodBody('lib/Controller/ProjectController.php', 'create');
			$projectAddMember = $t->methodBody('lib/Controller/ProjectController.php', 'addMember');
			$t->assertContains('sharedProjectsEnabled()', $projectCreate, 'Project creation should honor the shared areas setting');
			$t->assertContains("'share_basis_points'", $projectCreate, 'Project creation should persist member shares');
			$t->assertContains('Shared areas are disabled.', $projectAddMember, 'Adding members should be blocked when shared areas are disabled');
			$t->assertContains('userSearchAllowed()', $projectAddMember, 'Adding members should honor the Nextcloud user enumeration policy');
			$t->assertNotContains("'User not found'", $projectAddMember, 'Adding members should not disclose guessed account existence');
		},

		'Shared area notifications are user-scoped and opt-out aware' => function(TestRunner $t): void {
			$entryCreate = $t->methodBody('lib/Controller/EntryController.php', 'create');
			$t->assertContains('ProjectNotificationService', $t->read('lib/Controller/EntryController.php'), 'EntryController should inject project notifications');
			$t->assertContains('notifyEntryCreated', $entryCreate, 'Entry creation should notify other shared area members');

			$settle = $t->methodBody('lib/Controller/ProjectController.php', 'settle');
			$t->assertContains('prepareSettlementNotifications', $settle, 'Settlement should prepare notifications before DB changes');
			$t->assertContains('sendPreparedNotifications', $settle, 'Settlement should notify only after the transaction commits');

			$service = $t->read('lib/Service/ProjectNotificationService.php');
			$t->assertContains('SETTING_NOTIFY_ENTRIES', $service, 'Project notification service should use an entry setting');
			$t->assertContains('SETTING_NOTIFY_SETTLEMENTS', $service, 'Project notification service should use a settlement setting');
			$t->assertContains('$recipientUserId === $actorUserId', $service, 'Project notification service should skip the acting user');
			$t->assertContains('count($members) <= 1', $service, 'Project notification service should skip solo areas');
		},

		'Project details expose dashboard metrics' => function(TestRunner $t): void {
			$show = $t->methodBody('lib/Controller/ProjectController.php', 'show');
			$t->assertContains("\$project['dashboard']", $show, 'Project detail response should include project dashboard metrics');
			$t->assertContains('calculateProjectDashboard($id, $members, $workspaceId)', $show, 'Project detail should calculate dashboard metrics with configured member shares');

			$dashboard = $t->methodBody('lib/Controller/ProjectController.php', 'calculateProjectDashboard');
			$t->assertContains('storedOrCalculatedShareCents', $dashboard, 'Project dashboard should prefer stored payment allocations');
			$t->assertContains('is_settled', $dashboard, 'Project dashboard should split open and settled entries');
			$t->assertContains('activePersonal', $t->methodBody('lib/Controller/ProjectController.php', 'normalizeProjectDashboard'), 'Project dashboard should expose personal open totals');
			$t->assertContains('allPersonal', $t->methodBody('lib/Controller/ProjectController.php', 'normalizeProjectDashboard'), 'Project dashboard should expose personal totals including settled entries');
		},

		'Flexible area shares are persisted and used by entries' => function(TestRunner $t): void {
			$routes = require $t->path('appinfo/routes.php');
			$routeNames = array_column($routes['routes'], 'url', 'name');
			$t->assertTrue(($routeNames['project#updateShares'] ?? null) === '/api/projects/{id}/shares', 'Project share update route should exist');

			$migration = $t->read('lib/Migration/Version000001Date20260713000000.php');
			$t->assertContains("'share_basis_points'", $migration, 'Flexible shares migration should add member share_basis_points');
				$t->assertContains("'split_mode'", $migration, 'Flexible shares migration should add payment split_mode');
				$t->assertContains("'split_user_id'", $migration, 'Flexible shares migration should add payment split target users');

			$trait = $t->read('lib/Controller/WorkspaceAwareTrait.php');
			$t->assertContains('normalizeSplitMode', $trait, 'Workspace trait should normalize split mode');
			$t->assertContains('validateSplitMode', $trait, 'Workspace trait should validate split mode');
			$t->assertContains('entrySplitTargetUserId', $trait, 'Workspace trait should resolve single-user split targets');
			$t->assertContains('validateProjectSplitUser', $trait, 'Workspace trait should validate single-user split targets');
			$t->assertContains('memberShareBasisPoints', $trait, 'Workspace trait should normalize member shares');
			$t->assertContains('distributeAmountCents', $trait, 'Workspace trait should distribute cents without losing remainders');
			$t->assertContains('entryShareCentsForUser', $trait, 'Workspace trait should calculate one users entry share');

				$updateShares = $t->methodBody('lib/Controller/ProjectController.php', 'updateShares');
				$t->assertContains('requireProjectOwner($id)', $updateShares, 'Project share updates should require the area creator');
				$t->assertNotContains('$shareBasisPoints % 100 !== 0', $updateShares, 'Project share updates should allow two-decimal-place basis points');
				$t->assertContains('$shareBasisPoints < 0 || $shareBasisPoints > 10000', $updateShares, 'Project share updates should validate the 0..10000 basis point range');
				$t->assertContains('array_sum($normalizedShares) !== 10000', $updateShares, 'Project share updates should require exactly 100 percent');
				$t->assertContains("update('cobudget_members')", $updateShares, 'Project share updates should write members');
				$t->assertContains("set('share_basis_points'", $updateShares, 'Project share updates should write share_basis_points');

			$entryCreate = $t->methodBody('lib/Controller/EntryController.php', 'create');
			$t->assertContains('validateSplitMode($splitMode)', $entryCreate, 'Entry create should accept and validate splitMode');
			$t->assertContains('validateProjectSplitUser($projectId, $splitMode, $splitUserId, $entryUserId)', $entryCreate, 'Entry create should validate single-user split targets');
			$t->assertContains("'split_mode' => \$qb->createNamedParameter(\$splitMode)", $entryCreate, 'Entry create should persist split mode');
			$t->assertContains("'split_user_id' => \$qb->createNamedParameter(\$splitUserId", $entryCreate, 'Entry create should persist split target');

			$entryUpdate = $t->methodBody('lib/Controller/EntryController.php', 'update');
			$t->assertContains('validateProjectSplitUser($projectId, $splitMode, $splitUserId, $entryUserId)', $entryUpdate, 'Entry update should validate single-user split targets');
			$t->assertContains("set('split_user_id'", $entryUpdate, 'Entry update should persist split target');

			$entryPersonalAmount = $t->methodBody('lib/Controller/EntryController.php', 'entryPersonalAmountCents');
			$t->assertContains("normalizeSplitMode(\$entry['split_mode']", $entryPersonalAmount, 'Dashboard personal amount should inspect split mode');
			$t->assertContains('entrySplitTargetUserId($entry)', $entryPersonalAmount, 'Dashboard personal amount should honor explicit split target user');
			$t->assertContains('$projectShareBasisPoints[$projectId]', $entryPersonalAmount, 'Dashboard personal amount should use fetched share map');

			$entryListPayload = $t->methodBody('lib/Controller/EntryController.php', 'fetchEntryListPayload');
			$t->assertContains('$projectShareBasisPoints === null', $entryListPayload, 'Entry list payload should resolve current-user project shares when not preloaded');
			$t->assertContains('$this->fetchEntryRows($workspaceId', $entryListPayload, 'Entry list payload should fetch table rows through the row helper');
			$t->assertContains('$projectShareBasisPoints, $isInsurance);', $entryListPayload, 'Entry list payload should pass current-user shares to table rows');

			$entryRows = $t->methodBody('lib/Controller/EntryController.php', 'fetchEntryRows');
			$t->assertContains('entryPersonalAmountCents($entry, $projectShareBasisPoints)', $entryRows, 'Entry table rows should expose personal amount using split rules');
			$t->assertContains("'personal_amount_cents'", $entryRows, 'Entry table rows should include personal amount cents for the frontend');
			$t->assertContains("'personal_amount'", $entryRows, 'Entry table rows should include personal amount for the frontend');

				$infoXml = $t->read('appinfo/info.xml');
			$packageJson = json_decode($t->read('package.json'), true);
			$packageVersion = is_array($packageJson) ? ($packageJson['version'] ?? null) : null;
			if (!$packageVersion || preg_match('/<version>([^<]+)<\/version>/', $infoXml, $versionMatch) !== 1 || $versionMatch[1] !== $packageVersion) {
				throw new \RuntimeException('appinfo/info.xml version should match package.json');
			}
		},
	];
