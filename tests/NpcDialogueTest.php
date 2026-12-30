<?php

declare(strict_types=1);

namespace npcdialogue\test;

use Closure;
use cosmicpe\npcdialogue\dialogue\NpcDialogue;
use cosmicpe\npcdialogue\dialogue\NpcDialogueInteraction;
use cosmicpe\npcdialogue\dialogue\SimpleNpcDialogue;
use cosmicpe\npcdialogue\dialogue\SimpleNpcDialogueButton;
use cosmicpe\npcdialogue\dialogue\texture\DefaultNpcDialogueTexture;
use cosmicpe\npcdialogue\NpcDialogueBuilder;
use cosmicpe\npcdialogue\NpcDialogueException;
use cosmicpe\npcdialogue\NpcDialogueManager;
use Generator;
use Golem\Attribute\DataProvider;
use Golem\Golem;
use Golem\TestCase;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\protocol\NpcDialoguePacket;
use pocketmine\network\mcpe\protocol\NpcRequestPacket;
use pocketmine\network\mcpe\protocol\RemoveActorPacket;
use pocketmine\network\mcpe\protocol\ServerboundPacket;
use pocketmine\network\mcpe\protocol\types\AbilitiesLayer;
use pocketmine\network\mcpe\protocol\UpdateAbilitiesPacket;
use pocketmine\permission\DefaultPermissions;
use pocketmine\player\Player;
use RuntimeException;
use SOFe\AwaitGenerator\Await;
use stdClass;
use function assert;

final class NpcDialogueTest extends TestCase{

	private const int CLIENT_OPEN = NpcRequestPacket::REQUEST_EXECUTE_OPENING_COMMANDS;
	private const int CLIENT_CLOSE = NpcRequestPacket::REQUEST_EXECUTE_CLOSING_COMMANDS;
	private const int CLIENT_RESPOND = NpcRequestPacket::REQUEST_EXECUTE_ACTION;

	protected function setUp() : void{
		if(!NpcDialogueManager::isRegistered()){
			NpcDialogueManager::register($this->plugin());
		}
	}

	public function testDialogueContent() : Generator{
		$golem = yield $this->golem();
		NpcDialogueManager::send($golem->player(), NpcDialogueBuilder::create()
			->setName("Guide")
			->setText("Choose a route")
			->addSimpleButton("Okay")
			->addContextButton("Whatever")
			->build());
		$packet = $this->packet($golem);
		$this->assertSame("Guide", $packet->getNpcName());
		$this->assertSame("Choose a route", $packet->getDialogue());
		$buttons = json_decode($packet->getActionJson(), true, flags: JSON_THROW_ON_ERROR);
		$this->assertSame(["Okay", "Whatever"], array_column($buttons, "button_name"));
	}

	public function testDialogueOpenAndCloseEvents() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$events = [];
		NpcDialogueManager::send($player, NpcDialogueBuilder::create()
			->setOpenListener(function(Player $recipient) use($player, &$events) : void{
				$this->assertSame($player, $recipient);
				$events[] = "open";
			})
			->setCloseListener(static function() use(&$events) : void{ $events[] = "close"; })
			->build());
		$packet = $this->packet($golem);
		$this->assertSame([], $events);
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
		$this->assertSame(["open"], $events);
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $packet->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $packet->getSceneName()));
		$this->assertSame(["open", "close"], $events);
	}

	public function testDuplicateClientResponse() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$clicks = 0;
		NpcDialogueManager::send($player, NpcDialogueBuilder::create()
			->addSimpleButton("Okay", static function() use(&$clicks) : void{ ++$clicks; })
			->build());
		$packet = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
		$response = NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_RESPOND, "", 0, $packet->getSceneName());
		$this->clientRequest($player, $response);
		$this->clientRequest($player, $response);
		$this->assertSame(1, $clicks);
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $packet->getSceneName()));
	}

	public function testResendingClosedDialogueCreatesNewActor() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$opened = [];
		$dialogue = NpcDialogueBuilder::create()
			->setOpenListener(static function(Player $recipient) use(&$opened) : void{ $opened[] = $recipient; })
			->build();
		NpcDialogueManager::send($player, $dialogue);
		$first = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $first->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $first->getSceneName()));
		NpcDialogueManager::send($player, $dialogue);
		$second = $this->packet($golem);
		$this->assertNotSame($first->getNpcActorUniqueId(), $second->getNpcActorUniqueId());
		$this->clientRequest($player, NpcRequestPacket::create($second->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $second->getSceneName()));
		$this->assertSame([$player, $player], $opened);
		$this->clientRequest($player, NpcRequestPacket::create($second->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $second->getSceneName()));
	}

	public function testContextButtonCallbackOrder() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$events = [];
		NpcDialogueManager::send($player, NpcDialogueBuilder::create()
			->addSimpleButton("Okay")
			->addContextButton("Whatever", function(NpcDialogueInteraction $interaction) use($player, &$events) : void{
				$this->assertSame($player, $interaction->player);
				$this->assertSame(1, $interaction->index);
				$events[] = "button";
				$interaction->then(static function() use(&$events) : void{ $events[] = "then"; });
			})
			->setResponseListener(static function(Player $player, int $index) use(&$events) : void{ $events[] = $index; })
			->setCloseListener(static function() use(&$events) : void{ $events[] = "close"; })
			->build());
		$packet = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
		$golem->clearInbox();
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_RESPOND, "", 1, $packet->getSceneName()));
		$this->assertSame(["button", 1], $events);
		yield $this->waitUntil(fn() : bool => $golem->packets(NpcDialoguePacket::class) !== [], description: "server close after response");
		$close = $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE);
		$this->assertSame($packet->getNpcActorUniqueId(), $close->getNpcActorUniqueId());
		$this->assertSame($packet->getSceneName(), $close->getSceneName());
		$this->assertSame(["button", 1], $events);
		$this->clientRequest($player, NpcRequestPacket::create($close->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $close->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($close->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $close->getSceneName()));
		$this->assertSame(["button", 1, "close", "then"], $events);
		$this->assertTrue($golem->isOnline());
	}

	public function testDeferredButtonStateIsIsolatedBetweenPlayers() : Generator{
		[$first, $second] = yield $this->golems(2);
		$first_player = $first->player();
		$second_player = $second->player();
		$events = [];
		$dialogue = NpcDialogueBuilder::create()
			->addSimpleButton("Ordinary")
			->addDeferredButton("Deferred", static function(Player $player) use(&$events) : void{ $events[] = ["deferred", $player]; })
			->setResponseListener(static function(Player $player, int $index) use(&$events) : void{ $events[] = ["response", $player, $index]; })
			->setCloseListener(static function(Player $player, int $errno) use(&$events) : void{ $events[] = ["close", $player, $errno]; })
			->build();

		foreach([$first, $second] as $golem){
			$player = $golem->player();
			NpcDialogueManager::send($player, $dialogue);
			$packet = $this->packet($golem);
			$this->assertSame(["Ordinary", "Deferred"], array_column(json_decode($packet->getActionJson(), true, flags: JSON_THROW_ON_ERROR), "button_name"));
			$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
			$golem->clearInbox();
			$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_RESPOND, "", 1, $packet->getSceneName()));
		}
		$expected = [["response", $first_player, 1], ["response", $second_player, 1]];
		$this->assertSame($expected, $events);
		yield $this->waitUntil(fn() : bool => $first->packets(NpcDialoguePacket::class) !== [] && $second->packets(NpcDialoguePacket::class) !== [], description: "server close after deferred responses");
		$close = $this->packet($first, NpcDialoguePacket::ACTION_CLOSE);
		$this->packet($second, NpcDialoguePacket::ACTION_CLOSE);
		$this->assertSame($expected, $events);

		$this->clientRequest($first_player, NpcRequestPacket::create($close->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $close->getSceneName()));
		$this->clientRequest($first_player, NpcRequestPacket::create($close->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $close->getSceneName()));
		$expected[] = ["close", $first_player, NpcDialogueException::ERR_SERVER_CLOSED];
		$expected[] = ["deferred", $first_player];
		$this->assertSame($expected, $events);

		$second->quit();
		$expected[] = ["close", $second_player, NpcDialogueException::ERR_PLAYER_DISCONNECTED];
		$expected[] = ["deferred", $second_player];
		$this->assertSame($expected, $events);
	}

	#[DataProvider("ordinaryClosureModes")]
	public function testDeferredButtonDoesNotCarryOverOnReuse(?int $index) : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$events = [];
		$dialogue = NpcDialogueBuilder::create()
			->addSimpleButton("Ordinary")
			->addDeferredButton("Deferred", static function(Player $player) use(&$events) : void{ $events[] = ["deferred", $player]; })
			->setResponseListener(static function(Player $player, int $index) use(&$events) : void{ $events[] = ["response", $player, $index]; })
			->setCloseListener(static function(Player $player, int $errno) use(&$events) : void{ $events[] = ["close", $player, $errno]; })
			->build();
		NpcDialogueManager::send($player, $dialogue);
		$packet = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
		$golem->clearInbox();
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_RESPOND, "", 1, $packet->getSceneName()));
		yield $this->waitUntil(fn() : bool => $golem->packets(NpcDialoguePacket::class) !== [], description: "server close after deferred response");
		$close = $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE);
		$this->clientRequest($player, NpcRequestPacket::create($close->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $close->getSceneName()));
		$expected = [["response", $player, 1], ["close", $player, NpcDialogueException::ERR_SERVER_CLOSED], ["deferred", $player]];
		$this->assertSame($expected, $events);
		NpcDialogueManager::send($player, $dialogue);
		$packet = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
		if($index !== null){
			$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_RESPOND, "", $index, $packet->getSceneName()));
			$expected[] = ["response", $player, $index];
		}
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $packet->getSceneName()));
		$expected[] = ["close", $player, NpcDialogueException::ERR_PLAYER_CLOSED];
		$this->assertSame($expected, $events);
	}

	public static function ordinaryClosureModes() : iterable{
		yield "without button" => [null];
		yield "ordinary button" => [0];
	}

	public function testOpenRequiresMatchingActorAndScene() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$opened = 0;
		NpcDialogueManager::send($player, NpcDialogueBuilder::create()
			->setOpenListener(static function() use(&$opened) : void{ ++$opened; })
			->build());
		$packet = $this->packet($golem);
		$actor = $packet->getNpcActorUniqueId();
		$scene = $packet->getSceneName();
		foreach([[$actor + 1, $scene], [$actor, $scene . "0"]] as [$wrong_actor, $wrong_scene]){
			$this->clientRequest($player, NpcRequestPacket::create($wrong_actor, self::CLIENT_OPEN, "", 0, $wrong_scene));
			$this->assertSame(0, $opened);
		}
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
		$this->assertSame(1, $opened);
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $packet->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
		$this->assertSame(1, $opened);
	}

	#[DataProvider("requestSettlements")]
	public function testRequestSettlement(bool $acknowledge_open, ?int $index, ?array $button_mapping, array $expected) : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$results = [];
		Await::f2c(static function() use($player, $button_mapping, &$results) : Generator{
			try{
				$results[] = ["response", yield from NpcDialogueManager::request($player, "NPC", "Choose", buttons: [
					SimpleNpcDialogueButton::simple("First"),
					SimpleNpcDialogueButton::simple("Second")
				], button_mapping: $button_mapping)];
			}catch(NpcDialogueException $e){
				$results[] = ["error", $e->getCode(), $e->getMessage()];
			}
		});
		$packet = $this->packet($golem);
		$this->assertSame([], $results);
		if($acknowledge_open){
			$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
			$this->assertSame([], $results);
		}
		if($index !== null){
			$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_RESPOND, "", $index, $packet->getSceneName()));
			if($expected[0] === "error"){
				$this->assertSame([], $results);
				$close = $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE);
				$this->assertSame($packet->getNpcActorUniqueId(), $close->getNpcActorUniqueId());
				$this->assertSame($packet->getSceneName(), $close->getSceneName());
			}else{
				$this->assertSame([$expected], $results);
			}
		}
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $packet->getSceneName()));
		$this->assertSame([$expected], $results);
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $packet->getSceneName()));
		$this->assertSame([$expected], $results);
	}

	public static function requestSettlements() : iterable{
		$mapping = new stdClass();
		yield "button index" => [true, 1, null, ["response", 1]];
		yield "mapped button" => [true, 1, ["first", $mapping], ["response", $mapping]];
		yield "client close after open" => [true, null, null, ["error", NpcDialogueException::ERR_PLAYER_CLOSED, "client close"]];
		yield "client close before open" => [false, null, null, ["error", NpcDialogueException::ERR_PLAYER_CLOSED, "client close"]];
		yield "invalid button" => [true, 2, null, ["error", NpcDialogueException::ERR_PLAYER_RESPONSE_INVALID, "expected button ID in [0, 1] but received 2)"]];
	}

	#[DataProvider("serverCloseReasons")]
	public function testServerCloseReason(int $action, string $reason) : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$closed = [];
		$golem->clearInbox();
		NpcDialogueManager::send($player, new SimpleNpcDialogue("NPC", "Choose",
			new DefaultNpcDialogueTexture(DefaultNpcDialogueTexture::TEXTURE_NPC_10),
			[SimpleNpcDialogueButton::simple("First")],
			static function(Player $player, int $event, mixed $data) use(&$closed) : void{
				if($event === NpcDialogue::EVENT_CLOSE){
					$closed[] = $data;
				}
			}
		));
		$packet = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
		$golem->clearInbox();
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), $action, "", 0, $packet->getSceneName()));
		$this->assertSame([], $closed);
		if($action === self::CLIENT_RESPOND){
			yield $this->waitUntil(fn() : bool => $golem->packets(NpcDialoguePacket::class) !== [], description: "server close after response");
		}
		$close = $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE);
		$this->assertSame($packet->getNpcActorUniqueId(), $close->getNpcActorUniqueId());
		$this->assertSame($packet->getSceneName(), $close->getSceneName());
		$this->assertSame([], $closed);
		$this->clientRequest($player, NpcRequestPacket::create($close->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $close->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($close->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $close->getSceneName()));
		$this->assertSame([[NpcDialogueException::ERR_SERVER_CLOSED, $reason]], $closed);
	}

	public static function serverCloseReasons() : iterable{
		yield "duplicate open" => [self::CLIENT_OPEN, "out-of-state open ACK"];
		yield "response timeout" => [self::CLIENT_RESPOND, "timeout after client interaction"];
	}

	#[DataProvider("prematureResponseIdentities")]
	public function testResponseBeforeOpenIsIgnored(int $actor_offset, string $scene_suffix) : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$clicks = 0;
		NpcDialogueManager::send($player, NpcDialogueBuilder::create()
			->addSimpleButton("Okay", static function() use(&$clicks) : void{ ++$clicks; })
			->build());
		$packet = $this->packet($golem);
		$golem->clearInbox();
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId() + $actor_offset, self::CLIENT_RESPOND, "", 0, $packet->getSceneName() . $scene_suffix));
		$this->assertSame(0, $clicks);
		$this->assertSame([], $golem->packets(NpcDialoguePacket::class));
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_RESPOND, "", 0, $packet->getSceneName()));
		$this->assertSame(1, $clicks);
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $packet->getSceneName()));
	}

	public static function prematureResponseIdentities() : iterable{
		yield "matching identity" => [0, ""];
		yield "wrong actor" => [1, ""];
		yield "wrong scene" => [0, "0"];
	}

	public function testRequestReplacementReason() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$texture = new DefaultNpcDialogueTexture(DefaultNpcDialogueTexture::TEXTURE_NPC_10);
		$errors = [];
		foreach(["first", "second"] as $name){
			Await::f2c(static function() use($player, $texture, $name, &$errors) : Generator{
				try{
					yield from NpcDialogueManager::request($player, $name, "", $texture);
				}catch(NpcDialogueException $e){
					$errors[$name] = [$e->getCode(), $e->getMessage()];
				}
			});
			if($name === "first"){
				$first = $this->packet($golem);
				$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $first->getSceneName()));
			}
		}
		$second = $this->packet($golem);
		$this->assertSame($first->getNpcActorUniqueId(), $second->getNpcActorUniqueId());
		$this->assertNotSame($first->getSceneName(), $second->getSceneName());
		$this->assertSame([], $errors);
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $first->getSceneName()));
		$this->assertSame([
			"first" => [NpcDialogueException::ERR_DIALOGUE_REPLACED, "replaced with dialogue<{$second->getNpcActorUniqueId()}, {$second->getSceneName()}>"]
		], $errors);
	}

	public function testRequestRemovalReason() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$texture = new DefaultNpcDialogueTexture(DefaultNpcDialogueTexture::TEXTURE_NPC_10);
		NpcDialogueManager::send($player, new SimpleNpcDialogue("Old", "", $texture, [], static function() : void{}));
		$old = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($old->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $old->getSceneName()));
		$errors = [];
		Await::f2c(static function() use($player, $texture, &$errors) : Generator{
			try{
				yield from NpcDialogueManager::request($player, "NPC", "", $texture);
			}catch(NpcDialogueException $e){
				$errors[] = [$e->getCode(), $e->getMessage()];
			}
		});
		$packet = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($old->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $old->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
		NpcDialogueManager::remove($player);
		$this->assertSame([], $errors);
		$close = $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE);
		$this->assertSame($packet->getNpcActorUniqueId(), $close->getNpcActorUniqueId());
		$this->assertSame($packet->getSceneName(), $close->getSceneName());
		$this->clientRequest($player, NpcRequestPacket::create($close->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $close->getSceneName()));
		$this->assertSame([[NpcDialogueException::ERR_SERVER_CLOSED, "requested by plugin"]], $errors);
		$this->assertTrue($golem->isOnline());
	}

	public function testCancellingOpenedRequestClosesThatScene() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$cancel = null;
		$result = null;
		Await::f2c(static function() use($player, &$cancel, &$result) : Generator{
			$result = yield from Await::safeRace([
				NpcDialogueManager::request($player, "NPC", "Choose"),
				Await::promise(static function(Closure $resolve) use(&$cancel) : void{ $cancel = $resolve; })
			]);
		});
		$open = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($open->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $open->getSceneName()));
		$this->assertNull($result);
		assert($cancel !== null);
		$cancel("cancelled");
		$this->assertSame([1, "cancelled"], $result);
		$close = $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE);
		$this->assertSame($open->getNpcActorUniqueId(), $close->getNpcActorUniqueId());
		$this->assertSame($open->getSceneName(), $close->getSceneName());
		$this->clientRequest($player, NpcRequestPacket::create($close->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $close->getSceneName()));
		$this->assertSame([1, "cancelled"], $result);
	}

	public function testNavigationReusesActorAndIgnoresObsoleteCloseRequest() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$texture = new DefaultNpcDialogueTexture(DefaultNpcDialogueTexture::TEXTURE_NPC_10);
		$results = [];
		Await::f2c(static function() use($player, $texture, &$results) : Generator{
			foreach(["First", "Second"] as $page){
				$results[] = yield from NpcDialogueManager::request($player, $page, "Choose", $texture, [
					SimpleNpcDialogueButton::simple("Next")
				], [$page]);
			}
		});
		$first = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $first->getSceneName()));
		$ready = [];
		NpcDialogueManager::onReady($player, static function(bool $value) use(&$ready) : void{ $ready[] = $value; });
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_RESPOND, "", 0, $first->getSceneName()));
		$second = $this->packet($golem);
		$this->assertSame(["First"], $results);
		$this->assertSame("Second", $second->getNpcName());
		$this->assertSame($first->getNpcActorUniqueId(), $second->getNpcActorUniqueId());
		$this->assertNotSame($first->getSceneName(), $second->getSceneName());

		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $first->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($second->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $second->getSceneName()));
		$golem->clearInbox();
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $first->getSceneName()));
		$removed = array_column($golem->packets(RemoveActorPacket::class), "actorUniqueId");
		$this->assertNotContains($second->getNpcActorUniqueId(), $removed);
		NpcDialogueManager::remove($player, [$first->getNpcActorUniqueId(), $first->getSceneName()]);
		$this->assertSame([], $golem->packets(NpcDialoguePacket::class));
		$this->assertSame(["First"], $results);
		$this->assertSame([], $ready);
		$this->clientRequest($player, NpcRequestPacket::create($second->getNpcActorUniqueId(), self::CLIENT_RESPOND, "", 0, $second->getSceneName()));
		$this->assertSame(["First", "Second"], $results);
		yield $this->waitUntil(fn() : bool => $golem->packets(NpcDialoguePacket::class) !== [], description: "close after the second response");
		$this->assertCount(1, $golem->packets(NpcDialoguePacket::class));
		$close = $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE);
		$this->assertSame($second->getSceneName(), $close->getSceneName());
		$this->clientRequest($player, NpcRequestPacket::create($close->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $close->getSceneName()));
		$this->assertSame([true], $ready);
	}

	public function testStaleResponseNeverReachesReplacement() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$clicks = 0;
		$builder = NpcDialogueBuilder::create()->addSimpleButton("Next", static function() use(&$clicks) : void{ ++$clicks; });
		NpcDialogueManager::send($player, $builder->build());
		$first = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $first->getSceneName()));
		NpcDialogueManager::send($player, $builder->setName("Replacement")->build());
		$second = $this->packet($golem);
		$this->assertSame($first->getNpcActorUniqueId(), $second->getNpcActorUniqueId());
		$this->assertNotSame($first->getSceneName(), $second->getSceneName());
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $first->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($second->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $second->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_RESPOND, "", 0, $first->getSceneName()));
		$this->assertSame(0, $clicks);
		$close = $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE);
		$this->assertSame($second->getNpcActorUniqueId(), $close->getNpcActorUniqueId());
		$this->assertSame($second->getSceneName(), $close->getSceneName());
		$this->clientRequest($player, NpcRequestPacket::create($close->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $close->getSceneName()));
	}

	public function testCloseListenerCanOpenAnotherDialogue() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$next = NpcDialogueBuilder::create()->setName("Next")->build();
		NpcDialogueManager::send($player, NpcDialogueBuilder::create()
			->setCloseListener(static function(Player $player) use($next) : void{ NpcDialogueManager::send($player, $next); })
			->build());
		$first = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $first->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $first->getSceneName()));
		$second = $this->packet($golem);
		$this->assertSame("Next", $second->getNpcName());
		$this->assertNotSame($first->getNpcActorUniqueId(), $second->getNpcActorUniqueId());
		$this->clientRequest($player, NpcRequestPacket::create($second->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $second->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($second->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $second->getSceneName()));
	}

	public function testSameTextureQueuesUntilReplacementOpens() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$builder = NpcDialogueBuilder::create();
		$opened = [];
		foreach(["First", "Second", "Third"] as $name){
			NpcDialogueManager::send($player, $builder->setName($name)->setOpenListener(
				static function() use(&$opened, $name) : void{ $opened[] = $name; }
			)->build());
			if($name === "First"){
				$first = $this->packet($golem);
				$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $first->getSceneName()));
			}
		}
		$second = $this->packet($golem);
		$this->assertSame("Second", $second->getNpcName());
		$this->assertSame(["First"], $opened);
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $first->getSceneName()));
		$this->assertSame($second->getSceneName(), $this->packet($golem)->getSceneName());
		$this->clientRequest($player, NpcRequestPacket::create($second->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $second->getSceneName()));
		$third = $this->packet($golem);
		$this->assertSame("Third", $third->getNpcName());
		$this->assertSame($first->getNpcActorUniqueId(), $third->getNpcActorUniqueId());
		$this->assertSame(["First", "Second"], $opened);
		$this->clientRequest($player, NpcRequestPacket::create($second->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $second->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($third->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $third->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($third->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $third->getSceneName()));
		$this->assertSame(["First", "Second", "Third"], $opened);
	}

	public function testSameTextureSupersedesQueuedRequest() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$texture = new DefaultNpcDialogueTexture(DefaultNpcDialogueTexture::TEXTURE_NPC_10);
		$dialogue = static fn(string $name) : NpcDialogue => new SimpleNpcDialogue($name, "", $texture, [], static function() : void{});
		NpcDialogueManager::send($player, $dialogue("First"));
		$first = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $first->getSceneName()));
		NpcDialogueManager::send($player, $dialogue("Second"));
		$second = $this->packet($golem);
		$errors = [];
		Await::f2c(static function() use($player, $texture, &$errors) : Generator{
			try{
				yield from NpcDialogueManager::request($player, "Third", "", $texture);
			}catch(NpcDialogueException $e){
				$errors[] = [$e->getCode(), $e->getMessage()];
			}
		});
		$this->assertSame([], $errors);
		$this->assertSame($second->getSceneName(), $this->packet($golem)->getSceneName());
		NpcDialogueManager::send($player, $dialogue("Fourth"));
		$this->assertSame(1, count($errors));
		$this->assertSame(NpcDialogueException::ERR_DIALOGUE_REPLACED, $errors[0][0]);
		$this->assertTrue(str_contains($errors[0][1], "fire-and-forget rendering"));
		$third = $this->packet($golem);
		$this->assertSame("Third", $third->getNpcName());
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $first->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($second->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $second->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($third->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $third->getSceneName()));
		$fourth = $this->packet($golem);
		$this->assertSame("Fourth", $fourth->getNpcName());
		$this->clientRequest($player, NpcRequestPacket::create($third->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $third->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($fourth->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $fourth->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($fourth->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $fourth->getSceneName()));
		$this->assertSame(1, count($errors));
	}

	public function testLatestDifferentTextureWaitsForCloseAcknowledgement() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$closed = [];
		$dialogue = static function(string $name) use(&$closed) : NpcDialogue{
			return new SimpleNpcDialogue($name, "", new DefaultNpcDialogueTexture(DefaultNpcDialogueTexture::TEXTURE_NPC_10), [],
				static function(Player $player, int $event, mixed $data) use($name, &$closed) : void{
					if($event === NpcDialogue::EVENT_CLOSE){
						$closed[] = [$name, $data];
					}
				}
			);
		};
		NpcDialogueManager::send($player, $dialogue("first"));
		$first = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $first->getSceneName()));
		NpcDialogueManager::send($player, $dialogue("second"));
		NpcDialogueManager::send($player, $dialogue("last"));
		$this->assertSame([
			["second", [NpcDialogueException::ERR_DIALOGUE_REPLACED, "server sent another dialogue before this one could be sent"]]
		], $closed);
		$this->assertSame($first->getSceneName(), $this->packet($golem)->getSceneName());
		$close = $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE);
		$this->assertSame($first->getNpcActorUniqueId(), $close->getNpcActorUniqueId());
		$this->assertSame($first->getSceneName(), $close->getSceneName());

		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $first->getSceneName()));
		$last = $this->packet($golem);
		$this->assertSame("last", $last->getNpcName());
		$this->assertNotSame($first->getNpcActorUniqueId(), $last->getNpcActorUniqueId());
		$this->assertSame([
			["second", [NpcDialogueException::ERR_DIALOGUE_REPLACED, "server sent another dialogue before this one could be sent"]],
			["first", [NpcDialogueException::ERR_DIALOGUE_REPLACED, "server sent another dialogue"]]
		], $closed);
		$this->clientRequest($player, NpcRequestPacket::create($last->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $last->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($last->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $last->getSceneName()));
		$this->assertSame([
			["second", [NpcDialogueException::ERR_DIALOGUE_REPLACED, "server sent another dialogue before this one could be sent"]],
			["first", [NpcDialogueException::ERR_DIALOGUE_REPLACED, "server sent another dialogue"]],
			["last", [NpcDialogueException::ERR_PLAYER_CLOSED, "client close"]]
		], $closed);
	}

	public function testWaitResolvesImmediatelyWhenIdle() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$idle = [];
		Await::f2c(static function() use($player, &$idle) : Generator{
			$idle[] = yield from NpcDialogueManager::wait($player);
		});
		$this->assertSame([true], $idle);
	}

	public function testWaitResolvesWhenDialogueIsAcknowledgedClosed() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$ready = [];
		NpcDialogueManager::send($player, NpcDialogueBuilder::create()
			->setCloseListener(static function() use(&$ready) : void{ $ready[] = ["close"]; })
			->build());
		$packet = $this->packet($golem);
		NpcDialogueManager::onReady($player, static function(bool $value) use(&$ready) : void{ $ready[] = ["callback", $value]; });
		Await::f2c(static function() use($player, &$ready) : Generator{
			$ready[] = ["wait", yield from NpcDialogueManager::wait($player)];
		});
		$this->assertSame([], $ready);
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
		$this->assertSame([], $ready);
		NpcDialogueManager::remove($player);
		$this->assertSame([], $ready);
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $packet->getSceneName()));
		$this->assertSame(["close"], array_shift($ready));
		sort($ready);
		$this->assertSame([["callback", true], ["wait", true]], $ready);
	}

	public function testDisconnectRejectsOnlyThatPlayersRequests() : Generator{
		[$first, $second] = yield $this->golems(2);
		$first_player = $first->player();
		$second_player = $second->player();
		$errors = [];
		foreach(["active" => $first_player, "queued" => $first_player, "other" => $second_player] as $name => $player){
			Await::f2c(static function() use($player, $name, &$errors) : Generator{
				try{
					yield from NpcDialogueManager::request($player, $name, "");
				}catch(NpcDialogueException $e){
					$errors[$name] = [$e->getCode(), $e->getMessage()];
				}
			});
			if($name === "active"){
				$packet = $this->packet($first);
				$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
			}
		}
		$ready = [];
		NpcDialogueManager::onReady($first_player, static function(bool $value) use(&$ready) : void{ $ready["first"] = $value; });
		NpcDialogueManager::onReady($second_player, static function(bool $value) use(&$ready) : void{ $ready["second"] = $value; });
		$this->assertSame([], $errors);
		$this->assertSame([], $ready);
		$first->quit();
		ksort($errors);
		$this->assertSame([
			"active" => [NpcDialogueException::ERR_PLAYER_DISCONNECTED, "player disconnected while viewing dialogue"],
			"queued" => [NpcDialogueException::ERR_PLAYER_DISCONNECTED, "player disconnected before dialogue could be sent"]
		], $errors);
		$this->assertSame(["first" => false], $ready);
		$second->quit();
		$this->assertSame([NpcDialogueException::ERR_PLAYER_DISCONNECTED, "player disconnected while viewing dialogue"], $errors["other"] ?? null);
		$this->assertSame(["first" => false, "second" => false], $ready);
	}

	public function testResponseCanDisconnectAndCloseListenerCanSendDialogue() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$closed = [];
		$next = NpcDialogueBuilder::create()
			->setCloseListener(static function(Player $player, int $errno) use(&$closed) : void{ $closed[] = ["next", $errno]; })
			->build();
		NpcDialogueManager::send($player, NpcDialogueBuilder::create()
			->addSimpleButton("Disconnect", static function() use($golem) : void{ $golem->quit(); })
			->setCloseListener(static function(Player $player, int $errno) use($next, &$closed) : void{
				$closed[] = ["first", $errno];
				NpcDialogueManager::send($player, $next);
			})
			->build());
		$packet = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_RESPOND, "", 0, $packet->getSceneName()));
		$this->assertSame([["first", NpcDialogueException::ERR_PLAYER_DISCONNECTED], ["next", NpcDialogueException::ERR_PLAYER_DISCONNECTED]], $closed);
	}

	public function testOfflinePlayerRejectsDialogueAndWait() : Generator{
		$golem = yield $this->golem();
		$first_player = $golem->player();
		NpcDialogueManager::send($first_player, NpcDialogueBuilder::create()->build());
		$packet = $this->packet($golem);
		$this->clientRequest($first_player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
		NpcDialogueManager::send($first_player, NpcDialogueBuilder::create()->build());
		$golem->quit();
		$offline = [];
		Await::f2c(static function() use($first_player, &$offline) : Generator{
			$offline[] = yield from NpcDialogueManager::wait($first_player);
			try{
				yield from NpcDialogueManager::request($first_player, "offline", "");
			}catch(NpcDialogueException $e){
				$offline[] = [$e->getCode(), $e->getMessage()];
			}
		});
		$this->assertSame([false, [NpcDialogueException::ERR_PLAYER_DISCONNECTED, "player disconnected before dialogue could be sent"]], $offline);
	}

	public function testReplacingManagerLetsOnlinePlayerFinishNewDialogue() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$plugin = $this->plugin();
		$events = [];
		Await::f2c(static function() use($player, &$events) : Generator{
			try{
				yield from NpcDialogueManager::request($player, "Old", "Choose");
			}catch(NpcDialogueException $e){
				$events[] = [$e->getCode(), $e->getMessage()];
			}
		});
		$old = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($old->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $old->getSceneName()));
		$this->assertSame([], $events);
		NpcDialogueManager::register($plugin, replace: true);
		$this->assertSame([[NpcDialogueException::ERR_SERVER_CLOSED, "manager destroyed"]], $events);

		NpcDialogueManager::send($player, NpcDialogueBuilder::create()->setName("New")
			->setOpenListener(static function() use(&$events) : void{ $events[] = "open"; })
			->setCloseListener(static function() use(&$events) : void{ $events[] = "close"; })
			->build());
		$new = $this->packet($golem);
		$this->assertSame("New", $new->getNpcName());
		$this->clientRequest($player, NpcRequestPacket::create($new->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $new->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($new->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $new->getSceneName()));
		$this->assertSame([[NpcDialogueException::ERR_SERVER_CLOSED, "manager destroyed"], "open", "close"], $events);
		$this->assertTrue($golem->isOnline());
	}

	#[DataProvider("operatorTextures")]
	public function testOperatorTexture(string $texture) : Generator{
		$golem = (yield $this->golem())->op();
		$player = $golem->player();
		$this->assertTrue($player->hasPermission(DefaultPermissions::ROOT_OPERATOR));
		$builder = NpcDialogueBuilder::create();
		$dialogue = match($texture){
			"default" => $builder->build(),
			"entity" => $builder->setEntityNpcTexture("minecraft:bee")->build(),
			"skin" => $builder->setSkinNpcTexture($player->getSkin())->build()
		};
		$golem->clearInbox();
		NpcDialogueManager::send($player, $dialogue);
		$packet = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($packet->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $packet->getSceneName()));
		NpcDialogueManager::remove($player);
		$close = $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE);
		$this->clientRequest($player, NpcRequestPacket::create($close->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $close->getSceneName()));
		$this->assertTrue($golem->isOnline());
		$removed = array_column($golem->packets(RemoveActorPacket::class), "actorUniqueId");
		$this->assertCount(1, array_keys($removed, $packet->getNpcActorUniqueId(), true));
	}

	public static function operatorTextures() : iterable{
		yield "default" => ["default"];
		yield "entity" => ["entity"];
		yield "skin" => ["skin"];
	}

	public function testOperatorAbilityLifecycle() : Generator{
		$golem = (yield $this->golem())->op();
		$player = $golem->player();
		$operator = static function() use($golem) : bool{
			$packets = $golem->packets(UpdateAbilitiesPacket::class);
			$packet = $packets[array_key_last($packets)] ?? throw new RuntimeException("Missing abilities update");
			foreach($packet->getData()->getAbilityLayers() as $layer){
				if($layer->getLayerId() === AbilitiesLayer::LAYER_BASE){
					return $layer->getBoolAbilities()[AbilitiesLayer::ABILITY_OPERATOR] ?? throw new RuntimeException("Missing operator ability");
				}
			}
			throw new RuntimeException("Missing base abilities layer");
		};
		$dialogue = NpcDialogueBuilder::create()->build();
		NpcDialogueManager::send($player, $dialogue);
		$first = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $first->getSceneName()));
		$this->assertFalse($operator());
		$this->assertTrue($player->hasPermission(DefaultPermissions::ROOT_OPERATOR));
		$player->getNetworkSession()->syncAbilities($player);
		$this->assertFalse($operator());

		NpcDialogueManager::send($player, $dialogue);
		$second = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($first->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $first->getSceneName()));
		$this->clientRequest($player, NpcRequestPacket::create($second->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $second->getSceneName()));
		$this->assertFalse($operator());

		NpcDialogueManager::send($player, NpcDialogueBuilder::create()->build());
		$this->assertFalse($operator());
		$this->clientRequest($player, NpcRequestPacket::create($second->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $second->getSceneName()));
		$third = $this->packet($golem);
		$this->clientRequest($player, NpcRequestPacket::create($third->getNpcActorUniqueId(), self::CLIENT_OPEN, "", 0, $third->getSceneName()));
		$this->assertFalse($operator());
		NpcDialogueManager::remove($player);
		$this->assertFalse($operator());
		$this->clientRequest($player, NpcRequestPacket::create($third->getNpcActorUniqueId(), self::CLIENT_CLOSE, "", 0, $third->getSceneName()));
		$this->assertTrue($operator());
	}

	private function packet(Golem $golem, int $action = NpcDialoguePacket::ACTION_OPEN) : NpcDialoguePacket{
		$packets = array_filter($golem->packets(NpcDialoguePacket::class), static fn(NpcDialoguePacket $packet) : bool => $packet->getActionType() === $action);
		return $packets[array_key_last($packets)] ?? throw new RuntimeException("Missing NPC dialogue packet for action {$action}");
	}

	private function clientRequest(Player $player, ServerboundPacket $packet) : void{
		$writer = new ByteBufferWriter();
		$packet->encode($writer);
		$player->getNetworkSession()->handleDataPacket($packet, $writer->getData());
	}
}