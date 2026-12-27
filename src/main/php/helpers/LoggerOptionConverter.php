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
 * A convenience class to convert property values to specific types.
 *
 * @version $Revision$ 
 * @package log4php
 * @subpackage helpers
 * @since 0.5
 */
class LoggerOptionConverter {
	
	/** String values which are converted to boolean TRUE. */
	private static $trueValues = array('1', 'true', 'yes', 'on');
	
	/** 
	 * String values which are converted to boolean FALSE.
	 * 
	 * Note that an empty string must convert to false, because 
	 * parse_ini_file() which is used for parsing configuration 
	 * converts the value _false_ to an empty string.
	 */
	private static $falseValues = array('0', 'false', 'no', 'off', '');
	
	/**
	 * Read a predefined var.
	 *
	 * It returns a value referenced by <var>$key</var> using this search criteria:
	 * - if <var>$key</var> is a constant then return it. Else
	 * - if <var>$key</var> is set in <var>$_ENV</var> then return it. Else
	 * - return <var>$def</var>. 
	 *
	 * @param string $key The key to search for.
	 * @param string $def The default value to return.
	 * @return string	the string value of the system property, or the default
	 *					value if there is no property with that key.
	 */
	public static function getSystemProperty($key, $def) {
		if(defined($key)) {
			return (string)constant($key);
		} else if(isset($_SERVER[$key])) {
			return (string)$_SERVER[$key];
		} else if(isset($_ENV[$key])) {
			return (string)$_ENV[$key];
		} else {
			return $def;
		}
	}

	/** Converts $value to boolean, or throws an exception if not possible. */
	public static function toBooleanEx($value) {
		if (isset($value)) {
			if (is_bool($value)) {
				return $value;
			}
			if (!is_scalar($value)) {
				throw new LoggerException("Given value [" . LoggerUtils::exportValue($value) . "] cannot be converted to boolean.");
			}
			$value = strtolower(trim((string) $value));
			if (in_array($value, self::$trueValues)) {
				return true;
			}
			if (in_array($value, self::$falseValues)) {
				return false;
			}
		}
		
		throw new LoggerException("Given value [" . LoggerUtils::exportValue($value) . "] cannot be converted to boolean.");
	}
	
	/** 
	 * Converts $value to integer, or throws an exception if not possible. 
	 * Floats cannot be converted to integer.
	 */
	public static function toIntegerEx($value) {
		if (is_integer($value)) {
			return $value;
		}
		// Casting INF, NAN or a large float raises a warning since PHP 8.5. Numeric strings are left to the comparison below.
		if (is_float($value) && (!is_finite($value) || $value < PHP_INT_MIN || $value >= PHP_INT_MAX)) {
			throw new LoggerException("Given value [" . LoggerUtils::exportValue($value) . "] cannot be converted to integer.");
		}
		if (is_numeric($value) && ($value == (int) $value)) {
			return (int) $value;
		}
	
		throw new LoggerException("Given value [" . LoggerUtils::exportValue($value) . "] cannot be converted to integer.");
	}
	
	/** Converts $value to a number (int or float), or throws an exception if not possible. */
	public static function toNumericEx($value) {
		if (is_int($value) || is_float($value)) {
			return $value;
		}
		if (is_numeric($value)) {
			return $value + 0;
		}
	
		throw new LoggerException("Given value [" . LoggerUtils::exportValue($value) . "] cannot be converted to number.");
	}
	
	/**
	 * Converts $value to integer, or throws an exception if not possible.
	 * Floats cannot be converted to integer.
	 */
	public static function toPositiveIntegerEx($value) {
		if (is_integer($value) && $value > 0) {
			return $value;
		}
		if (is_float($value) && (!is_finite($value) || $value >= PHP_INT_MAX)) {
			throw new LoggerException("Given value [" . LoggerUtils::exportValue($value) . "] cannot be converted to a positive integer.");
		}
		if (is_numeric($value) && ($value == (int) $value) && $value > 0) {
			return (int) $value;
		}
	
		throw new LoggerException("Given value [" . LoggerUtils::exportValue($value) . "] cannot be converted to a positive integer.");
	}

	/** Converts the value to a level. Throws an exception if not possible. */
	public static function toLevelEx($value) {
		if ($value instanceof LoggerLevel) {
			return $value;
		}
		$level = LoggerLevel::toLevel($value);
		if ($level === null) {
			throw new LoggerException("Given value [" . LoggerUtils::exportValue($value) . "] cannot be converted to a logger level.");
		}
		return $level;
	}

	/**
	 * Converts a value to a valid file size (int).
	 * 
	 * Supports 'KB', 'MB' and 'GB' suffixes, where KB = 1024 B etc. 
	 *
	 * The final value will be rounded to the nearest integer.
	 *
	 * Examples:
	 * - '100' => 100
	 * - '100.12' => 100
	 * - '100KB' => 102400
	 * - '1.5MB' => 1572864
	 * 
	 * @param mixed $value File size (optionally with suffix).
	 * @return integer Parsed file size.
	 */
	public static function toFileSizeEx($value) {
		
		if (empty($value)) {
			throw new LoggerException("Empty value cannot be converted to a file size.");
		}
		
		if (!is_numeric($value) && !is_string($value)) {
			throw new LoggerException("Given value [" . LoggerUtils::exportValue($value) . "] cannot be converted to a file size.");
		}
		
		$size = null;
		if (is_numeric($value)) {
			$size = $value + 0;
		} else if (preg_match('/^([0-9]+\.?[0-9]*|\.[0-9]+)(KB|MB|GB)$/', strtoupper(trim($value)), $matches)) {
			$units = array('KB' => 1024, 'MB' => 1048576, 'GB' => 1073741824);
			$size = $matches[1] * $units[$matches[2]];
		}
		
		// The range is checked before the cast. NULL and NAN are rejected too.
		if (!($size >= 1 && $size < PHP_INT_MAX)) {
			throw new LoggerException("Given value [$value] cannot be converted to a file size.");
		}
		return (int) $size;
	}

	/** 
	 * Converts a value to string, or throws an exception if not possible. 
	 * 
	 * Objects can be converted to string if they implement the magic 
	 * __toString() method.
	 * 
	 */
	public static function toStringEx($value) {
		if (is_string($value)) {
			return $value;
		}
		if (is_numeric($value)) {
			return (string) $value;
		}
		if (is_object($value) && method_exists($value, '__toString')) {
			// Calling __toString() directly: a non-string return is a TypeError on PHP 8.
			try {
				$text = $value->__toString();
			} catch (Throwable $e) {
				throw new LoggerException("Given value [" . LoggerUtils::exportValue($value) . "] cannot be converted to string.");
			}
			if (is_string($text)) {
				return $text;
			}
		}
	
		throw new LoggerException("Given value [" . LoggerUtils::exportValue($value) . "] cannot be converted to string.");
	}
	
	/**
	 * Performs value substitution for string options.
	 * 
	 * An option can contain PHP constants delimited by '${' and '}'.
	 * 
	 * E.g. for input string "some ${FOO} value", the method will attempt 
	 * to substitute ${FOO} with the value of constant FOO if it exists.
	 * 
	 * Therefore, if FOO is a constant, and it has value "bar", the resulting 
	 * string will be "some bar value". 
	 * 
	 * If the constant is not defined, it will be replaced by an empty string, 
	 * and the resulting string will be "some  value". 
	 * 
	 * @param string $string String on which to perform substitution.
	 * @return string
	 */
	public static function substConstants($string) {
		preg_match_all('/\${([^}]+)}/', $string, $matches);
		
		foreach($matches[1] as $key => $match) {
			$match = trim($match);
			$search = $matches[0][$key];
			$replacement = defined($match) ? constant($match) : '';
			if (!is_scalar($replacement) && $replacement !== null) {
				$replacement = LoggerUtils::toText($replacement);
			}
			$string = str_replace($search, (string) $replacement, $string);
		}
		return $string;
	}
}
