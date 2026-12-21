<?php

declare(strict_types=1);

namespace npcdialogue\test;

use Closure;
use cosmicpe\npcdialogue\dialogue\NpcDialogue;
use cosmicpe\npcdialogue\dialogue\NpcDialogueInteraction;
use cosmicpe\npcdialogue\dialogue\SimpleNpcDialogueButton;
use cosmicpe\npcdialogue\dialogue\texture\DefaultNpcDialogueTexture;
use cosmicpe\npcdialogue\NpcDialogueBuilder;
use cosmicpe\npcdialogue\NpcDialogueException;
use cosmicpe\npcdialogue\NpcDialogueManager;
use Generator;
use Golem\Golem;
use Golem\TestCase;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\network\mcpe\protocol\NpcDialoguePacket;
use pocketmine\network\mcpe\protocol\NpcRequestPacket;
use pocketmine\network\mcpe\protocol\RemoveActorPacket;
use pocketmine\network\mcpe\protocol\types\AbilitiesLayer;
use pocketmine\network\mcpe\protocol\UpdateAbilitiesPacket;
use pocketmine\permission\DefaultPermissions;
use pocketmine\player\Player;
use SOFe\AwaitGenerator\Await;

final class NpcDialogueTest extends TestCase{

	private const int CLIENT_OPEN = NpcRequestPacket::REQUEST_EXECUTE_OPENING_COMMANDS;
	private const int CLIENT_CLOSE = NpcRequestPacket::REQUEST_EXECUTE_CLOSING_COMMANDS;
	private const int CLIENT_RESPOND = NpcRequestPacket::REQUEST_EXECUTE_ACTION;

	public function testSimpleDialogueLifecycle() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$events = [];
		$dialogue = NpcDialogueBuilder::create()
			->addSimpleButton("Okay")
			->addContextButton("Whatever", function(NpcDialogueInteraction $interaction) use($player, &$events) : void{
				$this->assertSame($player, $interaction->player);
				$this->assertSame(1, $interaction->index);
				$events[] = "button";
				$interaction->then(static function() use(&$events) : void{ $events[] = "then"; });
			})
			->setOpenListener(function(Player $recipient) use($player, &$events) : void{
				$this->assertSame($player, $recipient);
				$this->assertSame(1, func_num_args());
				$events[] = "open";
			})
			->setResponseListener(static function(Player $player, int $index) use(&$events) : void{ $events[] = $index; })
			->setCloseListener(static function() use(&$events) : void{ $events[] = "close"; })
			->build();

		NpcDialogueManager::send($player, $dialogue);
		$first = $this->packet($golem);
		$buttons = json_decode($first->getActionJson(), true, flags: JSON_THROW_ON_ERROR);
		$this->assertSame(["Okay", "Whatever"], array_column($buttons, "button_name"));
		$this->assertSame([], $events);
		$this->clientRequest($player, self::CLIENT_OPEN, $first);
		$this->assertSame(["open"], $events);
		$this->clientRequest($player, self::CLIENT_CLOSE, $first);
		$this->clientRequest($player, self::CLIENT_CLOSE, $first);
		$this->assertSame(["open", "close"], $events);

		NpcDialogueManager::send($player, $dialogue);
		$second = $this->packet($golem);
		$this->assertTrue($first->getNpcActorUniqueId() !== $second->getNpcActorUniqueId());
		$this->clientRequest($player, self::CLIENT_OPEN, $second);
		$this->clientRequest($player, self::CLIENT_RESPOND, $second, 1);
		$this->assertSame(["open", "close", "open", "button", 1], $events);
		$this->clientRequest($player, self::CLIENT_CLOSE, $second);
		$this->clientRequest($player, self::CLIENT_CLOSE, $second);
		$this->assertSame(["open", "close", "open", "button", 1, "close", "then"], $events);
	}

	public function testOpenRequiresMatchingActorAndScene() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$opened = 0;
		NpcDialogueManager::send($player, NpcDialogueBuilder::create()
			->setOpenListener(static function() use(&$opened) : void{ ++$opened; })
			->build());
		$packet = $this->packet($golem);
		$session = $player->getNetworkSession();
		$actor = $packet->getNpcActorUniqueId();
		$scene = $packet->getSceneName();
		foreach([[$actor + 1, $scene], [$actor, $scene . "0"]] as [$wrong_actor, $wrong_scene]){
			(new DataPacketReceiveEvent($session, NpcRequestPacket::create($wrong_actor, self::CLIENT_OPEN, "", 0, $wrong_scene)))->call();
			$this->assertSame(0, $opened);
		}
		$this->clientRequest($player, self::CLIENT_OPEN, $packet);
		$this->assertSame(1, $opened);
		$this->clientRequest($player, self::CLIENT_OPEN, $packet);
		$this->assertSame(1, $opened);
		$close = $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE);
		$this->assertSame($packet->getSceneName(), $close->getSceneName());
		$this->clientRequest($player, self::CLIENT_CLOSE, $close);
		$this->clientRequest($player, self::CLIENT_OPEN, $packet);
		$this->assertSame(1, $opened);
	}

	public function testRequestSettlement() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$mapping = new \stdClass();
		foreach([
			[1, null, ["response", 1]],
			[1, ["first", $mapping], ["response", $mapping]],
			[null, null, ["error", NpcDialogueException::ERR_PLAYER_CLOSED]],
			[2, null, ["error", NpcDialogueException::ERR_PLAYER_RESPONSE_INVALID]]
		] as [$index, $button_mapping, $expected]){
			$results = [];
			Await::f2c(static function() use($player, $button_mapping, &$results) : Generator{
				try{
					$results[] = ["response", yield from NpcDialogueManager::request($player, "NPC", "Choose", buttons: [
						SimpleNpcDialogueButton::simple("First"),
						SimpleNpcDialogueButton::simple("Second")
					], button_mapping: $button_mapping)];
				}catch(NpcDialogueException $e){
					$results[] = ["error", $e->getCode()];
				}
			});
			$packet = $this->packet($golem);
			$this->assertSame([], $results);
			$this->clientRequest($player, self::CLIENT_OPEN, $packet);
			$this->assertSame([], $results);
			if($index !== null){
				$this->clientRequest($player, self::CLIENT_RESPOND, $packet, $index);
				$this->assertSame([$expected], $results);
				if($expected[0] === "error"){
					$close = $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE);
					$this->assertSame($packet->getNpcActorUniqueId(), $close->getNpcActorUniqueId());
					$this->assertSame($packet->getSceneName(), $close->getSceneName());
				}
			}
			$this->clientRequest($player, self::CLIENT_CLOSE, $packet);
			$this->clientRequest($player, self::CLIENT_CLOSE, $packet);
			$this->assertSame([$expected], $results);
		}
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
		$this->clientRequest($player, self::CLIENT_OPEN, $open);
		$this->assertNull($result);
		$cancel("cancelled");
		$this->assertSame([1, "cancelled"], $result);
		$close = $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE);
		$this->assertSame($open->getNpcActorUniqueId(), $close->getNpcActorUniqueId());
		$this->assertSame($open->getSceneName(), $close->getSceneName());
		$this->clientRequest($player, self::CLIENT_CLOSE, $close);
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
		$this->clientRequest($player, self::CLIENT_OPEN, $first);
		$ready = [];
		NpcDialogueManager::onReady($player, static function(bool $value) use(&$ready) : void{ $ready[] = $value; });
		$this->clientRequest($player, self::CLIENT_RESPOND, $first, 0);
		$second = $this->packet($golem);
		$this->assertSame(["First"], $results);
		$this->assertSame("Second", $second->getNpcName());
		$this->assertSame($first->getNpcActorUniqueId(), $second->getNpcActorUniqueId());
		$this->assertTrue($first->getSceneName() !== $second->getSceneName());

		$this->clientRequest($player, self::CLIENT_CLOSE, $first);
		$this->clientRequest($player, self::CLIENT_OPEN, $second);
		$golem->clearInbox();
		$this->clientRequest($player, self::CLIENT_CLOSE, $first);
		$this->assertSame([], $golem->packets(RemoveActorPacket::class));
		NpcDialogueManager::remove($player, [$first->getNpcActorUniqueId(), $first->getSceneName()]);
		yield $this->wait(1);
		$this->assertSame([], $golem->packets(NpcDialoguePacket::class));
		$this->assertSame(["First"], $results);
		$this->assertSame([], $ready);
		$this->clientRequest($player, self::CLIENT_RESPOND, $second, 0);
		$this->clientRequest($player, self::CLIENT_CLOSE, $second);
		$this->assertSame(["First", "Second"], $results);
		$this->assertSame([true], $ready);
	}

	public function testStaleResponseNeverReachesReplacement() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$clicks = 0;
		$builder = NpcDialogueBuilder::create()->addSimpleButton("Next", static function() use(&$clicks) : void{ ++$clicks; });
		NpcDialogueManager::send($player, $builder->build());
		$first = $this->packet($golem);
		$this->clientRequest($player, self::CLIENT_OPEN, $first);
		NpcDialogueManager::send($player, $builder->setName("Replacement")->build());
		$second = $this->packet($golem);
		$this->assertSame($first->getNpcActorUniqueId(), $second->getNpcActorUniqueId());
		$this->assertTrue($first->getSceneName() !== $second->getSceneName());
		$this->clientRequest($player, self::CLIENT_CLOSE, $first);
		$this->clientRequest($player, self::CLIENT_OPEN, $second);
		$this->clientRequest($player, self::CLIENT_RESPOND, $first, 0);
		$this->assertSame(0, $clicks);
		$this->clientRequest($player, self::CLIENT_CLOSE, $second);
	}

	public function testCloseListenerCanOpenAnotherDialogue() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$next = NpcDialogueBuilder::create()->setName("Next")->build();
		NpcDialogueManager::send($player, NpcDialogueBuilder::create()
			->setCloseListener(static function(Player $player) use($next) : void{ NpcDialogueManager::send($player, $next); })
			->build());
		$first = $this->packet($golem);
		$this->clientRequest($player, self::CLIENT_OPEN, $first);
		$this->clientRequest($player, self::CLIENT_CLOSE, $first);
		$second = $this->packet($golem);
		$this->assertSame("Next", $second->getNpcName());
		$this->assertTrue($first->getNpcActorUniqueId() !== $second->getNpcActorUniqueId());
		$this->clientRequest($player, self::CLIENT_OPEN, $second);
		$this->clientRequest($player, self::CLIENT_CLOSE, $second);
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
				$this->clientRequest($player, self::CLIENT_OPEN, $first);
			}
		}
		$second = $this->packet($golem);
		$this->assertSame("Second", $second->getNpcName());
		$this->assertSame(["First"], $opened);
		$this->clientRequest($player, self::CLIENT_CLOSE, $first);
		$this->assertSame($second, $this->packet($golem));
		$this->clientRequest($player, self::CLIENT_OPEN, $second);
		$third = $this->packet($golem);
		$this->assertSame("Third", $third->getNpcName());
		$this->assertSame($first->getNpcActorUniqueId(), $third->getNpcActorUniqueId());
		$this->assertSame(["First", "Second"], $opened);
		$this->clientRequest($player, self::CLIENT_CLOSE, $second);
		$this->clientRequest($player, self::CLIENT_OPEN, $third);
		$this->clientRequest($player, self::CLIENT_CLOSE, $third);
		$this->assertSame(["First", "Second", "Third"], $opened);
	}

	public function testLatestDifferentTextureWaitsForCloseAcknowledgement() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$closed = [];
		$dialogue = static function(string $name) use(&$closed) : NpcDialogue{
			return NpcDialogueBuilder::create()->setName($name)
				->setCloseListener(static function() use($name, &$closed) : void{ $closed[] = $name; })
				->build();
		};
		NpcDialogueManager::send($player, $dialogue("first"));
		$first = $this->packet($golem);
		$this->clientRequest($player, self::CLIENT_OPEN, $first);
		NpcDialogueManager::send($player, $dialogue("second"));
		NpcDialogueManager::send($player, $dialogue("last"));
		$this->assertSame(["second"], $closed);
		$this->assertSame($first, $this->packet($golem));
		$close = $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE);
		$this->assertSame($first->getNpcActorUniqueId(), $close->getNpcActorUniqueId());
		$this->assertSame($first->getSceneName(), $close->getSceneName());

		$this->clientRequest($player, self::CLIENT_CLOSE, $first);
		$last = $this->packet($golem);
		$this->assertSame("last", $last->getNpcName());
		$this->assertTrue($first->getNpcActorUniqueId() !== $last->getNpcActorUniqueId());
		$this->assertSame(["second", "first"], $closed);
		$this->clientRequest($player, self::CLIENT_OPEN, $last);
		$this->clientRequest($player, self::CLIENT_CLOSE, $last);
		$this->assertSame(["second", "first", "last"], $closed);
	}

	public function testResponseSchedulesCloseAndWaitsForAcknowledgement() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$events = [];
		NpcDialogueManager::send($player, NpcDialogueBuilder::create()->addSimpleButton("Okay")
			->setResponseListener(static function() use(&$events) : void{ $events[] = "response"; })
			->setCloseListener(static function() use(&$events) : void{ $events[] = "close"; })
			->build());
		$open = $this->packet($golem);
		$this->clientRequest($player, self::CLIENT_OPEN, $open);
		$golem->clearInbox();
		$this->clientRequest($player, self::CLIENT_RESPOND, $open, 0);
		$this->assertSame(["response"], $events);
		$this->assertSame([], $golem->packets(NpcDialoguePacket::class));
		yield $this->waitUntil(fn() : bool => $golem->packets(NpcDialoguePacket::class) !== [], description: "server close after response");
		$close = $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE);
		$this->assertSame($open->getNpcActorUniqueId(), $close->getNpcActorUniqueId());
		$this->assertSame($open->getSceneName(), $close->getSceneName());
		$this->assertSame(["response"], $events);
		$this->clientRequest($player, self::CLIENT_CLOSE, $close);
		$this->assertSame(["response", "close"], $events);
	}

	public function testWaitResolvesWhenDialogueIsAcknowledgedClosed() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$idle = [];
		Await::f2c(static function() use($player, &$idle) : Generator{
			$idle[] = yield from NpcDialogueManager::wait($player);
		});
		$this->assertSame([true], $idle);
		NpcDialogueManager::send($player, NpcDialogueBuilder::create()->build());
		$packet = $this->packet($golem);
		$this->clientRequest($player, self::CLIENT_OPEN, $packet);
		$ready = [];
		NpcDialogueManager::onReady($player, static function(bool $value) use(&$ready) : void{ $ready[] = ["callback", $value]; });
		Await::f2c(static function() use($player, &$ready) : Generator{
			$ready[] = ["wait", yield from NpcDialogueManager::wait($player)];
		});
		NpcDialogueManager::remove($player);
		$this->assertSame([], $ready);
		$this->clientRequest($player, self::CLIENT_CLOSE, $packet);
		$this->assertSame([["callback", true], ["wait", true]], $ready);
	}

	public function testDisconnectRejectsActiveAndQueuedRequests() : Generator{
		$golem = yield $this->golem();
		$player = $golem->player();
		$errors = [];
		foreach(["active", "queued"] as $name){
			Await::f2c(static function() use($player, $name, &$errors) : Generator{
				try{
					yield from NpcDialogueManager::request($player, $name, "");
				}catch(NpcDialogueException $e){
					$errors[$name] = $e->getCode();
				}
			});
			if($name === "active"){
				$this->clientRequest($player, self::CLIENT_OPEN, $this->packet($golem));
			}
		}
		$ready = [];
		NpcDialogueManager::onReady($player, static function(bool $value) use(&$ready) : void{ $ready[] = $value; });
		$this->assertSame([], $errors);
		$golem->quit();
		$this->assertSame([
			"active" => NpcDialogueException::ERR_PLAYER_DISCONNECTED,
			"queued" => NpcDialogueException::ERR_PLAYER_DISCONNECTED
		], $errors);
		$this->assertSame([false], $ready);
		$this->assertNull(NpcDialogueManager::remove($player));
		$offline = [];
		Await::f2c(static function() use($player, &$offline) : Generator{
			$offline[] = yield from NpcDialogueManager::wait($player);
			try{
				yield from NpcDialogueManager::request($player, "offline", "");
			}catch(NpcDialogueException $e){
				$offline[] = $e->getCode();
			}
		});
		$this->assertSame([false, NpcDialogueException::ERR_PLAYER_DISCONNECTED], $offline);
	}

	public function testOperatorTextures() : Generator{
		$golem = (yield $this->golem())->op();
		$player = $golem->player();
		$this->assertTrue($player->hasPermission(DefaultPermissions::ROOT_OPERATOR));
		$builder = NpcDialogueBuilder::create();
		foreach([
			$builder->build(),
			$builder->setEntityNpcTexture("minecraft:bee")->build(),
			$builder->setSkinNpcTexture($player->getSkin())->build()
		] as $dialogue){
			$golem->clearInbox();
			NpcDialogueManager::send($player, $dialogue);
			$packet = $this->packet($golem);
			$this->clientRequest($player, self::CLIENT_OPEN, $packet);
			NpcDialogueManager::remove($player);
			$this->clientRequest($player, self::CLIENT_CLOSE, $this->packet($golem, NpcDialoguePacket::ACTION_CLOSE));
			$this->assertTrue($golem->isOnline());
			$removed = $golem->packets(RemoveActorPacket::class);
			$this->assertSame([$packet->getNpcActorUniqueId()], array_column($removed, "actorUniqueId"));
		}
	}

	public function testOperatorAbilityLifecycle() : Generator{
		$golem = (yield $this->golem())->op();
		$player = $golem->player();
		$operator = static function() use($golem) : bool{
			$packets = $golem->packets(UpdateAbilitiesPacket::class);
			return $packets[array_key_last($packets)]->getData()->getAbilityLayers()[0]->getBoolAbilities()[AbilitiesLayer::ABILITY_OPERATOR];
		};
		$dialogue = NpcDialogueBuilder::create()->build();
		NpcDialogueManager::send($player, $dialogue);
		$first = $this->packet($golem);
		$this->clientRequest($player, self::CLIENT_OPEN, $first);
		$this->assertSame(false, $operator());
		$this->assertTrue($player->hasPermission(DefaultPermissions::ROOT_OPERATOR));
		$player->getNetworkSession()->syncAbilities($player);
		$this->assertSame(false, $operator());

		NpcDialogueManager::send($player, $dialogue);
		$second = $this->packet($golem);
		$this->clientRequest($player, self::CLIENT_CLOSE, $first);
		$this->clientRequest($player, self::CLIENT_OPEN, $second);
		$this->assertSame(false, $operator());

		NpcDialogueManager::send($player, NpcDialogueBuilder::create()->build());
		$this->assertSame(false, $operator());
		$this->clientRequest($player, self::CLIENT_CLOSE, $second);
		$third = $this->packet($golem);
		$this->clientRequest($player, self::CLIENT_OPEN, $third);
		$this->assertSame(false, $operator());
		NpcDialogueManager::remove($player);
		$this->assertSame(false, $operator());
		$this->clientRequest($player, self::CLIENT_CLOSE, $third);
		$this->assertSame(true, $operator());
	}

	private function packet(Golem $golem, int $action = NpcDialoguePacket::ACTION_OPEN) : NpcDialoguePacket{
		$packets = array_filter($golem->packets(NpcDialoguePacket::class), static fn(NpcDialoguePacket $packet) : bool => $packet->getActionType() === $action);
		return $packets[array_key_last($packets)] ?? throw new \RuntimeException("Missing NPC dialogue packet for action {$action}");
	}

	private function clientRequest(Player $player, int $type, NpcDialoguePacket $packet, int $index = 0) : void{
		$request = NpcRequestPacket::create($packet->getNpcActorUniqueId(), $type, "", $index, $packet->getSceneName());
		(new DataPacketReceiveEvent($player->getNetworkSession(), $request))->call();
	}
}
