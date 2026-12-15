<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue\dialogue\texture;

use JsonSerializable;

final class NpcDialogueTextureOffset implements JsonSerializable{

	public static function defaultPicker() : self{
		static $instance = new self(0, 0, 0, 0, 0, 0);
		return $instance;
	}

	public static function defaultPortrait() : self{
		static $instance = new self(1, 1, 1, 0, 0, 0);
		return $instance;
	}

	public static function defaultPlayerPortrait() : self{
		/**
		 * portraitOffset->translate_y is used to set the offset of dialogue picker
		 * This only need when you want to spawn Human NPC. (the NPC goes off when you open dialogue)
		 * @author Tobias Grether ({@link https://github.com/TobiasGrether})
		 * {@link https://github.com/refteams/libNpcDialogue/commit/521bf630a1e4efc70f8c410a0f51f61950381e62}
		 */
		static $instance = self::defaultPortrait()->with(translate_y: -50);
		return $instance;
	}

	public function __construct(
		readonly public int|float $scale_x,
		readonly public int|float $scale_y,
		readonly public int|float $scale_z,
		readonly public int|float $translate_x,
		readonly public int|float $translate_y,
		readonly public int|float $translate_z
	){}

	public function with(int|float|null $scale_x = null, int|float|null $scale_y = null, int|float|null $scale_z = null, int|float|null $translate_x = null, int|float|null $translate_y = null, int|float|null $translate_z = null) : self{
		return new self($scale_x ?? $this->scale_x, $scale_y ?? $this->scale_y, $scale_z ?? $this->scale_z, $translate_x ?? $this->translate_x, $translate_y ?? $this->translate_y, $translate_z ?? $this->translate_z);
	}

	/**
	 * @return array{scale: array{int|float, int|float, int|float}, translate: array{int|float, int|float, int|float}}
	 */
	public function jsonSerialize() : array{
		return [
			"scale" => [$this->scale_x, $this->scale_y, $this->scale_z],
			"translate" => [$this->translate_x, $this->translate_y, $this->translate_z]
		];
	}
}