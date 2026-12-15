<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue\dialogue;

use Closure;
use cosmicpe\npcdialogue\dialogue\texture\NpcDialogueTexture;
use pocketmine\player\Player;

final class SimpleNpcDialogue implements NpcDialogue{

	/**
	 * @param string $name
	 * @param string $text
	 * @param NpcDialogueTexture $texture
	 * @param list<NpcDialogueButton> $buttons
	 * @param Closure(Player, int, mixed) : void $on_event
	 */
	public function __construct(
		readonly public string $name,
		readonly public string $text,
		readonly public NpcDialogueTexture $texture,
		readonly public array $buttons,
		readonly public Closure $on_event
	){}

	public function onEvent(Player $player, int $event, mixed $data) : void{
		($this->on_event)($player, $event, $data);
	}
}