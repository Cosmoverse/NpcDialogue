<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue\dialogue\texture;

use Generator;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;

final class DefaultNpcDialogueTexture implements NpcDialogueTexture{

	public const int TEXTURE_NPC_1 = 0;
	public const int TEXTURE_NPC_2 = 1;
	public const int TEXTURE_NPC_3 = 2;
	public const int TEXTURE_NPC_4 = 3;
	public const int TEXTURE_NPC_5 = 4;
	public const int TEXTURE_NPC_6 = 5;
	public const int TEXTURE_NPC_7 = 6;
	public const int TEXTURE_NPC_8 = 7;
	public const int TEXTURE_NPC_9 = 8;
	public const int TEXTURE_NPC_10 = 9;
	public const int TEXTURE_SCIENTIST_1 = 10;
	public const int TEXTURE_SCIENTIST_2 = 11;
	public const int TEXTURE_SCIENTIST_3 = 12;
	public const int TEXTURE_SCIENTIST_4 = 13;
	public const int TEXTURE_SCIENTIST_5 = 14;
	public const int TEXTURE_SCIENTIST_6 = 15;
	public const int TEXTURE_SCIENTIST_7 = 16;
	public const int TEXTURE_SCIENTIST_8 = 17;
	public const int TEXTURE_SCIENTIST_9 = 18;
	public const int TEXTURE_SCIENTIST_10 = 19;
	public const int TEXTURE_APIARY_1 = 20;
	public const int TEXTURE_APIARY_2 = 21;
	public const int TEXTURE_APIARY_3 = 22;
	public const int TEXTURE_APIARY_4 = 23;
	public const int TEXTURE_APIARY_5 = 24;
	public const int TEXTURE_TEACHER_1 = 25;
	public const int TEXTURE_TEACHER_2 = 26;
	public const int TEXTURE_TEACHER_3 = 27;
	public const int TEXTURE_TEACHER_4 = 28;
	public const int TEXTURE_TEACHER_5 = 29;
	public const int TEXTURE_CONSTRUCTION_1 = 30;
	public const int TEXTURE_CONSTRUCTION_2 = 31;
	public const int TEXTURE_CONSTRUCTION_3 = 32;
	public const int TEXTURE_CONSTRUCTION_4 = 33;
	public const int TEXTURE_CONSTRUCTION_5 = 34;
	public const int TEXTURE_AGRICULTURE_1 = 35;
	public const int TEXTURE_AGRICULTURE_2 = 36;
	public const int TEXTURE_AGRICULTURE_3 = 37;
	public const int TEXTURE_AGRICULTURE_4 = 38;
	public const int TEXTURE_AGRICULTURE_5 = 39;
	public const int TEXTURE_AGRICULTURE_6 = 40;
	public const int TEXTURE_AGRICULTURE_7 = 41;
	public const int TEXTURE_AGRICULTURE_8 = 42;
	public const int TEXTURE_AGRICULTURE_9 = 43;
	public const int TEXTURE_AGRICULTURE_10 = 44;
	public const int TEXTURE_BUSINESSMOBS_1 = 45;
	public const int TEXTURE_BUSINESSMOBS_2 = 46;
	public const int TEXTURE_BUSINESSMOBS_3 = 47;
	public const int TEXTURE_BUSINESSMOBS_4 = 48;
	public const int TEXTURE_BUSINESSMOBS_5 = 49;
	public const int TEXTURE_EVERYDAYBUSINESS_1 = 50;
	public const int TEXTURE_EVERYDAYBUSINESS_2 = 51;
	public const int TEXTURE_EVERYDAYBUSINESS_3 = 52;
	public const int TEXTURE_EVERYDAYBUSINESS_4 = 53;
	public const int TEXTURE_EVERYDAYBUSINESS_5 = 54;
	public const int TEXTURE_KIOSK_1 = 55;
	public const int TEXTURE_KIOSK_2 = 56;
	public const int TEXTURE_KIOSK_3 = 57;
	public const int TEXTURE_KIOSK_4 = 58;
	public const int TEXTURE_KIOSK_5 = 59;

	readonly private EntityNpcDialogueTexture $inner;

	/**
	 * @param self::TEXTURE_*|int $texture
	 * @param NpcDialogueTextureOffset|null $picker_offset
	 * @param NpcDialogueTextureOffset|null $portrait_offset
	 * @param EntityMetadataCollection|null $metadata
	 * @param float $yaw
	 * @param float $pitch
	 */
	public function __construct(
		readonly public int $texture,
		?NpcDialogueTextureOffset $picker_offset = null,
		?NpcDialogueTextureOffset $portrait_offset = null,
		?EntityMetadataCollection $metadata = null,
		float $yaw = 0.0,
		float $pitch = 0.0,
	){
		$this->inner = new EntityNpcDialogueTexture(EntityIds::NPC, $picker_offset, $portrait_offset, $metadata, $yaw, $pitch);
	}

	public function apply(int $entity_runtime_id, EntityMetadataCollection $metadata, Vector3 $pos) : Generator{
		$metadata->setInt(EntityMetadataProperties::VARIANT, $this->texture);
		yield from $this->inner->apply($entity_runtime_id, $metadata, $pos);
	}
}

