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
 *
 * @package log4php
 */

/**
 * LoggerAppenderRollingFile writes logging events to a specified file. The 
 * file is rolled over after a specified size has been reached.
 * 
 * This appender uses a layout.
 *
 * ## Configurable parameters: ##
 * 
 * - **file** - Path to the target file.
 * - **append** - If set to true, the appender will append to the file, 
 *     otherwise the file contents will be overwritten.
 * - **maxBackupIndex** - Maximum number of backup files to keep. Default is 1.
 *     If set to 0, the log file is truncated when it reaches maxFileSize and no
 *     backup files are created.
 * - **maxFileSize** - Maximum allowed file size (in bytes) before rolling 
 *     over. Suffixes "KB", "MB" and "GB" are allowed. 10KB = 10240 bytes, etc.
 *     Default is 10M.
 * - **compress** - If set to true, rolled-over files will be compressed. 
 *     Requires the zlib extension.
 *
 * @version $Revision$
 * @package log4php
 * @subpackage appenders
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache License, Version 2.0
 * @link http://logging.apache.org/log4php/docs/appenders/rolling-file.html Appender documentation
 */
class LoggerAppenderRollingFile extends LoggerAppenderFile {

	/** Compressing backup files is done in chunks, this determines how large. */
	const COMPRESS_CHUNK_SIZE = 102400; // 100KB
	
	/**
	 * The maximum size (in bytes) that the output file is allowed to reach 
	 * before being rolled over to backup files.
	 *
	 * The default maximum file size is 10MB (10485760 bytes). Maximum value 
	 * for this option may depend on the file system.
	 *
	 * @var integer
	 */
	protected $maxFileSize = 10485760;
	
	/**
	 * Set the maximum number of backup files to keep around.
	 * 
	 * Determines how many backup files are kept before the oldest is erased. 
	 * This option takes a positive integer value. If set to zero, then there 
	 * will be no backup files and the log file will be truncated when it 
	 * reaches <var>maxFileSize</var>.
	 * 
	 * There is one backup file by default.
	 *
	 * @var integer 
	 */
	protected $maxBackupIndex = 1;
	
	/**
	 * The <var>compress</var> parameter determindes the compression with zlib. 
	 * If set to true, the rollover files are compressed and saved with the .gz extension.
	 * @var boolean
	 */
	protected $compress = false;

	/**
	 * Set to true in the constructor if PHP >= 5.3.0. In that case clearstatcache
	 * supports conditional clearing of statistics.
	 * @var boolean
	 * @see http://php.net/manual/en/function.clearstatcache.php
	 */
	private $clearConditional = false;
	
	/**
	 * Get the maximum size that the output file is allowed to reach
	 * before being rolled over to backup files.
	 * @return integer
	 */
	public function getMaximumFileSize() {
		return $this->maxFileSize;
	}

	public function __construct($name = '') {
		parent::__construct($name);
		if (version_compare(PHP_VERSION, '5.3.0') >= 0) {
			$this->clearConditional = true;
		}
	}
	
	/**
	 * Implements the usual roll over behaviour.
	 *
	 * If MaxBackupIndex is positive, then files File.1, ..., File.MaxBackupIndex -1 are renamed to File.2, ..., File.MaxBackupIndex. 
	 * Moreover, File is renamed File.1 and closed. A new File is created to receive further log output.
	 * 
	 * If MaxBackupIndex is equal to zero, then the File is truncated with no backup files created.
	 * 
	 * Rollover must be called while the file is locked so that it is safe for concurrent access. 
	 * 
	 * @throws LoggerException If any part of the rollover procedure fails.
	 */
	private function rollOver() {
		// If maxBackups <= 0, then there is no file renaming to be done.
		if($this->maxBackupIndex > 0) {
			// Only shift the archives up to the first free index. A rollover that failed
			// halfway leaves a gap; trying again must not delete one more old archive.
			$free = 1;
			while ($free < $this->maxBackupIndex && @file_exists($this->getBackupFile($free))) {
				$free++;
			}

			// Delete the oldest file, to keep Windows happy.
			$file = $this->getBackupFile($free);
			if (@file_exists($file) && !@unlink($file)) {
				throw new LoggerException("Unable to delete oldest backup file from [$file].");
			}

			// Map {(free - 1), ..., 2, 1} to {free, ..., 3, 2}
			$this->renameArchievedLogs($free);
	
			// Backup the active file
			$this->moveToBackup($this->resolvePath($this->file));
		}
		
		// Truncate the active file
		if (!is_resource($this->fp) || @ftruncate($this->fp, 0) === false) {
			if ($this->maxBackupIndex > 0) {
				// The active file still has its content: do not keep a duplicate that the
				// next rollover would archive, pushing out an older backup.
				@unlink($this->getBackupFile(1));
			}
			throw new LoggerException("Unable to truncate active log file [" . $this->file . "].");
		}
		if (@rewind($this->fp) === false) {
			throw new LoggerException("Unable to rewind active log file [" . $this->file . "].");
		}
	}
	
	/** Returns the path of the backup file with the given index. */
	private function getBackupFile($index) {
		return $this->resolvePath($this->file) . '.' . $index . ($this->compress ? '.gz' : '');
	}
	
	private function moveToBackup($source) {
		$target = $this->getBackupFile(1);
		try {
			if ($this->compress) {
				$this->compressFile($source, $target);
			} else if (!@copy($source, $target)) {
				throw new LoggerException("Unable to copy [$source] to [$target].");
			}
		} catch (LoggerException $ex) {
			// The active file is kept. Remove the incomplete backup, otherwise the next
			// rollover would archive it and push out a complete one.
			@unlink($target);
			throw $ex;
		}
	}
	
	private function compressFile($source, $target) {
		$target = 'compress.zlib://' . $target;

		// Copy first: on Windows the active handle is opened in append mode and
		// flock()'ed, so a second reader can fail with Permission denied.
		$snapshot = $source . '.compressing';
		if (!@copy($source, $snapshot)) {
			throw new LoggerException("Unable to snapshot file for compression: [$source].");
		}

		$fin = @fopen($snapshot, 'rb');
		if ($fin === false) {
			@unlink($snapshot);
			throw new LoggerException("Unable to open file for reading: [$snapshot].");
		}
		
		$fout = @fopen($target, 'wb');
		if ($fout === false) {
			@fclose($fin);
			@unlink($snapshot);
			throw new LoggerException("Unable to open file for writing: [$target].");
		}
	
		while (!feof($fin)) {
			$chunk = @fread($fin, self::COMPRESS_CHUNK_SIZE);
			if ($chunk === false) {
				@fclose($fin);
				@fclose($fout);
				@unlink($snapshot);
				throw new LoggerException("Failed reading file to compress: [$source].");
			}
			if ($chunk === '') {
				break;
			}
			if (@fwrite($fout, $chunk) !== strlen($chunk)) {
				@fclose($fin);
				@fclose($fout);
				@unlink($snapshot);
				throw new LoggerException("Failed writing to compressed file.");
			}
		}
	
		@fclose($fin);
		$closed = @fclose($fout);
		@unlink($snapshot);
		if ($closed === false) {
			throw new LoggerException("Failed closing compressed file.");
		}
	}
	
	private function renameArchievedLogs($free) {
		for($i = $free - 1; $i >= 1; $i--) {
			$source = $this->getBackupFile($i);
			if(@file_exists($source)) {
				$target = $this->getBackupFile($i + 1);
				if (!@rename($source, $target)) {
					throw new LoggerException("Unable to rename [$source] to [$target].");
				}
			}
		}
	}
	
	/**
	 * Writes a string while holding the exclusive lock, then rolls over if needed.
	 *
	 * @param string $string
	 * @return boolean
	 */
	protected function writeToOpenFile($string) {
		if (!is_resource($this->fp)) {
			return false;
		}

		if(@flock($this->fp, LOCK_EX)) {
			if(!$this->writeBytes($string, true)) {
				@flock($this->fp, LOCK_UN);
				return false;
			}
			
			// Stats cache must be cleared, otherwise filesize() returns cached results
			// If supported (PHP 5.3+), clear only the state cache for the target file
			$file = $this->resolvePath($this->file);
			if ($this->clearConditional) {
				clearstatcache(true, $file);
			} else {
				clearstatcache();
			}
			
			// Rollover if needed. A failed rollover must not disable the appender:
			// the event is already written, and the next event can try again.
			if (@filesize($file) > $this->maxFileSize) {
				try {
					$this->rollOver();
				} catch (LoggerException $ex) {
					$this->reportLoggingFailure("Rollover failed: " . $ex->getMessage());
				}
			}
			
			@flock($this->fp, LOCK_UN);
			return true;
		}

		$this->reportLoggingFailure("Failed locking file for writing [" . $this->getTargetFile() . "].");
		return false;
	}
	
	public function activateOptions() {
		parent::activateOptions();
		
		if ($this->compress && !extension_loaded('zlib')) {
			$this->warn("The 'zlib' extension is required for file compression. Disabling compression.");
			$this->compress = false;
		}
	}
	
	/**
	 * Set the 'maxBackupIndex' parameter.
	 * Accepts 0 (truncate without backups) or a positive integer.
	 * @param integer $maxBackupIndex
	 */
	public function setMaxBackupIndex($maxBackupIndex) {
		if (is_integer($maxBackupIndex) && $maxBackupIndex >= 0) {
			$this->maxBackupIndex = $maxBackupIndex;
			return;
		}
		// The range is checked first: casting INF, NAN or 1e30 raises a warning since PHP 8.5.
		if (is_numeric($maxBackupIndex) && $maxBackupIndex >= 0 && $maxBackupIndex < PHP_INT_MAX && $maxBackupIndex == (int) $maxBackupIndex) {
			$this->maxBackupIndex = (int) $maxBackupIndex;
			return;
		}

		$value = LoggerUtils::exportValue($maxBackupIndex);
		$this->warn("Invalid value given for 'maxBackupIndex' property: [$value]. Expected a non-negative integer. Property not changed.");
	}
	
	/**
	 * Returns the 'maxBackupIndex' parameter.
	 * @return integer
	 */
	public function getMaxBackupIndex() {
		return $this->maxBackupIndex;
	}
	
	/**
	 * Set the 'maxFileSize' parameter.
	 * @param mixed $maxFileSize
	 */
	public function setMaxFileSize($maxFileSize) {
		$this->setFileSize('maxFileSize', $maxFileSize);
	}
	
	/**
	 * Returns the 'maxFileSize' parameter.
	 * @return integer
	 */
	public function getMaxFileSize() {
		return $this->maxFileSize;
	}
	
	/**
	 * Set the 'maxFileSize' parameter (kept for backward compatibility).
	 * @param mixed $maxFileSize
	 * @deprecated Use setMaxFileSize() instead.
	 */
	public function setMaximumFileSize($maxFileSize) {
		$this->warn("The 'maximumFileSize' parameter is deprecated. Use 'maxFileSize' instead.");
		return $this->setMaxFileSize($maxFileSize);
	}
	
	/**
	 * Sets the 'compress' parameter.
	 * @param boolean $compress
	 */
	public function setCompress($compress) {
		$this->setBoolean('compress', $compress);
	}
	
	/**
	 * Returns the 'compress' parameter.
	 * @param boolean 
	 */
	public function getCompress() {
		return $this->compress;
	}
}
