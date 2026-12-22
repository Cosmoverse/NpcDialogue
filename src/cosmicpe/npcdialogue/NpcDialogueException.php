<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue;

use RuntimeException;

class NpcDialogueException extends RuntimeException{

	/** Player closed the dialogue by clicking the cross button or by pressing Esc key. */
	public const int ERR_PLAYER_CLOSED = 100001;

	/** Player disconnected server while viewing the dialogue, or before the dialogue could be sent. */
	public const int ERR_PLAYER_DISCONNECTED = 100002;

	/** Player sent an invalid response value to server (e.g., clicking a button that does not exist). */
	public const int ERR_PLAYER_RESPONSE_INVALID = 100003;

	/** {@see NpcDialogueManager::remove()} was invoked, or player clicked a button so server closed dialogue. */
	public const int ERR_SERVER_CLOSED = 100004;

	/** Dialogue was superseded by another dialogue. */
	public const int ERR_DIALOGUE_REPLACED = 100005;
}