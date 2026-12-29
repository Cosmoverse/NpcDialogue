<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue;

use Closure;
use cosmicpe\npcdialogue\dialogue\NpcDialogue;
use cosmicpe\npcdialogue\dialogue\NpcDialogueButton;
use cosmicpe\npcdialogue\dialogue\NpcDialogueInteraction;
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

	/** @var list<Closure(Player, int) : void> */
	public array $response_listeners = [];

	/** @var list<Closure(Player) : void> */
	public array $close_listeners = [];

	/** @var list<Closure(Player) : void> */
	public array $open_listeners = [];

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
		?Closure $on_respond = null,
		?Closure $on_close = null,
		?Closure $on_open = null
	){
		$this->texture = $texture ?? new DefaultNpcDialogueTexture(DefaultNpcDialogueTexture::TEXTURE_NPC_10);
		if($on_respond !== null){
			$this->setResponseListener($on_respond);
		}
		if($on_close !== null){
			$this->setCloseListener($on_close);
		}
		if($on_open !== null){
			$this->setOpenListener($on_open);
		}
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

	public function addButton(NpcDialogueButton $button) : self{
		$this->buttons[] = $button;
		return $this;
	}

	/**
	 * @param string $name
	 * @param (Closure(Player) : void)|null $on_click
	 * @return self
	 */
	public function addSimpleButton(string $name, ?Closure $on_click = null) : self{
		return $this->addButton(SimpleNpcDialogueButton::simple($name, $on_click));
	}

	/**
	 * @param string $name
	 * @param (Closure(NpcDialogueInteraction) : void)|null $on_click
	 * @return self
	 */
	public function addContextButton(string $name, ?Closure $on_click = null) : self{
		return $this->addButton(new SimpleNpcDialogueButton($name, on_click: $on_click));
	}

	/**
	 * @param string $name
	 * @param Closure(NpcDialogueInteraction) : void $on_click
	 * @return self
	 */
	public function addDeferredButton(string $name, Closure $on_click) : self{
		return $this->addContextButton($name, static fn(NpcDialogueInteraction $interaction) => $interaction->then[] = $on_click);
	}

	/**
	 * @param (Closure(Player, int) : void)|null $on_respond
	 * @param int $index
	 * @return self
	 */
	public function setResponseListener(?Closure $on_respond, int $index = -1) : self{
		if($on_respond !== null){
			$this->response_listeners[$index] = $on_respond;
		}else{
			unset($this->response_listeners[$index]);
		}
		return $this;
	}

	/**
	 * @param (Closure(Player) : void)|null $on_close
	 * @param int $index
	 * @return self
	 */
	public function setCloseListener(?Closure $on_close, int $index = -1) : self{
		if($on_close !== null){
			$this->close_listeners[$index] = $on_close;
		}else{
			unset($this->close_listeners[$index]);
		}
		return $this;
	}

	/**
	 * @param (Closure(Player) : void)|null $on_open
	 * @param int $index
	 * @return self
	 */
	public function setOpenListener(?Closure $on_open, int $index = -1) : self{
		if($on_open !== null){
			$this->open_listeners[$index] = $on_open;
		}else{
			unset($this->open_listeners[$index]);
		}
		return $this;
	}

	/**
	 * @param Closure(Player, int) : void $listener
	 * @return self
	 */
	public function addResponseListener(Closure $listener) : self{
		$this->response_listeners[] = $listener;
		return $this;
	}

	/**
	 * @param Closure(Player) : void $listener
	 * @return self
	 */
	public function addCloseListener(Closure $listener) : self{
		$this->close_listeners[] = $listener;
		return $this;
	}

	/**
	 * @param Closure(Player) : void $listener
	 * @return self
	 */
	public function addOpenListener(Closure $listener) : self{
		$this->open_listeners[] = $listener;
		return $this;
	}

	public function build() : NpcDialogue{
		$buttons = $this->buttons;
		$respond_listeners = $this->response_listeners;
		$close_listeners = $this->close_listeners;
		$open_listeners = $this->open_listeners;
		/** @var array<int, NpcDialogueInteraction> $interactions */
		$interactions = [];
		return new SimpleNpcDialogue($this->name, $this->text, $this->texture, $buttons, static function(Player $player, int $id, mixed $data) use($buttons, $respond_listeners, $close_listeners, $open_listeners, &$interactions) : void{
			switch($id){
				case NpcDialogue::EVENT_OPEN:
					foreach($open_listeners as $listener){
						$listener($player);
					}
					break;
				case NpcDialogue::EVENT_RESPONSE:
					assert(is_int($data));
					$interaction = new NpcDialogueInteraction($player, $buttons[$data], $data);
					$buttons[$data]->onClick($interaction);
					$interactions[$player->getId()] = $interaction;
					foreach($respond_listeners as $listener){
						$listener($player, $data);
					}
					break;
				case NpcDialogue::EVENT_CLOSE:
					$interaction = $interactions[$id = $player->getId()] ?? null;
					unset($interactions[$id]);
					foreach($close_listeners as $listener){
						$listener($player);
					}
					if($interaction !== null){
						foreach($interaction->then as $callback){
							$callback($interaction);
						}
					}
					break;
			}
		});
	}
}