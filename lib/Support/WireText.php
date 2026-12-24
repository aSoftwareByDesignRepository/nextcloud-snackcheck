<?php

declare(strict_types=1);

namespace OCA\SnackCheck\Support;

use OCP\IL10N;

final class WireText
{
	private function __construct()
	{
	}

	public static function translate(IL10N $l10n, string $message): string
	{
		if ($message === '') {
			return $message;
		}
		try {
			return $l10n->t($message);
		} catch (\Throwable) {
			return $message;
		}
	}
}
