<?php

declare(strict_types=1);

namespace cosmicpe\npcdialogue;

use BadMethodCallException;
use Closure;
use cosmicpe\npcdialogue\dialogue\NpcDialogue;
use cosmicpe\npcdialogue\dialogue\NpcDialogueButton;
use cosmicpe\npcdialogue\dialogue\SimpleNpcDialogue;
use cosmicpe\npcdialogue\dialogue\texture\DefaultNpcDialogueTexture;
use cosmicpe\npcdialogue\dialogue\texture\NpcDialogueTexture;
use Generator;
use Logger;
use pocketmine\entity\Entity;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\player\PlayerLoginEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\plugin\PluginDisableEvent;
use pocketmine\event\RegisteredListener;
use pocketmine\event\server\DataPacketDecodeEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\NetworkBroadcastUtils;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\NpcDialoguePacket;
use pocketmine\network\mcpe\protocol\NpcRequestPacket;
use pocketmine\network\mcpe\protocol\RemoveActorPacket;
use pocketmine\network\mcpe\protocol\types\AbilitiesData;
use pocketmine\network\mcpe\protocol\types\AbilitiesLayer;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\UpdateAbilitiesPacket;
use pocketmine\permission\DefaultPermissions;
use pocketmine\player\Player;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\snooze\SleeperNotifier;
use PrefixedLogger;
use ReflectionClass;
use RuntimeException;
use SOFe\AwaitGenerator\Await;
use SOFe\AwaitGenerator\Channel;
use function array_diff_key;
use function array_flip;
use function array_map;
use function array_push;
use function array_shift;
use function array_slice;
use function assert;
use function count;
use function hrtime;
use function intdiv;
use function is_array;
use function is_string;
use function json_encode;
use function sprintf;
use function str_increment;
use function strtolower;
use function substr;
use const JSON_THROW_ON_ERROR;

/**
 * @phpstan-type State Generator<int, list<array{Player, NpcDialogue, NpcDialogue::EVENT_*, mixed}>, array{self::STATE_*, ...}, void>
 */
final class NpcDialogueManager{

	private const int STATE_EOT_SCHEDULE = 0;
	private const int STATE_EOT_DRAIN = 1;
	private const int STATE_ENQUEUE = 2;
	private const int STATE_SEND_ACTOR = 3;
	private const int STATE_ADVANCE_DIALOGUE = 4;
	private const int STATE_SEND_DIALOGUE = 5;
	private const int STATE_CLIENT_OPEN_ACK = 6;
	private const int STATE_CLIENT_RESPOND = 7;
	private const int STATE_CLIENT_CLOSE = 8;
	private const int STATE_CLIENT_CLOSE_ACK_FOR_REPLACE = 9;
	private const int STATE_SERVER_CLOSE = 10;
	private const int STATE_FINALIZE_CLOSE = 11;
	private const int STATE_DEQUEUE = 12;
	private const int STATE_TERMINATE = 13;

	private static ?self $instance = null;

	/**
	 * @param self::STATE_* $state
	 * @return string
	 */
	private static function stateToString(int $state) : string{
		static $names = array_map(static fn($e) => strtolower(substr($e, 6)), array_flip((new ReflectionClass(self::class))->getConstants()));
		return $names[$state];
	}

	public static function isRegistered() : bool{
		return self::$instance !== null;
	}

	public static function register(Plugin $plugin, bool $replace = false, bool $debug = false) : void{
		$replace || self::$instance === null || throw new BadMethodCallException("NpcDialogue is already registered");
		self::$instance?->destroy();
		self::$instance = new self($plugin, $debug);
	}

	public static function send(Player $player, NpcDialogue $dialogue) : void{
		self::$instance !== null || throw new BadMethodCallException("NpcDialogue is not registered");
		if(!isset(self::$instance->states[$id = $player->getId()])){
			$dialogue->onEvent($player, NpcDialogue::EVENT_CLOSE, [NpcDialogueException::ERR_PLAYER_DISCONNECTED, "player disconnected before dialogue could be sent"]);
		}else{
			self::$instance->resume($id, self::STATE_ENQUEUE, [$dialogue]);
		}
	}

	/**
	 * Schedule a callback until the player is ready to accept dialogues. Effectively, this waits whether the player
	 * is no longer viewing a dialogue nor has any pending to be sent. Callback may execute early with a `false` if the
	 * player disconncted.
	 *
	 * @param Closure(bool) : void $callback
	 */
	public static function onReady(Player $player, Closure $callback) : void{
		self::$instance !== null || throw new BadMethodCallException("NpcDialogue is not registered");
		if(!isset(self::$instance->states[$id = $player->getId()])){
			$callback(false);
		}else{
			self::$instance->ready($id, $callback);
		}
	}

	/**
	 * Removes a dialogue the player is currently viewing, and returns the removed dialogue.
	 *
	 * @param Player $player
	 * @param array{int, string}|null $identifier
	 * @return NpcDialogue|null
	 */
	public static function remove(Player $player, ?array $identifier = null) : ?NpcDialogue{
		self::$instance !== null || throw new BadMethodCallException("NpcDialogue is not registered");
		if(!isset(self::$instance->dialogues[$player->getId()])){
			return null;
		}
		$found = null;
		$data = [$identifier[0] ?? null, $identifier[1] ?? null, NpcDialogueException::ERR_SERVER_CLOSED, "requested by plugin"];
		foreach(self::$instance->resume($player->getId(), self::STATE_SERVER_CLOSE, $data) as [, $dialogue, $event, ]){
			if($event === NpcDialogue::EVENT_CLOSE){
				$found = $dialogue;
			}
		}
		return $found;
	}

	/**
	 * Like {@see self::request()}, but uses await-generator style syntax.
	 *
	 * @template TKey of string|int
	 * @template TResponseType of mixed
	 * @param Player $player
	 * @param string $name
	 * @param string $text
	 * @param NpcDialogueTexture|null $texture
	 * @param array<TKey, NpcDialogueButton> $buttons
	 * @param list<TResponseType>|null $button_mapping When not null, uses this map to retrieve value rather than returning raw button index.
	 * @return Generator<mixed, Await::RESOLVE|Await::REJECT|Await::ONCE, mixed, ($button_mapping is null ? TKey : TResponseType)>
	 */
	public static function request(Player $player, string $name, string $text, ?NpcDialogueTexture $texture = null, array $buttons = [], ?array $button_mapping = null) : Generator{
		$texture ??= new DefaultNpcDialogueTexture(DefaultNpcDialogueTexture::TEXTURE_NPC_10);
		$channel = new Channel();
		$dialogue = new SimpleNpcDialogue($name, $text, $texture, $buttons, static function(Player $player, int $id, mixed $data) use(&$channel) : void{ $channel?->sendWithoutWait([$id, $data]); });
		$dialogue_id = null;
		try{
			self::send($player, $dialogue);
			[$id, $data] = yield from $channel->receive();
			if($id === NpcDialogue::EVENT_OPEN){
				$dialogue_id = $data;
				[$id, $data] = yield from $channel->receive();
			}
			$channel = null;
			$dialogue_id = null;
			if($id === NpcDialogue::EVENT_RESPONSE){
				return $button_mapping !== null ? $button_mapping[$data] : $data;
			}
			assert($id === NpcDialogue::EVENT_CLOSE);
			throw new NpcDialogueException($data[1], $data[0]);
		}finally{
			$channel = null;
			if($dialogue_id !== null){
				self::remove($player, $dialogue_id);
			}
		}
	}

	/**
	 * Like {@see self::onReady()}, but uses await-generator style syntax.
	 *
	 * @param Player $player
	 * @return Generator<mixed, Await::RESOLVE|Await::REJECT|Await::ONCE, mixed, bool>
	 */
	public static function wait(Player $player) : Generator{
		return yield from Await::promise(static fn($resolve) => self::onReady($player, $resolve));
	}

	readonly private int $eot_notifier_id;
	readonly private SleeperNotifier $eot_notifier;

	/** @var list<RegisteredListener> */
	readonly private array $registered_listeners;

	/** @var array<int, int> */
	private array $eot_operations = [];

	/** @var array<int, State> */
	private array $states = [];

	/** @var array<int, list<Closure(bool) : void>> */
	private array $waiters = [];

	/** @var array<int, NpcDialogue> */
	private(set) array $dialogues = [];

	private function __construct(Plugin $plugin, bool $debug){
		$server = Server::getInstance();
		$sleeper = $server->getTickSleeper();
		$entry = $sleeper->addNotifier(function() : void{
			$operations = $this->eot_operations;
			$this->eot_operations = [];
			foreach($operations as $id){
				$this->resume($id, self::STATE_EOT_DRAIN);
			}
		});
		$this->eot_notifier_id = $entry->getNotifierId();
		$this->eot_notifier = $entry->createNotifier();
		$debugger = $debug ? new PrefixedLogger($plugin->getLogger(), "NpcDialogue") : null;

		$manager = $server->getPluginManager();
		$this->registered_listeners = [
			$manager->registerEvent(PlayerLoginEvent::class, fn(PlayerLoginEvent $event) => $this->attach($event->getPlayer(), $debugger), EventPriority::MONITOR, $plugin),
			$manager->registerEvent(PlayerQuitEvent::class, fn(PlayerQuitEvent $event) => $this->detatchId(
				$event->getPlayer()->getId(), NpcDialogueException::ERR_PLAYER_DISCONNECTED, "player disconnected while viewing dialogue",
				NpcDialogueException::ERR_PLAYER_DISCONNECTED, "player disconnected before dialogue could be sent"
			), EventPriority::MONITOR, $plugin),
			$manager->registerEvent(PluginDisableEvent::class, function(PluginDisableEvent $event) use($plugin) : void{
				if($event->getPlugin() === $plugin){
					$this->destroy();
				}
			}, EventPriority::MONITOR, $plugin),
			$manager->registerEvent(DataPacketDecodeEvent::class, function(DataPacketDecodeEvent $event) : void{
				if(
					$event->getPacketId() === NpcRequestPacket::NETWORK_ID &&
					// no need to decode this packet if this player is not on dialogue screen
					isset($this->dialogues[$event->getOrigin()->getPlayer()?->getId() ?? -1])
				){
					$event->uncancel();
				}
			}, EventPriority::NORMAL, $plugin, true),
			$manager->registerEvent(DataPacketReceiveEvent::class, function(DataPacketReceiveEvent $event) : void{
				$packet = $event->getPacket();
				if(!($packet instanceof NpcRequestPacket)){
					return;
				}
				$player = $event->getOrigin()->getPlayer();
				if($player === null || !isset($this->dialogues[$id = $player->getId()])){
					return;
				}
				if($packet->requestType === NpcRequestPacket::REQUEST_EXECUTE_ACTION){
					$this->resume($id, self::STATE_CLIENT_RESPOND, [$packet->actorRuntimeId, $packet->sceneName, $packet->actionIndex]);
				}elseif($packet->requestType === NpcRequestPacket::REQUEST_EXECUTE_OPENING_COMMANDS){
					$this->resume($id, self::STATE_CLIENT_OPEN_ACK, [$packet->actorRuntimeId, $packet->sceneName]);
				}elseif($packet->requestType === NpcRequestPacket::REQUEST_EXECUTE_CLOSING_COMMANDS){
					$this->resume($id, self::STATE_CLIENT_CLOSE, [$packet->actorRuntimeId, $packet->sceneName]);
				}
			}, EventPriority::MONITOR, $plugin),
			$manager->registerEvent(DataPacketSendEvent::class, function(DataPacketSendEvent $event) : void{
				static $processing = false;
				if($processing || $this->dialogues === []){
					return;
				}
				$packets = $event->getPackets();
				$targets = $event->getTargets();
				$remove = [];
				foreach($packets as $packet_index => $packet){
					if(!($packet instanceof UpdateAbilitiesPacket)){
						continue;
					}
					foreach($targets as $id => $target){
						$player = $target->getPlayer();
						if($player === null || !isset($this->dialogues[$player->getId()])){
							continue;
						}
						$data = $packet->getData();
						$ability_layers = $data->getAbilityLayers();
						$modified = false;
						foreach($ability_layers as $index => $layer){
							$abilities = $layer->getBoolAbilities();
							if($abilities[AbilitiesLayer::ABILITY_OPERATOR] ?? false){
								$modified = true;
								$abilities[AbilitiesLayer::ABILITY_OPERATOR] = false;
								$ability_layers[$index] = new AbilitiesLayer($layer->getLayerId(), $abilities, $layer->getFlySpeed(), $layer->getVerticalFlySpeed(), $layer->getWalkSpeed());
							}
						}
						if(!$modified){
							continue;
						}
						$remove[$id][$packet_index] = UpdateAbilitiesPacket::create(new AbilitiesData($data->getCommandPermission(), $data->getPlayerPermission(), $data->getTargetActorUniqueId(), $ability_layers));
					}
				}
				if($remove === []){
					return;
				}
				$event->cancel();
				$processing = true;
				foreach($remove as $id => $replacements){
					foreach($packets as $index => $packet){
						$targets[$id]->sendDataPacket($replacements[$index] ?? $packet);
					}
				}
				$new_targets = array_diff_key($targets, $remove);
				if($new_targets !== []){
					NetworkBroadcastUtils::broadcastPackets(array_map(
						static fn(NetworkSession $session) : Player => $session->getPlayer() ?? throw new RuntimeException("Expected connected player"),
						$new_targets
					), $packets);
				}
				$processing = false;
			}, EventPriority::MONITOR, $plugin)
		];

		foreach($server->getOnlinePlayers() as $player){
			$this->attach($player, $debugger);
		}
	}

	private function attach(Player $player, ?Logger $debugger) : void{
		$id = $player->getId();
		$this->states[$id] = $this->run($id, $player, $debugger !== null ? new PrefixedLogger($debugger, $player->getName()) : null);
	}

	/**
	 * @param int $id
	 * @param NpcDialogueException::* $errno_viewing
	 * @param string $errstr_viewing
	 * @param NpcDialogueException::* $errno_queued
	 * @param string $errstr_queued
	 */
	private function detatchId(int $id, int $errno_viewing, string $errstr_viewing, int $errno_queued, string $errstr_queued) : void{
		// ideally always valid(), but can be invalid if exception was thrown in/by generator
		$pending = $this->states[$id]->valid() ? $this->states[$id]->send([self::STATE_TERMINATE, $errno_viewing, $errstr_viewing, $errno_queued, $errstr_queued]) : [];
		$waiters = $this->waiters[$id] ?? [];
		unset($this->states[$id], $this->dialogues[$id], $this->eot_operations[$id], $this->waiters[$id]);
		foreach($pending as [$player, $dialogue, $event_id, $event_data]){
			$dialogue->onEvent($player, $event_id, $event_data);
		}
		foreach($waiters as $cb){
			$cb(false);
		}
	}

	private function destroy() : void{
		foreach($this->states as $id => $_){
			$this->detatchId($id, NpcDialogueException::ERR_SERVER_CLOSED, "manager destroyed", NpcDialogueException::ERR_SERVER_CLOSED, "manager destroyed");
		}
		foreach($this->waiters as $cbs){
			foreach($cbs as $cb){
				$cb(false);
			}
		}
		$this->waiters = [];
		$manager = HandlerListManager::global();
		foreach($this->registered_listeners as $listener){
			$manager->unregisterAll($listener);
		}
		Server::getInstance()->getTickSleeper()->removeNotifier($this->eot_notifier_id);
	}

	/**
	 * @param int $id
	 * @param self::STATE_* $state
	 * @param list<mixed> $data
	 * @return list<array{Player, NpcDialogue, NpcDialogue::EVENT_*, mixed}>
	 */
	private function resume(int $id, int $state, array $data = []) : array{
		$pending = $this->states[$id]->send([$state, ...$data]);
		foreach($pending as [$player, $dialogue, $event_id, $event_data]){
			assert($player instanceof Player);
			assert($dialogue instanceof NpcDialogue);
			$dialogue->onEvent($player, $event_id, $event_data);
		}
		if(isset($this->waiters[$id]) && !isset($this->dialogues[$id])){
			$waiters = $this->waiters[$id];
			unset($this->waiters[$id]);
			foreach($waiters as $cb){
				$cb(true);
			}
		}
		return $pending;
	}

	/** @param Closure(bool) : void $callback */
	private function ready(int $id, Closure $callback) : void{
		if(isset($this->dialogues[$id])){
			$this->waiters[$id][] = $callback;
		}else{
			$callback(isset($this->states[$id]));
		}
	}

	/**
	 * @param int $id
	 * @param Player $player
	 * @param Logger|null $debugger
	 * @return Generator<int, list<array{Player, NpcDialogue, NpcDialogue::EVENT_*, mixed}>, array{self::STATE_*, ...}, void>
	 */
	private function run(int $id, Player $player, ?Logger $debugger) : Generator{
		$session = $player->getNetworkSession();
		$sent_at = -1;
		$npc_actor_id = -1;
		$scene = "0";
		$expect = null;
		$next = null;
		$terminating = false;
		$events = [];
		$translate = [];
		$eot_operations = [];
		$states = [yield []];
		$next_close_reason = null;
		while(true){
			if(($cur = array_shift($states)) === null){ // no more ops to execute so broadcast collected events
				$states[] = yield $events;
				$events = [];
				if($terminating){
					break;
				}
				continue;
			}
			$op = $cur[0];
			$data = array_slice($cur, 1);
			if(isset($translate[$op])){
				$outdatd_op = $op;
				[$op, $extra_data] = $translate[$op];
				unset($translate[$outdatd_op]);
				array_push($data, ...$extra_data);
			}
			assert(is_array($data));
			$debugger?->debug("Executing op=" . self::stateToString($op));
			switch($op){
				case self::STATE_EOT_SCHEDULE:
					array_push($eot_operations, ...$data);
					$wakeup = $this->eot_operations === [];
					$this->eot_operations[$id] = $id;
					if($wakeup){
						$this->eot_notifier->wakeupSleeper();
					}
					break;
				case self::STATE_EOT_DRAIN:
					array_push($states, ...$eot_operations);
					$eot_operations = [];
					break;
				case self::STATE_ENQUEUE:
					$dialogue = $data[0];
					assert($dialogue instanceof NpcDialogue);
					if(!isset($this->dialogues[$id])){ // not viewing dialogue rn so create actor and send dialogue
						$debugger?->debug("Attaching a fresh dialogue");
						$states[] = [self::STATE_SEND_ACTOR, Entity::nextRuntimeId(), $dialogue];
						$states[] = [self::STATE_ADVANCE_DIALOGUE, $dialogue];
						$states[] = [self::STATE_SEND_DIALOGUE];
					}elseif($this->dialogues[$id]->texture !== $dialogue->texture){ // viewing dialogue with different texture so close it, wait for ack, then send $dialogue
						$states[] = [self::STATE_SERVER_CLOSE, $npc_actor_id, $scene, NpcDialogueException::ERR_DIALOGUE_REPLACED, "server sent another dialogue"];
						if($next !== null){
							$debugger?->debug("Forcefully dropping a queued fresh dialogue");
							$events[] = [$player, $next, NpcDialogue::EVENT_CLOSE, [NpcDialogueException::ERR_DIALOGUE_REPLACED, "server sent another dialogue before this one could be sent"]];
						}
						$next = $dialogue;
					}elseif($expect !== self::STATE_CLIENT_OPEN_ACK && !isset($translate[self::STATE_CLIENT_CLOSE])){ // viewing dialogue with same texture, so reuse it
						$debugger?->debug("Replacing an existing dialogue");
						$states[] = [self::STATE_ADVANCE_DIALOGUE, $dialogue];
						$states[] = [self::STATE_SEND_DIALOGUE];
					}else{ // viewing dialogue with same texture but we are already sent a replacement and have not received ack
						$debugger?->debug("Replacing an existing dialogue after ack from previous replacement");
						if($next !== null){
							$debugger?->debug("Forcefully dropping a queued replacement dialogue");
							$events[] = [$player, $next, NpcDialogue::EVENT_CLOSE, [NpcDialogueException::ERR_DIALOGUE_REPLACED, "server sent another dialgoue immdiately after, performing fire-and-forget rendering"]];
							// fire-and-forget rendering - this smoothens updates when sending at high frequency. this
							// will drop interactions on this intermediate dialogue due to 'expected dialogue<235, x>>
							// but received <client_respond, dialogue<235, x-1>>' but this is intended and safe.
							$expect = self::STATE_CLIENT_OPEN_ACK;
							$states[] = [self::STATE_ADVANCE_DIALOGUE, $next];
							$states[] = [self::STATE_SEND_DIALOGUE];
						}
						$next = $dialogue;
					}
					$dialogue = null;
					break;
				case self::STATE_SEND_ACTOR:
					[$npc_actor_id, $dialogue] = $data;
					assert($dialogue instanceof NpcDialogue);
					$metadata = new EntityMetadataCollection();
					$metadata->setGenericFlag(EntityMetadataFlags::IMMOBILE, true);
					$metadata->setByte(EntityMetadataProperties::HAS_NPC_COMPONENT, 1);
					foreach($dialogue->texture->apply($npc_actor_id, $metadata, new Vector3(0.0, -2.0, 0.0)) as $packet){
						$session->sendDataPacket($packet);
					}
					break;
				case self::STATE_ADVANCE_DIALOGUE:
					$dialogue = $data[0];
					$scene = str_increment($scene);
					assert(is_string($scene));
					assert($dialogue instanceof NpcDialogue);
					$next_close_reason = [NpcDialogueException::ERR_PLAYER_CLOSED, "client close"];
					if(!isset($this->dialogues[$id])){
						$expect = self::STATE_CLIENT_OPEN_ACK;
					}else{
						$expect = self::STATE_CLIENT_CLOSE_ACK_FOR_REPLACE;
						$translate[self::STATE_CLIENT_CLOSE] = [$expect, [$this->dialogues[$id]]];
					}
					$this->dialogues[$id] = $dialogue;
					break;
				case self::STATE_SEND_DIALOGUE:
					$dialogue = $this->dialogues[$id];
					if($player->hasPermission(DefaultPermissions::ROOT_OPERATOR)){
						$session->syncAbilities($player);
					}
					$session->sendDataPacket(NpcDialoguePacket::create(
						$npc_actor_id,
						NpcDialoguePacket::ACTION_OPEN,
						$dialogue->text,
						$scene,
						$dialogue->name,
						json_encode(array_map(static fn(NpcDialogueButton $button) : array => [
							"button_name" => $button->name,
							"text" => $button->text,
							"data" => $button->data,
							"mode" => $button->mode,
							"type" => $button->type
						], $dialogue->buttons), JSON_THROW_ON_ERROR)
					));
					$sent_at = hrtime(true);
					$dialogue = null;
					break;
				case self::STATE_CLIENT_OPEN_ACK:
					if($data[0] !== $npc_actor_id || $data[1] !== $scene){
						$debugger?->debug(sprintf("Ignoring an open ACK, expected dialogue<%d, %s> but received dialogue<%d, %s>", $npc_actor_id, $scene, $data[0], $data[1]));
						break;
					}
					if($op !== $expect){
						$states[] = [self::STATE_SERVER_CLOSE, $npc_actor_id, $scene, NpcDialogueException::ERR_SERVER_CLOSED, "out-of-state open ACK"];
					}else{
						$debugger?->debug(sprintf("Opened dialogue<%d, %s> %dms after being sent", $npc_actor_id, $scene, intdiv(hrtime(true) - $sent_at, 1_000_000)));
						$expect = self::STATE_CLIENT_RESPOND;
						$events[] = [$player, $this->dialogues[$id], NpcDialogue::EVENT_OPEN, [$npc_actor_id, $scene]];
						$states[] = [self::STATE_DEQUEUE];
					}
					break;
				case self::STATE_CLIENT_RESPOND:
					if($op !== $expect){
						// this path is never reached in vanilla but if a custom client does invoke this path, we can
						// safely ignore without attempting a server-side close.
						$debugger?->debug(sprintf("Ignoring a response, expected %s but received %s", $expect !== null ? self::stateToString($expect) : "NULL", self::stateToString($op)));
					}elseif($data[0] !== $npc_actor_id || $data[1] !== $scene){
						$reason = sprintf("expected dialogue<%d, %s> but received dialogue<%d, %s>", $npc_actor_id, $scene, $data[0], $data[1]);
						$states[] = [self::STATE_SERVER_CLOSE, $npc_actor_id, $scene, NpcDialogueException::ERR_SERVER_CLOSED, $reason];
					}elseif(!isset($this->dialogues[$id]->buttons[$index = $data[2]])){
						$expect = null;
						$reason = "expected button ID in [0, " . (count($this->dialogues[$id]->buttons) - 1) . "] but received {$index})";
						$states[] = [self::STATE_SERVER_CLOSE, $npc_actor_id, $scene, NpcDialogueException::ERR_PLAYER_RESPONSE_INVALID, $reason];
					}else{
						$expect = null;
						$events[] = [$player, $this->dialogues[$id], NpcDialogue::EVENT_RESPONSE, $index];
						$states[] = [self::STATE_EOT_SCHEDULE, [self::STATE_SERVER_CLOSE, $npc_actor_id, $scene, NpcDialogueException::ERR_SERVER_CLOSED, "timeout after client interaction"]];
					}
					break;
				case self::STATE_CLIENT_CLOSE:
					if($data[0] !== $npc_actor_id || $data[1] !== $scene){
						$debugger?->debug(sprintf("Ignoring a close ACK, expected dialogue<%d, %s> but received dialogue<%d, %s>", $npc_actor_id, $scene, $data[0], $data[1]));
						break;
					}
					$dialogue = $this->dialogues[$id];
					unset($this->dialogues[$id]);
					$session->sendDataPacket(RemoveActorPacket::create($npc_actor_id));
					if($player->hasPermission(DefaultPermissions::ROOT_OPERATOR)){
						$session->syncAbilities($player);
					}
					$expect = null;
					$states[] = [self::STATE_FINALIZE_CLOSE, $data[0], $data[1], $dialogue, $next_close_reason[0], $next_close_reason[1]];
					$npc_actor_id = -1;
					$dialogue = null;
					$next_close_reason = null;
					break;
				case self::STATE_CLIENT_CLOSE_ACK_FOR_REPLACE:
					$expect = self::STATE_CLIENT_OPEN_ACK;
					$states[] = [self::STATE_FINALIZE_CLOSE, $data[0], $data[1], $data[2], NpcDialogueException::ERR_DIALOGUE_REPLACED, "replaced with dialogue<{$npc_actor_id}, {$scene}>"];
					break;
				case self::STATE_SERVER_CLOSE:
					if($npc_actor_id === -1 || (isset($data[0], $data[1]) && ($data[0] !== $npc_actor_id || $data[1] !== $scene))){
						$states[] = [self::STATE_DEQUEUE];
						break;
					}
					$next_close_reason = [$data[2], $data[3]];
					$debugger?->debug("Closing dialogue server-side due to ({$next_close_reason[0]}): {$next_close_reason[1]}");
					$session->sendDataPacket(NpcDialoguePacket::create($npc_actor_id, NpcDialoguePacket::ACTION_CLOSE, "", $scene, "", ""));
					break;
				case self::STATE_FINALIZE_CLOSE:
					$debugger?->debug("Removed dialogue<{$data[0]}, {$data[1]}> due to ({$data[3]}): {$data[4]}");
					$events[] = [$player, $data[2], NpcDialogue::EVENT_CLOSE, [$data[3], $data[4]]];
					$states[] = [self::STATE_DEQUEUE];
					break;
				case self::STATE_DEQUEUE:
					if($next !== null){
						$states[] = [self::STATE_ENQUEUE, $next];
						$next = null;
					}
					break;
				case self::STATE_TERMINATE:
					[$errno_viewing, $errstr_viewing, $errno_queued, $errstr_queued] = $data;
					if(isset($this->dialogues[$id])){
						$events[] = [$player, $this->dialogues[$id], NpcDialogue::EVENT_CLOSE, [$errno_viewing, $errstr_viewing]];
					}
					if($next !== null){
						$events[] = [$player, $next, NpcDialogue::EVENT_CLOSE, [$errno_queued, $errstr_queued]];
					}
					$terminating = true;
					break;
				default:
					throw new RuntimeException("Unexpected operation: {$op}");
			}
		}
	}
}