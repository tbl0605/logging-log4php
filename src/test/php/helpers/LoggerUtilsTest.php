<?php
/**
 * Licensed to the Apache Software Foundation (ASF) under one or more
 * contributor license agreements.  See the NOTICE file distributed with
 * this work for additional information regarding copyright ownership.
 * The ASF licenses this file to You under the Apache License, Version 2.0
 * (the "License"); you may not use this file except in compliance with
 * the License.  You may obtain a copy of the License at
 *
 *      http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 *
 * @category   tests
 * @package    log4php
 * @subpackage helpers
 * @license    http://www.apache.org/licenses/LICENSE-2.0 Apache License, Version 2.0
 * @version    $Revision$
 * @link       http://logging.apache.org/log4php
 */

/**
 * @group helpers
 */
class LoggerUtilsTest extends PHPUnit_Framework_TestCase {
	
	public function testShorten() {
		$name = 'org\\apache\\logging\\log4php\\Foo';
		
		$actual = LoggerUtils::shortenClassName($name, null);
		self::assertSame($name, $actual);
		
		$actual = LoggerUtils::shortenClassName($name, 0);
		self::assertSame('Foo', $actual);
		
		$actual = LoggerUtils::shortenClassName($name, 5);
		self::assertSame('o\\a\\l\\l\\Foo', $actual);
		
		$actual = LoggerUtils::shortenClassName($name, 16);
		self::assertSame('o\\a\\l\\l\\Foo', $actual);
		
		$actual = LoggerUtils::shortenClassName($name, 17);
		self::assertSame('o\\a\\l\\log4php\\Foo', $actual);
		
		$actual = LoggerUtils::shortenClassName($name, 25);
		self::assertSame('o\\a\\logging\\log4php\\Foo', $actual);
		
		$actual = LoggerUtils::shortenClassName($name, 28);
		self::assertSame('o\\apache\\logging\\log4php\\Foo', $actual);
		
		$actual = LoggerUtils::shortenClassName($name, 30);
		self::assertSame('org\\apache\\logging\\log4php\\Foo', $actual);
	}
	
	/** Dot separated notation must be supported for legacy reasons. */
	public function testShortenWithDots() {
		$name = 'org.apache.logging.log4php.Foo';
	
		$actual = LoggerUtils::shortenClassName($name, null);
		self::assertSame($name, $actual);
	
		$actual = LoggerUtils::shortenClassName($name, 0);
		self::assertSame('Foo', $actual);
	
		$actual = LoggerUtils::shortenClassName($name, 5);
		self::assertSame('o\a\l\l\Foo', $actual);
	
		$actual = LoggerUtils::shortenClassName($name, 16);
		self::assertSame('o\a\l\l\Foo', $actual);
	
		$actual = LoggerUtils::shortenClassName($name, 17);
		self::assertSame('o\a\l\log4php\Foo', $actual);
	
		$actual = LoggerUtils::shortenClassName($name, 25);
		self::assertSame('o\a\logging\log4php\Foo', $actual);
	
		$actual = LoggerUtils::shortenClassName($name, 28);
		self::assertSame('o\apache\logging\log4php\Foo', $actual);
	
		$actual = LoggerUtils::shortenClassName($name, 30);
		self::assertSame('org\apache\logging\log4php\Foo', $actual);
	}

	public function testToText() {
		self::assertSame('line', LoggerUtils::toText('line'));
		self::assertSame('Array', LoggerUtils::toText(array('x')));
		self::assertSame('Object(stdClass)', LoggerUtils::toText(new stdClass()));
		self::assertSame('', LoggerUtils::toText(null));
		self::assertSame('closure', LoggerUtils::toText(function () { return 'closure'; }));
		self::assertSame('Object(Closure)', LoggerUtils::toText(function () { throw new Exception('closure-failed'); }));
		self::assertSame('ok', LoggerUtils::toText(new LoggerUtilsTestString()));
		self::assertSame('Object(LoggerUtilsTestThrow)', LoggerUtils::toText(new LoggerUtilsTestThrow()));
		self::assertSame('Object(LoggerUtilsTestBadReturn)', LoggerUtils::toText(new LoggerUtilsTestBadReturn()));
	}

	public function testExportValue() {
		self::assertSame(var_export(null, true), LoggerUtils::exportValue(null));
		self::assertSame(var_export(true, true), LoggerUtils::exportValue(true));
		self::assertSame(var_export('foo', true), LoggerUtils::exportValue('foo'));
		self::assertSame(var_export(array('x'), true), LoggerUtils::exportValue(array('x')));
		self::assertSame(var_export(new stdClass(), true), LoggerUtils::exportValue(new stdClass()));

		$circular = new LoggerUtilsTestCircular();
		self::assertSame('Object(LoggerUtilsTestCircular)', LoggerUtils::exportValue($circular));

		$array = array();
		$array['self'] = &$array;
		self::assertSame('Array', LoggerUtils::exportValue($array));
	}
	
}

class LoggerUtilsTestCircular {
	public $self;
	public function __construct() {
		$this->self = $this;
	}
}

class LoggerUtilsTestString {
	public function __toString() { return 'ok'; }
}

class LoggerUtilsTestThrow {
	public function __toString() { throw new Exception('tostring-failed'); }
}

class LoggerUtilsTestBadReturn {
	public function __toString() { return array('x'); }
}