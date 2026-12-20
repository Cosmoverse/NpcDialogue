<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue\dialogue;

use Closure;
use pocketmine\player\Player;

final class NpcDialogueInteraction{

	/**
	 * @param Player $player
	 * @param NpcDialogueButton $button
	 * @param int $index
	 * @param list<Closure(Player) : void> $then
	 */
	public function __construct(
		readonly public Player $player,
		readonly public NpcDialogueButton $button,
		readonly public int $index,
		public array $then = []
	){}

	public function then(Closure $callback) : void{
		$this->then[] = $callback;
	}
}