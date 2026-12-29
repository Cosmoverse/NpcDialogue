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
![](resources-readme/example-1.webp)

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
### Build a dialogue with portrait of some entity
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

### Build a dialogue with portrait of some player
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

Supplying a `Human` entity to `setEntityNpcTexture()` copies their skin, entity metadata, and held item.

### Display an item in a player portrait
You may make a player portrait weild an item - supply an `item` argument to skin NPC texture:
```php
use cosmicpe\npcdialogue\NpcDialogueBuilder;
use cosmicpe\npcdialogue\NpcDialogueManager;
use pocketmine\item\VanillaItems;

NpcDialogueManager::send($player, NpcDialogueBuilder::create()
    ->setSkinNpcTexture($player->getSkin(), item: VanillaItems::GOLD_SWORD())
    ->setName("Weaponsmith")
    ->setText("Looking for a sword to take on the Ender Dragon?")
    ->addSimpleButton("Yes sirr!")
->build());
```
![img.png](resources-readme/example-6.png)

### Customize entity portrait
Entity metadata may be supplied to `setEntityNpcTexture()` to customise appearance of an entity. E.g., bestiary can
display a charged creeper alongside information about it:
```php
use cosmicpe\npcdialogue\NpcDialogueBuilder;
use cosmicpe\npcdialogue\NpcDialogueManager;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;

$metadata = new EntityMetadataCollection();
$metadata->setGenericFlag(EntityMetadataFlags::POWERED, true);
NpcDialogueManager::send($player, NpcDialogueBuilder::create()
    ->setEntityNpcTexture(EntityIds::CREEPER, metadata: $metadata)
    ->setName("Charged Creeper")
    ->setText("A creeper struck by lightning. Its explosion is considerably more powerful!")
->build());
```
![img.png](resources-readme/example-7.webp)

### Send consecutive dialogues
You may send a player a another dialogue without necessarily closing the current dialogue. When a dialogue use the exact
texture as the player's current dialogue, NpcDialogue will reuse the portrait.
```php
use cosmicpe\npcdialogue\NpcDialogueBuilder;
use cosmicpe\npcdialogue\NpcDialogueManager;
use cosmicpe\npcdialogue\dialogue\texture\DefaultNpcDialogueTexture;

$texture = new DefaultNpcDialogueTexture(DefaultNpcDialogueTexture::TEXTURE_AGRICULTURE_1);
$next = NpcDialogueBuilder::create()
    ->setTexture($texture)
    ->setName("Farmer")
    ->setText("Bring me 10 carrots and I'll reward you for your efforts.")
    ->addSimpleButton("Understood")
->build();

NpcDialogueManager::send($player, NpcDialogueBuilder::create()
    ->setTexture($texture)
    ->setName("Farmer")
    ->setText("I could use some help around the farm. Got a minute?")
    ->addSimpleButton("What do you need?", fn($player) => NpcDialogueManager::send($player, $next))
    ->addSimpleButton("Maybe later")
->build());
```
![img.png](resources-readme/example-8.webp)

You can pick from 60 [built-in NPC appearances](src/cosmicpe/npcdialogue/dialogue/texture/DefaultNpcDialogueTexture.php).
The list includes farmers, merchants, teachers, and scientists.

```php
$parent = NpcDialogueBuilder::create()
    ->setName("You are playing Factions!")
    ->setSkinNpcTexture($player->getSkin());

$text = "Welcome, {$player->getName()}!\n\nWhat brings you here?";
$offset = 0;
$length = strlen($text);
$plugin->getScheduler()->scheduleRepeatingTask(new ClosureTask(function() use($player, $parent, $text, $length, &$offset) : void{
    NpcDialogueManager::send($player, match(++$offset){
        $length + 1 => $parent->addSimpleButton("Ocelots")->build(),
        $length + 2 => $parent->addSimpleButton("Flower Pots")->build(),
        $length + 3 => $parent->addSimpleButton("Diamond blocks")->build(),
        $length + 4 => throw new CancelTaskException("All data sent"),
        default => $parent->setText(substr($text, 0, $offset))->build()
    });
}), 1);
```
![img.png](resources-readme/example-9.webp)

### Send an inventory upon clicking a button
NpcDialogue invokes button callback immediately, well before the dialogue closes on player's end. This prevents chaining
mechanisms like sending an inventory or a form UI. NpcDialogue offers three approaches - an invocable `then()` during
button press, an `addDeferredButton()`, and dialogue close listeners. `then()` is available when using
`addContextButton()`, which unlike `addSimpleButton()` gives you a richer [NpcDialogueInteraction](src/cosmicpe/npcdialogue/dialogue/NpcDialogueInteraction.php).
```php
// using addContextButton():
NpcDialogueManager::send($player, NpcDialogueBuilder::create()
    ->setDefaultNpcTexture(DefaultNpcDialogueTexture::TEXTURE_EVERYDAYBUSINESS_1)
    ->setName("Food delivery")
    ->setText("Hey, I am your delivery rider. Here is the stuff you ordered.")
    ->addContextButton("Collect stuff", function(NpcDialogueInteraction $interaction) use($menu) : void{
        $interaction->then(function(NpcDialogueInteraction $interaction) use($menu) : void{
            $menu->send($interaction->player);
        });
    })
->build());

// even simpler, using addDeferredButton():
NpcDialogueManager::send($player, NpcDialogueBuilder::create()
    ->setDefaultNpcTexture(DefaultNpcDialogueTexture::TEXTURE_EVERYDAYBUSINESS_1)
    ->setName("Food delivery")
    ->setText("Hey, I am your delivery rider. Here is the stuff you ordered.")
    ->addDeferredButton("Collect stuff", fn(NpcDialogueInteraction $interaction) => $menu->send($interaction->player))
->build());
```
![img.png](resources-readme/example-10.webp)

Alternatively, you may choose to send an inventory when the dialogue closes:
```php
NpcDialogueManager::send($player, NpcDialogueBuilder::create()
    ->setDefaultNpcTexture(DefaultNpcDialogueTexture::TEXTURE_EVERYDAYBUSINESS_1)
    ->setName("Food delivery")
    ->setText("Hey, I am your delivery rider. Here is the stuff you ordered.")
    ->addCloseListener(fn(Player $player) => $menu->send($player))
->build());
```
Internally, `then()` uses a close listener so both approaches are functionally the same.

### Integrate with await-generator
NpcDialogue has an await-generator friendly `request()` that waits until a player responds to a dialogue. You may even
map buttons to values of your choice instead of having to work with button indices. E.g., a travel guide may return the
player's chosen destination directly:
```php
use cosmicpe\npcdialogue\NpcDialogueException;
use cosmicpe\npcdialogue\NpcDialogueManager;
use cosmicpe\npcdialogue\dialogue\SimpleNpcDialogueButton;
use pocketmine\world\Position;

$spawn = $player->getWorld()->getSpawnLocation();
$market = new Position(64, 128, 32, $player->getWorld());
try{
    $destination = yield from NpcDialogueManager::request($player, "Travel Guide", "Where would you like to go?", buttons: [
        SimpleNpcDialogueButton::simple("Spawn"),
        SimpleNpcDialogueButton::simple("Market")
    ], button_mapping: [$spawn, $market]);
    $player->teleport($destination);
}catch(NpcDialogueException){
    // dialogue dismissed
}
```

`request()` is `safeRace()`-friendly. The following would close the dialogue after 3 seconds of no
interaction:
```php
$sleep = fn($ticks) => yield from Await::promise(fn($resolve) => $plugin->getScheduler()->scheduleDelayedTask(new ClosureTask($resolve)), $ticks);

[$k, $v] = yield from Await::safeRace([
    NpcDialogueManager::request($player, "Travel Guide"),
    $sleep(20 * 3)
]);
```