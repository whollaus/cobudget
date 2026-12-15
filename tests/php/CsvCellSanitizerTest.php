<?php

declare(strict_types=1);

namespace CoBudget\Tests;

require_once dirname(__DIR__, 2) . '/lib/Service/CsvCellSanitizer.php';

use CoBudget\Tests\Support\TestRunner;
use OCA\CoBudget\Service\CsvCellSanitizer;

return [
	'CSV text cells neutralize spreadsheet formula prefixes' => function (TestRunner $t): void {
		foreach (['=1+1', '+cmd', '-2+3', '@SUM(A1:A2)', "\tformula", "\rformula", "\nformula", '  =1+1'] as $value) {
			$t->assertSame("'" . $value, CsvCellSanitizer::sanitize($value), 'Dangerous CSV text should be prefixed with an apostrophe: ' . json_encode($value));
		}
	},

	'CSV text cells preserve ordinary user content' => function (TestRunner $t): void {
		foreach (['', 'Lebensmittel', 'Rechnung 4711', '#urlaub', '20 EUR'] as $value) {
			$t->assertSame($value, CsvCellSanitizer::sanitize($value), 'Ordinary CSV text should remain unchanged: ' . $value);
		}
	},

	'RFC-4180 fputcsv with empty escape keeps backslash-quote payloads inside one sanitized cell' => function (TestRunner $t): void {
		$payload = 'note\\";=1+1;x';
		$handle = fopen('php://temp', 'r+');
		$t->assertTrue($handle !== false, 'Temporary stream should open');
		fputcsv($handle, [CsvCellSanitizer::sanitize($payload), '-12.34'], ';', '"', '');
		rewind($handle);
		$csv = stream_get_contents($handle);
		$t->assertSame("\"note\\\"\";=1+1;x\";-12.34\n", $csv, 'fputcsv with empty escape should double quote after backslash');
		rewind($handle);
		$parsed = fgetcsv($handle, 0, ';', '"', '');
		fclose($handle);
		$t->assertSame([$payload, '-12.34'], $parsed, 'RFC-4180 parser should decode back to two intact cells');
	},
];
