<?php

declare(strict_types=1);

namespace OCA\SnackCheck\Tests\Unit\Controller;

use OCA\SnackCheck\Controller\ApiController;
use OCA\SnackCheck\Service\AccessControlService;
use OCA\SnackCheck\Service\LicenseService;
use OCA\SnackCheck\Service\SiteService;
use OCA\SnackCheck\Service\TerminalDeviceService;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

final class ApiErrorMessageContractTest extends TestCase
{
	private function controller(
		IRequest $request,
		?LicenseService $license = null,
		?TerminalDeviceService $terminals = null,
		?SiteService $sites = null,
	): ApiController {
		$session = $this->createMock(IUserSession::class);
		$me = $this->createMock(IUser::class);
		$me->method('getUID')->willReturn('admin');
		$session->method('getUser')->willReturn($me);

		$access = $this->createMock(AccessControlService::class);
		$access->method('assertAppAdmin');

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, $parameters = []) => $text);

		return new ApiController(
			'snackcheck',
			$request,
			$session,
			$access,
			$this->createMock(\OCA\SnackCheck\Service\ConsumptionLogService::class),
			$this->createMock(\OCA\SnackCheck\Service\CatalogService::class),
			$this->createMock(\OCA\SnackCheck\Service\CatalogImageService::class),
			$this->createMock(\OCA\SnackCheck\Service\PeriodService::class),
			$sites ?? $this->createMock(SiteService::class),
			$this->createMock(\OCA\SnackCheck\Service\SettingsService::class),
			$license ?? $this->createMock(LicenseService::class),
			$terminals ?? $this->createMock(TerminalDeviceService::class),
			$this->createMock(\OCA\SnackCheck\Service\LicenseEnforcementService::class),
			$this->createMock(\OCA\SnackCheck\Service\PayrollExportService::class),
			$this->createMock(\OCA\SnackCheck\Service\UnlockService::class),
			$this->createMock(\OCA\SnackCheck\Db\HospAllowMapper::class),
			$this->createMock(\OCA\SnackCheck\Service\PulseService::class),
			$this->createMock(\OCA\SnackCheck\Service\RateLimitService::class),
			$this->createMock(IUserManager::class),
			$this->createMock(\OCA\SnackCheck\Db\ConsumptionLogMapper::class),
			$this->createMock(\OCA\SnackCheck\Service\SubsidyService::class),
			$this->createMock(\OCA\SnackCheck\Service\AdminTotalsService::class),
			$this->createMock(\OCA\SnackCheck\Service\AuditService::class),
			$this->createMock(\OCA\SnackCheck\Service\DigestMailService::class),
			$this->createMock(IGroupManager::class),
			$this->createMock(\OCA\SnackCheck\Service\BrAggregateService::class),
			$this->createMock(\OCA\SnackCheck\Service\ComplimentaryExportService::class),
			$this->createMock(\OCA\SnackCheck\Service\ShelfQrService::class),
			$l10n,
			new \OCA\SnackCheck\Service\MyMonthStatementPresenter(),
		);
	}

	private function request(array $params): IRequest
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => $params[$key] ?? $default
		);
		return $request;
	}

	public function testLicenseApplyRejectionCarriesHumanMessageNotMachineCode(): void
	{
		$license = $this->createMock(LicenseService::class);
		$license->method('applyLicenseKey')->willReturn(false);
		$license->method('getLastApplyErrorCode')->willReturn('INVALID_FORMAT');

		$res = $this->controller($this->request(['licenseKey' => 'bad']), $license)->applyLicense();
		$body = $res->getData();

		self::assertSame(422, $res->getStatus());
		self::assertSame('INVALID_FORMAT', $body['error']['code']);
		self::assertSame(
			'The license key format is invalid. Please paste the complete key as a single line.',
			$body['error']['message'],
		);
	}

	public function testTerminalRegisterRejectionCarriesHumanMessageNotMachineCode(): void
	{
		$terminals = $this->createMock(TerminalDeviceService::class);
		$terminals->method('register')->willReturn(['ok' => false, 'error' => 'invalid_label']);
		$sites = $this->createMock(SiteService::class);
		$sites->method('requireExplicitSiteId')->willReturn(1);

		$res = $this->controller(
			$this->request(['label' => '', 'siteId' => 1]),
			null,
			$terminals,
			$sites,
		)->registerTerminal();
		$body = $res->getData();

		self::assertSame(400, $res->getStatus());
		self::assertSame('invalid_label', $body['error']['code']);
		self::assertSame('Please check your entries and try again.', $body['error']['message']);
	}

	public function testTerminalRevokeNotFoundCarriesHumanMessageNotMachineCode(): void
	{
		$terminals = $this->createMock(TerminalDeviceService::class);
		$terminals->method('revoke')->willReturn(['ok' => false, 'error' => 'terminal_not_found']);

		$res = $this->controller($this->request(['deviceId' => 99]), null, $terminals)->revokeTerminal();
		$body = $res->getData();

		self::assertSame(404, $res->getStatus());
		self::assertSame('terminal_not_found', $body['error']['code']);
		self::assertSame('Device not found', $body['error']['message']);
	}
}
