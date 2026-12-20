<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue\dialogue;

interface NpcDialogueButton{

	public string $name{ get; }
	public string $text{ get; }
	public ?string $data{ get; }
	public int $mode{ get; }
	public int $type{ get; }

	public function onClick(NpcDialogueInteraction $interaction) : void;
}