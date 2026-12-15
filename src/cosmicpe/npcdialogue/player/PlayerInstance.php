<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue\player;

use cosmicpe\npcdialogue\NpcDialogueException;
use Logger;
use cosmicpe\npcdialogue\dialogue\NpcDialogue;
use cosmicpe\npcdialogue\dialogue\NpcDialogueButton;
use cosmicpe\npcdialogue\dialogue\NullNpcDialogue;
use pocketmine\entity\Entity;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\NpcDialoguePacket;
use pocketmine\network\mcpe\protocol\RemoveActorPacket;
use pocketmine\network\mcpe\protocol\types\AbilitiesData;
use pocketmine\network\mcpe\protocol\types\AbilitiesLayer;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\UpdateAbilitiesPacket;
use pocketmine\permission\DefaultPermissions;
use pocketmine\player\Player;
use function array_map;
use function in_array;
use function json_encode;
use const JSON_THROW_ON_ERROR;

final class PlayerInstance{

	private bool $modify_abilities = false;
	private ?PlayerNpcDialogueInfo $current_dialogue = null;
	private ?PlayerNpcDialogueInfo $next_dialogue = null;

	public function __construct(
		readonly private PlayerManager $manager,
		readonly private Player $player,
		readonly private Logger $logger
	){}

	public function destroy() : void{
		$dialogue = $this->getCurrentDialogue();
		$next = $this->next_dialogue;
		$this->current_dialogue = null;
		$this->next_dialogue = null;
		$dialogue?->onPlayerDisconnect($this->player);
		$next?->dialogue->onPlayerDisconnect($this->player);
	}

	public function tick() : bool{
		$info = $this->current_dialogue;
		if($info === null || !in_array($info->status, [
			PlayerNpcDialogueInfo::STATUS_AWAITING_CLOSE_FOR_REMOVAL,
			PlayerNpcDialogueInfo::STATUS_AWAITING_CLOSE_FOR_REUSE,
			PlayerNpcDialogueInfo::STATUS_RECEIVED_AWAITING_CLOSE_FOR_REUSE
		], true)){
			return false;
		}
		if(++$info->tick >= 8){
			$this->onDialogueClose($info->actor_runtime_id);
		}
		return true;
	}

	public function handleUpdateAbilities(UpdateAbilitiesPacket $packet) : ?UpdateAbilitiesPacket{
		if(!$this->modify_abilities){
			return null;
		}

		$data = $packet->getData();
		$ability_layers = $data->getAbilityLayers();
		foreach($ability_layers as $index => $layer){
			$abilities = $layer->getBoolAbilities();
			if(isset($abilities[AbilitiesLayer::ABILITY_OPERATOR])){
				$abilities[AbilitiesLayer::ABILITY_OPERATOR] = false;
				$ability_layers[$index] = new AbilitiesLayer($layer->getLayerId(), $abilities, $layer->getFlySpeed(), $layer->getVerticalFlySpeed(), $layer->getWalkSpeed());
			}
		}

		return UpdateAbilitiesPacket::create(new AbilitiesData(
			$data->getCommandPermission(),
			$data->getPlayerPermission(),
			$data->getTargetActorUniqueId(),
			$ability_layers
		));
	}

	public function sendDialogue(NpcDialogue $dialogue) : void{
		$info = $this->current_dialogue;
		if($info === null || $info->status === PlayerNpcDialogueInfo::STATUS_CLOSED){
			$this->current_dialogue = new PlayerNpcDialogueInfo(Entity::nextRuntimeId(), $dialogue, PlayerNpcDialogueInfo::nextScene(), PlayerNpcDialogueInfo::STATUS_SENT, 0);
			$this->sendDialogueInternal($this->current_dialogue);
		}elseif($info->dialogue !== NullNpcDialogue::instance() && $info->dialogue->texture === $dialogue->texture){
			$previous = $info->dialogue;
			$info->dialogue = $dialogue;
			$info->status = PlayerNpcDialogueInfo::STATUS_AWAITING_CLOSE_FOR_REUSE;
			$info->scene = PlayerNpcDialogueInfo::nextScene();
			$info->tick = 0;
			$this->sendDialogueWindow($info);
			$this->manager->tick($this->player);
			$previous->onPlayerClose($this->player);
		}else{
			$previous = $this->next_dialogue;
			$this->next_dialogue = new PlayerNpcDialogueInfo(Entity::nextRuntimeId(), $dialogue, PlayerNpcDialogueInfo::nextScene(), PlayerNpcDialogueInfo::STATUS_SENT, 0);
			$this->removeCurrentDialogue();
			$previous?->dialogue->onPlayerClose($this->player);
		}
	}

	private function sendDialogueInternal(PlayerNpcDialogueInfo $info) : void{
		$this->logger->debug("Attempting to send dialogue");
		$session = $this->player->getNetworkSession();
		$metadata = new EntityMetadataCollection();
		$metadata->setGenericFlag(EntityMetadataFlags::IMMOBILE, true);
		$metadata->setByte(EntityMetadataProperties::HAS_NPC_COMPONENT, 1);
		foreach($info->dialogue->texture->apply($info->actor_runtime_id, $metadata, new Vector3(0.0, -2.0, 0.0)) as $packet){
			$session->sendDataPacket($packet);
		}
		$this->sendDialogueWindow($info);
	}

	private function sendDialogueWindow(PlayerNpcDialogueInfo $info) : void{
		$session = $this->player->getNetworkSession();
		$is_op = $this->player->hasPermission(DefaultPermissions::ROOT_OPERATOR);
		if($is_op){
			$this->modify_abilities = true;
			$session->syncAbilities($this->player);
		}
		$session->sendDataPacket(NpcDialoguePacket::create(
			$info->actor_runtime_id,
			NpcDialoguePacket::ACTION_OPEN,
			$info->dialogue->text,
			$info->scene,
			$info->dialogue->name,
			json_encode(array_map(static fn(NpcDialogueButton $button) : array => [
				"button_name" => $button->name,
				"text" => $button->text,
				"data" => $button->data,
				"mode" => $button->mode,
				"type" => $button->type
			], $info->dialogue->buttons), JSON_THROW_ON_ERROR)
		));
		if($is_op){
			$this->modify_abilities = false;
			$session->syncAbilities($this->player);
		}
	}

	public function onDialogueReceive(int $id) : void{
		$info = $this->getCurrentDialogueInfo();
		if($info !== null && $info->actor_runtime_id === $id){
			$info->status = match($info->status){
				PlayerNpcDialogueInfo::STATUS_SENT => PlayerNpcDialogueInfo::STATUS_RECEIVED,
				PlayerNpcDialogueInfo::STATUS_AWAITING_CLOSE_FOR_REUSE => PlayerNpcDialogueInfo::STATUS_RECEIVED_AWAITING_CLOSE_FOR_REUSE,
				default => $info->status
			};
		}
	}

	public function onDialogueClose(int $id) : void{
		$info = $this->current_dialogue;
		if($info === null || $info->actor_runtime_id !== $id){
			return;
		}
		if($info->status === PlayerNpcDialogueInfo::STATUS_RECEIVED_AWAITING_CLOSE_FOR_REUSE){
			$info->status = PlayerNpcDialogueInfo::STATUS_RECEIVED;
			return;
		}
		if($info->status === PlayerNpcDialogueInfo::STATUS_AWAITING_CLOSE_FOR_REUSE){
			$info->status = PlayerNpcDialogueInfo::STATUS_SENT;
			return;
		}
		if($info->status === PlayerNpcDialogueInfo::STATUS_RECEIVED){
			$this->removeCurrentDialogue();
		}
		if($info->status !== PlayerNpcDialogueInfo::STATUS_AWAITING_CLOSE_FOR_REMOVAL){
			return;
		}
		$info->status = PlayerNpcDialogueInfo::STATUS_CLOSED;
		if($this->next_dialogue !== null){
			$this->current_dialogue = $this->next_dialogue;
			$this->next_dialogue = null;
			$this->sendDialogueInternal($this->current_dialogue);
		}
	}

	public function getCurrentDialogueInfo() : ?PlayerNpcDialogueInfo{
		$dialogue = $this->current_dialogue?->dialogue;
		return $dialogue !== NullNpcDialogue::instance() ? $this->current_dialogue : null;
	}

	public function getCurrentDialogue() : ?NpcDialogue{
		return $this->getCurrentDialogueInfo()?->dialogue;
	}

	public function onDialogueRespond(int $id, string $scene, int $index) : void{
		$info = $this->getCurrentDialogueInfo();
		if($info === null || $info->actor_runtime_id !== $id || $info->scene !== $scene || $info->status !== PlayerNpcDialogueInfo::STATUS_RECEIVED){
			return;
		}
		$dialogue = $info->dialogue;
		if(!isset($dialogue->buttons[$index])){
			$this->removeCurrentDialogue(NpcDialogueException::ERR_PLAYER_RESPONSE_INVALID);
			$dialogue->onPlayerRespondInvalid($this->player, $index);
			return;
		}
		$dialogue->onPlayerRespond($this->player, $index);
		if($this->getCurrentDialogue() === $dialogue && $info->scene === $scene){
			$this->removeCurrentDialogue();
		}
	}

	/**
	 * @param NpcDialogueException::ERR_* $reason
	 * @return NpcDialogue|null
	 */
	public function removeCurrentDialogue(int $reason = NpcDialogueException::ERR_PLAYER_CLOSED) : ?NpcDialogue{
		$info = $this->getCurrentDialogueInfo();
		if($info === null){
			return null;
		}

		$this->logger->debug("Removed dialogue due to: " . NpcDialogueException::errorToString($reason));
		$current_dialogue = $this->current_dialogue;
		$dialogue = $current_dialogue->dialogue;
		$current_dialogue->dialogue = NullNpcDialogue::instance();
		$current_dialogue->status = PlayerNpcDialogueInfo::STATUS_AWAITING_CLOSE_FOR_REMOVAL;
		$current_dialogue->tick = 0;
		$session = $this->player->getNetworkSession();
		$session->sendDataPacket(NpcDialoguePacket::create($current_dialogue->actor_runtime_id, NpcDialoguePacket::ACTION_CLOSE, "", "", "", ""));
		$session->sendDataPacket(RemoveActorPacket::create($current_dialogue->actor_runtime_id));
		$this->manager->tick($this->player);
		if($reason === NpcDialogueException::ERR_PLAYER_CLOSED){
			$dialogue->onPlayerClose($this->player);
		}
		return $dialogue;
	}
}