<?php declare(strict_types=1);

/*
  Copyright (c) 2026, Manticore Software LTD (https://manticoresearch.com)

  This program is free software; you can redistribute it and/or modify
  it under the terms of the GNU General Public License version 3 or any later
  version. You should have received a copy of the GPL license along with this
  program; if you did not, you can find it at http://www.gnu.org/
*/

namespace Manticoresearch\BuddyUnitTest\Process;

use PHPUnit\Framework\TestCase;
use Swoole\Process as SwooleProcess;

final class ProcessTickerTest extends TestCase {
	private const WAIT_SECONDS = 10;

	private RecordingProcessor $processor;

	protected function setUp(): void {
		require_once __DIR__ . '/RecordingProcessor.php';
		$this->processor = new RecordingProcessor();
		$this->processor->logFile = (string)tempnam(sys_get_temp_dir(), 'buddy-ticker-test-');
		$processor = $this->processor;
		$processor->getProcess()
			->setTickers([[static fn () => $processor->tick(), 1]])
			->start();
	}

	protected function tearDown(): void {
		$this->processor->stop();
		$this->waitUntil(
			static fn (): bool => SwooleProcess::wait(false) !== false,
			'the processor to exit on shutdown'
		);
		unlink($this->processor->logFile);
	}

	public function testTickerRunsInsideTheProcessorProcessWithoutMessages(): void {
		$this->waitUntil(fn (): bool => sizeof($this->events('tick')) >= 2, 'two ticks');

		$childPid = $this->processor->getProcess()->process->pid;
		$this->assertSame([$childPid], array_unique($this->events('tick')));
		$this->assertSame([], $this->events('command'));
	}

	public function testCommandIsHandledWhileTickersRun(): void {
		$this->waitUntil(fn (): bool => sizeof($this->events('tick')) >= 1, 'the first tick');
		$this->processor->execute('doWork', ['hello']);
		$this->waitUntil(fn (): bool => sizeof($this->events('command:hello')) === 1, 'the command');

		$ticks = sizeof($this->events('tick'));
		$this->waitUntil(fn (): bool => sizeof($this->events('tick')) > $ticks, 'a tick after the command');
	}

	public function testPausedProcessorSkipsTicksUntilResumed(): void {
		$this->waitUntil(fn (): bool => sizeof($this->events('tick')) >= 1, 'the first tick');
		$this->processor->execute('pause');
		// Let the pause land before counting, then wait past two periods
		sleep(1);
		$ticks = sizeof($this->events('tick'));
		sleep(2);
		$this->assertSame($ticks, sizeof($this->events('tick')));

		$this->processor->execute('resume');
		$this->waitUntil(fn (): bool => sizeof($this->events('tick')) > $ticks, 'a tick after resume');
	}

	/**
	 * Pids of the recorded events that start with the prefix
	 * @param string $prefix
	 * @return array<int>
	 */
	private function events(string $prefix): array {
		$pids = [];
		foreach (file($this->processor->logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
			[$event, $pid] = explode(' ', $line);
			if (!str_starts_with($event, $prefix)) {
				continue;
			}
			$pids[] = (int)$pid;
		}
		return $pids;
	}

	/**
	 * @param callable():bool $condition
	 * @param string $what
	 * @return void
	 */
	private function waitUntil(callable $condition, string $what): void {
		$deadline = microtime(true) + self::WAIT_SECONDS;
		while (microtime(true) < $deadline) {
			if ($condition()) {
				$this->addToAssertionCount(1);
				return;
			}
			usleep(50000);
		}

		$this->fail("Timed out waiting for: $what");
	}
}
