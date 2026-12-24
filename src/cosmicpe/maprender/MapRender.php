<?php

declare(strict_types=1);

namespace cosmicpe\maprender;

use GdImage;
use Generator;
use InvalidArgumentException;
use pocketmine\block\Block;
use pocketmine\plugin\Plugin;
use pocketmine\scheduler\ClosureTask;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\SubChunk;
use pocketmine\world\World;
use SOFe\AwaitGenerator\Await;
use SOFe\AwaitGenerator\Traverser;
use function array_fill;
use function assert;
use function count;
use function imagealphablending;
use function imagecolorallocatealpha;
use function imagecolordeallocate;
use function imagecreatetruecolor;
use function imagefill;
use function imagesavealpha;
use function imagesetpixel;
use function min;

final class MapRender{

	public static function create(Plugin $plugin) : self{
		return new self($plugin);
	}

	readonly public MapColorPalette $palette;

	/** @var array<int, array{float|null, float, float, float}> */
	readonly private array $modifiers;

	/**
	 * @param Plugin $plugin
	 * @param MapColorPalette|null $palette colors used to represent blocks
	 * @param int $chunks_per_tick number of chunks to process per tick
	 * @param int|null $chunk_loads_per_tick number of chunks to load per tick, or null to never read unloaded chunks
	 * @param int|null $chunk_gens_per_tick number of chunks to generate per tick, or null to never generate chunks
	 * @param int $min_subchunk_index sub-chunks at Y < this value are not scanned - useful for dimensions
	 * @param int $max_subchunk_index sub-chunks at Y > this value are not scanned - useful for dimensions
	 * @param positive-int|null $cavity minimum consecutive air blocks above the rendered surface, or null to disable cavity detection
	 * @param bool $load_from_provider read unloaded chunks from world provider directly - slightly improves performance
	 */
	public function __construct(
		readonly public Plugin $plugin,
		?MapColorPalette $palette = null,
		readonly public int $chunks_per_tick = 16,
		readonly public ?int $chunk_loads_per_tick = 8,
		readonly public ?int $chunk_gens_per_tick = 2,
		readonly public int $min_subchunk_index = Chunk::MIN_SUBCHUNK_INDEX,
		readonly public int $max_subchunk_index = Chunk::MAX_SUBCHUNK_INDEX,
		readonly public ?int $cavity = null,
		readonly public bool $load_from_provider = true
	){
		$this->palette = $palette ?? MapColorPalette::default();
		$min_y = $min_subchunk_index << SubChunk::COORD_BIT_SIZE;
		$max_y = (($max_subchunk_index + 1) << SubChunk::COORD_BIT_SIZE) - 1;
		$modifiers = array_fill($min_y, $max_y - $min_y + 1, [null, 0.5294, 0.7058, 0.8627]);
		if($cavity !== null){
			$scale = 0.6 / ($max_y - $min_y);
			foreach($modifiers as $y => [, $a, $b, $c]){
				$depth = 0.4 + ($y - $min_y) * $scale;
				$modifiers[$y] = [$depth, $a * $depth, $b * $depth, $c * $depth];
			}
		}
		$this->modifiers = $modifiers;
	}

	/**
	 * Asynchronously reads chunks within the specified region from a world and renders a 2D map as a PHP GdImage with
	 * alpha channel information.
	 *
	 * @param World $world world to read chunks from
	 * @param int $x1 X coordinate of the chunk to read from (inclusive)
	 * @param int $z1 Z coordinate of the chunk to read from (inclusive)
	 * @param int $x2 X coordinate of the chunk to read until (inclusive)
	 * @param int $z2 Z coordinate of the chunk to read until (inclusive)
	 * @return Generator<mixed, Await::RESOLVE, void, GdImage>
	 */
	public function render(World $world, int $x1, int $z1, int $x2, int $z2) : Generator{
		$width = (1 + ($x2 - $x1)) << Chunk::COORD_BIT_SIZE;
		$height = (1 + ($z2 - $z1)) << Chunk::COORD_BIT_SIZE;
		$image = imagecreatetruecolor($width, $height);
		imagesavealpha($image, true);

		[$r, $g, $b, $a] = $this->palette->fallback;
		$background = imagecolorallocatealpha($image, $r, $g, $b, 127 - ($a >> 1));
		imagefill($image, 0, 0, $background);
		imagecolordeallocate($image, $background);
		imagealphablending($image, true);

		$elevation = [];
		$reader = new Traverser($this->read($world, $x1, $z1, $x2, $z2));
		while(yield from $reader->next($entry)){
			[$x, $y, $z, $color, $layer] = $entry;
			[$r, $g, $b, $a] = $this->palette->colors[$color];
			$modifiers = $this->modifiers[$y];
			$modifier = $modifiers[0];
			if($layer === 1){
				$elevation[$x][$z] = $y;
				if(isset($elevation[$x][$z - 1], $elevation[$x - 1][$z - 1])){
					$north = $elevation[$x][$z - 1];
					$north_west = $elevation[$x - 1][$z - 1];
					$modifier = match(true){
						$north > $y && $north_west > $y => $modifiers[1],
						$north > $y && $north_west <= $y => $modifiers[2],
						$north >= $y || $north_west >= $y => $modifiers[3],
						default => $modifiers[0]
					};
				}
			}
			if($modifier !== null){
				$r = (int) ($r * $modifier);
				$g = (int) ($g * $modifier);
				$b = (int) ($b * $modifier);
			}
			$color = imagecolorallocatealpha($image, $r, $g, $b, 127 - ($a >> 1));
			imagesetpixel($image, $x, $z, $color);
		}
		return $image;
	}

	/**
	 * Asynchronously reads chunks within the specified region from a world and returns a 2D color map.
	 *
	 * @param World $world world to read chunks from
	 * @param int $x1 X coordinate of the chunk to read from (inclusive)
	 * @param int $z1 Z coordinate of the chunk to read from (inclusive)
	 * @param int $x2 X coordinate of the chunk to read until (inclusive)
	 * @param int $z2 Z coordinate of the chunk to read until (inclusive)
	 * @return Generator<array{int, int, int, int, int<1, 15>}, Traverser::VALUE> an array of [X (0-W), Y (absolute),
	 * Z (0-H), colorIdx, layer]. colors can be accessed by reading this->palette->colors[colorIdx]. W and H are the
	 * widths and heights of the map (or image) bounds.
	 */
	public function read(World $world, int $x1, int $z1, int $x2, int $z2) : Generator{
		$x1 <= $x2 || throw new InvalidArgumentException("x1 ({$x1}) must be <= x2 ({$x2})");
		$z1 <= $z2 || throw new InvalidArgumentException("z1 ({$z1}) must be <= z2 ({$z2})");

		$provider = $world->getProvider();
		$x0 = $x1;
		$z0 = $z1;
		$ax = 0;
		$az = 0;
		$chunk = null;
		$n_chunks = 0;
		$n_chunk_loads = 0;
		$n_chunk_gens = 0;
		$state = "read";
		while($state !== null){
			switch($state){
				case "next": // select coordinates for the next chunk
					$z0++;
					if($z0 <= $z2){
						$az += Chunk::EDGE_LENGTH;
						$state = "read";
						break;
					}
					$z0 = $z1;
					$az = 0;
					$x0++;
					if($x0 <= $x2){
						$ax += Chunk::EDGE_LENGTH;
						$state = "read";
						break;
					}
					$state = null;
					break;
				case "read": // read current chunk
					if(!$world->isLoaded()){
						$state = null;
						break;
					}
					$chunk = $world->getChunk($x0, $z0);
					if($chunk === null && $this->chunk_loads_per_tick !== null){
						if(!$this->load_from_provider){
							$chunk = $world->loadChunk($x0, $z0);
						}elseif(($chunk_data = $provider->loadChunk($x0, $z0)) !== null){
							$chunk = new Chunk($chunk_data->getData()->getSubChunks(), $chunk_data->getData()->isPopulated());
						}else{
							$chunk = null;
						}
						if($chunk !== null){
							$n_chunk_loads++;
						}
					}
					if($chunk === null && $this->chunk_gens_per_tick !== null){
						$chunk = yield from Await::promise(fn($resolve) => $world->orderChunkPopulation($x0, $z0, null)->onCompletion($resolve, fn() => $resolve(null)));
						if($chunk !== null){
							$n_chunk_gens++;
						}
					}
					if($chunk === null){
						$state = "next";
					}else{
						$n_chunks++;
						$state = "color";
					}
					break;
				case "color": // compute colors for current chunk
					foreach($this->colors($chunk) as [$dx, $y, $dz, $color, $layer]){
						yield [$ax + $dx, $y, $az + $dz, $color, $layer] => Traverser::VALUE;
					}
					$state = "sleep";
					break;
				case "sleep": // evaluate sleeping condition (sleep if necessary)
					$sleep = ($n_chunks > 0 && ($n_chunks % $this->chunks_per_tick) === 0) ||
						($this->chunk_loads_per_tick !== null && $n_chunk_loads > 0 && ($n_chunk_loads % $this->chunk_loads_per_tick) === 0) ||
						($this->chunk_gens_per_tick !== null && $n_chunk_gens > 0 && ($n_chunk_gens % $this->chunk_gens_per_tick) === 0);
					if($sleep){
						$n_chunks = 0;
						$n_chunk_loads = 0;
						$n_chunk_gens = 0;
						yield from $this->sleep();
					}
					$state = "next";
					break;
			}
		}
	}

	/**
	 * Reads blocks at every column (XZ) of the chunk. A column scan terminates when a block with a color opacity of 255
	 * is encountered. Blocks are returned from BOTTOM to TOP.
	 *
	 * @param Chunk $chunk the chunk to read colors from
	 * @return Generator<array{int, int, int, int, int<1, 15>}> array of [X (0-15), Y (absolute), Z (0-15), colorIdx,
	 * layer]. colors can be accessed by reading this->palette->colors[colorIdx].
	 */
	public function colors(Chunk $chunk) : Generator{
		$cavity_map = $this->cavity !== null ? $this->cavityMap($chunk, $this->cavity) : [];
		/** @var list<array{SubChunk, int}> $sub_chunks */
		$sub_chunks = [];
		$sub_chunks_ = $chunk->getSubChunks();
		for($y = $this->max_subchunk_index; $y >= $this->min_subchunk_index; $y--){
			if(!$sub_chunks_[$y]->isEmptyFast()){
				$sub_chunks[] = [$sub_chunks_[$y], $y << SubChunk::COORD_BIT_SIZE];
			}
		}
		$index = 0;
		for($x = 0; $x < Chunk::EDGE_LENGTH; $x++){
			for($z = 0; $z < Chunk::EDGE_LENGTH; $z++){
				$column_y = $cavity_map[$index++] ?? null;
				$found = [];
				foreach($sub_chunks as [$sub_chunk, $yo]){
					assert($sub_chunk instanceof SubChunk);
					for($dy = $column_y === null ? SubChunk::EDGE_LENGTH - 1 : min(SubChunk::EDGE_LENGTH - 1, $column_y - $yo); $dy >= 0; $dy--){
						$block_id = $sub_chunk->getBlockStateId($x, $dy, $z);
						if(!isset($this->palette->blocks[$block_id])){
							continue;
						}
						$color = $this->palette->blocks[$block_id];
						$found[] = [$x, $yo + $dy, $z, $color];
						$a = $this->palette->colors[$color][3];
						if($a === 255){
							break 2;
						}
						if(count($found) === 15){
							// bail if we could not find a solid block after encountering 15 translucent blocks
							break 2;
						}
					}
				}
				$n = count($found);
				for($i = $n - 1; $i >= 0; $i--){
					$e = $found[$i];
					yield [$e[0], $e[1], $e[2], $e[3], $n - $i];
				}
			}
		}
	}

	/** @return list<int|null> */
	private function cavityMap(Chunk $chunk, int $cavity) : array{
		$min_y = $this->min_subchunk_index << SubChunk::COORD_BIT_SIZE;
		$max_y = (($this->max_subchunk_index + 1) << SubChunk::COORD_BIT_SIZE) - 1;
		$map = [];
		for($x = 0; $x < Chunk::EDGE_LENGTH; ++$x){
			for($z = 0; $z < Chunk::EDGE_LENGTH; ++$z){
				$height = 0;
				for($y = $max_y; $y >= $min_y; --$y){
					$height = $chunk->getBlockStateId($x, $y, $z) === Block::EMPTY_STATE_ID ? $height + 1 : 0;
					if($height === $cavity){
						break;
					}
				}
				$map[] = $y >= $min_y ? $y : null;
			}
		}
		return $map;
	}

	/**
	 * Sleeps until the next tick.
	 *
	 * @return Generator<mixed, Await::RESOLVE, void, null>
	 */
	private function sleep() : Generator{
		return yield from Await::promise(fn($resolve) => $this->plugin->getScheduler()->scheduleDelayedTask(new ClosureTask($resolve), 1));
	}
}