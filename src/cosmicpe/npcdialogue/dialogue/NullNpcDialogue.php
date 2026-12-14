<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue\dialogue;

use cosmicpe\npcdialogue\dialogue\texture\NpcDialogueTexture;
use pocketmine\player\Player;
use RuntimeException;

final class NullNpcDialogue implements NpcDialogue{

	public static function instance() : self{
		static $instance = new self();
		return $instance;
	}

	public string $name{ get => throw new RuntimeException("Cannot get name of null dialogue"); }
	public string $text{ get => throw new RuntimeException("Cannot get text of null dialogue"); }
	public NpcDialogueTexture $texture{ get => throw new RuntimeException("Cannot get texture of null dialogue"); }
	public array $buttons{ get => throw new RuntimeException("Cannot get buttons of null dialogue"); }

	private function __construct(){}

	public function onPlayerRespond(Player $player, int $button) : never{
		throw new RuntimeException("Cannot handle response in a null dialogue");
	}

	public function onPlayerRespondInvalid(Player $player, int $invalid_response) : never{
		throw new RuntimeException("Cannot handle response in a null dialogue");
	}

	public function onPlayerClose(Player $player) : never{
		throw new RuntimeException("Cannot close a null dialogue");
	}

	public function onPlayerDisconnect(Player $player) : never{
		throw new RuntimeException("Cannot handle disconnect in a null dialogue");
	}
}