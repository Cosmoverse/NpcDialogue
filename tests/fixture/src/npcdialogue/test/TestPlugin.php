<?php

declare(strict_types=1);

namespace npcdialogue\test;

use cosmicpe\npcdialogue\NpcDialogueManager;
use pocketmine\plugin\PluginBase;
use pocketmine\YmlServerProperties;
use Symfony\Component\Filesystem\Path;

final class TestPlugin extends PluginBase{

	protected function onLoad() : void{
		$this->getServer()->getLoader()->addPath("", Path::join($this->getFile(), "vendor"));
	}

	protected function onEnable() : void{
		$cfg = $this->getServer()->getConfigGroup();
		$cfg->setConfigString("level-type", "void");
		$cfg->setConfigInt(YmlServerProperties::CHUNK_GENERATION_POPULATION_QUEUE_SIZE, PHP_INT_MAX);
		NpcDialogueManager::register($this);
	}
}
