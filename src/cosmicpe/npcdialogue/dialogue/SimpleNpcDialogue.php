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
	 * @param Closure(Player, int, ?int) : void $on_event
	 */
	public function __construct(
		readonly public string $name,
		readonly public string $text,
		readonly public NpcDialogueTexture $texture,
		readonly public array $buttons,
		readonly private Closure $on_event
	){}

	public function onPlayerOpen(Player $player) : void{
		($this->on_event)($player, self::EVENT_OPEN, null);
	}

	public function onPlayerRespond(Player $player, int $button) : void{
		($this->on_event)($player, self::EVENT_RESPONSE, $button);
	}

	public function onPlayerRespondInvalid(Player $player, int $invalid_response) : void{
		($this->on_event)($player, self::EVENT_RESPONSE_INVALID, $invalid_response);
	}

	public function onPlayerClose(Player $player) : void{
		($this->on_event)($player, self::EVENT_CLOSE, null);
	}

	public function onPlayerDisconnect(Player $player) : void{
		($this->on_event)($player, self::EVENT_DISCONNECT, null);
	}
}