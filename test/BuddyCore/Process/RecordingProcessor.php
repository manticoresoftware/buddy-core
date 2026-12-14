<?php declare(strict_types=1);

/*
  Copyright (c) 2026, Manticore Software LTD (https://manticoresearch.com)

  This program is free software; you can redistribute it and/or modify
  it under the terms of the GNU General Public License version 3 or any later
  version. You should have received a copy of the GPL license along with this
  program; if you did not, you can find it at http://www.gnu.org/
*/

namespace Manticoresearch\BuddyUnitTest\Process;

use Manticoresearch\Buddy\Core\Process\BaseProcessor;

/** Records every tick and command with the pid that ran it */
final class RecordingProcessor extends BaseProcessor {
	public string $logFile = '';

	/**
	 * @return void
	 */
	public function tick(): void {
		$this->log('tick');
	}

	/**
	 * @param string $arg
	 * @return void
	 */
	public function doWork(string $arg): void {
		$this->log("command:$arg");
	}

	/**
	 * @param string $event
	 * @return void
	 */
	private function log(string $event): void {
		file_put_contents($this->logFile, "$event " . getmypid() . "\n", FILE_APPEND | LOCK_EX);
	}
}
