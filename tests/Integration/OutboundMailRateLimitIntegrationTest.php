<?php

declare(strict_types=1);

namespace OCA\SnackCheck\Tests\Integration;

use OCA\SnackCheck\Service\OutboundMailRateLimitService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * Live-DB proof that outbound-mail suppression is durable and concurrency-safe
 * at the database boundary rather than an in-memory/IP-only throttle.
 *
 * @group integration
 */
final class OutboundMailRateLimitIntegrationTest extends TestCase
{
	private string $actor = '';
	private OutboundMailRateLimitService $service;
	/** @var list<string> */
	private array $recipientKeys = [];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud runtime required');
		}
		$this->service = \OCP\Server::get(OutboundMailRateLimitService::class);
		$this->actor = 'snk_mailtest_' . bin2hex(random_bytes(5));
	}

	protected function tearDown(): void
	{
		if (isset(\OC::$server) && $this->actor !== '') {
			try {
				$db = \OCP\Server::get(IDBConnection::class);
				foreach (['snk_mail_events', 'snk_mail_budget'] as $table) {
					$qb = $db->getQueryBuilder();
					$qb->delete($table)
						->where($qb->expr()->like('actor_user_id', $qb->createNamedParameter($this->actor . '%')));
					$qb->executeStatement();

					foreach ($this->recipientKeys as $recipientKey) {
						$qb = $db->getQueryBuilder();
						$qb->delete($table)
							->where($qb->expr()->eq('recipient_hash', $qb->createNamedParameter(hash('sha256', $recipientKey))));
						$qb->executeStatement();
					}

					$qb = $db->getQueryBuilder();
					$qb->delete($table)
						->where($qb->expr()->eq('entity_type', $qb->createNamedParameter('integration_entity')));
					$qb->executeStatement();
				}
			} catch (\Throwable) {
			}
		}
		parent::tearDown();
	}

	public function testExactDuplicateIsCollapsedAndReleaseAllowsOneRetry(): void
	{
		$recipient = $this->recipient('boss');
		$first = $this->service->reserve('integration', $this->actor, $recipient, 'same-edge', 'period', 1001);
		self::assertNotNull($first);
		self::assertNull($this->service->reserve('integration', $this->actor, $recipient, 'same-edge', 'period', 1001));

		$this->service->release($first);
		self::assertNotNull($this->service->reserve('integration', $this->actor, $recipient, 'same-edge', 'period', 1001));
	}

	public function testActorRecipientHourlyBudgetIsPersistentAcrossServiceInstances(): void
	{
		$recipient = $this->recipient('boss');
		for ($i = 1; $i <= OutboundMailRateLimitService::MAX_PER_ACTOR_RECIPIENT_HOUR; $i++) {
			self::assertNotNull(
				$this->service->reserve('integration', $this->actor, $recipient, 'edge-' . $i, 'period', 1100 + $i),
				'initial in-budget send must be allowed'
			);
		}

		$freshInstance = \OCP\Server::get(OutboundMailRateLimitService::class);
		self::assertNull(
			$freshInstance->reserve('integration', $this->actor, $recipient, 'edge-over-budget', 'period', 1999),
			'a fresh service instance must still see the durable pair budget'
		);
	}

	public function testRecipientHourlyBudgetSpansDistinctActors(): void
	{
		$recipient = $this->recipient('shared-recipient');
		for ($i = 1; $i <= OutboundMailRateLimitService::MAX_PER_RECIPIENT_HOUR; $i++) {
			self::assertNotNull($this->service->reserve(
				'integration', $this->actor . '_a' . $i, $recipient, 'recipient-edge-' . $i, 'period', 2000 + $i
			));
		}
		self::assertNull($this->service->reserve(
			'integration', $this->actor . '_overflow', $recipient, 'recipient-edge-overflow', 'period', 2999
		));
	}

	public function testActorHourlyBudgetIsEnforcedAtTheDurableCounterEdge(): void
	{
		$firstRecipient = $this->recipient('actor-r1');
		self::assertNotNull($this->service->reserve('integration', $this->actor, $firstRecipient, 'actor-edge-1', 'period', 3001));
		$this->setCounterEdge('actor_hour', $this->actor, OutboundMailRateLimitService::MAX_PER_ACTOR_HOUR - 1);

		self::assertNotNull($this->service->reserve(
			'integration', $this->actor, $this->recipient('actor-r2'), 'actor-edge-2', 'period', 3002
		), 'the counter edge itself must remain sendable');
		self::assertNull($this->service->reserve(
			'integration', $this->actor, $this->recipient('actor-r3'), 'actor-edge-3', 'period', 3003
		), 'the first row beyond the actor budget must be suppressed');
	}

	public function testEntityDailyBudgetSurvivesDedupeKeyMutation(): void
	{
		$entityId = random_int(100000, 999999);
		self::assertNotNull($this->service->reserve(
			'integration', $this->actor, $this->recipient('entity-r1'), 'entity-edge-1', 'integration_entity', $entityId
		));
		$this->setCounterEdge('entity_day', '-', OutboundMailRateLimitService::MAX_PER_ENTITY_DAY - 1, 'integration_entity', $entityId);

		self::assertNotNull($this->service->reserve(
			'integration', $this->actor . '_e2', $this->recipient('entity-r2'), 'entity-edge-2', 'integration_entity', $entityId
		), 'the counter edge itself must remain sendable');
		self::assertNull($this->service->reserve(
			'integration', $this->actor . '_e3', $this->recipient('entity-r3'), 'entity-edge-3', 'integration_entity', $entityId
		), 'mutating the dedupe key must not bypass the entity budget');
	}

	public function testSuppressedAttemptsDoNotBurnTheVictimsBudget(): void
	{
		$recipient = $this->recipient('noburn');
		for ($i = 1; $i <= OutboundMailRateLimitService::MAX_PER_ACTOR_RECIPIENT_HOUR; $i++) {
			self::assertNotNull($this->service->reserve(
				'integration', $this->actor, $recipient, 'noburn-edge-' . $i, 'period', 4000 + $i
			));
		}
		self::assertSame(
			OutboundMailRateLimitService::MAX_PER_ACTOR_RECIPIENT_HOUR,
			$this->counterValue('pair_hour', $this->actor, $recipient),
			'in-budget sends must land exactly at the cap'
		);

		for ($i = 1; $i <= 5; $i++) {
			self::assertNull($this->service->reserve(
				'integration', $this->actor, $recipient, 'noburn-overflow-' . $i, 'period', 4900 + $i
			), 'over-budget attempt must be suppressed');
		}
		self::assertSame(
			OutboundMailRateLimitService::MAX_PER_ACTOR_RECIPIENT_HOUR,
			$this->counterValue('pair_hour', $this->actor, $recipient),
			'suppressed attempts must not increment the durable counter (no budget burning)'
		);
		foreach (range(1, 5) as $i) {
			self::assertSame(
				0,
				$this->eventRowCount('integration', $recipient, 'noburn-overflow-' . $i),
				'suppressed attempts must roll back their exact-edge event rows'
			);
		}
	}

	public function testDuplicateAttemptDoesNotSpendBudgetAgain(): void
	{
		$recipient = $this->recipient('dupnoburn');
		$first = $this->service->reserve('integration', $this->actor, $recipient, 'dup-edge', 'period', 5001);
		self::assertNotNull($first);
		$countAfterFirst = $this->counterValue('pair_hour', $this->actor, $recipient);
		self::assertNull($this->service->reserve('integration', $this->actor, $recipient, 'dup-edge', 'period', 5001));
		self::assertSame(
			$countAfterFirst,
			$this->counterValue('pair_hour', $this->actor, $recipient),
			'an exact-duplicate retry must collapse before any counter increment'
		);
	}

	public function testReservationIsRefusedInsideAnOuterTransaction(): void
	{
		$db = \OCP\Server::get(IDBConnection::class);
		$recipient = $this->recipient('outertx');
		$db->beginTransaction();
		try {
			self::assertNull(
				$this->service->reserve('integration', $this->actor, $recipient, 'outertx-edge', 'period', 6001),
				'a reservation inside a caller transaction cannot be durable pre-dispatch and must be refused'
			);
		} finally {
			$db->rollBack();
		}
		self::assertSame(0, $this->counterValue('pair_hour', $this->actor, $recipient));
		self::assertSame(0, $this->eventRowCount('integration', $recipient, 'outertx-edge'));
	}

	private function counterValue(string $windowKind, string $actorUserId, string $recipientKey): int
	{
		$db = \OCP\Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->select('send_count')
			->from('snk_mail_budget')
			->where($qb->expr()->eq('window_kind', $qb->createNamedParameter($windowKind)))
			->andWhere($qb->expr()->eq('actor_user_id', $qb->createNamedParameter($actorUserId)))
			->andWhere($qb->expr()->eq('recipient_hash', $qb->createNamedParameter(hash('sha256', $recipientKey))));
		$value = $qb->executeQuery()->fetchOne();
		return is_numeric($value) ? (int)$value : 0;
	}

	private function eventRowCount(string $kind, string $recipientKey, string $dedupeKey): int
	{
		$db = \OCP\Server::get(IDBConnection::class);
		$recipientHash = hash('sha256', strtolower(trim($recipientKey)));
		$eventHash = hash('sha256', implode("\x1f", [$kind, $this->actor, $recipientHash, $dedupeKey]));
		$qb = $db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from('snk_mail_events')
			->where($qb->expr()->eq('event_hash', $qb->createNamedParameter($eventHash)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	private function setCounterEdge(string $windowKind, string $actorUserId, int $count, string $entityType = '-', ?int $entityId = null): void
	{
		$db = \OCP\Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update('snk_mail_budget')
			->set('send_count', $qb->createNamedParameter($count, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('window_kind', $qb->createNamedParameter($windowKind)))
			->andWhere($qb->expr()->eq('actor_user_id', $qb->createNamedParameter($actorUserId)))
			->andWhere($qb->expr()->eq('entity_type', $qb->createNamedParameter($entityType)));
		if ($entityId === null) {
			$qb->andWhere($qb->expr()->isNull('entity_id'));
		} else {
			$qb->andWhere($qb->expr()->eq('entity_id', $qb->createNamedParameter($entityId, IQueryBuilder::PARAM_INT)));
		}
		self::assertSame(1, $qb->executeStatement(), 'counter edge fixture must update exactly one durable row');
	}

	private function recipient(string $suffix): string
	{
		$key = 'user:' . $this->actor . ':' . $suffix . '@example.invalid';
		$this->recipientKeys[] = $key;
		return $key;
	}
}
