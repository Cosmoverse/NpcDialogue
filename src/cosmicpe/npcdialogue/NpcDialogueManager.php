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
use cosmicpe\npcdialogue\player\PlayerManager;
use Generator;
use pocketmine\player\Player;
use pocketmine\plugin\Plugin;
use RuntimeException;
use SOFe\AwaitGenerator\Await;
use SOFe\AwaitGenerator\Traverser;
use Throwable;
use function array_keys;
use function array_shift;
use function array_values;
use function assert;
use function is_int;

final class NpcDialogueManager{

	private static ?PlayerManager $manager = null;

	public static function isRegistered() : bool{
		return self::$manager !== null;
	}

	public static function register(Plugin $plugin) : void{
		self::$manager === null || throw new BadMethodCallException("NpcDialog is already registered");
		self::$manager = new PlayerManager();
		self::$manager->init($plugin);
	}

	public static function send(Player $player, NpcDialogue $dialogue) : void{
		self::$manager !== null || throw new BadMethodCallException("NpcDialog is not registered");
		self::$manager->getPlayer($player)->sendDialogue($dialogue);
	}

	/**
	 * @template TKey of string|int
	 * @template TResponseType of mixed
	 * @param Player $player
	 * @param string $name
	 * @param string $text
	 * @param NpcDialogueTexture|null $texture
	 * @param array<TKey, NpcDialogueButton> $buttons
	 * @param list<TResponseType>|null $button_mapping
	 * @return Generator<mixed, Await::RESOLVE|Await::REJECT|Await::ONCE, mixed, ($button_mapping is null ? TKey : TResponseType)>
	 */
	public static function request(Player $player, string $name, string $text, ?NpcDialogueTexture $texture = null, array $buttons = [], ?array $button_mapping = null) : Generator{
		$events = new Traverser(self::requestEvents($player, $name, $text, $texture, $buttons, $button_mapping));
		try{
			while(yield from $events->next($event)){
				[$id, $data] = $event;
				if($id === NpcDialogue::EVENT_OPEN){
					continue;
				}
				return match($id){
					NpcDialogue::EVENT_RESPONSE => $data,
					NpcDialogue::EVENT_RESPONSE_INVALID => throw new NpcDialogueException("Player sent an invalid response ({$data})", NpcDialogueException::ERR_PLAYER_RESPONSE_INVALID),
					NpcDialogue::EVENT_CLOSE => throw new NpcDialogueException("Player closed", NpcDialogueException::ERR_PLAYER_CLOSED),
					NpcDialogue::EVENT_DISCONNECT => throw new NpcDialogueException($data, NpcDialogueException::ERR_PLAYER_DISCONNECTED)
				};
			}
		}catch(Throwable $e){
			throw ((yield from $events->interrupt($e)) ?? $e);
		}
		throw new RuntimeException("Dialogue ended without a terminal event");
	}

	/**
	 * Yields opening event followed by a terminal event, or just a terminal event if dialogue is closed before it is
	 * acknowledged. Interrupt the traverser if you stop consuming it before a terminal event.
	 *
	 * @template TKey of string|int
	 * @template TResponseType
	 * @param array<TKey, NpcDialogueButton> $buttons
	 * @param list<TResponseType>|null $button_mapping
	 * @return Generator<mixed, Await::RESOLVE|Await::REJECT|Await::ONCE|Traverser::VALUE, mixed, void>
	 */
	public static function requestEvents(Player $player, string $name, string $text, ?NpcDialogueTexture $texture = null, array $buttons = [], ?array $button_mapping = null) : Generator{
		self::$manager !== null || throw new BadMethodCallException("NpcDialog is not registered");
		$instance = self::$manager->getPlayerNullable($player);
		if($instance === null){
			yield [NpcDialogue::EVENT_DISCONNECT, "Player is not connected"] => Traverser::VALUE;
			return;
		}
		$texture ??= new DefaultNpcDialogueTexture(DefaultNpcDialogueTexture::TEXTURE_NPC_10);
		$button_mapping ??= array_keys($buttons);
		/** @var list<NpcDialogueButton> $buttons */
		$buttons = array_values($buttons);
		// traverser advances to next await before consumer handles current event
		$queue = [];
		$receiver = null;
		$finished = false;
		$relay = static function(Player $player, int $id, mixed $data) use($buttons, $button_mapping, &$queue, &$receiver, &$finished) : void{
			if($finished){
				return;
			}
			if($id !== NpcDialogue::EVENT_OPEN){
				$finished = true;
			}
			if($id === NpcDialogue::EVENT_RESPONSE){
				// button cb can replace dialogue before returning
				assert(is_int($data));
				$buttons[$data]->onClick($player);
				$data = $button_mapping[$data];
			}elseif($id === NpcDialogue::EVENT_DISCONNECT){
				$data = "Player disconnected";
			}
			$event = [$id, $data];
			if($receiver !== null){
				$resolve = $receiver;
				$receiver = null;
				$resolve($event);
			}elseif($queue !== null){
				$queue[] = $event;
			}
		};
		try{
			$instance->sendDialogue(new SimpleNpcDialogue($name, $text, $texture, $buttons, $relay));
			do{
				$event = yield from Await::promise(static function(Closure $resolve) use(&$queue, &$receiver) : void{
					if($queue === []){
						$receiver = $resolve;
					}else{
						$resolve(array_shift($queue));
					}
				});
				yield $event => Traverser::VALUE;
			}while($event[0] === NpcDialogue::EVENT_OPEN);
		}finally{
			$finished = true;
			$receiver = null;
			$queue = null;
		}
	}

	public static function remove(Player $player) : ?NpcDialogue{
		self::$manager !== null || throw new BadMethodCallException("NpcDialog is not registered");
		return self::$manager->getPlayerNullable($player)?->removeCurrentDialogue();
	}
}