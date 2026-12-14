<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue\player;

use cosmicpe\npcdialogue\dialogue\NpcDialogue;

final class PlayerNpcDialogueInfo{

	public const int STATUS_SENT = 0;
	public const int STATUS_RECEIVED = 1;
	public const int STATUS_CLOSED = 2;

	/**
	 * @param int $actor_runtime_id
	 * @param NpcDialogue $dialogue
	 * @param self::STATUS_* $status
	 * @param int $tick
	 */
	public function __construct(
		readonly public int $actor_runtime_id,
		public NpcDialogue $dialogue,
		public int $status,
		public int $tick
	){}
}