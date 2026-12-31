<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Schwarzes Brett contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SchwarzesBrett\Service;

use OCA\SchwarzesBrett\AppInfo\Application;
use OCA\SchwarzesBrett\Db\Note;
use OCA\SchwarzesBrett\Db\NoteMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\IConfig;
use OCP\IL10N;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

final class NoteService {
	private const MAX_CATEGORIES = 12;

	public function __construct(
		private readonly NoteMapper $mapper,
		private readonly IConfig $config,
		private readonly ILockingProvider $locks,
		private readonly IL10N $l10n,
		private readonly ModerationService $moderationService,
	) {
	}

	/**
	 * @return list<Note>
	 */
	public function findAll(string $userId, int $offset): array {
		return $this->mapper->findAll(
			$userId,
			$this->moderationService->isAdmin($userId),
			$this->moderationService->isModerator($userId),
			$offset,
		);
	}

	/**
	 * @return list<Note>
	 */
	public function findLatest(int $limit = 5, ?int $beforeCreatedAt = null): array {
		return $this->mapper->findLatest(max(1, min($limit, 100)), $beforeCreatedAt);
	}

	public function find(int $id): Note {
		try {
			return $this->mapper->find($id);
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			throw new NoteNotFoundException($this->l10n->t('The note could not be found.'));
		}
	}

	/**
	 * @param list<mixed> $categories
	 */
	public function create(
		string $userId,
		string $title,
		string $content = '',
		array $categories = [],
		?int $eventStart = null,
		?int $eventEnd = null,
		bool $isAllDay = false,
		string $location = '',
		string $linkUrl = '',
		string $linkLabel = '',
		bool $isDraft = false,
		?int $publishAt = null,
		?int $archiveAt = null,
	): Note {
		$values = $this->validate(
			$title,
			$content,
			$categories,
			$eventStart,
			$eventEnd,
			$isAllDay,
			$location,
			$linkUrl,
			$linkLabel,
			$isDraft,
			$publishAt,
			$archiveAt,
		);

		$now = time();
		$note = new Note();
		$note->setUserId($userId);
		$this->applyValues($note, $values);
		$this->applyModeration($note);
		$note->setCreatedAt($now);
		$note->setUpdatedAt($now);

		return $this->withinQuota($note, false);
	}

	/** Serialize the count and write per owner, including admin uploads. */
	private function withinQuota(Note $note, bool $image): Note {
		$key = $image ? 'max_images_per_user' : 'max_notes_per_user';
		$default = $image ? '100' : '1000';
		$limit = (int)$this->config->getAppValue(Application::APP_ID, $key, $default);
		$owner = $note->getUserId();
		$lock = Application::APP_ID . '/quota/' . hash('sha256', $owner);
		try {
			$this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			throw new RevisionConflict();
		}
		try {
			if ($this->mapper->countOwned($owner, $image) >= $limit) {
				throw new ValidationException($image
					? $this->l10n->t('Image quota reached.')
					: $this->l10n->t('Note quota reached.'));
			}
			return $image ? $this->mapper->saveRevision($note) : $this->mapper->insert($note);
		} finally {
			$this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * @param list<mixed> $categories
	 */
	public function update(
		int $id,
		string $userId,
		bool $isAdmin,
		string $title,
		string $content = '',
		array $categories = [],
		?int $eventStart = null,
		?int $eventEnd = null,
		bool $isAllDay = false,
		string $location = '',
		string $linkUrl = '',
		string $linkLabel = '',
		bool $isDraft = false,
		?int $publishAt = null,
		?int $archiveAt = null,
	): Note {
		$note = $this->find($id);
		$this->assertCanManage($note, $userId, $isAdmin);
		$wasArchived = $this->isInArchive($note);
		$values = $this->validate(
			$title,
			$content,
			$categories,
			$eventStart,
			$eventEnd,
			$isAllDay,
			$location,
			$linkUrl,
			$linkLabel,
			$isDraft,
			$publishAt,
			$archiveAt,
		);

		$this->applyValues($note, $values);
		if ($wasArchived) {
			// Saving an archived note re-posts it. A manual archive flag must be
			// cleared, and retaining an already-expired end bound would otherwise
			// put the note straight back into the date-based archive.
			$note->setIsArchived(false);
			if ($note->getArchiveAt() !== null && $note->getArchiveAt() <= time()) {
				$note->setArchiveAt(null);
			}
		}
		// Publishing new or changed content goes back through moderation. Drafts
		// remain outside that workflow until their author submits them.
		$this->applyModeration($note);
		// An edit re-posts the note: it returns to the top of the board and the
		// date it shows is the date of that edit, so both stamps move together.
		$now = time();
		$note->setCreatedAt($now);
		$note->setUpdatedAt($now);

		return $this->mapper->saveRevision($note);
	}

	public function delete(int $id, string $userId, bool $isAdmin): Note {
		$note = $this->find($id);
		$this->assertCanManage($note, $userId, $isAdmin);
		$this->mapper->delete($note);

		return $note;
	}

	public function unarchive(int $id, string $userId): Note {
		$note = $this->find($id);
		$this->assertCanUnarchive($note, $userId);

		if ($this->isInArchive($note)) {
			$now = time();
			$note->setIsArchived(false);
			if ($note->getArchiveAt() !== null && $note->getArchiveAt() <= $now) {
				$note->setArchiveAt(null);
			}
			// Restoring is a new posting moment, just like editing or approval.
			$note->setCreatedAt($now);
			$note->setUpdatedAt($now);
			$note = $this->mapper->saveRevision($note);
		}

		return $note;
	}

	public function archive(int $id, string $userId): Note {
		$note = $this->find($id);
		$this->assertCanArchive($note, $userId);

		if (!$note->getIsArchived()) {
			$note->setIsArchived(true);
			$note->setUpdatedAt(time());
			$note = $this->mapper->saveRevision($note);
		}

		return $note;
	}

	public function approve(int $id, string $userId, ?int $revision): Note {
		$note = $this->find($id);
		$this->assertCanRead($note, $userId);
		if (!$this->moderationService->canModerate($userId)) {
			throw new PermissionException($this->l10n->t('Only a moderator or administrator can approve notes.'));
		}
		if ($note->getIsDraft()) {
			throw new ValidationException($this->l10n->t('Drafts cannot be approved.'));
		}
		if ($note->getIsArchived()) {
			throw new ValidationException($this->l10n->t('Archived notes cannot be approved.'));
		}

		if ($revision !== $note->getRevision()) {
			throw new RevisionConflict();
		}
		if (!$note->getIsApproved()) {
			$note->setIsApproved(true);
			// Approval is the moment the note reaches the board.
			$now = time();
			$note->setCreatedAt($now);
			$note->setUpdatedAt($now);
			$note = $this->mapper->saveRevision($note);
		}

		return $note;
	}

	public function approveAllPending(): void {
		$this->mapper->approveAllPending();
	}

	private function applyModeration(Note $note): void {
		$note->setIsApproved($note->getIsDraft() || !$this->moderationService->isEnabled());
	}

	public function saveImageMetadata(
		Note $note,
		?string $imageName,
		?string $imageMime,
	): Note {
		$adding = $note->getImageName() === null;
		if ($adding && $imageName === null) {
			return $note;
		}
		$note->setImageName($imageName);
		$note->setImageMime($imageMime);
		$this->applyModeration($note);
		$note->setUpdatedAt(time());

		return $adding ? $this->withinQuota($note, true) : $this->mapper->saveRevision($note);
	}

	/**
	 * Administrators can read everything. Drafts and future-scheduled notes are
	 * otherwise private to their author. Moderators may read submissions only
	 * once their publication time is reached. Keep this in sync with findAll().
	 * Answering "not found" keeps private content undiscoverable.
	 */
	public function assertCanRead(Note $note, string $userId): void {
		if ($this->moderationService->isAdmin($userId) || $note->getUserId() === $userId) {
			return;
		}
		if (!$note->getIsDraft()
			&& ($note->getPublishAt() === null || $note->getPublishAt() <= time())
			&& ($note->getIsApproved() || $this->moderationService->isModerator($userId))) {
			return;
		}
		throw new NoteNotFoundException($this->l10n->t('The note could not be found.'));
	}

	public function assertCanManage(Note $note, string $userId, bool $isAdmin): void {
		if ($isAdmin) {
			return;
		}
		$this->assertCanRead($note, $userId);
		if ($note->getUserId() !== $userId) {
			throw new PermissionException($this->l10n->t('Only the author or an administrator can change this note.'));
		}
	}

	public function assertCanArchive(Note $note, string $userId): void {
		// Preserve draft and scheduling privacy, including against moderators
		// guessing a private note's id.
		$this->assertCanRead($note, $userId);
		if ($note->getUserId() === $userId || $this->moderationService->canModerate($userId)) {
			return;
		}
		throw new PermissionException(
			$this->l10n->t('Only the author, a moderator, or an administrator can archive this note.'),
		);
	}

	public function assertCanUnarchive(Note $note, string $userId): void {
		$this->assertCanRead($note, $userId);
		if ($note->getUserId() === $userId || $this->moderationService->canModerate($userId)) {
			return;
		}
		throw new PermissionException(
			$this->l10n->t('Only the author, a moderator, or an administrator can restore this note.'),
		);
	}

	/**
	 * Manual archives override workflow state. A scheduling end only archives a note
	 * after it has been published and approved, matching the client-side tabs.
	 */
	public function isInArchive(Note $note): bool {
		if ($note->getIsArchived()) {
			return true;
		}

		return !$note->getIsDraft()
			&& $note->getIsApproved()
			&& $note->getArchiveAt() !== null
			&& $note->getArchiveAt() <= time();
	}

	/**
	 * @param list<mixed> $categories
	 * @return array<string, mixed>
	 */
	private function validate(
		string $title,
		string $content,
		array $categories,
		?int $eventStart,
		?int $eventEnd,
		bool $isAllDay,
		string $location,
		string $linkUrl,
		string $linkLabel,
		bool $isDraft,
		?int $publishAt,
		?int $archiveAt,
	): array {
		$title = trim($title);
		$content = trim($content);
		$location = trim($location);
		$linkUrl = trim($linkUrl);
		$linkLabel = trim($linkLabel);

		$this->assertLength($title, 1, 255, 'title', $this->l10n->t('Please enter a title.'));
		$this->assertLength($content, 0, 10_000, 'content', $this->l10n->t('The description is too long.'));
		$this->assertLength($location, 0, 255, 'location', $this->l10n->t('The location is too long.'));
		$this->assertLength($linkLabel, 0, 255, 'linkLabel', $this->l10n->t('The link label is too long.'));

		if (strlen($linkUrl) > 2048) {
			throw new ValidationException($this->l10n->t('The link is too long.'), 'linkUrl');
		}
		if ($linkUrl !== '') {
			$scheme = strtolower((string)parse_url($linkUrl, PHP_URL_SCHEME));
			if (!filter_var($linkUrl, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
				throw new ValidationException($this->l10n->t('Enter a valid http or https link.'), 'linkUrl');
			}
		}

		if ($eventStart !== null && $eventStart < 0) {
			throw new ValidationException($this->l10n->t('The start date is invalid.'), 'eventStart');
		}
		if ($eventEnd !== null && $eventEnd < 0) {
			throw new ValidationException($this->l10n->t('The end date is invalid.'), 'eventEnd');
		}
		if ($eventStart !== null && $eventEnd !== null && $eventEnd < $eventStart) {
			throw new ValidationException($this->l10n->t('The end date must be after the start date.'), 'eventEnd');
		}

		if ($publishAt !== null && $publishAt < 0) {
			throw new ValidationException($this->l10n->t('The publication date is invalid.'), 'publishAt');
		}
		if ($archiveAt !== null && $archiveAt < 0) {
			throw new ValidationException($this->l10n->t('The archive date is invalid.'), 'archiveAt');
		}
		if ($publishAt !== null && $archiveAt !== null && $archiveAt < $publishAt) {
			throw new ValidationException($this->l10n->t('The archive date must be after the publication date.'), 'archiveAt');
		}

		$cleanCategories = [];
		foreach ($categories as $category) {
			if (!is_string($category)) {
				continue;
			}
			$category = trim($category);
			if ($category === '') {
				continue;
			}
			$this->assertLength($category, 1, 40, 'categories', $this->l10n->t('A category is too long.'));
			$cleanCategories[mb_strtolower($category)] = $category;
		}
		$cleanCategories = array_values($cleanCategories);
		if (count($cleanCategories) > self::MAX_CATEGORIES) {
			throw new ValidationException(
				$this->l10n->n(
					'Use no more than %n category.',
					'Use no more than %n categories.',
					self::MAX_CATEGORIES,
				),
				'categories',
			);
		}

		return [
			'title' => $title,
			'content' => $content,
			'categories' => $cleanCategories,
			'eventStart' => $eventStart,
			'eventEnd' => $eventEnd,
			'publishAt' => $publishAt,
			'archiveAt' => $archiveAt,
			'isAllDay' => $isAllDay,
			'location' => $location,
			'linkUrl' => $linkUrl,
			'linkLabel' => $linkLabel,
			'isDraft' => $isDraft,
		];
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function applyValues(Note $note, array $values): void {
		$encodedCategories = json_encode($values['categories'], JSON_THROW_ON_ERROR);
		$note->setTitle($values['title']);
		$note->setContent($values['content'] !== '' ? $values['content'] : null);
		$note->setCategories($encodedCategories !== '[]' ? $encodedCategories : null);
		$note->setEventStart($values['eventStart']);
		$note->setEventEnd($values['eventEnd']);
		$note->setPublishAt($values['publishAt']);
		$note->setArchiveAt($values['archiveAt']);
		$note->setIsAllDay($values['isAllDay']);
		$note->setLocation($values['location'] !== '' ? $values['location'] : null);
		$note->setLinkUrl($values['linkUrl'] !== '' ? $values['linkUrl'] : null);
		$note->setLinkLabel($values['linkLabel'] !== '' ? $values['linkLabel'] : null);
		$note->setIsDraft($values['isDraft']);
	}

	private function assertLength(
		string $value,
		int $min,
		int $max,
		string $field,
		string $message,
	): void {
		$length = mb_strlen($value);
		if ($length < $min || $length > $max) {
			throw new ValidationException($message, $field);
		}
	}
}
