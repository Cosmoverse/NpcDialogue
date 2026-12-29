<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue\dialogue;

use cosmicpe\npcdialogue\dialogue\texture\NpcDialogueTexture;
use cosmicpe\npcdialogue\NpcDialogueException;
use pocketmine\player\Player;

interface NpcDialogue{

	/** Called when the dialogue opens at the client's side. */
	public const int EVENT_OPEN = 0;

	/**
	 * Called when the client clicks a dialogue button.
	 *
	 * This event does NOT represent the client clicking an invalid button. For that, see {@see self::EVENT_CLOSE},
	 * specifically {@see NpcDialogueException::ERR_PLAYER_RESPONSE_INVALID}.
	 */
	public const int EVENT_RESPONSE = 1;

	/** Called when dialogue closes for any of the reasons mentioned in {@see NpcDialogueException}. */
	public const int EVENT_CLOSE = 2;

	/** Text shown at the top of the dialogue. */
	public string $name{ get; }

	/** Text displayed in the dialogue. */
	public string $text{ get; }

	/** Image used for the dialogue portrait. */
	public NpcDialogueTexture $texture{ get; }

	/** @var array<int, NpcDialogueButton> Buttons shown in the dialogue. */
	public array $buttons{ get; }

	/** @param self::EVENT_* $event Called when a dialogue event happens. */
	public function onEvent(Player $player, int $event, mixed $data) : void;
}