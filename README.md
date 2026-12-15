# NpcDialogue

![CI](https://github.com/Cosmoverse/NpcDialogue/actions/workflows/ci.yaml/badge.svg?branch=master)
![Coverage](https://img.shields.io/endpoint?url=https://gist.githubusercontent.com/Muqsit/73db18108f8f74cb639a5d00a4e2f35c/raw/npcdialogue.json)

An NPC dialogue is an interactive window that displays an entity portrait, text, and selectable buttons. NpcDialogue
lets you build these windows without spawning (and handling despawning of) any entity whatsoever.

NpcDialogue requires event handling. You must call `NpcDialogueManager::register()` on plugin enable:

```php
use cosmicpe\npcdialogue\NpcDialogueManager;

class MyPlugin extends PluginBase{

	protected function onEnable() : void{
		if(!NpcDialogueManager::isRegistered()){
			NpcDialogueManager::register($this);
		}
	}
}
```

## Quick start
NpcDialogue offers a convenient [builder](src/cosmicpe/npcdialogue/NpcDialogueBuilder.php) to setup a dialogue. Use
`NpcDialogueManager::send()` to display a dialogue to a player.
```php
use cosmicpe\npcdialogue\NpcDialogueBuilder;
use cosmicpe\npcdialogue\NpcDialogueManager;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;

NpcDialogueManager::send($player, NpcDialogueBuilder::create()
	->setEntityNpcTexture(EntityIds::BOGGED)
	->setName("Welcome, " . $player->getName() . "!")
	->setText("You seem new here. Vote for our server to get free $100,000!")
	->addSimpleButton("How to vote?", fn($player) => $player->sendMessage("Visit vote.example.com"))
	->addSimpleButton("My balance?", fn($player) => $player->getServer()->dispatchCommand($player, "money"))
	->addSimpleButton("Who are you?", fn($player) => $player->sendMessage("Don't worry about that!"))
->build());
```
![](resources-readme/example-1.png)

`NpcDialogueManager::remove($player)` closes an opened dialogue and returns it, or `null` if the player is not viewing a
dialogue:
```php
// timeout after 3 seconds
$plugin->getScheduler()->scheduleDelayedTask(new ClosureTask(function() use($player){
	if($player->isConnected()){
		$dialogue = NpcDialogueManager::remove($player);
		if($dialogue !== null){
			$player->sendMessage($dialogue->text); // "You seem new here..."
		}
	}
}), 20 * 3);
```

## Examples
### Building a dialogue with portrait of some entity
A registered entity's identifier may be supplied to `NpcDialogueBuilder::setEntityNpcTexture()`. Resource pack entities
are supported as well.
```php
use cosmicpe\npcdialogue\NpcDialogueBuilder;
use cosmicpe\npcdialogue\NpcDialogueManager;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;

NpcDialogueManager::send($player, NpcDialogueBuilder::create()
	->setEntityNpcTexture(EntityIds::BEE)
	->setName("Honey Bee")
	->setText(file_get_contents("bee_movie_script.txt"))
->build());
```
![img.png](resources-readme/example-2.png)

You may also build a dialogue with portait of some live entity using the `setEntityNpcTexture()` method:
```php
use cosmicpe\npcdialogue\NpcDialogueBuilder;
use cosmicpe\npcdialogue\NpcDialogueManager;
use pocketmine\entity\Villager;

$entity = new Villager($player->getLocation());
NpcDialogueManager::send($player, NpcDialogueBuilder::create()
	->setEntityNpcTexture($entity)
	->setName("Welcome, " . $player->getName() . "!")
	->setText("You seem new to the village. Want my help?")
	->addSimpleButton("Yes", fn($player) => $player->sendMessage("<Villager> Follow me"))
	->addSimpleButton("No", fn($player) => $player->kick("<Villager> Sure, your loss"))
	->addSimpleButton("Who are you?", fn($player) => $player->kick("Hrmm"))
->build());
$entity->flagForDespawn();
```
![img.png](resources-readme/example-5.png)

### Building a dialogue with portrait of some player
A player skin (a `Skin` object) may be supplied to `NpcDialogueBuilder::setSkinNpcTexture()`.
```php
use cosmicpe\npcdialogue\NpcDialogueBuilder;
use cosmicpe\npcdialogue\NpcDialogueManager;

NpcDialogueManager::send($player, NpcDialogueBuilder::create()
	->setSkinNpcTexture($player->getSkin())
	->setName("This is YOU!")
	->setText("You have the power within you to overcome any obstacle that comes your way. You are resilient, capable, and determined to achieve greatness. Embrace the challenges, believe in yourself, and remember that every step you take brings you closer to your dreams. Keep pushing forward with unwavering determination, for the world awaits the extraordinary impact you're destined to make.")
->build());
```
![img.png](resources-readme/example-3.png)

You may also set a "portrait offset" to adjust scale of texture.
```php
use cosmicpe\npcdialogue\NpcDialogueBuilder;
use cosmicpe\npcdialogue\NpcDialogueManager;
use cosmicpe\npcdialogue\dialogue\texture\NpcDialogueTextureOffset;

$offset = NpcDialogueTextureOffset::defaultPlayerPortrait()->with(scale_x: 2.0, scale_y: 2.0, scale_z: 2.0);
NpcDialogueManager::send($player, NpcDialogueBuilder::create()
	->setSkinNpcTexture($player->getSkin(), portrait_offset: $offset)
	->setName("This is YOU!")
	->setText("You have the power within you to overcome any obstacle that comes your way. You are resilient, capable, and determined to achieve greatness. Embrace the challenges, believe in yourself, and remember that every step you take brings you closer to your dreams. Keep pushing forward with unwavering determination, for the world awaits the extraordinary impact you're destined to make.")
->build());
```
![img.png](resources-readme/example-4.png)