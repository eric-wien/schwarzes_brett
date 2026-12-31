<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\SchwarzesBrett\Listener;

use OCA\SchwarzesBrett\Db\NoteMapper;
use OCA\SchwarzesBrett\Service\ImageService;
use OCA\SchwarzesBrett\Service\ModerationService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/** @implements IEventListener<UserDeletedEvent> */
final class UserDeletedListener implements IEventListener {
	public function __construct(
		private readonly NoteMapper $mapper,
		private readonly ImageService $images,
		private readonly ModerationService $moderation,
		private readonly LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		$uid = $event->getUser()->getUID();
		$this->moderation->removeModerator($uid);
		while ($notes = $this->mapper->ownedBatch($uid)) {
			foreach ($notes as $note) {
				$this->mapper->delete($note);
				try {
					$this->images->delete($note);
				} catch (\Throwable $e) {
					$this->logger->error('Could not delete notice board image {file}', [
						'file' => $note->getImageName(), 'exception' => $e,
					]);
				}
			}
		}
	}
}
