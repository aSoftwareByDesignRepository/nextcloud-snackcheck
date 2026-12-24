<?php

declare(strict_types=1);

namespace OCA\SnackCheck\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * Aristoteles MF — createLog must re-validate item + attribution under the period lock.
 */
final class CreateLogUnderLockContractTest extends TestCase
{
	public function testItemAndAttributionResolvedAfterPeriodLock(): void
	{
		$src = (string)file_get_contents(dirname(__DIR__, 3) . '/lib/Service/ConsumptionLogService.php');
		$create = strpos($src, 'public function create(array $input): array');
		self::assertNotFalse($create);
		$begin = strpos($src, 'beginTransaction();', $create);
		$periodLock = strpos($src, 'periodMapper->lockRow', (int)$begin);
		$catalogLock = strpos($src, 'catalog->getForUpdate($itemId)', (int)$periodLock);
		$attribution = strpos($src, 'resolveAttribution', (int)$catalogLock);
		foreach ([$begin, $periodLock, $catalogLock, $attribution] as $pos) {
			self::assertNotFalse($pos);
		}
		self::assertLessThan($periodLock, $begin);
		self::assertLessThan($catalogLock, $periodLock);
		self::assertLessThan($attribution, $catalogLock);
		self::assertStringContainsString('under the same period lock', $src);
		self::assertStringContainsString('period row → catalog row', $src);
		self::assertDoesNotMatchRegularExpression(
			'/public function create\(array \$input\): array[\s\S]*?resolveAttribution\([\s\S]{0,300}?beginTransaction\(\)/',
			$src
		);
	}
}
