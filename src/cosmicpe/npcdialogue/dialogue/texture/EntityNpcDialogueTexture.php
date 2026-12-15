<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue\dialogue\texture;

use Generator;
use JsonException;
use pocketmine\entity\Entity;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\AddActorPacket;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\entity\PropertySyncData;
use function json_encode;
use const JSON_THROW_ON_ERROR;

final class EntityNpcDialogueTexture implements NpcDialogueTexture{

	public static function snapshot(Entity $entity, ?NpcDialogueTextureOffset $picker_offset = null, ?NpcDialogueTextureOffset $portrait_offset = null, ?EntityMetadataCollection $metadata = null, float $yaw = 0.0, float $pitch = 0.0) : self{
		$collection = new EntityMetadataCollection();
		$collection->setAtomicBatch($entity->getNetworkProperties()->getAll());
		if($metadata !== null){
			$collection->setAtomicBatch($metadata->getAll());
		}
		return new self($entity::getNetworkTypeId(), $picker_offset, $portrait_offset, $collection, $yaw, $pitch);
	}

	readonly public string $skin_index;

	/**
	 * @param string $entity_network_id
	 * @param NpcDialogueTextureOffset|null $picker_offset
	 * @param NpcDialogueTextureOffset|null $portrait_offset
	 * @param EntityMetadataCollection|null $metadata
	 * @param float $yaw
	 * @param float $pitch
	 */
	public function __construct(
		readonly public string $entity_network_id,
		readonly public ?NpcDialogueTextureOffset $picker_offset = null,
		readonly public ?NpcDialogueTextureOffset $portrait_offset = null,
		readonly public ?EntityMetadataCollection $metadata = null,
		readonly public float $yaw = 0.0,
		readonly public float $pitch = 0.0,
	){
		$this->skin_index = json_encode([
			"picker_offsets" => $picker_offset ?? NpcDialogueTextureOffset::defaultPicker(),
			"portrait_offsets" => $portrait_offset ?? NpcDialogueTextureOffset::defaultPortrait()
		], JSON_THROW_ON_ERROR);
	}

	public function apply(int $entity_runtime_id, EntityMetadataCollection $metadata, Vector3 $pos) : Generator{
		$metadata->setGenericFlag(EntityMetadataFlags::BABY, true);
		$metadata->setString(EntityMetadataProperties::NPC_SKIN_INDEX, $this->skin_index);
		if($this->metadata !== null){
			$metadata->setAtomicBatch($this->metadata->getAll());
		}
		yield AddActorPacket::create(
			$entity_runtime_id,
			$entity_runtime_id,
			$this->entity_network_id,
			$pos,
			null,
			$this->pitch,
			$this->yaw,
			$this->yaw,
			$this->yaw,
			[],
			$metadata->getAll(),
			new PropertySyncData([], []),
			[],
			null
		);
	}
}