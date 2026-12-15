<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue\player;

use cosmicpe\npcdialogue\dialogue\NpcDialogue;
use function bin2hex;
use function pack;

final class PlayerNpcDialogueInfo{

	public const int STATUS_SENT = 0;
	public const int STATUS_RECEIVED = 1;
	public const int STATUS_RECEIVED_AWAITING_CLOSE_FOR_REUSE = 2;
	public const int STATUS_AWAITING_CLOSE_FOR_REUSE = 3;
	public const int STATUS_AWAITING_CLOSE_FOR_REMOVAL = 4;
	public const int STATUS_CLOSED = 5;

	public static function nextScene() : string{
		static $i = 0;
		return bin2hex(pack("N", ++$i));
	}

	/**
	 * @param int $actor_runtime_id
	 * @param NpcDialogue|null $dialogue
	 * @param string $scene
	 * @param self::STATUS_* $status
	 * @param int $tick
	 */
	public function __construct(
		readonly public int $actor_runtime_id,
		public ?NpcDialogue $dialogue,
		public string $scene,
		public int $status = self::STATUS_SENT,
		public int $tick = 0
	){}
}