<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue\dialogue;

use Closure;
use pocketmine\player\Player;

final class SimpleNpcDialogueButton implements NpcDialogueButton{

	/**
	 * @param string $name
	 * @param (Closure(Player) : void)|null $on_click
	 * @return self
	 */
	public static function simple(string $name, ?Closure $on_click = null) : self{
		return new self($name, on_click: $on_click !== null ? static fn(NpcDialogueInteraction $interaction) => $on_click($interaction->player) : null);
	}

	/**
	 * @param string $name
	 * @param string $text
	 * @param string|null $data
	 * @param int $mode
	 * @param int $type
	 * @param (Closure(NpcDialogueInteraction) : void)|null $on_click
	 */
	public function __construct(
		readonly public string $name,
		readonly public string $text = "",
		readonly public ?string $data = null,
		readonly public int $mode = 0,
		readonly public int $type = 1,
		readonly public ?Closure $on_click = null
	){}

	public function onClick(NpcDialogueInteraction $interaction) : void{
		if($this->on_click !== null){
			($this->on_click)($interaction);
		}
	}
}