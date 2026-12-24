<?php

declare(strict_types=1);

namespace OCA\SnackCheck\Controller;

use OCA\SnackCheck\Config\InstanceId;
use OCA\SnackCheck\Db\ConsumptionLogMapper as LogMapper;
use OCA\SnackCheck\Db\HospAllowMapper;
use OCA\SnackCheck\Service\AccessControlService;
use OCA\SnackCheck\Service\AdminTotalsService;
use OCA\SnackCheck\Service\AuditService;
use OCA\SnackCheck\Service\BrAggregateService;
use OCA\SnackCheck\Service\CatalogService;
use OCA\SnackCheck\Service\LicenseService;
use OCA\SnackCheck\Service\MyMonthStatementPresenter;
use OCA\SnackCheck\Service\PayrollExportService;
use OCA\SnackCheck\Service\PeriodService;
use OCA\SnackCheck\Service\PulseService;
use OCA\SnackCheck\Service\SettingsSectionCatalog;
use OCA\SnackCheck\Service\SettingsService;
use OCA\SnackCheck\Service\SiteService;
use OCA\SnackCheck\Service\SubsidyService;
use OCA\SnackCheck\Service\TerminalDeviceService;
use OCA\SnackCheck\Support\PeriodDisplay;
use OCA\SnackCheck\Support\SupportUsLinks;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Util;

class PageController extends Controller
{
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly IURLGenerator $urlGenerator,
		private readonly AccessControlService $access,
		private readonly SettingsService $settings,
		private readonly SiteService $sites,
		private readonly CatalogService $catalog,
		private readonly PeriodService $periods,
		private readonly LogMapper $logs,
		private readonly SubsidyService $subsidy,
		private readonly PulseService $pulse,
		private readonly LicenseService $license,
		private readonly TerminalDeviceService $terminals,
		private readonly HospAllowMapper $hospAllow,
		private readonly PayrollExportService $payroll,
		private readonly AuditService $audit,
		private readonly AdminTotalsService $adminTotals,
		private readonly BrAggregateService $brAggregate,
		private readonly SettingsSectionCatalog $settingsSections,
		private readonly IL10N $l10n,
		private readonly MyMonthStatementPresenter $myMonthStatement,
		private readonly InstanceId $instanceId,
		private readonly \OCA\SnackCheck\ConfigTransfer\TransferReceiptStore $transferReceipts,
		private readonly ?\OCA\SnackCheck\Service\ExpenseClaimsBridge $claimsBridge = null,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): RedirectResponse
	{
		return new RedirectResponse($this->urlGenerator->linkToRoute('snackcheck.page.log'));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function log(): TemplateResponse
	{
		$user = $this->requireUser();
		$requested = $this->requestSiteId();
		$sitePickRequired = false;
		$siteId = 0;
		try {
			if (!$this->access->isAppAdmin($user) && $this->access->isKitchenManager($user)) {
				$siteId = $this->access->resolveManagedSiteId($user, $requested);
			} else {
				$siteId = $this->sites->requireExplicitSiteId($requested);
			}
		} catch (\OCA\SnackCheck\Exception\DomainException $e) {
			if (in_array($e->errorCode, ['site_required', 'validation_failed'], true)) {
				$sitePickRequired = true;
			} elseif ($e->errorCode === 'not_found') {
				// Uniform 404 at page level too — never confirm a foreign kitchen exists.
				return $this->denied('not_found', Http::STATUS_NOT_FOUND);
			} else {
				return $this->denied('site');
			}
		}
		$items = $sitePickRequired ? [] : $this->catalog->listActive($siteId);
		$canHosp = $this->settings->isHospitalityEnabled() && $this->hospAllow->isAllowed($user);
		$open = $this->periods->findOpen();
		$canProxy = $siteId > 0 && $this->access->canManageSite($user, $siteId);
		// The dialog promise reflects the STORED routing — a degraded claim
		// mode still shows the claim note so the honest 409 on submit makes
		// sense to the member (INT-05).
		$expenseRouting = $this->settings->getExpenseRoutingStored();
		$expenseMaxCents = $this->settings->getExpenseSelfEntryMaxCents();
		$expenseAvailable = $this->settings->isExpenseEnabled()
			&& $open !== null
			&& !$sitePickRequired
			&& ($this->settings->isExpenseSelfEntryEnabled() || $canProxy);
		$mapped = $this->mapLogItems($items);
		return $this->page('log', [
			'items' => $mapped,
			'itemGroups' => $this->groupLogItems($mapped),
			'siteId' => $siteId,
			'sitePickRequired' => $sitePickRequired,
			'canProxy' => $canProxy,
			'hospitalityAllowed' => $canHosp,
			'periodClosed' => $open === null,
			'expenseAvailable' => $expenseAvailable,
			'expenseSelfEntry' => $this->settings->isExpenseSelfEntryEnabled(),
			'expenseSelfEntryMaxCents' => $expenseMaxCents,
			// Hint shows only when the cap actually restricts someone —
			// the platform maximum is not a meaningful "limit" to announce.
			'expenseSelfEntryCapped' => $expenseMaxCents < \OCA\SnackCheck\Service\ConsumptionLogService::EXPENSE_MAX_CENTS,
			'expenseCanProxy' => $canProxy,
			'expenseClaimRouting' => $expenseRouting === \OCA\SnackCheck\Service\SettingsService::EXPENSE_ROUTING_CLAIM,
		]);
	}

	/**
	 * Claim routing is effective only while EXP is live AND the org's
	 * category/cost-center mapping resolves — any degradation means ledger.
	 */
	private function expenseClaimRoutingReady(): bool
	{
		return ($this->claimsBridge?->routingReady(
			$this->settings->getExpenseClaimCategoryId(),
			$this->settings->getExpenseClaimCostCenterId(),
		)) ?? false;
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function myMonth(): TemplateResponse
	{
		$user = $this->requireUser();
		$period = $this->periods->findOpen() ?? $this->periods->findLatestClosed();
		if ($period === null) {
			return $this->page('mymonth', [
				'periodLabel' => '—',
				'periodClosed' => true,
				'lines' => [],
				'freeQty' => 0,
				'grossCents' => 0,
				'subsidyCents' => 0,
				'subsidyAllowanceCents' => $this->settings->getSubsidyAllowanceCents(),
				'deductCents' => 0,
				'showSubsidyStat' => false,
				'breakdownRows' => [],
				'multiSite' => $this->settings->isMultiSiteEnabled(),
				'expenseQuickLink' => false,
			]);
		}
		$lines = $this->logs->findForUserPeriod((int)$period->getId(), $user);
		$multiSite = $this->settings->isMultiSiteEnabled();
		$siteMap = [];
		if ($multiSite) {
			foreach ($this->sites->listActive() as $s) {
				$siteMap[(int)$s->getId()] = $s->getName();
			}
		}
		$lineArr = [];
		$freeQty = 0;
		foreach ($lines as $l) {
			$bucket = (string)$l->getBillingBucket();
			if ($bucket === 'company_hospitality') {
				continue;
			}
			$free = $bucket === 'personal' && ((int)$l->getLineTotalCents()) === 0;
			if ($free) {
				$freeQty += (int)$l->getQty();
			}
			$lineArr[] = [
				'line_total_cents' => (int)$l->getLineTotalCents(),
				'billing_bucket' => $bucket,
				'voided' => false,
				'name' => $l->getItemNameSnap(),
				'qty' => $l->getQty(),
				'createdAt' => $l->getCreatedAt()?->format('Y-m-d H:i'),
				'id' => $l->getId(),
				'free' => $free,
				'expenseReason' => $bucket === 'personal_credit' ? (string)($l->getExpenseReason() ?? '') : '',
				'siteName' => $multiSite ? ($siteMap[(int)$l->getSiteId()] ?? '') : '',
			];
		}
		$subsidyAllowanceCents = $this->settings->getSubsidyAllowanceCents();
		$calc = $this->subsidy->computeForUser(
			$subsidyAllowanceCents,
			$lineArr,
			$this->settings->isExpenseClampNegativeDeduct(),
		);
		$grossCents = (int)$calc['gross_cents'];
		$subsidyCents = (int)$calc['subsidy_cents'];
		$creditsCents = (int)($calc['credits_cents'] ?? 0);
		$unusedCreditCents = (int)($calc['unused_credit_cents'] ?? 0);
		$deductCents = (int)$calc['deduct_cents'];
		return $this->page('mymonth', [
			'periodLabel' => PeriodDisplay::format((string)$period->getLabel()),
			'periodClosed' => $period->getState() !== 'open',
			'lines' => $lineArr,
			'freeQty' => $freeQty,
			'grossCents' => $grossCents,
			'subsidyCents' => $subsidyCents,
			'subsidyAllowanceCents' => $subsidyAllowanceCents,
			'creditsCents' => $creditsCents,
			'unusedCreditCents' => $unusedCreditCents,
			'deductCents' => $deductCents,
			'showSubsidyStat' => $this->myMonthStatement->showSubsidy($subsidyAllowanceCents, $subsidyCents),
			'expenseQuickLink' => $this->settings->isExpenseEnabled()
				&& $period->getState() === 'open',
			'breakdownRows' => $this->myMonthStatement->breakdownRows(
				$this->l10n, $grossCents, $subsidyCents, $subsidyAllowanceCents, $creditsCents, $unusedCreditCents,
			),
			'multiSite' => $multiSite,
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function catalog(): TemplateResponse
	{
		$user = $this->requireUser();
		if (!$this->access->isKitchenManager($user)) {
			return $this->denied('kitchen_manager');
		}
		$sitePickRequired = false;
		$siteId = 0;
		try {
			$siteId = $this->access->resolveManagedSiteId($user, $this->requestSiteId());
		} catch (\OCA\SnackCheck\Exception\DomainException $e) {
			if (in_array($e->errorCode, ['site_required', 'validation_failed'], true)) {
				$sitePickRequired = true;
			} elseif ($e->errorCode === 'not_found') {
				// Uniform 404 at page level too — never confirm a foreign kitchen exists.
				return $this->denied('not_found', Http::STATUS_NOT_FOUND);
			} else {
				return $this->denied('site');
			}
		}
		$items = $sitePickRequired ? [] : $this->catalog->listAll($siteId);
		$multiSite = $this->settings->isMultiSiteEnabled();
		$otherSites = [];
		if ($multiSite && !$sitePickRequired) {
			foreach ($this->access->sitesVisibleTo($user) as $site) {
				if ((int)$site->getId() !== $siteId) {
					$otherSites[] = $site;
				}
			}
		}
		return $this->page('catalog', [
			'siteId' => $siteId,
			'items' => $items,
			'empty' => !$sitePickRequired && count($items) === 0,
			'sitePickRequired' => $sitePickRequired,
			'multiSite' => $multiSite,
			'otherSites' => $otherSites,
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function pulse(): TemplateResponse
	{
		$user = $this->requireUser();
		if (!$this->access->isKitchenManager($user)) {
			return $this->denied('kitchen_manager');
		}
		$sitePickRequired = false;
		$siteId = 0;
		try {
			$siteId = $this->access->resolveManagedSiteId($user, $this->requestSiteId());
		} catch (\OCA\SnackCheck\Exception\DomainException $e) {
			if (in_array($e->errorCode, ['site_required', 'validation_failed'], true)) {
				$sitePickRequired = true;
			} elseif ($e->errorCode === 'not_found') {
				// Uniform 404 at page level too — never confirm a foreign kitchen exists.
				return $this->denied('not_found', Http::STATUS_NOT_FOUND);
			} else {
				return $this->denied('site');
			}
		}
		$category = (string)($this->request->getParam('category') ?? '');
		$data = $sitePickRequired
			? ['ranks' => [], 'topUp' => [], 'shoppingList' => []]
			: $this->pulse->buildForSite($siteId, $category !== '' ? $category : null);
		return $this->page('pulse', [
			'siteId' => $siteId,
			'sitePickRequired' => $sitePickRequired,
			'pulse' => $data,
			'category' => $category !== '' ? $category : 'all',
			'categories' => ['all', 'drink', 'snack', 'alcohol', 'other'],
			'paceWindowDays' => $this->settings->getPaceWindowDays(),
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function periods(): TemplateResponse
	{
		$user = $this->requireUser();
		if (!$this->access->isAppAdmin($user)) {
			return $this->denied('app_admin');
		}
		return $this->page('periods', [
			'periods' => $this->periods->listAll(),
			'open' => $this->periods->findOpen(),
			'siteNote' => $this->settings->isMultiSiteEnabled(),
			'sites' => $this->sites->listActive(),
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function hospitality(): TemplateResponse|RedirectResponse
	{
		$user = $this->requireUser();
		if (!$this->access->isKitchenManager($user)) {
			return $this->denied('kitchen_manager');
		}
		if (!$this->settings->isHospitalityEnabled()) {
			return new RedirectResponse($this->urlGenerator->linkToRoute('snackcheck.page.log'));
		}
		$requested = (int)($this->request->getParam('periodId') ?: 0);
		if ($requested > 0) {
			try {
				$period = $this->periods->get($requested);
			} catch (\OCA\SnackCheck\Exception\DomainException) {
				return $this->denied('not_found', Http::STATUS_NOT_FOUND);
			}
		} else {
			$period = $this->periods->findOpen() ?? $this->periods->findLatestClosed();
		}
		if ($period === null) {
			return $this->page('hospitality', $this->hospitalityView($user, null, [], null));
		}
		$siteFilter = null;
		$sitePickRequired = false;
		try {
			if (!$this->access->isAppAdmin($user)) {
				$siteFilter = $this->access->resolveManagedSiteId($user, $this->requestSiteId());
			} elseif ($this->requestSiteId()) {
				$siteFilter = $this->requestSiteId();
			}
		} catch (\OCA\SnackCheck\Exception\DomainException $e) {
			if (in_array($e->errorCode, ['site_required', 'validation_failed'], true)) {
				$sitePickRequired = true;
			} elseif ($e->errorCode === 'not_found') {
				// Uniform 404 at page level too — never confirm a foreign kitchen exists.
				return $this->denied('not_found', Http::STATUS_NOT_FOUND);
			} else {
				return $this->denied('site');
			}
		}
		$rows = $sitePickRequired
			? []
			: $this->payroll->buildHospitalityRows((int)$period->getId(), $siteFilter);
		return $this->page('hospitality', array_merge(
			$this->hospitalityView($user, $period, $rows, $siteFilter),
			['sitePickRequired' => $sitePickRequired],
		));
	}

	/**
	 * @param list<array<string,mixed>> $rows
	 * @return array<string,mixed>
	 */
	private function hospitalityView(string $viewerUid, ?object $period, array $rows, ?int $exportSiteId): array
	{
		$companyUid = $this->settings->getHospitalityCompanyUserId();
		// Allowlist names are workplace PII — app admins only (site managers see bookings for their site).
		$allowDisplay = [];
		$allowIds = [];
		if ($this->access->isAppAdmin($viewerUid)) {
			$allowIds = $this->hospAllow->listUserIds();
			foreach ($allowIds as $uid) {
				$allowDisplay[] = $this->displayNameFor((string)$uid);
			}
		}
		return [
			'companyUserId' => $companyUid,
			'companyUserDisplay' => $companyUid !== '' ? $this->displayNameFor($companyUid) : '',
			'period' => $period,
			'periods' => $this->periods->listAll(),
			'rows' => $rows,
			'allowlist' => $allowIds,
			'allowlistDisplay' => $allowDisplay,
			'exportSiteId' => $exportSiteId,
			'multiSite' => $this->settings->isMultiSiteEnabled(),
		];
	}

	private function displayNameFor(string $userId): string
	{
		$user = $this->userManager->get($userId);
		$dn = $user?->getDisplayName();
		return is_string($dn) && $dn !== '' ? $dn : $userId;
	}

	/**
	 * @param list<mixed> $uids
	 * @return list<array{id:string,displayName:string}>
	 */
	private function userChips(array $uids): array
	{
		$out = [];
		foreach ($uids as $uid) {
			$uid = trim((string)$uid);
			if ($uid === '') {
				continue;
			}
			$out[] = ['id' => $uid, 'displayName' => $this->displayNameFor($uid)];
		}
		return $out;
	}

	/**
	 * @param list<mixed> $gids
	 * @return list<array{id:string,displayName:string}>
	 */
	private function groupChips(array $gids): array
	{
		$out = [];
		foreach ($gids as $gid) {
			$gid = trim((string)$gid);
			if ($gid === '') {
				continue;
			}
			$g = $this->groupManager->get($gid);
			$dn = $g !== null ? (string)$g->getDisplayName() : '';
			$out[] = ['id' => $gid, 'displayName' => $dn !== '' ? $dn : $gid];
		}
		return $out;
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function sites(): TemplateResponse|RedirectResponse
	{
		$user = $this->requireUser();
		if (!$this->access->isAppAdmin($user)) {
			return $this->denied('app_admin');
		}
		if (!$this->settings->isMultiSiteEnabled()) {
			return new RedirectResponse($this->urlGenerator->linkToRoute('snackcheck.page.settings', ['section' => 'benefits']));
		}
		$sites = [];
		foreach ($this->sites->listAll() as $site) {
			$managerUids = $this->sites->managerUids($site);
			$sites[] = [
				'id' => $site->getId(),
				'name' => $site->getName(),
				'code' => $site->getCode(),
				'active' => (int)$site->getActive() === 1,
				'managers' => $managerUids,
				'managerChips' => $this->userChips($managerUids),
			];
		}
		return $this->page('sites', ['siteRows' => $sites]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function users(): TemplateResponse
	{
		$user = $this->requireUser();
		if (!$this->access->isKitchenManager($user)) {
			return $this->denied('kitchen_manager');
		}
		$siteIds = null;
		if (!$this->access->isAppAdmin($user)) {
			$siteIds = array_map(static fn ($s) => (int)$s->getId(), $this->access->sitesVisibleTo($user));
		}
		$requested = $this->requestSiteId();
		$sitePickRequired = false;
		$siteId = 0;
		try {
			if (!$this->access->isAppAdmin($user) && $this->access->isKitchenManager($user)) {
				$siteId = $this->access->resolveManagedSiteId($user, $requested);
			} else {
				$siteId = $this->sites->requireExplicitSiteId($requested);
			}
		} catch (\OCA\SnackCheck\Exception\DomainException $e) {
			if (in_array($e->errorCode, ['site_required', 'validation_failed'], true)) {
				$sitePickRequired = true;
			} elseif ($e->errorCode === 'not_found') {
				// Uniform 404 at page level too — never confirm a foreign kitchen exists.
				return $this->denied('not_found', Http::STATUS_NOT_FOUND);
			} else {
				return $this->denied('site');
			}
		}
		$open = $this->periods->findOpen();
		$periodClosed = $open === null;
		$canProxy = $siteId > 0 && !$sitePickRequired && $this->access->canManageSite($user, $siteId);
		$proxyItems = [];
		if ($canProxy && !$periodClosed) {
			$proxyItems = $this->mapLogItems($this->catalog->listActive($siteId));
		}
		return $this->page('users', array_merge(
			$this->adminTotals->buildForOpenPeriod(null, $siteIds),
			[
				'canProxy' => $canProxy,
				'siteId' => $siteId,
				'sitePickRequired' => $sitePickRequired,
				'periodClosed' => $periodClosed,
				'proxyItems' => $proxyItems,
				// Single-writer rule (US-003 AC-3b): while EXP owns its claim
				// credits the web offers no void affordance — only the chip.
				'expenseClaimsManaged' => $this->claimsBridge?->capabilityPresent() ?? false,
			]
		));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function brReport(): TemplateResponse
	{
		$user = $this->requireUser();
		if (!$this->access->isAppAdmin($user)) {
			return $this->denied('app_admin');
		}
		$periodId = (int)($this->request->getParam('periodId') ?: 0);
		$open = $this->periods->findOpen();
		if ($periodId <= 0) {
			if ($open === null) {
				$closed = $this->periods->findLatestClosed();
				$periodId = $closed !== null ? (int)$closed->getId() : 0;
			} else {
				$periodId = (int)$open->getId();
			}
		}
		$data = $periodId > 0
			? $this->brAggregate->buildForPeriod($periodId)
			: ['periodLabel' => '—', 'byCategory' => [], 'byItem' => []];
		return $this->page('brreport', [
			'report' => $data,
			'periodId' => $periodId,
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function audit(): TemplateResponse
	{
		$user = $this->requireUser();
		if (!$this->access->isAppAdmin($user)) {
			return $this->denied('app_admin');
		}
		$events = [];
		foreach ($this->audit->recent(100) as $e) {
			$events[] = [
				'createdAt' => $e->getCreatedAt()?->format('Y-m-d H:i'),
				'actor' => $e->getActorUid(),
				'action' => $e->getAction(),
				'entityType' => $e->getEntityType(),
				'entityId' => $e->getEntityId(),
			];
		}
		return $this->page('audit', ['events' => $events]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function settingsIndex(): TemplateResponse|RedirectResponse
	{
		$user = $this->requireUser();
		if (!$this->access->isAppAdmin($user)) {
			return $this->denied('app_admin');
		}
		return new RedirectResponse($this->urlGenerator->linkToRoute(
			'snackcheck.page.settings',
			['section' => SettingsSectionCatalog::DEFAULT_SECTION],
		));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function settings(string $section): TemplateResponse|RedirectResponse|NotFoundResponse
	{
		$user = $this->requireUser();
		if (!$this->access->isAppAdmin($user)) {
			return $this->denied('app_admin');
		}
		if ($section === 'periods') {
			return new RedirectResponse($this->urlGenerator->linkToRoute('snackcheck.page.periods'));
		}
		if ($section === 'sites') {
			return new RedirectResponse($this->urlGenerator->linkToRoute('snackcheck.page.sites'));
		}
		if (!$this->settingsSections->isSection($section)) {
			return new NotFoundResponse();
		}
		$all = $this->settings->getAll();
		// Effective value, not raw storage — a stale 'expense_claim' must
		// force-degrade to ledger whenever the EXP capability is absent.
		$all['expenseRouting'] = $this->settings->getExpenseRouting(
			$this->expenseClaimRoutingReady());
		// The radio paints the STORED choice — painting the degraded effective
		// value would hide the admin's claim selection plus its warning.
		$all['expenseRoutingStored'] = $this->settings->getExpenseRoutingStored();
		// The cap input edits the STORED value (0 = no explicit limit) — the
		// effective getter would paint the platform maximum into the field.
		$all['expenseSelfEntryMaxCents'] = $this->settings->getExpenseSelfEntryMaxCentsStored();
		$hospIds = $this->hospAllow->listUserIds();
		$companyUid = trim((string)($all['hospitalityCompanyUserId'] ?? ''));

		$sectionLabels = [];
		$sectionUrls = [];
		foreach (SettingsSectionCatalog::SECTIONS as $sectionId) {
			$sectionLabels[$sectionId] = $this->settingsSections->navLabel($this->l10n, $sectionId);
			$sectionUrls[$sectionId] = $this->urlGenerator->linkToRoute('snackcheck.page.settings', ['section' => $sectionId]);
		}

		$payload = [
			'section' => $section,
			'settingsSection' => $section,
			'settingsSectionLabels' => $sectionLabels,
			'urls' => ['settingsSections' => $sectionUrls],
			'pageTitle' => $this->settingsSections->label($this->l10n, $section),
			'pageHelp' => $this->settingsSections->help($this->l10n, $section),
			'pageIcon' => 'settings',
			'settings' => $all,
			'hospAllowlist' => $hospIds,
			'accessUserChips' => $this->userChips(is_array($all['accessUsers'] ?? null) ? $all['accessUsers'] : []),
			'accessGroupChips' => $this->groupChips(is_array($all['accessGroups'] ?? null) ? $all['accessGroups'] : []),
			'appAdminChips' => $this->userChips(is_array($all['appAdmins'] ?? null) ? $all['appAdmins'] : []),
			'hospAllowChips' => $this->userChips($hospIds),
			'hospCompanyChips' => $companyUid !== '' ? $this->userChips([$companyUid]) : [],
			'expenseClaimsCapability' => $this->claimsBridge?->capabilityPresent() ?? false,
			'expenseClaimMappingReady' => $this->expenseClaimRoutingReady(),
			'license' => $this->license->getLicenseSummary(),
			'terminals' => $this->terminals->listActive(),
			'terminalLimit' => $this->terminals->getDeviceLimit(),
			'terminalUsed' => $this->terminals->getActiveCount(),
			'sites' => $this->sites->listActive(),
		];
		if ($section === 'license') {
			$lang = method_exists($this->l10n, 'getLanguageCode') ? (string)$this->l10n->getLanguageCode() : 'en';
			$supportLinks = new SupportUsLinks(
				'SnackCheck',
				true,
				$this->urlGenerator->linkToRouteAbsolute('snackcheck.page.settings', ['section' => 'license']) . '#snk-license-key',
			);
			// Shared SupportUsLinks resync (5fcdc83) dropped productsUrl()/
			// licenseMailto(): appsPageUrl() is the canonical apps-catalogue link
			// and the license mailto keeps its de/en subject inline (family
			// pattern, cf. arbeitszeitcheck LicenseAdminController).
			$payload['productsUrl'] = $supportLinks->appsPageUrl($lang);
			$licenseSubject = $supportLinks->isGermanLocale($lang)
				? 'SnackCheck: Küchen-Tablet-Lizenz'
				: 'SnackCheck: kitchen tablet license';
			$payload['licenseRenewMailto'] = 'mailto:' . SupportUsLinks::CONTACT_EMAIL
				. '?subject=' . rawurlencode($licenseSubject);
			$payload['instanceId'] = $this->instanceId->get();
			// Shared license page (_shared/license-page) params.
			$payload['productCode'] = 'SNK2';
			$payload['companionText'] = $this->l10n->t('the kitchen tablets');
			$payload['terminalDevicesUsed'] = (int)($payload['terminalUsed'] ?? 0);
			$payload['terminalDevicesLimit'] = (int)($payload['terminalLimit'] ?? 0);
			$payload['showTerminal'] = $payload['terminalDevicesLimit'] > 0;
			$payload['terminalMode'] = 'register';
			$payload['deviceFields'] = [[
				'name' => 'siteId',
				'type' => 'number',
				'label' => $this->l10n->t('Site ID'),
				'hint' => $this->l10n->t('Numeric ID of the site this kitchen tablet belongs to.'),
				'required' => true,
			]];
			$payload['deviceStrings'] = [
				'title' => $this->l10n->t('Kitchen tablets'),
				'lead' => $this->l10n->t('Each registered kitchen tablet uses one license slot.'),
				'nameLabel' => $this->l10n->t('Tablet name'),
				'namePlaceholder' => $this->l10n->t('e.g. Kitchen 1 pass'),
				'registerLabel' => $this->l10n->t('Register tablet'),
				'revokeLabel' => $this->l10n->t('Revoke'),
				'colLabel' => $this->l10n->t('Tablet'),
				'colDetail' => $this->l10n->t('Site'),
				'colRegistered' => $this->l10n->t('Registered'),
				'emptyTitle' => $this->l10n->t('No kitchen tablets yet'),
				'emptyText' => $this->l10n->t('Register a tablet above to give it access.'),
			];
			$siteNames = [];
			foreach ($payload['sites'] ?? [] as $site) {
				$siteNames[(int)$site->getId()] = (string)$site->getName();
			}
			$payload['terminals'] = array_map(
				static fn (array $t): array => $t + ['meta' => (string)($siteNames[(int)($t['siteId'] ?? 0)] ?? '')],
				is_array($payload['terminals'] ?? null) ? $payload['terminals'] : [],
			);
			$payload['apiLicenseUrl'] = $this->urlGenerator->linkToRoute('snackcheck.api.applyLicense');
			$payload['apiClearLicenseUrl'] = $this->urlGenerator->linkToRoute('snackcheck.api.clearLicense');
			$payload['apiRegisterDeviceUrl'] = $this->urlGenerator->linkToRoute('snackcheck.api.registerTerminal');
			$payload['apiRevokeDeviceUrl'] = $this->urlGenerator->linkToRoute('snackcheck.api.revokeTerminal');
			$payload['requesttoken'] = \OCP\Util::callRegister();
		}
		if ($section === 'transfer') {
			$payload['isSystemAdmin'] = $this->groupManager->isAdmin($user);
			$payload['transferLastReceipt'] = $this->transferReceipts->lastReceipt();
		}
		if ($section === 'support') {
			$payload['supportUsLinks'] = new SupportUsLinks(
				'SnackCheck',
				true,
				$this->urlGenerator->linkToRouteAbsolute('snackcheck.page.settings', ['section' => 'license']) . '#snk-license-key',
			);
		}

		return $this->page('settings', $payload);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function shelf(int $itemId): TemplateResponse
	{
		$user = $this->requireUser();
		// Argus MF-A04: assert app access BEFORE catalog probe — otherwise NC users
		// denied SnackCheck can distinguish missing/inactive (404) vs active SKU (403).
		if (!$this->access->canAccessApp($user)) {
			return $this->denied('access');
		}
		try {
			$item = $this->catalog->get($itemId);
		} catch (\OCA\SnackCheck\Exception\DomainException) {
			return $this->denied('not_found', Http::STATUS_NOT_FOUND);
		}
		// Inactive / archived: same 404 as missing — no shelf deep-link probe of retired SKUs.
		if ((int)$item->getActive() !== 1) {
			return $this->denied('not_found', Http::STATUS_NOT_FOUND);
		}
		$canHosp = $this->settings->isHospitalityEnabled() && $this->hospAllow->isAllowed($user);
		$open = $this->periods->findOpen();
		return $this->page('log', [
			'items' => [[
				'id' => $item->getId(),
				'name' => $item->getName(),
				'priceCents' => $item->getPriceCents(),
				'category' => $item->getCategory(),
				'free' => ((int)$item->getPriceCents()) === 0,
			]],
			'siteId' => $item->getSiteId(),
			'canProxy' => $this->access->canManageSite($user, (int)$item->getSiteId()),
			'hospitalityAllowed' => $canHosp,
			'periodClosed' => $open === null,
			'shelfFocus' => true,
			'shelfItemName' => $item->getName(),
		]);
	}

	/**
	 * @param array<string,mixed> $params
	 */
	private function page(string $pageId, array $params): TemplateResponse
	{
		$user = $this->requireUser();
		if (!$this->access->canAccessApp($user)) {
			return $this->denied('access');
		}
		Util::addStyle('snackcheck', 'app');
		Util::addScript('snackcheck', 'app');
		if ($pageId === 'catalog') {
			Util::addStyle('snackcheck', 'common/file-drop');
			Util::addScript('snackcheck', 'common/file-drop');
		}
		if (($params['section'] ?? '') === 'license') {
			Util::addStyle('snackcheck', 'common/license-page');
			Util::addScript('snackcheck', 'common/license-page');
		}
		if (($params['section'] ?? '') === 'transfer') {
			Util::addStyle('snackcheck', 'common/transfer');
			Util::addScript('snackcheck', 'transfer-bridge');
			Util::addScript('snackcheck', 'transfer');
		}
		Util::addScript('snackcheck', 'common/app-feedback');
		$params['pageId'] = $pageId;
		$params['userId'] = $user;
		$params['urlGenerator'] = $this->urlGenerator;
		$params['isAppAdmin'] = $this->access->isAppAdmin($user);
		$params['isManager'] = $this->access->isKitchenManager($user);
		$params['multiSite'] = $this->settings->isMultiSiteEnabled();
		$params['hospitalityEnabled'] = $this->settings->isHospitalityEnabled();
		$visibleSites = $this->settings->isMultiSiteEnabled()
			? ($this->access->isAppAdmin($user) || $this->access->isKitchenManager($user)
				? $this->access->sitesVisibleTo($user)
				: $this->sites->listActive())
			: [];
		// Employees (non-managers) may pick any active site for logging when Y ON.
		if ($this->settings->isMultiSiteEnabled() && !$this->access->isKitchenManager($user)) {
			$visibleSites = $this->sites->listActive();
		}
		$params['sites'] = $params['sites'] ?? $visibleSites;
		$requested = $this->requestSiteId();
		// Never pretend a site is selected when logging requires an explicit pick.
		if (!empty($params['sitePickRequired'])) {
			$params['currentSiteId'] = 0;
		} elseif ($this->access->isKitchenManager($user) && !$this->access->isAppAdmin($user) && $this->settings->isMultiSiteEnabled()) {
			try {
				$params['currentSiteId'] = $this->access->resolveManagedSiteId($user, $requested);
			} catch (\Throwable) {
				$params['currentSiteId'] = $visibleSites !== [] ? (int)$visibleSites[0]->getId() : $this->sites->getDefaultSiteId();
			}
		} else {
			$params['currentSiteId'] = $requested ?? $this->sites->getDefaultSiteId();
		}
		$params['nav'] = $this->navFor($user);
		return new TemplateResponse('snackcheck', 'main', $params);
	}

	/**
	 * @return list<array{id:string,label:string,route:string,group:string,icon:string,hint:string}>
	 */
	private function navFor(string $userId): array
	{
		$nav = [
			['id' => 'log', 'label' => 'Log', 'route' => 'snackcheck.page.log', 'group' => 'me', 'icon' => 'utensils', 'hint' => 'Tap a snack'],
			['id' => 'mymonth', 'label' => 'My month', 'route' => 'snackcheck.page.myMonth', 'group' => 'me', 'icon' => 'calendar', 'hint' => 'Payroll preview'],
		];
		if ($this->access->isKitchenManager($userId)) {
			$nav[] = ['id' => 'pulse', 'label' => 'Kitchen overview', 'route' => 'snackcheck.page.pulse', 'group' => 'kitchen', 'icon' => 'activity', 'hint' => 'Stock & restock'];
			$nav[] = ['id' => 'catalog', 'label' => 'Catalog', 'route' => 'snackcheck.page.catalog', 'group' => 'kitchen', 'icon' => 'package', 'hint' => 'Items & prices'];
			$nav[] = ['id' => 'users', 'label' => 'Users / totals', 'route' => 'snackcheck.page.users', 'group' => 'kitchen', 'icon' => 'users', 'hint' => 'Totals & book for others'];
		}
		if ($this->access->isAppAdmin($userId)) {
			$nav[] = ['id' => 'periods', 'label' => 'Periods', 'route' => 'snackcheck.page.periods', 'group' => 'money', 'icon' => 'calendar-range', 'hint' => 'Open & close'];
			$nav[] = ['id' => 'brreport', 'label' => 'Payroll summary', 'route' => 'snackcheck.page.brReport', 'group' => 'money', 'icon' => 'file-text', 'hint' => 'Payroll export'];
			if ($this->settings->isMultiSiteEnabled()) {
				$nav[] = ['id' => 'sites', 'label' => 'Sites', 'route' => 'snackcheck.page.sites', 'group' => 'admin', 'icon' => 'building-2', 'hint' => 'Kitchens'];
			}
			$nav[] = ['id' => 'audit', 'label' => 'Audit', 'route' => 'snackcheck.page.audit', 'group' => 'admin', 'icon' => 'clipboard-list', 'hint' => 'Change log'];
			$nav[] = ['id' => 'settings', 'label' => 'Settings', 'route' => 'snackcheck.page.settingsIndex', 'group' => 'admin', 'icon' => 'settings', 'hint' => 'Access & rules'];
		}
		if ($this->settings->isHospitalityEnabled() && $this->access->isKitchenManager($userId)) {
			$nav[] = ['id' => 'hospitality', 'label' => 'Company treats', 'route' => 'snackcheck.page.hospitality', 'group' => 'money', 'icon' => 'coffee', 'hint' => 'Company treats'];
		}
		return $nav;
	}

	/**
	 * @param list<\OCA\SnackCheck\Db\CatalogItem> $items
	 * @return list<array{id:int,name:string,priceCents:int,category:?string,tags:list<string>,free:bool,hasImage:bool,imageUrl:?string,icon:string}>
	 */
	private function mapLogItems(array $items): array
	{
		$out = [];
		foreach ($items as $i) {
			$tags = [];
			$raw = $i->getTagsJson();
			if (is_string($raw) && $raw !== '') {
				try {
					$decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
					if (is_array($decoded)) {
						$tags = array_values(array_filter($decoded, 'is_string'));
					}
				} catch (\JsonException) {
					$tags = [];
				}
			}
			$hasImage = \OCA\SnackCheck\Service\CatalogImageService::hasImage($i);
			$imageUrl = null;
			if ($hasImage) {
				$imageUrl = $this->urlGenerator->linkToRoute('snackcheck.api.catalogImage', ['id' => (int)$i->getId()])
					. '?v=' . rawurlencode((string)$i->getImageName());
			}
			$out[] = [
				'id' => (int)$i->getId(),
				'name' => (string)$i->getName(),
				'priceCents' => (int)$i->getPriceCents(),
				'category' => $i->getCategory(),
				'tags' => $tags,
				'free' => ((int)$i->getPriceCents()) === 0,
				'hasImage' => $hasImage,
				'imageUrl' => $imageUrl,
				'icon' => \OCA\SnackCheck\Service\IconCatalog::forCategory($i->getCategory()),
			];
		}
		return $out;
	}

	/**
	 * @param list<array{id:int,name:string,priceCents:int,category:?string,tags:list<string>,free:bool,hasImage:bool,imageUrl:?string,icon:string}> $items
	 * @return list<array{category:string,items:list<array{id:int,name:string,priceCents:int,category:?string,tags:list<string>,free:bool,hasImage:bool,imageUrl:?string,icon:string}>}>
	 */
	private function groupLogItems(array $items): array
	{
		$buckets = [];
		foreach ($items as $item) {
			$cat = (string)($item['category'] ?? '');
			if ($cat === '' || !in_array($cat, CatalogService::CATEGORIES, true)) {
				$cat = 'other';
			}
			if (!isset($buckets[$cat])) {
				$buckets[$cat] = [];
			}
			$buckets[$cat][] = $item;
		}
		$groups = [];
		foreach (CatalogService::CATEGORIES as $cat) {
			if (!empty($buckets[$cat])) {
				$groups[] = ['category' => $cat, 'items' => $buckets[$cat]];
			}
		}
		return $groups;
	}

	private function requireUser(): string
	{
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new \OCA\SnackCheck\Exception\DomainException('permission_denied', 'Login required', 403);
		}
		return $user->getUID();
	}

	/**
	 * Clean 403 (or 404) HTML page for gated page routes — an uncaught
	 * DomainException would surface as a raw HTTP 500 (Atlas web_api probe).
	 */
	private function denied(string $reason, int $status = Http::STATUS_FORBIDDEN): TemplateResponse
	{
		$messages = [
			'access' => $this->l10n->t('You do not have access to SnackCheck. Ask your SnackCheck administrator to add you.'),
			'kitchen_manager' => $this->l10n->t('This area is for kitchen managers. Your Log and My month are still available.'),
			'app_admin' => $this->l10n->t('This area is for SnackCheck administrators.'),
			'site' => $this->l10n->t('This kitchen is not managed by you.'),
			'not_found' => $this->l10n->t('This page or item was not found.'),
		];
		$backToLog = $reason !== 'access';
		$response = new TemplateResponse('snackcheck', 'denied', [
			'deniedMessage' => $messages[$reason] ?? $this->l10n->t('You do not have access to this page.'),
			'backUrl' => $backToLog
				? $this->urlGenerator->linkToRoute('snackcheck.page.log')
				: $this->urlGenerator->linkToRoute('dashboard.dashboard.index'),
			'backLabel' => $backToLog
				? $this->l10n->t('Back to Log')
				: $this->l10n->t('Back to Dashboard'),
		]);
		$response->setStatus($status);
		return $response;
	}

	private function requestSiteId(): ?int
	{
		$raw = $this->request->getParam('siteId');
		if ($raw === null || $raw === '') {
			return null;
		}
		return (int)$raw;
	}
}
