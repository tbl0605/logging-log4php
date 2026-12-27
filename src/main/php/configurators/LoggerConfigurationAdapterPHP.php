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
 * Converts PHP configuration files to a PHP array.
 * 
 * The file should only hold the PHP config array preceded by "return".
 * 
 * Example PHP config file:
 * <code>
 * <?php
 * return array(
 *   'rootLogger' => array(
 *     'level' => 'info',
 *     'appenders' => array('default')
 *   ),
 *   'appenders' => array(
 *     'default' => array(
 *       'class' => 'LoggerAppenderEcho',
 *       'layout' => array(
 *       	'class' => 'LoggerLayoutSimple'
 *        )
 *     )
 *   )
 * )
 * ?>
 * </code>
 * 
 * @package log4php
 * @subpackage configurators
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache License, Version 2.0
 * @version $Revision$
 * @since 2.2
 */
class LoggerConfigurationAdapterPHP implements LoggerConfigurationAdapter
{
	public function convert($url) {
		if (!@file_exists($url)) {
			throw new LoggerException("File [$url] does not exist.");
		}
		
		// Load the config file
		// error_get_last() is not updated when the application error handler returns true.
		$error = 'unknown error';
		set_error_handler(function ($severity, $message) use (&$error) {
			$error = trim($message);
			return true;
		});
		try {
			$data = file_get_contents($url);
		} finally {
			restore_error_handler();
		}
		if ($data === false) {
			throw new LoggerException("Error loading config file: $error");
		}
		
		// Since PHP 7, eval() throws a ParseError instead of returning false.
		try {
			$config = @eval('?>' . $data);
		} catch (ParseError $e) {
			throw new LoggerException("Error parsing configuration: {$e->getMessage()} in $url on line {$e->getLine()}", 0, $e);
		}
		
		if (empty($config)) {
			throw new LoggerException("Invalid configuration: empty configuration array.");
		}
		
		if (!is_array($config)) {
			throw new LoggerException("Invalid configuration: not an array.");
		}
		
		return $config;
	}
}

