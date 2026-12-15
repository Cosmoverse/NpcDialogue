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

	public static function snapshot(Entity $entity, ?NpcDialogueTextureOffset $picker_offset = null, ?NpcDialogueTextureOffset $portrait_offset = null) : self{
		$collection = new EntityMetadataCollection();
		$collection->setAtomicBatch($entity->getNetworkProperties()->getAll());
		return new self($entity::getNetworkTypeId(), $picker_offset, $portrait_offset, $collection);
	}

	readonly public string $skin_index;

	/**
	 * @param EntitycIds::*|string $entity_network_id
	 * @param NpcDialogueTextureOffset|null $picker_offset
	 * @param NpcDialogueTextureOffset|null $portrait_offset
	 * @param EntityMetadataCollection|null $metadata
	 * @throws JsonException
	 */
	public function __construct(
		readonly public string $entity_network_id,
		readonly public ?NpcDialogueTextureOffset $picker_offset = null,
		readonly public ?NpcDialogueTextureOffset $portrait_offset = null,
		readonly public ?EntityMetadataCollection $metadata = null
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
			0.0,
			0.0,
			0.0,
			0.0,
			[],
			$metadata->getAll(),
			new PropertySyncData([], []),
			[],
			null
		);
	}
}