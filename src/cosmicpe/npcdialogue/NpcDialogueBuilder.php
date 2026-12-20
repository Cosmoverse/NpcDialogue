<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue;

use Closure;
use cosmicpe\npcdialogue\dialogue\NpcDialogue;
use cosmicpe\npcdialogue\dialogue\NpcDialogueButton;
use cosmicpe\npcdialogue\dialogue\SimpleNpcDialogue;
use cosmicpe\npcdialogue\dialogue\SimpleNpcDialogueButton;
use cosmicpe\npcdialogue\dialogue\texture\DefaultNpcDialogueTexture;
use cosmicpe\npcdialogue\dialogue\texture\EntityNpcDialogueTexture;
use cosmicpe\npcdialogue\dialogue\texture\NpcDialogueTexture;
use cosmicpe\npcdialogue\dialogue\texture\NpcDialogueTextureOffset;
use cosmicpe\npcdialogue\dialogue\texture\PlayerNpcDialogueTexture;
use pocketmine\entity\Entity;
use pocketmine\entity\Human;
use pocketmine\entity\Skin;
use pocketmine\item\Item;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\player\Player;
use function assert;
use function is_int;

final class NpcDialogueBuilder{

	public static function create() : self{
		return new self();
	}

	public static function import(NpcDialogue $dialogue) : self{
		return new self($dialogue->name, $dialogue->text, $dialogue->texture);
	}

	public NpcDialogueTexture $texture;

	/**
	 * @param string $name
	 * @param string $text
	 * @param NpcDialogueTexture|null $texture
	 * @param list<NpcDialogueButton> $buttons
	 * @param (Closure(Player, int) : void)|null $on_respond
	 * @param (Closure(Player) : void)|null $on_close
	 * @param (Closure(Player) : void)|null $on_open
	 */
	public function __construct(
		public string $name = "Default name",
		public string $text = "Default text",
		?NpcDialogueTexture $texture = null,
		public array $buttons = [],
		public ?Closure $on_respond = null,
		public ?Closure $on_close = null,
		public ?Closure $on_open = null
	){
		$this->texture = $texture ?? new DefaultNpcDialogueTexture(DefaultNpcDialogueTexture::TEXTURE_NPC_10);
	}

	public function setName(string $name) : self{
		$this->name = $name;
		return $this;
	}

	public function setText(string $text) : self{
		$this->text = $text;
		return $this;
	}

	public function setTexture(NpcDialogueTexture $texture) : self{
		$this->texture = $texture;
		return $this;
	}

	/**
	 * @param DefaultNpcDialogueTexture::TEXTURE_* $id
	 * @param NpcDialogueTextureOffset|null $picker_offset
	 * @param NpcDialogueTextureOffset|null $portrait_offset
	 * @param EntityMetadataCollection|null $metadata
	 * @param float $yaw
	 * @param float $pitch
	 * @return self
	 */
	public function setDefaultNpcTexture(int $id, ?NpcDialogueTextureOffset $picker_offset = null, ?NpcDialogueTextureOffset $portrait_offset = null, ?EntityMetadataCollection $metadata = null, float $yaw = 0.0, float $pitch = 0.0) : self{
		return $this->setTexture(new DefaultNpcDialogueTexture($id, $picker_offset, $portrait_offset, $metadata, $yaw, $pitch));
	}

	/**
	 * @param Entity|EntityIds::*|string $entity
	 * @return self
	 */
	public function setEntityNpcTexture(Entity|string $entity, ?NpcDialogueTextureOffset $picker_offset = null, ?NpcDialogueTextureOffset $portrait_offset = null, ?EntityMetadataCollection $metadata = null, float $yaw = 0.0, float $pitch = 0.0) : self{
		return $this->setTexture(match(true){
			$entity instanceof Human => PlayerNpcDialogueTexture::snapshot($entity, $picker_offset, $portrait_offset, $metadata, $yaw, $pitch),
			$entity instanceof Entity => EntityNpcDialogueTexture::snapshot($entity, $picker_offset, $portrait_offset, $metadata, $yaw, $pitch),
			default => new EntityNpcDialogueTexture($entity, $picker_offset, $portrait_offset, $metadata, $yaw, $pitch)
		});
	}

	public function setSkinNpcTexture(Skin $skin, ?NpcDialogueTextureOffset $picker_offset = null, ?NpcDialogueTextureOffset $portrait_offset = null, ?EntityMetadataCollection $metadata = null, ?Item $item = null, float $yaw = 0.0, float $pitch = 0.0) : self{
		return $this->setTexture(new PlayerNpcDialogueTexture($skin, $picker_offset, $portrait_offset, $metadata, $item, $yaw, $pitch));
	}

	/**
	 * @param list<NpcDialogueButton> $buttons
	 * @return self
	 */
	public function setButtons(array $buttons) : self{
		$this->buttons = $buttons;
		return $this;
	}

	/**
	 * @param string $name
	 * @param (Closure(Player) : void)|null $on_click
	 * @return self
	 */
	public function addSimpleButton(string $name, ?Closure $on_click = null) : self{
		$this->buttons[] = SimpleNpcDialogueButton::simple($name, $on_click);
		return $this;
	}

	/**
	 * @param (Closure(Player, int) : void)|null $on_respond
	 * @return self
	 */
	public function setResponseListener(?Closure $on_respond) : self{
		$this->on_respond = $on_respond;
		return $this;
	}

	/**
	 * @param (Closure(Player) : void)|null $on_close
	 * @return self
	 */
	public function setCloseListener(?Closure $on_close) : self{
		$this->on_close = $on_close;
		return $this;
	}

	/**
	 * @param (Closure(Player) : void)|null $on_open
	 * @return self
	 */
	public function setOpenListener(?Closure $on_open) : self{
		$this->on_open = $on_open;
		return $this;
	}

	public function build() : NpcDialogue{
		$buttons = $this->buttons;
		$on_open = $this->on_open;
		$on_respond = $this->on_respond;
		$on_close = $this->on_close;
		return new SimpleNpcDialogue($this->name, $this->text, $this->texture, $buttons, static function(Player $player, int $id, mixed $data) use($buttons, $on_open, $on_respond, $on_close) : void{
			switch($id){
				case NpcDialogue::EVENT_OPEN:
					$on_open === null || $on_open($player);
					break;
				case NpcDialogue::EVENT_RESPONSE:
					assert(is_int($data));
					$buttons[$data]->onClick($player);
					$on_respond === null || $on_respond($player, $data);
					break;
				case NpcDialogue::EVENT_CLOSE:
					$on_close === null || $on_close($player);
					break;
			}
		});
	}
}
