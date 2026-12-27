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
 * Contains various helper methods.
 * 
 * @package log4php
 * @subpackage helpers
 * @since 2.3
 */
class LoggerUtils {
	
	/** Maps strftime format specifiers to date() format characters. */
	private static $strftimeToDate = array(
		'%Y' => 'Y',
		'%y' => 'y',
		'%m' => 'm',
		'%B' => 'F',
		'%b' => 'M',
		'%d' => 'd',
		'%H' => 'H',
		'%I' => 'h',
		'%M' => 'i',
		'%S' => 's',
		'%p' => 'A',
		'%P' => 'a',
		'%A' => 'l',
		'%a' => 'D',
		'%c' => 'Y-m-d H:i:s',
		'%x' => 'm/d/Y',
		'%X' => 'H:i:s',
		'%D' => 'm/d/y',
		'%F' => 'Y-m-d',
		'%T' => 'H:i:s',
		'%R' => 'H:i',
		'%r' => 'h:i:s A',
		'%z' => 'O',
		'%Z' => 'T',
		'%w' => 'w',
	);
	
	/**
	 * Formats a timestamp using a strftime-style format string.
	 *
	 * Uses strftime() when available. Otherwise converts common strftime
	 * specifiers with date(), in English. Unrecognized specifiers trigger a
	 * warning and are left unchanged.
	 *
	 * @param string $format strftime-style format string
	 * @param integer $timestamp Unix timestamp
	 * @return string
	 */
	public static function strftime($format, $timestamp) {
		if (function_exists('strftime')) {
			// Deprecated since PHP 8.1 but still available: keep the same output, without the notice.
			return @strftime($format, $timestamp);
		}
		$unsupported = false;
		// Only the specifiers are given to date(), which would also interpret the other letters.
		$result = preg_replace_callback('/%[a-zA-Z%]/', function($match) use ($timestamp, &$unsupported) {
			$text = self::formatSpecifier($match[0], $timestamp);
			if ($text === null) {
				$unsupported = true;
				return $match[0];
			}
			return $text;
		}, $format);
		if ($unsupported) {
			trigger_error(
				"log4php: strftime format [$format] contains specifiers which are not supported without strftime(). Output may be incorrect.",
				E_USER_WARNING
			);
		}
		return $result;
	}
	
	/**
	 * Formats one strftime specifier with date().
	 * @return string|null null if the specifier is not supported.
	 */
	private static function formatSpecifier($specifier, $timestamp) {
		if (isset(self::$strftimeToDate[$specifier])) {
			return date(self::$strftimeToDate[$specifier], $timestamp);
		}
		switch ($specifier) {
			case '%%':
				return '%';
			case '%n':
				return "\n";
			case '%t':
				return "\t";
			case '%e': // Day of the month, padded with a space
				return sprintf('%2d', date('j', $timestamp));
			case '%j': // Day of the year, from 001 to 366
				return sprintf('%03d', date('z', $timestamp) + 1);
			case '%U': // Week of the year, starting with the first Sunday
				return sprintf('%02d', (int) ((date('z', $timestamp) + 7 - date('w', $timestamp)) / 7));
			case '%W': // Week of the year, starting with the first Monday
				return sprintf('%02d', (int) ((date('z', $timestamp) + 8 - date('N', $timestamp)) / 7));
		}
		return null;
	}
	
	/**
 	 * Splits a fully qualified class name into fragments delimited by the 
 	 * namespace separator (\). 
 	 * 
 	 * For backward compatibility, a dot (.) can be used as a delimiter as
 	 * well. 
	 * 
	 * @param string $name
	 * 
	 * @return array Class name split into fragments.
	 */
	public static function tokenizeClassName($name) {
		$name = str_replace('.', '\\', $name);
		$name = trim($name, ' \\');
		$fragments = explode('\\', $name);
		
		foreach($fragments as $key => $fragment) {
			if (trim($fragment) === '') {
				unset($fragments[$key]);
			}
		}
		
		return $fragments;
	}
	
	/**
	 * Attempts to shorten the given class name to the desired length.
	 * 
	 * This is done by separating the class name into fragments (delimited
	 * by \ or .) and trimming individual fragments, starting with the left,
	 * until desired length has been reached. 
	 * 
	 * The final fragment (i.e. class name) will never be shortened so the 
	 * result may still be longer than given length.
	 * 
	 * @param string $name The (qualified) class name.  
	 * @param integer $length The length to shorten to. If null or 0 is given,
	 * the name will be returned without shortening. 
	 */
	public static function shortenClassName($name, $length) {
		if ($length === null || $length < 0) {
			return $name;
		}
		
		$name = str_replace('.', '\\', $name);
		$name = trim($name, ' \\');
		
		// Check if any shortening is required
		$currentLength = strlen($name);
		if ($currentLength <= $length) {
			return $name;
		}
	
		// Split name into fragments
		$fragments = explode('\\', $name);

		// If zero length is specified, return only last fragment
		if ($length == 0) {
			return array_pop($fragments);
		}
		
		// If the name splits to only one fragment, then it cannot be shortened
		$count = count($fragments);
		if ($count == 1) {
			return $name;
		}
	
		foreach($fragments as $key => &$fragment) {
	
			// Never shorten last fragment
			if ($key == $count - 1) {
				break;
			}
	
			// Check for empty fragments (shouldn't happen but it's possible)
			$fragLen = strlen($fragment);
			if ($fragLen <= 1) {
				continue;
			}
	
			// Shorten fragment to one character and check if total length satisfactory
			$fragment = substr($fragment, 0, 1);
			$currentLength = $currentLength - $fragLen + 1;
	
			if ($currentLength <= $length) {
				break;
			}
		}
		unset($fragment);
	
		return implode('\\', $fragments);
	}

	/**
	 * Converts any value to a string without raising an error.
	 *
	 * A closure is replaced by its result. Arrays and objects which have no string
	 * representation are not dumped: they can be large or hold sensitive data.
	 * A failed conversion is replaced by a short placeholder, so a bad value
	 * cannot abort the request.
	 *
	 * @param mixed $value
	 * @return string
	 */
	public static function toText($value) {
		if ($value instanceof Closure) {
			try {
				$value = $value();
			} catch (Throwable $e) {
				return 'Object(Closure)';
			}
		}
		if (is_array($value)) {
			return 'Array';
		}
		if (is_object($value)) {
			if (!method_exists($value, '__toString')) {
				return 'Object(' . get_class($value) . ')';
			}
			try {
				$text = $value->__toString();
			} catch (Throwable $e) {
				return 'Object(' . get_class($value) . ')';
			}
			return is_string($text) ? $text : 'Object(' . get_class($value) . ')';
		}
		try {
			return (string) $value;
		} catch (Throwable $e) {
			return gettype($value);
		}
	}

	/**
	 * Returns a string representation of a configuration value.
	 *
	 * var_export() raises a warning for circular references. That warning must
	 * not reach the application error handler. When the export cannot be
	 * completed, a short placeholder is returned instead.
	 *
	 * @param mixed $value
	 * @return string
	 */
	public static function exportValue($value) {
		$failed = false;
		set_error_handler(function () use (&$failed) {
			$failed = true;
			return true;
		});
		try {
			$text = var_export($value, true);
		} catch (Throwable $e) {
			$failed = true;
			$text = null;
		} finally {
			restore_error_handler();
		}
		if ($failed || !is_string($text)) {
			return self::toText($value);
		}
		return $text;
	}
}

