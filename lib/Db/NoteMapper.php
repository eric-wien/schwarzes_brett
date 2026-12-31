<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Schwarzes Brett contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SchwarzesBrett\Db;

use OCA\SchwarzesBrett\Service\RevisionConflict;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class NoteMapper extends QBMapper {
	public const PAGE_SIZE = 100;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'sb_notes', Note::class);
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 */
	public function find(int $id): Note {
		$query = $this->db->getQueryBuilder();
		$query->select('*')
			->from($this->getTableName())
			->where($query->expr()->eq('id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

		return $this->findEntity($query);
	}

	/** Claim the exact revision before writing any changed fields. */
	public function saveRevision(Note $note): Note {
		$revision = $note->getRevision();
		$q = $this->db->getQueryBuilder();
		$q->update($this->getTableName())
			->set('revision', $q->createNamedParameter($revision + 1, IQueryBuilder::PARAM_INT))
			->where($q->expr()->eq('id', $q->createNamedParameter($note->getId(), IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('revision', $q->createNamedParameter($revision, IQueryBuilder::PARAM_INT)));
		$this->db->beginTransaction();
		try {
			if ($q->executeStatement() !== 1) {
				throw new RevisionConflict();
			}
			$this->update($note);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$note->setRevision($revision + 1);
		$note->resetUpdatedFields();
		return $note;
	}

	public function countOwned(string $userId, bool $imagesOnly): int {
		$q = $this->db->getQueryBuilder();
		$q->select($q->func()->count('*'))->from($this->getTableName())
			->where($q->expr()->eq('user_id', $q->createNamedParameter($userId)));
		if ($imagesOnly) {
			$q->andWhere($q->expr()->isNotNull('image_name'));
		}
		$result = $q->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/** @return list<Note> */
	public function ownedBatch(string $userId): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')->from($this->getTableName())
			->where($q->expr()->eq('user_id', $q->createNamedParameter($userId)))
			->setMaxResults(self::PAGE_SIZE);
		return $this->findEntities($q);
	}

	/**
	 * Notes are ordered by their last change, falling back to their creation
	 * time, so an edited note returns to the top of the board.
	 *
	 * The column names need no quoting - they are lower case and not reserved -
	 * which keeps the expression portable across MySQL, PostgreSQL and SQLite.
	 */
	private function orderByLastChange(IQueryBuilder $query): void {
		$query->orderBy($query->createFunction('COALESCE(updated_at, created_at)'), 'DESC')
			->addOrderBy('id', 'DESC');
	}

	/**
	 * Administrators see every note. Drafts and future-scheduled notes are
	 * otherwise private to their author. Moderators also see submissions once
	 * their publication time is reached; everyone else sees approved notes.
	 * Filtering in SQL keeps private content out of controller memory.
	 *
	 * @return list<Note>
	 */
	public function findAll(string $userId, bool $isAdmin, bool $isModerator, int $offset): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')
			->from($this->getTableName())
			->setFirstResult(max(0, $offset))
			->setMaxResults(self::PAGE_SIZE + 1);

		if ($isAdmin) {
			$this->orderByLastChange($query);
			return $this->findEntities($query);
		}

		if ($isModerator) {
			$query->where(
				$query->expr()->orX(
					$query->expr()->eq(
						'is_draft',
						$query->createNamedParameter(false, IQueryBuilder::PARAM_BOOL),
					),
					$query->expr()->eq(
						'user_id',
						$query->createNamedParameter($userId, IQueryBuilder::PARAM_STR),
					),
				),
			);
		} else {
			$query->where(
				$query->expr()->orX(
					$query->expr()->eq(
						'user_id',
						$query->createNamedParameter($userId, IQueryBuilder::PARAM_STR),
					),
					$query->expr()->andX(
						$query->expr()->eq(
							'is_draft',
							$query->createNamedParameter(false, IQueryBuilder::PARAM_BOOL),
						),
						$query->expr()->eq(
							'is_approved',
							$query->createNamedParameter(true, IQueryBuilder::PARAM_BOOL),
						),
					),
				),
			);
		}
		// Scheduling privacy applies even to approved or manually archived notes
		// and to moderators. Authors retain access to their own scheduled notes.
		$query->andWhere(
			$query->expr()->orX(
				$query->expr()->eq(
					'user_id',
					$query->createNamedParameter($userId, IQueryBuilder::PARAM_STR),
				),
				$query->expr()->isNull('publish_at'),
				$query->expr()->lte(
					'publish_at',
					$query->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
				),
			),
		);
		$this->orderByLastChange($query);

		return $this->findEntities($query);
	}

	/**
	 * Returns the newest notes that are currently on the board, so callers such
	 * as the Dashboard widget never surface drafts, scheduled or archived ones.
	 *
	 * @return list<Note>
	 */
	public function findLatest(int $limit = 5, ?int $beforeCreatedAt = null): array {
		$query = $this->db->getQueryBuilder();
		$now = time();
		$query->select('*')
			->from($this->getTableName())
			->where(
				$query->expr()->eq(
					'is_draft',
					$query->createNamedParameter(false, IQueryBuilder::PARAM_BOOL),
				),
			)
			->andWhere(
				$query->expr()->eq(
					'is_approved',
					$query->createNamedParameter(true, IQueryBuilder::PARAM_BOOL),
				),
			)
			->andWhere(
				$query->expr()->eq(
					'is_archived',
					$query->createNamedParameter(false, IQueryBuilder::PARAM_BOOL),
				),
			)
			// Only scheduling dates control board visibility, not event dates.
			->andWhere(
				$query->expr()->orX(
					$query->expr()->isNull('publish_at'),
					$query->expr()->lte(
						'publish_at',
						$query->createNamedParameter($now, IQueryBuilder::PARAM_INT),
					),
				),
			)
			->andWhere(
				$query->expr()->orX(
					$query->expr()->isNull('archive_at'),
					$query->expr()->gt(
						'archive_at',
						$query->createNamedParameter($now, IQueryBuilder::PARAM_INT),
					),
				),
			)
			->setMaxResults($limit);
		$this->orderByLastChange($query);

		if ($beforeCreatedAt !== null) {
			$query->andWhere(
				$query->expr()->lt(
					'created_at',
					$query->createNamedParameter($beforeCreatedAt, IQueryBuilder::PARAM_INT),
				),
			);
		}

		return $this->findEntities($query);
	}

	/**
	 * Disabling moderation publishes anything that was still waiting. This
	 * avoids old submissions becoming hidden again if the workflow is later
	 * re-enabled.
	 */
	public function approveAllPending(): void {
		$query = $this->db->getQueryBuilder();
		$query->update($this->getTableName())
			->set('revision', $query->createFunction('revision + 1'))
			->set(
				'is_approved',
				$query->createNamedParameter(true, IQueryBuilder::PARAM_BOOL),
			)
			->where(
				$query->expr()->eq(
					'is_approved',
					$query->createNamedParameter(false, IQueryBuilder::PARAM_BOOL),
				),
			);
		$query->executeStatement();
	}
}
