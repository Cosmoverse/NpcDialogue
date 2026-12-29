<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue\dialogue;

use Closure;
use cosmicpe\npcdialogue\NpcDialogueException;
use pocketmine\player\Player;

final class NpcDialogueInteraction{

	/** @var NpcDialogueException::ERR_* */
	public int $errno = 0;

	public string $errstr = "";

	/**
	 * @param Player $player
	 * @param NpcDialogueButton $button
	 * @param int $index
	 * @param list<Closure(NpcDialogueInteraction) : void> $then
	 */
	public function __construct(
		readonly public Player $player,
		readonly public NpcDialogueButton $button,
		readonly public int $index,
		public array $then = []
	){}

	/**
	 * @param Closure(NpcDialogueInteraction) : void $callback
	 */
	public function then(Closure $callback) : void{
		$this->then[] = $callback;
	}
}