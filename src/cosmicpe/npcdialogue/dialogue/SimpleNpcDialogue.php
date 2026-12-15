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
	 * @param (Closure(Player, int) : void)|null $on_respond
	 * @param (Closure(Player) : void)|null $on_close
	 * @param (Closure(Player, int) : void)|null $on_response_invalid
	 * @param (Closure(Player) : void)|null $on_disconnect
	 * @param (Closure(Player) : void)|null $on_open
	 */
	public function __construct(
		readonly public string $name,
		readonly public string $text,
		readonly public NpcDialogueTexture $texture,
		readonly public array $buttons,
		readonly private ?Closure $on_respond = null,
		readonly private ?Closure $on_close = null,
		readonly private ?Closure $on_response_invalid = null,
		readonly private ?Closure $on_disconnect = null,
		readonly private ?Closure $on_open = null
	){}

	public function onPlayerOpen(Player $player) : void{
		if($this->on_open !== null){
			($this->on_open)($player);
		}
	}

	public function onPlayerRespond(Player $player, int $button) : void{
		$this->buttons[$button]->onClick($player);
		if($this->on_respond !== null){
			($this->on_respond)($player, $button);
		}
	}

	public function onPlayerRespondInvalid(Player $player, int $invalid_response) : void{
		if($this->on_response_invalid !== null){
			($this->on_response_invalid)($player, $invalid_response);
		}
	}

	public function onPlayerClose(Player $player) : void{
		if($this->on_close !== null){
			($this->on_close)($player);
		}
	}

	public function onPlayerDisconnect(Player $player) : void{
		if($this->on_disconnect !== null){
			($this->on_disconnect)($player);
		}
	}
}