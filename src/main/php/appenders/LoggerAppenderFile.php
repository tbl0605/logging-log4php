<?php
/**
 * Licensed to the Apache Software Foundation (ASF) under one or more
 * contributor license agreements. See the NOTICE file distributed with
 * this work for additional information regarding copyright ownership.
 * The ASF licenses this file to You under the Apache License, Version 2.0
 * (the "License"); you may not use this file except in compliance with
 * the License. You may obtain a copy of the License at
 *
 *	   http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

/**
 * LoggerAppenderFile appends log events to a file.
 *
 * This appender uses a layout.
 * 
 * ## Configurable parameters: ##
 * 
 * - **file** - Path to the target file. Relative paths are resolved based on 
 *     the working directory.
 * - **append** - If set to true, the appender will append to the file, 
 *     otherwise the file contents will be overwritten.
 *
 * @version $Revision$
 * @package log4php
 * @subpackage appenders
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache License, Version 2.0
 * @link http://logging.apache.org/log4php/docs/appenders/file.html Appender documentation
 */
class LoggerAppenderFile extends LoggerAppender {

	/**
	 * If set to true, the file is locked before appending. This allows 
	 * concurrent access. However, appending without locking is faster so
	 * it should be used where appropriate.
	 * 
	 * TODO: make this a configurable parameter
	 * 
	 * @var boolean
	 */
	protected $locking = true;
	
	/**
	 * If set to true, appends to file. Otherwise overwrites it.
	 * @var boolean
	 */
	protected $append = true;
	
	/**
	 * Path to the target file.
	 * @var string 
	 */
	protected $file;

	/**
	 * The file resource.
	 * @var resource
	 */
	protected $fp;

	/**
	 * Number of fopen() attempts when the target file is temporarily unavailable.
	 * Same idea as NLog FileOpenRetryCount: retry a sharing violation before dropping the event.
	 * @var integer
	 */
	protected $openRetryAttempts = 8;

	/**
	 * Initial delay between fopen() retries, in microseconds. Doubled after each failure.
	 * @var integer
	 */
	protected $openRetryDelayUs = 5000;

	/**
	 * Upper bound for the fopen() retry delay, in microseconds.
	 * @var integer
	 */
	protected $openRetryMaxDelayUs = 100000;

	/**
	 * Minimum interval between diagnostic reports of the same appender failure.
	 * @var integer
	 */
	protected $failureReportIntervalSec = 30;

	/**
	 * Unix timestamp of the last report of each diagnostic message, used to avoid flooding.
	 * @var array
	 */
	private $lastFailureReports = array();

	/**
	 * True after an open burst has failed. Later events try fopen() once, without sleeping,
	 * so a long lock cannot stall the request on every log line (Logback / Serilog pattern).
	 * @var boolean
	 */
	protected $inOpenFailure = false;

	/**
	 * True when the last open failed for a permanent reason such as missing write
	 * permission, a read-only file, or an unusable path.
	 * @var boolean
	 */
	protected $lastOpenPermanent = false;

	/**
	 * PHP error raised by the last failed fopen(), without the function prefix.
	 * @var string
	 */
	protected $lastOpenError = '';

	/**
	 * Target file already opened by this appender. When it is reopened after an IO
	 * error it must be continued, not overwritten, even if 'append' is false.
	 * @var string
	 */
	protected $openedTarget = null;

	/**
	 * Working directory used to resolve a relative target path. Set when the file is opened
	 * for the first time: a later chdir() must not make the appender change files.
	 * @var string
	 */
	private $baseDirectory = null;

	/**
	 * Unix time of the next deletion check. Checking on every line forces a
	 * filesystem stat and made writes several times slower than before.
	 * @var integer
	 */
	private $nextTargetCheck = 0;

	/**
	 * Formatted lines kept in memory while the target file is temporarily unavailable.
	 * Oldest lines are kept when the buffer reaches its cap.
	 * @var array
	 */
	protected $pendingLines = array();

	/**
	 * Current size of {@link $pendingLines}, in bytes.
	 * @var integer
	 */
	protected $pendingBytes = 0;

	/**
	 * Number of lines dropped because the pending buffer was full.
	 * @var integer
	 */
	protected $droppedLineCount = 0;

	/**
	 * True once the shutdown function protecting the pending lines is registered.
	 * @var boolean
	 */
	private $shutdownFlushRegistered = false;

	/**
	 * Maximum number of pending lines kept in memory.
	 * @var integer
	 */
	protected $maxPendingLines = 500;

	/**
	 * Maximum size of the pending buffer, in bytes.
	 * @var integer
	 */
	protected $maxPendingBytes = 262144;
	
	/** 
	 * Helper function which can be easily overriden by daily file appender. 
	 */
	protected function getTargetFile() {
		return $this->file;
	}

	/**
	 * Converts a relative path to an absolute one. Other paths, including stream
	 * wrappers, are returned unchanged.
	 *
	 * @param string $file
	 * @return string
	 */
	protected function resolvePath($file) {
		$file = (string) $file;
		if ($file === '' || preg_match('~^([a-z][a-z0-9+.-]*:|[/\\\\])~i', $file)) {
			return $file;
		}
		if ($this->baseDirectory === null) {
			$this->baseDirectory = (string) getcwd();
		}
		return $this->baseDirectory === '' ? $file : $this->baseDirectory . DIRECTORY_SEPARATOR . $file;
	}

	/**
	 * Creates the destination folder if necessary.
	 * Tolerates a concurrent mkdir() by another process.
	 *
	 * @param string $file Target file path
	 * @return boolean
	 */
	protected function ensureTargetDirectory($file) {
		if (@is_file($file)) {
			return true;
		}

		$dir = dirname($file);
		if (@is_dir($dir)) {
			return true;
		}

		if (@mkdir($dir, 0777, true) || @is_dir($dir)) {
			return true;
		}

		$this->lastOpenPermanent = true;
		return false;
	}

	/**
	 * Tries to open the target file once and records the error of this very call.
	 *
	 * error_get_last() must not be used here: PHP does not update it when the application
	 * error handler returns true, so it may be empty or describe an older, unrelated error.
	 *
	 * @param string $file Target file path
	 * @param string $mode fopen() mode
	 * @return resource|false
	 */
	protected function tryOpen($file, $mode) {
		$messages = array();
		set_error_handler(function ($errno, $errstr) use (&$messages) {
			$messages[] = $errstr;
			return true;
		});
		try {
			$fp = fopen($file, $mode);
		} finally {
			restore_error_handler();
		}

		if (is_resource($fp)) {
			$this->lastOpenError = '';
			return $fp;
		}
		$this->lastOpenError = preg_replace('/^fopen\(.*?\): /s', '', implode(' / ', $messages));
		return false;
	}

	/**
	 * Returns true when the state of the file system proves that the target cannot be opened:
	 * the path is a directory, the file is read-only, or it cannot be created.
	 *
	 * @param string $file Target file path
	 * @return boolean
	 */
	protected function isTargetUnusable($file) {
		clearstatcache(true, $file);
		if (@is_dir($file)) {
			return true;
		}
		if (@file_exists($file)) {
			return !@is_writable($file);
		}
		$dir = dirname($file);
		return !@is_dir($dir) || !@is_writable($dir);
	}

	/**
	 * Returns true when the error message describes a failure that is normally permanent.
	 * Unknown messages, including Windows sharing violations ("Resource temporarily
	 * unavailable"), are considered temporary.
	 *
	 * @param string $message
	 * @return boolean
	 */
	protected function isPermanentErrorMessage($message) {
		return preg_match('/permission denied|operation not permitted|open_basedir restriction'
			. '|read-only file system|invalid argument|no such file or directory'
			. '|not a directory|is a directory|file ?name too long/i', (string) $message) === 1;
	}

	/**
	 * Stops the appender after a permanent target failure.
	 * Uses warn() like the original library: the appender is closed and a
	 * configuration/IO warning is raised.
	 *
	 * @param string $message
	 */
	protected function failPermanently($message) {
		if ($this->hasPendingOutput()) {
			$this->spillPendingToErrorLog();
		}
		$this->resetFileHandle();
		$this->closed = true;
		$this->warn($message);
	}

	/**
	 * Opens the target file, retrying transient failures such as Windows sharing violations.
	 * PHP warnings are captured, so a temporary lock cannot reach the application error
	 * handler (which would otherwise re-enter the logger and abort the request).
	 *
	 * An error such as "Permission denied" that the file system state does not explain can
	 * be short-lived on Windows (e.g. file being deleted). It is only declared permanent
	 * when every attempt failed that way.
	 *
	 * @param string $file Target file path
	 * @param string $mode fopen() mode
	 * @return resource|false
	 */
	protected function fopenWithRetry($file, $mode) {
		$attempts = max(1, (int) $this->openRetryAttempts);
		$delayUs = max(0, (int) $this->openRetryDelayUs);
		$maxDelayUs = max($delayUs, (int) $this->openRetryMaxDelayUs);
		$allPermanent = true;
		$this->lastOpenPermanent = false;

		for ($attempt = 1; $attempt <= $attempts; $attempt++) {
			$fp = $this->tryOpen($file, $mode);
			if ($fp !== false) {
				return $fp;
			}
			if (!$this->isPermanentErrorMessage($this->lastOpenError)) {
				$allPermanent = false;
			} else if ($this->isTargetUnusable($file)) {
				$this->lastOpenPermanent = true;
				return false;
			}
			if ($attempt < $attempts && $delayUs > 0) {
				// Small jitter, as NLog does, so concurrent workers do not retry in lockstep.
				$sleepUs = $delayUs + mt_rand(0, (int) max(1, $delayUs / 2));
				usleep(min($sleepUs, $maxDelayUs));
				$delayUs = min($delayUs * 2, $maxDelayUs);
			}
		}

		$this->lastOpenPermanent = $allPermanent;
		return false;
	}

	/**
	 * Reports a logging failure without going through the application logger.
	 * error_log() writes to the PHP/SAPI log and does not call the user error handler.
	 *
	 * @param string $message
	 */
	protected function reportLoggingFailure($message) {
		$now = time();
		foreach ($this->lastFailureReports as $reported => $time) {
			if (($now - $time) >= $this->failureReportIntervalSec) {
				unset($this->lastFailureReports[$reported]);
			}
		}
		if (isset($this->lastFailureReports[$message])) {
			return;
		}
		$this->lastFailureReports[$message] = $now;

		$id = get_class($this) . (empty($this->name) ? '' : ":{$this->name}");
		error_log("log4php: [$id]: $message");
	}

	/**
	 * Closes a broken file handle so the next log event can reopen the target.
	 * The appender itself stays active: a transient IO error must not disable logging
	 * for the rest of the request.
	 */
	protected function resetFileHandle() {
		if (is_resource($this->fp)) {
			@flock($this->fp, LOCK_UN);
			@fclose($this->fp);
		}
		$this->fp = null;
	}

	/**
	 * Returns true if the opened file does not exist any more. PHP opens files with
	 * FILE_SHARE_DELETE, so another process can delete the path while the handle stays valid.
	 *
	 * @return boolean
	 */
	private function isTargetDeleted() {
		// Other streams (php://stdout...) cannot always be tested with file_exists().
		$meta = stream_get_meta_data($this->fp);
		if (!isset($meta['wrapper_type']) || $meta['wrapper_type'] !== 'plainfile') {
			return false;
		}
		// The stat cache must be cleared to notice a deletion by another process.
		$file = $this->resolvePath($this->getTargetFile());
		clearstatcache(true, $file);
		return !@file_exists($file);
	}

	/**
	 * Opens the target file if needed.
	 *
	 * @return boolean
	 */
	protected function ensureFileOpen() {
		if (is_resource($this->fp)) {
			$now = time();
			if ($now < $this->nextTargetCheck) {
				return true;
			}
			$this->nextTargetCheck = $now + 1;
			if (!$this->isTargetDeleted()) {
				return true;
			}
			// Recreate the file on the next write.
			$this->resetFileHandle();
		}
		return $this->openFile();
	}
	
	/**
	 * Acquires the target file resource, creates the destination folder if 
	 * necessary. Writes layout header to file.
	 * 
	 * @return boolean FALSE if opening failed
	 */
	protected function openFile() {
		$file = (string) $this->getTargetFile();

		// fopen() and mkdir() throw a ValueError on such paths.
		if ($file === '' || strpos($file, "\0") !== false) {
			$this->failPermanently("Invalid target file [" . str_replace("\0", '\0', $file) . "]. Closing appender.");
			return false;
		}

		$file = $this->resolvePath($file);
		if (!$this->ensureTargetDirectory($file)) {
			$this->failPermanently("Failed creating target directory [" . dirname($file) . "]. Closing appender.");
			return false;
		}
		
		$reopening = ($this->openedTarget === $file);
		$mode = ($this->append || $reopening) ? 'a' : 'w';
		$fp = false;
		if ($this->inOpenFailure) {
			// A previous burst already waited. Probe once so later events stay cheap.
			$fp = $this->tryOpen($file, $mode);
		}
		if ($fp === false && (!$this->inOpenFailure || $this->isPermanentErrorMessage($this->lastOpenError))) {
			// First failure, or the reason has changed: a full burst decides if it is permanent.
			$fp = $this->fopenWithRetry($file, $mode);
			if ($fp === false && $this->lastOpenPermanent) {
				$this->failPermanently("Failed opening target file [$file]: {$this->lastOpenError}. Closing appender.");
				return false;
			}
		}
		if ($fp === false) {
			$this->fp = null;
			$this->inOpenFailure = true;
			$this->reportLoggingFailure("Failed opening target file [$file]: {$this->lastOpenError}.");
			return false;
		}

		$this->fp = $fp;
		$this->inOpenFailure = false;
		
		// Required when appending with concurrent access. The result is ignored because pipes
		// and devices such as /dev/stdout are not seekable; mode 'a' writes at the end anyway.
		if($mode === 'a') {
			@fseek($this->fp, 0, SEEK_END);
		}
		
		// When continuing a file after an IO error, its header is already there.
		$stat = $reopening ? @fstat($this->fp) : false;
		if ($stat !== false && $stat['size'] > 0) {
			return true;
		}
		
		// Write the header on the already opened handle. Do not go through write(),
		// which would try to recover and reopen recursively.
		if ($this->writeToOpenFile($this->layout->getHeader()) === false) {
			$this->resetFileHandle();
			$this->inOpenFailure = true;
			return false;
		}
		$this->openedTarget = $file;
		return true;
	}

	/**
	 * Writes a string to the already opened file.
	 *
	 * @param string $string
	 * @return boolean
	 */
	protected function writeToOpenFile($string) {
		if ($this->locking) {
			return $this->writeWithLocking($string);
		}
		return $this->writeWithoutLocking($string);
	}
	
	/**
	 * Returns true when buffered lines or a drop marker still need to be written.
	 *
	 * @return boolean
	 */
	protected function hasPendingOutput() {
		return !empty($this->pendingLines) || $this->droppedLineCount > 0;
	}

	/**
	 * Builds the marker written after a successful flush when lines were dropped.
	 *
	 * @return string
	 */
	protected function getDroppedLinesMarker() {
		return 'log4php: ' . $this->droppedLineCount
			. ' lines were not written to [' . $this->getTargetFile() . ']'
			. ' (pending buffer full during a file lock)'
			. PHP_EOL;
	}

	/**
	 * Keeps a formatted line in memory until the target file can be written again.
	 * When the buffer is full, the oldest lines are kept and the new line is dropped.
	 *
	 * @param string $string
	 */
	protected function enqueuePending($string) {
		if (!is_string($string)) {
			$string = LoggerUtils::toText($string);
		}
		$length = strlen($string);
		if ($length === 0) {
			return;
		}
		$this->registerShutdownFlush();

		if (count($this->pendingLines) >= $this->maxPendingLines
			|| ($this->pendingBytes + $length) > $this->maxPendingBytes) {
			$this->droppedLineCount++;
			$this->reportLoggingFailure(
				"Pending log buffer is full for [" . $this->getTargetFile() . "]; further lines will be dropped until the file is writable again."
			);
			return;
		}

		$this->pendingLines[] = $string;
		$this->pendingBytes += $length;
	}

	/**
	 * Destructors are not called after a fatal error (timeout, memory limit), but shutdown
	 * functions are. Registered only when a line has to be buffered. The weak reference
	 * keeps the normal life cycle of the appender (PHP >= 7.4).
	 */
	private function registerShutdownFlush() {
		if ($this->shutdownFlushRegistered || !class_exists('WeakReference', false)) {
			return;
		}
		$this->shutdownFlushRegistered = true;
		$reference = WeakReference::create($this);
		register_shutdown_function(static function () use ($reference) {
			$appender = $reference->get();
			if ($appender !== null && !$appender->closed) {
				$appender->flushOrSpillPending();
			}
		});
	}

	/**
	 * Writes buffered lines, then the drop marker if needed.
	 * Lines already written are removed from the buffer immediately so a later
	 * failure cannot duplicate them.
	 *
	 * @return boolean TRUE if nothing remains pending
	 */
	protected function flushPendingOutput() {
		if (!is_resource($this->fp)) {
			return false;
		}

		while (!empty($this->pendingLines)) {
			$line = $this->pendingLines[0];
			if (!$this->writeToOpenFile($line)) {
				return false;
			}
			array_shift($this->pendingLines);
			$this->pendingBytes -= strlen($line);
			if ($this->pendingBytes < 0) {
				$this->pendingBytes = 0;
			}
		}

		if ($this->droppedLineCount > 0) {
			if (!$this->writeToOpenFile($this->getDroppedLinesMarker())) {
				return false;
			}
			$this->droppedLineCount = 0;
		}

		return true;
	}

	/**
	 * Last-chance flush used at the end of a request or before a daily rollover.
	 * If the target file is still unavailable, remaining lines are copied to error_log().
	 */
	protected function flushOrSpillPending() {
		if (!$this->hasPendingOutput()) {
			return;
		}

		// Last chance: allow a full retry burst even if a previous open already failed.
		$this->inOpenFailure = false;
		if ($this->ensureFileOpen() && $this->flushPendingOutput()) {
			return;
		}

		$this->spillPendingToErrorLog();
	}

	/**
	 * Writes remaining buffered lines to the PHP/SAPI log so they are not lost
	 * when the target file is still locked at the end of the request.
	 */
	protected function spillPendingToErrorLog() {
		$id = get_class($this) . (empty($this->name) ? '' : ":{$this->name}");
		foreach ($this->pendingLines as $line) {
			error_log('log4php: [' . $id . ']: ' . rtrim($line, "\r\n"));
		}
		if ($this->droppedLineCount > 0) {
			error_log('log4php: [' . $id . ']: ' . rtrim($this->getDroppedLinesMarker(), "\r\n"));
		}
		$this->pendingLines = array();
		$this->pendingBytes = 0;
		$this->droppedLineCount = 0;
	}

	/**
	 * Writes a string to the target file. Opens file if not already open.
	 * If the file is temporarily unavailable, the line is kept in a bounded
	 * memory buffer and flushed later, including at the end of the request.
	 * If the write fails, closes the handle, reopens, and retries the same
	 * payload once (Monolog StreamHandler pattern).
	 *
	 * @param string $string Data to write.
	 */
	protected function write($string) {
		if (!is_string($string)) {
			$string = LoggerUtils::toText($string);
		}

		if ($this->closed) {
			return;
		}

		if ($this->hasPendingOutput()) {
			if ($this->ensureFileOpen() && $this->flushPendingOutput()) {
				// Recovered: buffered lines are on disk, continue with the current line.
			} else {
				if ($this->closed) {
					return;
				}
				$this->resetFileHandle();
				$this->enqueuePending($string);
				return;
			}
		}

		if (!$this->ensureFileOpen()) {
			if ($this->closed) {
				return;
			}
			$this->enqueuePending($string);
			return;
		}

		if ($this->writeToOpenFile($string)) {
			return;
		}

		$this->resetFileHandle();
		$this->inOpenFailure = false;
		if ($this->ensureFileOpen() && $this->flushPendingOutput() && $this->writeToOpenFile($string)) {
			return;
		}

		if ($this->closed) {
			return;
		}
		$this->resetFileHandle();
		$this->enqueuePending($string);
	}
	
	protected function writeWithLocking($string) {
		if (!is_resource($this->fp)) {
			return false;
		}
		if(@flock($this->fp, LOCK_EX)) {
			$ok = $this->writeBytes($string, true);
			@flock($this->fp, LOCK_UN);
			return $ok;
		}

		$this->reportLoggingFailure("Failed locking file for writing [" . $this->getTargetFile() . "].");
		return false;
	}
	
	protected function writeWithoutLocking($string) {
		if (!is_resource($this->fp)) {
			return false;
		}
		return $this->writeBytes($string, false);
	}
	
	/**
	 * Writes the whole string to the opened file. A short write (e.g. disk full) is a
	 * failure: the caller will write the complete string again later.
	 *
	 * @param string $string
	 * @param boolean $locked TRUE if the exclusive lock is held, which makes it safe to
	 *     remove an incomplete fragment from the end of the file.
	 * @return boolean
	 */
	protected function writeBytes($string, $locked) {
		if (!is_string($string)) {
			$string = LoggerUtils::toText($string);
		}
		$written = @fwrite($this->fp, $string);
		if ($written === strlen($string)) {
			return true;
		}
		
		if ($locked && $written > 0) {
			$stat = @fstat($this->fp);
			if ($stat !== false && $stat['size'] >= $written) {
				@ftruncate($this->fp, $stat['size'] - $written);
				// In mode 'w' the position would stay after the new end and leave a gap.
				@fseek($this->fp, 0, SEEK_END);
			}
		}
		$this->reportLoggingFailure("Failed writing to file [" . $this->getTargetFile() . "].");
		return false;
	}
	
	public function activateOptions() {
		if (empty($this->file)) {
			$this->warn("Required parameter 'file' not set. Closing appender.");
			$this->closed = true;
			return;
		}
	}
	
	/**
	 * Writes the layout footer. A file deleted in the meantime is not created again just
	 * for the footer.
	 */
	protected function writeFooter() {
		$footer = LoggerUtils::toText($this->layout->getFooter());
		if ($footer !== '' && is_resource($this->fp) && !$this->isTargetDeleted()) {
			$this->write($footer);
		}
	}

	public function close() {
		if ($this->closed) {
			return;
		}

		// End of request: try to write anything kept while the file was locked.
		$this->flushOrSpillPending();

		if (is_resource($this->fp)) {
			$this->writeFooter();
			if ($this->hasPendingOutput()) {
				// Footer could not be written to the target file either.
				$this->flushOrSpillPending();
			}
			if (is_resource($this->fp)) {
				@fclose($this->fp);
			}
		}
		$this->fp = null;
		$this->closed = true;
	}

	public function append(LoggerLoggingEvent $event) {
		$this->write($this->layout->format($event));
	}
	
	/**
	 * Sets the 'file' parameter.
	 * @param string $file
	 */
	public function setFile($file) {
		$this->setString('file', $file);
	}
	
	/**
	 * Returns the 'file' parameter.
	 * @return string
	 */
	public function getFile() {
		return $this->file;
	}
	
	/**
	 * Returns the 'append' parameter.
	 * @return boolean
	 */
	public function getAppend() {
		return $this->append;
	}

	/**
	 * Sets the 'append' parameter.
	 * @param boolean $append
	 */
	public function setAppend($append) {
		$this->setBoolean('append', $append);
	}

	/**
	 * Sets the 'file' parmeter. Left for legacy reasons.
	 * @param string $fileName
	 * @deprecated Use setFile() instead.
	 */
	public function setFileName($fileName) {
		$this->setFile($fileName);
	}
	
	/**
	 * Returns the 'file' parmeter. Left for legacy reasons.
	 * @return string
	 * @deprecated Use getFile() instead.
	 */
	public function getFileName() {
		return $this->getFile();
	}
}
