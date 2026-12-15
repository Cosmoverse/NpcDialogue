<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue\dialogue;

use cosmicpe\npcdialogue\dialogue\texture\NpcDialogueTexture;
use pocketmine\player\Player;

interface NpcDialogue{

	public const int EVENT_OPEN = 0;
	public const int EVENT_RESPONSE = 1;
	public const int EVENT_RESPONSE_INVALID = 2;
	public const int EVENT_CLOSE = 3;
	public const int EVENT_DISCONNECT = 4;

	public string $name{ get; }
	public string $text{ get; }
	public NpcDialogueTexture $texture{ get; }

	/** @var array<int, NpcDialogueButton> */
	public array $buttons{ get; }

	/** @param self::EVENT_* $event */
	public function onEvent(Player $player, int $event, mixed $data) : void;
}