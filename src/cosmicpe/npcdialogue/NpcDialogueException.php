<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue;

use RuntimeException;

class NpcDialogueException extends RuntimeException{

	/**
	 * Thrown when a player closes a dialogue, either from clicking
	 * the cross button or pressing Esc key.
	 */
	public const int ERR_PLAYER_CLOSED = 100001;

	/**
	 * Thrown when a player disconnects the server without responding
	 * to a dialogue. Also thrown when sending a dialogue to a player
	 * who is no longer connected.
	 */
	public const int ERR_PLAYER_DISCONNECTED = 100002;

	/**
	 * Thrown when a player sends an invalid response value to the
	 * server.
	 */
	public const int ERR_PLAYER_RESPONSE_INVALID = 100003;

	/**
	 * @param self::ERR_* $error
	 * @return string
	 */
	public static function errorToString(int $error) : string{
		return match($error){
			self::ERR_PLAYER_CLOSED => "closed",
			self::ERR_PLAYER_DISCONNECTED => "disconnected",
			self::ERR_PLAYER_RESPONSE_INVALID => "invalid response",
		};
	}
}