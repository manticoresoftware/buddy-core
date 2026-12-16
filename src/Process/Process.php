<?php declare(strict_types=1);

/*
	Copyright (c) 2024, Manticore Software LTD (https://manticoresearch.com)

	This program is free software; you can redistribute it and/or modify
	it under the terms of the GNU General Public License version 3 or any later
	version. You should have received a copy of the GPL license along with this
	program; if you did not, you can find it at http://www.gnu.org/
*
*/

namespace Manticoresearch\Buddy\Core\Process;

use Exception;
use Manticoresearch\Buddy\Core\Tool\Buddy;
use Manticoresearch\Buddy\Core\Tool\Strings;
use Swoole\Process as SwooleProcess;

/** @package Manticoresearch\Buddy\Core\Process */
final class Process {
	/** @var array<string,Worker> $workers */
	protected array $workers = [];

	/** @var array<array{0:callable,1:int}> $tickers Periodic jobs [fn, seconds] of the processor */
	private array $tickers = [];

	/**
	 * @param SwooleProcess $process
	 * @return void
	 */
	public function __construct(public readonly SwooleProcess $process) {
	}

	/**
	 * Create a worker with given id
	 * @param  WorkerRunnerInterface $runner
	 * @param  string|null $id
	 * @return Worker
	 */
	public static function createWorker(WorkerRunnerInterface $runner, ?string $id = null): Worker {
		if (!isset($id)) {
			$id = uniqid();
		}

		return new Worker($id, $runner);
	}

	/**
	 * Add extra worker to current process, so base processor can control it
	 * @param Worker $worker
	 * @param bool $shouldStart if we should start instantly the worker
	 * @return static
	 */
	public function addWorker(Worker $worker, bool $shouldStart = false): static {
		if (isset($this->workers[$worker->id])) {
			throw new Exception("Failed to add worker with cuz id '{$worker->id}' exists already");
		}

		$this->workers[$worker->id] = $worker;
		if ($shouldStart) {
			$worker->start();
		}
		return $this;
	}

	/**
	 * Remove the given worker from the pool and stop it
	 * @param Worker $worker
	 * @return static
	 */
	public function removeWorker(Worker $worker): static {
		if (!isset($this->workers[$worker->id])) {
			throw new Exception("Missing worker with id '{$worker->id}' in the pool");
		}

		$worker = $this->workers[$worker->id];
		if ($worker->isRunning()) {
			$worker->stop();
		}
		unset($this->workers[$worker->id]);

		return $this;
	}

	/**
	 * Fetch worker from the pool
	 * @param  string $id
	 * @return Worker
	 */
	public function getWorker(string $id): Worker {
		if (!isset($this->workers[$id])) {
			throw new Exception("Missing worker with id '{$id}' in the pool");
		}

		return $this->workers[$id];
	}

	/**
	 * Get all workers we set
	 * @return array<string,Worker>
	 */
	public function getWorkers(): array {
		return $this->workers;
	}

	/**
	 * Start all workers that is not running
	 * @return static
	 */
	public function startWorkers(): static {
		foreach ($this->workers as $worker) {
			if ($worker->isRunning()) {
				continue;
			}
			$worker->start();
		}

		return $this;
	}

	/**
	 * Stop all workers that are running
	 * @return static
	 */
	public function stopWorkers(): static {
		foreach ($this->workers as $worker) {
			if (!$worker->isRunning()) {
				continue;
			}
			$worker->stop();
		}

		return $this;
	}

	/**
	 * Create a new process based on the given instance
	 * @param BaseProcessor $processor
	 * @return static
	 */
	public static function create(BaseProcessor $processor): static {
		$process = new SwooleProcess(
			static function (SwooleProcess $worker) use ($processor) {
				$name = Buddy::getProcessName(Strings::classNameToIdentifier($processor::class));
				swoole_set_process_name($name);
				chdir(sys_get_temp_dir());
				self::serve($worker, $processor);
			}, true, 2
		);
		return new static($process);
	}

	/**
	 * Set the tickers the processor process runs on its own timers once it starts
	 * @param array<array{0:callable,1:int}> $tickers
	 * @return static
	 */
	public function setTickers(array $tickers): static {
		$this->tickers = $tickers;
		return $this;
	}

	/**
	 * Start the created process that will handle all actions
	 * @return static
	 */
	public function start(): static {
		$this->process->start();
		return $this;
	}

	/**
	 * Stop handle that actually send kill and process stop on its own
	 * @return static
	 */
	public function stop(): static {
		$this->stopWorkers();
		$this->execute('shutdown');
		return $this;
	}

	/**
	 * Execute the process event in a single one shot way
	 *
	 * @param string $method
	 *  Which method we want to execute
	 * @param mixed[] $args
	 *  Arguments that will be expanded to pass to the method
	 * @return static
	 */
	public function execute(string $method, array $args = []): static {
		Buddy::debugvv("[process] execute: $method " . json_encode($args));
		$message = ProcessReader::packMessage([$method, $args]);
		$this->process->write($message);
		return $this;
	}

	/**
	 * Serve the processor in one plain loop: wait on the pipe until the next
	 * ticker is due, run the commands that arrived, then the due tickers.
	 * It stays outside coroutines on purpose: inside a Swoole server every
	 * event and timer callback is a coroutine, so a ticker waiting on the
	 * daemon would overlap with the next one, and processors could not fork
	 * their workers, which Swoole forbids inside a coroutine.
	 * A slow run only delays the next one, missed ticks are skipped, and a
	 * paused processor skips its tickers.
	 * @param SwooleProcess $worker
	 * @param BaseProcessor $processor
	 * @return void
	 */
	private static function serve(SwooleProcess $worker, BaseProcessor $processor): void {
		$tickers = $processor->getProcess()->tickers;
		$dueAt = array_map(static fn (array $ticker): float => microtime(true) + $ticker[1], $tickers);
		// Sibling processes keep the pipe open, so a lost supervisor shows only
		// as a new parent pid; an orphan must not keep working next to the
		// process that replaces it
		$parentPid = posix_getppid();
		while (posix_getppid() === $parentPid) {
			self::handleMessages($worker, $processor, $dueAt ? min($dueAt) - microtime(true) : null);
			foreach ($tickers as $i => [$fn, $period]) {
				if (microtime(true) < $dueAt[$i]) {
					continue;
				}

				if (!$processor->isPaused()) {
					$fn();
				}
				$dueAt[$i] = microtime(true) + $period;
			}
		}
	}

	/**
	 * Wait for commands until the next ticker is due and run them on the processor
	 * @param SwooleProcess $worker
	 * @param BaseProcessor $processor
	 * @param ?float $secondsToNextTick Null when the processor has no tickers,
	 *  so the read blocks until a command arrives
	 * @return void
	 */
	private static function handleMessages(
		SwooleProcess $worker,
		BaseProcessor $processor,
		?float $secondsToNextTick
	): void {
		if ($secondsToNextTick !== null) {
			// A ticker is already due: it runs first and the pipe waits for the next pass
			if ($secondsToNextTick <= 0) {
				return;
			}
			$worker->setTimeout($secondsToNextTick);
		}

		foreach (ProcessReader::read($worker) as $msg) {
			/** @var string $msg */
			$fn = $processor->parseMessage($msg);
			if (!$fn) {
				continue;
			}
			$fn();
		}
	}
}
