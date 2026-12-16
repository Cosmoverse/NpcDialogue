<?php

declare(strict_types=1);

namespace npcdialogue\test;

use Closure;
use cosmicpe\npcdialogue\dialogue\NpcDialogue;
use cosmicpe\npcdialogue\dialogue\SimpleNpcDialogueButton;
use cosmicpe\npcdialogue\dialogue\texture\DefaultNpcDialogueTexture;
use cosmicpe\npcdialogue\NpcDialogueBuilder;
use cosmicpe\npcdialogue\NpcDialogueException;
use cosmicpe\npcdialogue\NpcDialogueManager;
use cosmicpe\npcdialogue\player\PlayerInstance;
use Generator;
use Golem\TestCase;
use pocketmine\network\mcpe\protocol\types\AbilitiesLayer;
use pocketmine\network\mcpe\protocol\UpdateAbilitiesPacket;
use pocketmine\permission\DefaultPermissions;
use pocketmine\player\Player;
use ReflectionProperty;
use SOFe\AwaitGenerator\Await;
use SOFe\AwaitGenerator\Traverser;
use WeakReference;

final class NpcDialogueTest extends TestCase{

	// #1, #4, #5: opening is not closure; both dismissal and a terminal button close once.
	public function testSimpleDialogueLifecycle() : Generator{
		$player = (yield $this->golem())->player();
		$instance = $this->instance($player);
		$events = [];
		$dialogue = NpcDialogueBuilder::create()
			->addSimpleButton("Okay")
			->addSimpleButton("Whatever", static function() use(&$events) : void{ $events[] = "button"; })
			->setResponseListener(static function(Player $player, int $index) use(&$events) : void{ $events[] = $index; })
			->setCloseListener(static function() use(&$events) : void{ $events[] = "close"; })
			->build();
		NpcDialogueManager::send($player, $dialogue);
		$info = $instance->getCurrentDialogueInfo();
		$id = $info->actor_runtime_id;
		$instance->onDialogueClose($id);
		$instance->onDialogueReceive($id);
		yield $this->wait(12);
		$this->assertSame([], $events);
		$this->assertSame($dialogue, $instance->getCurrentDialogue());
		$instance->onDialogueClose($id);
		$instance->onDialogueClose($id);
		$this->assertSame(["close"], $events);
		$this->assertNull($instance->getCurrentDialogue());

		NpcDialogueManager::send($player, $dialogue);
		$info = $instance->getCurrentDialogueInfo();
		$this->assertTrue($id !== $info->actor_runtime_id);
		$instance->onDialogueReceive($info->actor_runtime_id);
		$instance->onDialogueRespond($info->actor_runtime_id, $info->scene, 1);
		$instance->onDialogueRespond($info->actor_runtime_id, $info->scene, 1);
		$instance->onDialogueClose($info->actor_runtime_id);
		$this->assertSame(["close", "button", 1, "close"], $events);
		$this->assertNull(NpcDialogueManager::remove($player));
	}

	public function testOpenListener() : Generator{
		$player = (yield $this->golem())->player();
		$instance = $this->instance($player);
		$opened = [];
		$builder = NpcDialogueBuilder::create();
		foreach(["First", "Second", "Third"] as $name){
			$builder->setName($name)->setOpenListener(function(Player $recipient) use($player, $name, &$opened) : void{
				$this->assertSame($player, $recipient);
				$this->assertSame(1, func_num_args());
				$opened[] = $name;
			});
			NpcDialogueManager::send($player, $builder->build());
			$id = $instance->getCurrentDialogueInfo()->actor_runtime_id;
			$expected = $opened;
			$instance->onDialogueReceive($id + 1);
			$this->assertSame($expected, $opened);
			if($name === "Second"){
				$instance->onDialogueClose($id);
			}
			$instance->onDialogueReceive($id);
			$expected[] = $name;
			$this->assertSame($expected, $opened);
			$instance->onDialogueReceive($id);
			$this->assertSame($expected, $opened);
			if($name === "Third"){
				$instance->onDialogueClose($id);
				$this->assertSame($expected, $opened);
			}
		}
		$this->assertSame(["First", "Second", "Third"], $opened);
		NpcDialogueManager::remove($player);
		$instance->onDialogueReceive($id);
		$this->assertSame(3, count($opened));
	}

	public function testRequestEvents() : Generator{
		$player = (yield $this->golem())->player();
		$instance = $this->instance($player);
		$events = [];
		$resume = null;
		Await::f2c(static function() use($player, &$events, &$resume) : Generator{
			$traverser = new Traverser(NpcDialogueManager::requestEvents($player, "NPC", "Choose", buttons: [
				"accept" => SimpleNpcDialogueButton::simple("Accept")
			]));
			while(yield from $traverser->next($event)){
				$events[] = $event;
				if($event[0] === NpcDialogue::EVENT_OPEN){
					yield from Await::promise(static function(Closure $resolve) use(&$resume) : void{ $resume = $resolve; });
				}
			}
		});
		$info = $instance->getCurrentDialogueInfo();
		$id = $info->actor_runtime_id;
		$this->assertSame([], $events);
		$instance->onDialogueReceive($id);
		$instance->onDialogueReceive($id);
		$this->assertSame([[NpcDialogue::EVENT_OPEN, null]], $events);
		$instance->onDialogueRespond($id, $info->scene, 0);
		$instance->onDialogueClose($id);
		$this->assertSame([[NpcDialogue::EVENT_OPEN, null]], $events);
		$resume();
		$this->assertSame([[NpcDialogue::EVENT_OPEN, null], [NpcDialogue::EVENT_RESPONSE, "accept"]], $events);
		$this->assertNull($instance->getCurrentDialogue());

		foreach([NpcDialogue::EVENT_CLOSE, NpcDialogue::EVENT_RESPONSE_INVALID] as $terminal){
			$events = [];
			Await::f2c(static function() use($player, &$events) : Generator{
				$events = yield from (new Traverser(NpcDialogueManager::requestEvents($player, "NPC", "Choose")))->collect();
			});
			$info = $instance->getCurrentDialogueInfo();
			$instance->onDialogueReceive($info->actor_runtime_id);
			if($terminal === NpcDialogue::EVENT_CLOSE){
				$instance->onDialogueClose($info->actor_runtime_id);
			}else{
				$instance->onDialogueRespond($info->actor_runtime_id, $info->scene, 2);
				$instance->onDialogueClose($info->actor_runtime_id);
			}
			$this->assertSame([[NpcDialogue::EVENT_OPEN, null], [$terminal, $terminal === NpcDialogue::EVENT_CLOSE ? null : 2]], $events);
		}
	}

	public function testRequestEventsDuringSend() : Generator{
		$player = (yield $this->golem())->player();
		$instance = $this->instance($player);
		foreach([false, true] as $reuse){
			$old_id = null;
			$builder = NpcDialogueBuilder::create()->setCloseListener(static function() use($instance, &$old_id) : void{
				$instance->onDialogueClose($old_id);
				$info = $instance->getCurrentDialogueInfo();
				$instance->onDialogueReceive($info->actor_runtime_id);
				$instance->onDialogueRespond($info->actor_runtime_id, $info->scene, 0);
				$instance->onDialogueClose($info->actor_runtime_id);
			});
			$first = $builder->build();
			NpcDialogueManager::send($player, $first);
			$old_id = $instance->getCurrentDialogueInfo()->actor_runtime_id;
			$instance->onDialogueReceive($old_id);
			$mapping = new \stdClass();
			$events = [];
			Await::f2c(static function() use($player, $reuse, $first, $mapping, &$events) : Generator{
				$events = yield from (new Traverser(NpcDialogueManager::requestEvents($player, "NPC", "", $reuse ? $first->texture : null, [
					SimpleNpcDialogueButton::simple("Next")
				], [$mapping])))->collect();
			});
			$this->assertSame([[NpcDialogue::EVENT_OPEN, null], [NpcDialogue::EVENT_RESPONSE, $mapping]], $events);
			$this->assertNull($instance->getCurrentDialogue());
		}
	}

	public function testRequestEventsInterrupt() : Generator{
		$player = (yield $this->golem())->player();
		$instance = $this->instance($player);
		$events = new Traverser(NpcDialogueManager::requestEvents($player, "NPC", "Choose", buttons: [SimpleNpcDialogueButton::simple("Accept")]));
		$opened = [];
		Await::f2c(static function() use($events, &$opened) : Generator{
			if(yield from $events->next($event)){
				$opened[] = $event;
			}
		});
		$info = $instance->getCurrentDialogueInfo();
		$instance->onDialogueReceive($info->actor_runtime_id);
		$this->assertSame([[NpcDialogue::EVENT_OPEN, null]], $opened);
		$instance->onDialogueRespond($info->actor_runtime_id, $info->scene, 0);
		$instance->onDialogueClose($info->actor_runtime_id);
		$this->assertNull(yield from $events->interrupt());
		$this->assertSame(false, yield from $events->next($event));
		$this->assertNull($instance->getCurrentDialogue());
	}

	public function testRequestButtonCanReplaceDialogue() : Generator{
		$player = (yield $this->golem())->player();
		$instance = $this->instance($player);
		$next = NpcDialogueBuilder::create()->build();
		$events = [];
		Await::f2c(static function() use($player, $next, &$events) : Generator{
			$events[] = yield from NpcDialogueManager::request($player, "NPC", "Choose", buttons: [
				"next" => SimpleNpcDialogueButton::simple("Next", static function(Player $player) use($next, &$events) : void{
					NpcDialogueManager::send($player, $next);
					$events[] = "clicked";
				})
			]);
		});
		$info = $instance->getCurrentDialogueInfo();
		$instance->onDialogueReceive($info->actor_runtime_id);
		$instance->onDialogueRespond($info->actor_runtime_id, $info->scene, 0);
		$this->assertSame(["clicked", "next"], $events);
		$instance->onDialogueClose($info->actor_runtime_id);
		$this->assertSame($next, $instance->getCurrentDialogue());
		$info = $instance->getCurrentDialogueInfo();
		NpcDialogueManager::remove($player);
		$instance->onDialogueClose($info->actor_runtime_id);
	}

	public function testRequestSettlementAndRelease() : Generator{
		$player = (yield $this->golem())->player();
		$instance = $this->instance($player);
		foreach(["second", 42, NpcDialogueException::ERR_PLAYER_CLOSED, NpcDialogueException::ERR_PLAYER_RESPONSE_INVALID] as $expected){
			$results = [];
			$clicks = 0;
			$await = Await::f2c(static function() use($player, $expected, &$results, &$clicks) : Generator{
				try{
					$response = yield from NpcDialogueManager::request($player, "NPC", "Choose", buttons: [
						"first" => SimpleNpcDialogueButton::simple("First"),
						"second" => SimpleNpcDialogueButton::simple("Second", static function() use(&$clicks) : void{ ++$clicks; })
					], button_mapping: $expected === 42 ? [10, 42] : null);
					$results[] = ["response", $response];
				}catch(NpcDialogueException $e){
					$results[] = ["error", $e->getCode()];
				}
			});
			$reference = WeakReference::create($await);
			unset($await);
			$info = $instance->getCurrentDialogueInfo();
			$dialogue = $info->dialogue;
			$this->assertSame([], $results);
			$instance->onDialogueReceive($info->actor_runtime_id);
			if($expected === NpcDialogueException::ERR_PLAYER_CLOSED){
				$instance->onDialogueClose($info->actor_runtime_id);
			}else{
				$instance->onDialogueRespond($info->actor_runtime_id, $info->scene, $expected === NpcDialogueException::ERR_PLAYER_RESPONSE_INVALID ? 2 : 1);
			}
			$instance->onDialogueClose($info->actor_runtime_id);
			$responded = $expected === "second" || $expected === 42;
			$this->assertSame([[$responded ? "response" : "error", $expected]], $results);
			$this->assertSame($responded ? 1 : 0, $clicks);
			$this->assertNull($instance->getCurrentDialogue());
			// Keeping the old dialogue alive must not retain the completed coroutine.
			$this->assertNull($reference->get());
			unset($dialogue);
		}
	}

	// 6383683: a response to an outdated version must not reach the replacement.
	public function testNavigation() : Generator{
		$player = (yield $this->golem())->player();
		$instance = $this->instance($player);
		$texture = new DefaultNpcDialogueTexture(DefaultNpcDialogueTexture::TEXTURE_NPC_10);
		foreach([false, true] as $open_first){
			$results = [];
			Await::f2c(static function() use($player, $texture, &$results) : Generator{
				foreach(["First", "Second"] as $page){
					$results[] = yield from NpcDialogueManager::request($player, $page, "Choose", $texture, [$page => SimpleNpcDialogueButton::simple("Next")]);
				}
			});
			$first = $instance->getCurrentDialogueInfo();
			$id = $first->actor_runtime_id;
			$scene = $first->scene;
			$instance->onDialogueReceive($id);
			$instance->onDialogueRespond($id, $scene, 0);
			$second = $instance->getCurrentDialogueInfo();
			$this->assertSame(["First"], $results);
			$this->assertSame($id, $second->actor_runtime_id);
			$this->assertTrue($scene !== $second->scene);
			$this->assertSame("Second", $second->dialogue->name);
			if($open_first){
				$instance->onDialogueReceive($id);
				$instance->onDialogueClose($id);
			}else{
				$instance->onDialogueClose($id);
				$instance->onDialogueReceive($id);
				yield $this->wait(12);
				$this->assertSame($second, $instance->getCurrentDialogueInfo());
			}
			$instance->onDialogueRespond($id, $scene, 0);
			$this->assertSame(["First"], $results);
			$instance->onDialogueRespond($id, $second->scene, 0);
			$this->assertSame(["First", "Second"], $results);
			$this->assertNull($instance->getCurrentDialogue());
			$instance->onDialogueClose($id);
		}
	}

	public function testCloseListenerCanOpenAnotherDialogue() : Generator{
		$player = (yield $this->golem())->player();
		$instance = $this->instance($player);
		$next = NpcDialogueBuilder::create()->build();
		$first = NpcDialogueBuilder::create()->setCloseListener(static function(Player $player) use($next) : void{
			NpcDialogueManager::send($player, $next);
		})->build();
		NpcDialogueManager::send($player, $first);
		$id = $instance->getCurrentDialogueInfo()->actor_runtime_id;
		$instance->onDialogueReceive($id);
		$instance->onDialogueClose($id);
		$this->assertSame($next, $instance->getCurrentDialogue());
		$this->assertTrue($id !== $instance->getCurrentDialogueInfo()->actor_runtime_id);
		$this->assertSame($next, NpcDialogueManager::remove($player));
	}

	public function testRapidReplacement() : Generator{
		$player = (yield $this->golem())->player();
		$instance = $this->instance($player);
		$closed = [];
		$first = NpcDialogueBuilder::create()->setCloseListener(static function() use(&$closed) : void{ $closed[] = "first"; })->build();
		$second = NpcDialogueBuilder::create()->setCloseListener(static function() use(&$closed) : void{ $closed[] = "second"; })->build();
		$last = NpcDialogueBuilder::create()->setCloseListener(static function() use(&$closed) : void{ $closed[] = "last"; })->build();
		NpcDialogueManager::send($player, $first);
		$id = $instance->getCurrentDialogueInfo()->actor_runtime_id;
		$instance->onDialogueReceive($id);
		NpcDialogueManager::send($player, $second);
		NpcDialogueManager::send($player, $last);
		$this->assertSame(["first", "second"], $closed);
		$this->assertNull($instance->getCurrentDialogue());
		$instance->onDialogueClose($id);
		$this->assertSame($last, $instance->getCurrentDialogue());
		$info = $instance->getCurrentDialogueInfo();
		$this->assertTrue($id !== $info->actor_runtime_id);
		$instance->onDialogueReceive($info->actor_runtime_id);
		$instance->onDialogueClose($id);
		$this->assertSame($last, $instance->getCurrentDialogue());
		$this->assertSame($last, NpcDialogueManager::remove($player));
		$instance->onDialogueClose($info->actor_runtime_id);
		$this->assertSame(["first", "second", "last"], $closed);
		$this->assertNull($instance->getCurrentDialogue());
	}

	public function testReplacementAfterRemovalTimeout() : Generator{
		$player = (yield $this->golem())->player();
		$instance = $this->instance($player);
		$first = NpcDialogueBuilder::create()->build();
		$second = NpcDialogueBuilder::create()->build();
		NpcDialogueManager::send($player, $first);
		$id = $instance->getCurrentDialogueInfo()->actor_runtime_id;
		NpcDialogueManager::send($player, $second);
		$this->assertNull($instance->getCurrentDialogue());
		yield $this->waitUntil(fn() : bool => $instance->getCurrentDialogue() === $second, description: "queued dialogue after timeout");
		$info = $instance->getCurrentDialogueInfo();
		$this->assertTrue($id !== $info->actor_runtime_id);
		$instance->onDialogueReceive($info->actor_runtime_id);
		$instance->onDialogueClose($id);
		$this->assertSame($second, $instance->getCurrentDialogue());
		$this->assertSame($second, NpcDialogueManager::remove($player));
	}

	public function testReuseTimeoutPreservesRequest() : Generator{
		$player = (yield $this->golem())->player();
		$instance = $this->instance($player);
		$first = NpcDialogueBuilder::create()->build();
		NpcDialogueManager::send($player, $first);
		$id = $instance->getCurrentDialogueInfo()->actor_runtime_id;
		$instance->onDialogueReceive($id);
		$results = [];
		Await::f2c(static function() use($player, $first, &$results) : Generator{
			$results[] = yield from NpcDialogueManager::request($player, "Next", "", $first->texture, [SimpleNpcDialogueButton::simple("OK")]);
		});
		$dialogue = $instance->getCurrentDialogue();
		$this->assertSame($id, $instance->getCurrentDialogueInfo()->actor_runtime_id);
		$instance->onDialogueReceive($id);
		yield $this->wait(12);
		$info = $instance->getCurrentDialogueInfo();
		$this->assertSame($id, $info->actor_runtime_id);
		$this->assertSame($dialogue, $info->dialogue);
		$this->assertSame([], $results);
		$instance->onDialogueRespond($id, $info->scene, 0);
		$this->assertSame([0], $results);
		$this->assertNull($instance->getCurrentDialogue());
	}

	// 0fddc5d: a disconnect must unregister the player before resuming requests.
	public function testDisconnectRejectsRequests() : Generator{
		foreach([false, true] as $queued){
			$golem = yield $this->golem();
			$player = $golem->player();
			if($queued){
				NpcDialogueManager::send($player, NpcDialogueBuilder::create()->build());
			}
			$errors = [];
			Await::f2c(static function() use($player, &$errors) : Generator{
				for($i = 0; $i < 2; ++$i){
					try{
						yield from NpcDialogueManager::request($player, "NPC", "");
					}catch(NpcDialogueException $e){
						$errors[] = $e->getCode();
					}
				}
			});
			$this->assertSame([], $errors);
			$golem->quit();
			$this->assertSame([NpcDialogueException::ERR_PLAYER_DISCONNECTED, NpcDialogueException::ERR_PLAYER_DISCONNECTED], $errors);
			$this->assertNull(NpcDialogueManager::remove($player));
		}
	}

	// #2 and 49406a3: exercise real server compatibility for every texture type as an operator.
	public function testOperatorTextures() : Generator{
		$golem = yield $this->golem();
		$golem->op();
		$player = $golem->player();
		$this->assertTrue($player->hasPermission(DefaultPermissions::ROOT_OPERATOR));
		$instance = $this->instance($player);
		$builder = NpcDialogueBuilder::create();
		foreach([
			$builder->build(),
			$builder->setEntityNpcTexture("minecraft:bee")->build(),
			$builder->setSkinNpcTexture($player->getSkin())->build()
		] as $dialogue){
			NpcDialogueManager::send($player, $dialogue);
			$this->assertSame($dialogue, $instance->getCurrentDialogue());
			$info = $instance->getCurrentDialogueInfo();
			$instance->onDialogueReceive($info->actor_runtime_id);
			$this->assertSame($dialogue, NpcDialogueManager::remove($player));
			$instance->onDialogueClose($info->actor_runtime_id);
			$this->assertTrue($golem->isOnline());
		}
	}

	public function testOperatorAbilityLifecycle() : Generator{
		$golem = (yield $this->golem())->op();
		$player = $golem->player();
		$instance = $this->instance($player);
		$operator = static function() use($golem) : bool{
			$packets = $golem->packets(UpdateAbilitiesPacket::class);
			return $packets[array_key_last($packets)]->getData()->getAbilityLayers()[0]->getBoolAbilities()[AbilitiesLayer::ABILITY_OPERATOR];
		};

		$dialogue = NpcDialogueBuilder::create()->build();
		NpcDialogueManager::send($player, $dialogue);
		$id = $instance->getCurrentDialogueInfo()->actor_runtime_id;
		$instance->onDialogueReceive($id);
		$this->assertSame(false, $operator());
		$this->assertTrue($player->hasPermission(DefaultPermissions::ROOT_OPERATOR));
		$player->getNetworkSession()->syncAbilities($player);
		$this->assertSame(false, $operator());

		NpcDialogueManager::send($player, $dialogue);
		$instance->onDialogueClose($id);
		$instance->onDialogueReceive($id);
		$this->assertSame(false, $operator());

		NpcDialogueManager::send($player, NpcDialogueBuilder::create()->build());
		$this->assertSame(false, $operator());
		$instance->onDialogueClose($id);
		$id = $instance->getCurrentDialogueInfo()->actor_runtime_id;
		$instance->onDialogueReceive($id);
		$this->assertSame(false, $operator());
		$instance->onDialogueClose($id);
		$this->assertSame(true, $operator());

		NpcDialogueManager::send($player, $dialogue);
		$this->assertSame(false, $operator());
		NpcDialogueManager::remove($player);
		$this->assertSame(false, $operator());
		yield $this->wait(10);
		$this->assertSame(true, $operator());
	}

	private function instance(Player $player) : PlayerInstance{
		return (new ReflectionProperty(NpcDialogueManager::class, "manager"))->getValue()->getPlayer($player);
	}
}
