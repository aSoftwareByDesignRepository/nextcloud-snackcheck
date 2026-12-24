<?php

declare(strict_types=1);

namespace OCA\SnackCheck\Tests\Unit\Support;

use OCA\SnackCheck\Support\WireText;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

final class WireTextTest extends TestCase
{
	public function testTranslatesCatalogMessage(): void
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->expects(self::once())
			->method('t')
			->with('Access denied')
			->willReturn('Zugriff verweigert');

		self::assertSame('Zugriff verweigert', WireText::translate($l10n, 'Access denied'));
	}

	public function testFallsBackToOriginalMessageWhenTranslationThrows(): void
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willThrowException(new \RuntimeException('catalog unavailable'));

		self::assertSame('Access denied', WireText::translate($l10n, 'Access denied'));
	}

	public function testEmptyMessageStaysEmptyWithoutCatalogLookup(): void
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->expects(self::never())->method('t');

		self::assertSame('', WireText::translate($l10n, ''));
	}
}
