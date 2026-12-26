<?php

declare(strict_types=1);

namespace OCA\SnackCheck\Tests\Integration;

use OCA\SnackCheck\Db\ConsumptionLog;
use OCA\SnackCheck\Db\ConsumptionLogMapper;
use OCA\SnackCheck\Exception\DomainException;
use OCA\SnackCheck\Service\DigestMailService;
use OCA\SnackCheck\Service\PeriodService;
use OCA\SnackCheck\Service\SettingsService;
use OCA\SnackCheck\Service\SiteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use Test\TestCase;

/**
 * Real-SMTP regression proof for the durable outbound-mail boundary.
 *
 * The digest claim in appconfig is the first idempotency layer. This test
 * removes only the fixture user's claim between two identical digest triggers,
 * forcing the second trigger through the deeper durable guard. The exact-edge
 * reservation must collapse the repeat before another SMTP transaction exists.
 *
 * Requires the compose stack (nextcloud + mailhog at mailhog:8025).
 */
final class DigestMailDedupeIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private IConfig $config;
	private IUserManager $users;
	private ConsumptionLogMapper $logs;
	private PeriodService $periods;
	private SiteService $sites;
	private DigestMailService $digests;

	private string $uid = '';
	private string $email = '';
	private ?int $logId = null;
	private ?int $periodId = null;
	/** @var array<string, array{exists:bool,count:int}> */
	private array $budgetSnapshots = [];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud runtime required');
		}
		$this->db = \OCP\Server::get(IDBConnection::class);
		$this->config = \OCP\Server::get(IConfig::class);
		$this->users = \OCP\Server::get(IUserManager::class);
		$this->logs = \OCP\Server::get(ConsumptionLogMapper::class);
		$this->periods = \OCP\Server::get(PeriodService::class);
		$this->sites = \OCP\Server::get(SiteService::class);
		$this->digests = \OCP\Server::get(DigestMailService::class);
	}

	protected function tearDown(): void
	{
		if (isset(\OC::$server)) {
			try {
				if ($this->logId !== null) {
					$log = $this->logs->find($this->logId);
					if ($log !== null) {
						$this->logs->delete($log);
					}
				}
				if ($this->uid !== '') {
					$this->users->get($this->uid)?->delete();
				}
				if ($this->periodId !== null && $this->uid !== '') {
					$this->config->deleteAppValue(SettingsService::APP_ID, $this->claimKey($this->periodId, $this->uid));
				}
				if ($this->email !== '') {
					$recipientHash = hash('sha256', strtolower($this->email));
					foreach (['snk_mail_events', 'snk_mail_budget'] as $table) {
						$qb = $this->db->getQueryBuilder();
						$qb->delete($table)
							->where($qb->expr()->eq('recipient_hash', $qb->createNamedParameter($recipientHash)));
						$qb->executeStatement();
					}
				}
				$this->restoreBudgetSnapshots();
			} catch (\Throwable) {
			}
		}
		parent::tearDown();
	}

	public function testRepeatedDigestTriggerIsCollapsedBeforeSmtp(): void
	{
		$this->uid = 'snkdg' . bin2hex(random_bytes(5));
		$this->email = $this->uid . '@mailtest.de';
		$user = $this->users->createUser($this->uid, 'Snk!pass' . bin2hex(random_bytes(6)));
		self::assertNotFalse($user);
		$user->setEMailAddress($this->email);

		$period = $this->openPeriod();
		$this->periodId = (int)$period->getId();
		$endsOn = $period->getEndsOn();
		self::assertNotNull($endsOn, 'digest fixture requires a dated open period');
		$site = $this->sites->ensureDefaultSite();

		$log = new ConsumptionLog();
		$log->setPeriodId($this->periodId);
		$log->setSiteId((int)$site->getId());
		$log->setUserId($this->uid);
		$log->setUserDisplaySnap('Digest Dedupe Fixture');
		$log->setItemId(null);
		$log->setItemNameSnap('Digest Guard Coffee');
		$log->setQty(1);
		$log->setUnitPriceCents(150);
		$log->setLineTotalCents(150);
		$log->setBillingBucket('personal');
		$log->setSource('integration_test');
		$log->setDeviceId(null);
		$log->setLoggedBy($this->uid);
		$log->setProxyReason(null);
		$log->setHospReason(null);
		$log->setExpenseReason(null);
		$log->setIdempotencyKey('snk-digest-mailhog-' . bin2hex(random_bytes(8)));
		$log->setCreatedAt(new \DateTime());
		$log = $this->logs->insert($log);
		$this->logId = (int)$log->getId();

		$this->snapshotBudgetRows($this->periodId);
		$before = $this->mailhogCount($this->email);
		$runAt = \DateTimeImmutable::createFromInterface($endsOn)->modify('-1 day')->setTime(12, 0, 0);

		$first = $this->digests->sendPersonalDigests($runAt);
		self::assertTrue($first['eligible']);
		self::assertGreaterThanOrEqual(1, $first['sent']);
		self::assertSame($before + 1, $this->mailhogCount($this->email), 'first trigger must reach MailHog exactly once');

		$claimKey = $this->claimKey($this->periodId, $this->uid);
		$this->config->deleteAppValue(SettingsService::APP_ID, $claimKey);
		self::assertNotSame('1', $this->config->getAppValue(SettingsService::APP_ID, $claimKey, ''), 'fixture claim must be removed so the deeper guard is exercised');

		$recipientHash = hash('sha256', strtolower($this->email));
		$pairBefore = $this->recipientCounterValue('pair_hour', 'personal_digest_job', $recipientHash);
		$recipientBefore = $this->recipientCounterValue('recipient_hour', '-', $recipientHash);
		self::assertSame(1, $pairBefore);
		self::assertSame(1, $recipientBefore);

		$this->digests->sendPersonalDigests($runAt);

		self::assertSame($before + 1, $this->mailhogCount($this->email), 'repeat trigger must not produce a second SMTP delivery');
		self::assertSame(1, $this->eventCount($recipientHash), 'successful first send keeps the exact-edge reservation');
		self::assertSame($pairBefore, $this->recipientCounterValue('pair_hour', 'personal_digest_job', $recipientHash), 'duplicate must collapse before consuming more pair budget');
		self::assertSame($recipientBefore, $this->recipientCounterValue('recipient_hour', '-', $recipientHash), 'duplicate must collapse before consuming more recipient budget');
	}

	private function openPeriod(): \OCA\SnackCheck\Db\Period
	{
		$open = $this->periods->findOpen();
		if ($open !== null) {
			return $open;
		}
		try {
			return $this->periods->ensureOpenPeriod();
		} catch (DomainException) {
			return $this->periods->openNextPeriod('snk_digest_integration');
		}
	}

	private function claimKey(int $periodId, string $uid): string
	{
		// Mirrors DigestMailService::claimStorageKey — appconfig keys are varchar(64).
		return 'snkdgst_' . substr(hash('sha256', 'digest_sent_' . $periodId . '_' . hash('sha256', $uid)), 0, 56);
	}

	private function snapshotBudgetRows(int $periodId): void
	{
		$now = time();
		$hourKey = gmdate('YmdH', $now);
		$dayKey = gmdate('Ymd', $now);
		foreach ([
			['actor_hour', $hourKey, 'personal_digest_job', '-', '-', null],
			['actor_day', $dayKey, 'personal_digest_job', '-', '-', null],
			['entity_day', $dayKey, '-', '-', 'period', $periodId],
		] as [$windowKind, $windowKey, $actor, $recipient, $entityType, $entityId]) {
			$scopeHash = $this->scopeHash($windowKind, $windowKey, $actor, $recipient, $entityType, $entityId);
			$this->budgetSnapshots[$scopeHash] = [
				'exists' => $this->counterExists($scopeHash),
				'count' => $this->counterValue($scopeHash),
			];
		}
	}

	private function restoreBudgetSnapshots(): void
	{
		foreach ($this->budgetSnapshots as $scopeHash => $snapshot) {
			if (!$snapshot['exists']) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete('snk_mail_budget')
					->where($qb->expr()->eq('scope_hash', $qb->createNamedParameter($scopeHash)));
				$qb->executeStatement();
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->update('snk_mail_budget')
				->set('send_count', $qb->createNamedParameter($snapshot['count'], IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('scope_hash', $qb->createNamedParameter($scopeHash)));
			$qb->executeStatement();
		}
	}

	private function recipientCounterValue(string $windowKind, string $actorUserId, string $recipientHash): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('send_count', 'total'))
			->from('snk_mail_budget')
			->where($qb->expr()->eq('window_kind', $qb->createNamedParameter($windowKind)))
			->andWhere($qb->expr()->eq('actor_user_id', $qb->createNamedParameter($actorUserId)))
			->andWhere($qb->expr()->eq('recipient_hash', $qb->createNamedParameter($recipientHash)));
		$value = $qb->executeQuery()->fetchOne();
		return is_numeric($value) ? (int)$value : 0;
	}

	private function scopeHash(string $windowKind, string $windowKey, string $actorUserId, string $recipientHash, string $entityType, ?int $entityId): string
	{
		return hash('sha256', implode("\x1f", [$windowKind, $windowKey, $actorUserId, $recipientHash, $entityType, (string)($entityId ?? 0)]));
	}

	private function counterExists(string $scopeHash): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('snk_mail_budget')
			->where($qb->expr()->eq('scope_hash', $qb->createNamedParameter($scopeHash)));
		return $qb->executeQuery()->fetchOne() !== false;
	}

	private function counterValue(string $scopeHash): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('send_count')
			->from('snk_mail_budget')
			->where($qb->expr()->eq('scope_hash', $qb->createNamedParameter($scopeHash)));
		$value = $qb->executeQuery()->fetchOne();
		return is_numeric($value) ? (int)$value : 0;
	}

	private function eventCount(string $recipientHash): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'c'))
			->from('snk_mail_events')
			->where($qb->expr()->eq('recipient_hash', $qb->createNamedParameter($recipientHash)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter('personal_digest')));
		$row = $qb->executeQuery()->fetch();
		return (int)($row['c'] ?? 0);
	}

	private function mailhogCount(string $to): int
	{
		$ch = curl_init('http://mailhog:8025/api/v2/search?kind=to&query=' . rawurlencode($to));
		curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
		$body = curl_exec($ch);
		curl_close($ch);
		if (!is_string($body)) {
			self::fail('MailHog API unreachable at mailhog:8025 — is the compose stack up?');
		}
		$data = json_decode($body, true);
		return (int)($data['count'] ?? 0);
	}
}
