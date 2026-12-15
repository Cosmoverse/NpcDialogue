<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue\dialogue;

use cosmicpe\npcdialogue\dialogue\texture\NpcDialogueTexture;
use pocketmine\player\Player;

interface NpcDialogue{

	public string $name{ get; }
	public string $text{ get; }
	public NpcDialogueTexture $texture{ get; }

	/** @var array<int, NpcDialogueButton> */
	public array $buttons{ get; }

	public function onPlayerOpen(Player $player) : void;

	public function onPlayerRespond(Player $player, int $button) : void;

	public function onPlayerRespondInvalid(Player $player, int $invalid_response) : void;

	public function onPlayerClose(Player $player) : void;

	public function onPlayerDisconnect(Player $player) : void;
}