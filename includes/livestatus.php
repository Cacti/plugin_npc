<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Livestatus client for Nagios 4 and Naemon.
 *
 * A request is one LQL query sent over a Unix or TCP stream socket. Every
 * query asks for JSON output and the fixed16 response header, so the length
 * of the answer is known before it is read; answers larger than the read
 * limit, slower than the timeout or with a header that is not well formed are
 * refused. Filter and header lines are only built from values that contain no
 * line break, so request data can never add a header line of its own.
 */

class NpcLivestatusException extends Exception {
}

/**
 * Parse a Livestatus address.
 *
 * Accepts an absolute Unix socket path, host:port or [IPv6]:port. A path is
 * limited to the characters a socket path needs and may not contain '.' or
 * '..' segments; a port is 1 to 65535.
 *
 * @param string $address The configured address
 *
 * @return array|null array('type' => 'unix', 'path' => ...) or
 *                    array('type' => 'tcp', 'host' => ..., 'port' => ...),
 *                    null when the address is not valid
 */
function npc_livestatus_parse_address($address) {
	if (!is_string($address)) {
		return null;
	}

	/* Not trimmed: the address is used exactly as it was saved */
	if ($address === '' || strlen($address) > 255) {
		return null;
	}

	if ($address[0] === '/') {
		/* sockaddr_un holds 108 bytes including the terminator */
		if (strlen($address) > 107 || !preg_match('#^(/[A-Za-z0-9_.@+-]+)+$#D', $address)) {
			return null;
		}

		foreach (explode('/', substr($address, 1)) as $segment) {
			if ($segment === '.' || $segment === '..') {
				return null;
			}
		}

		return array('type' => 'unix', 'path' => $address);
	}

	if (preg_match('/^\[([0-9A-Fa-f:.]+)\]:([0-9]{1,5})$/D', $address, $match)) {
		if (filter_var($match[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
			return null;
		}

		$host = '[' . $match[1] . ']';
	} elseif (preg_match('/^([A-Za-z0-9.-]+):([0-9]{1,5})$/D', $address, $match)) {
		$host = $match[1];

		if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
			&& filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
			return null;
		}
	} else {
		return null;
	}

	$port = (int) $match[2];

	if ($port < 1 || $port > 65535) {
		return null;
	}

	return array('type' => 'tcp', 'host' => $host, 'port' => $port);
}

/**
 * Settings filter for the Livestatus address: the value when it is empty or
 * valid, false otherwise. Cacti releases that support a settings filter show
 * the field as an error and keep the previous value.
 *
 * @param string $value
 *
 * @return string|false
 */
function npc_livestatus_validate_address($value) {
	if (!is_string($value)) {
		return false;
	}

	if (trim($value) === '') {
		return '';
	}

	return npc_livestatus_parse_address($value) === null ? false : $value;
}

/**
 * Settings filter for the Livestatus timeout: whole seconds from 1 to 60.
 *
 * @param string $value
 *
 * @return string|false
 */
function npc_livestatus_validate_timeout($value) {
	return is_string($value) && preg_match('/^[0-9]{1,2}$/D', $value) && (int) $value >= 1 && (int) $value <= 60 ? $value : false;
}

/**
 * Builds LQL queries from validated parts.
 */
class NpcLql {
	/** Operators Livestatus accepts in Filter and Stats lines. */
	const OPERATORS = array('=', '!=', '~', '!~', '=~', '!=~', '~~', '!~~', '<', '>', '<=', '>=');

	/** Header lines a query may carry besides Columns, Filter and Limit. */
	const HEADERS = array('Stats', 'StatsAnd', 'StatsOr', 'And', 'Or', 'Negate', 'Sort');

	/**
	 * Check a table or column name.
	 *
	 * @throws NpcLivestatusException
	 */
	public static function name($name) {
		if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name)) {
			throw new NpcLivestatusException('Invalid Livestatus name');
		}

		return $name;
	}

	/**
	 * Check a value for a filter or command: no line break or NUL may reach the
	 * socket, as it would end the line and start a header line of its own.
	 *
	 * @throws NpcLivestatusException
	 */
	public static function value($value) {
		if (is_int($value) || is_float($value)) {
			return (string) $value;
		}

		if (!is_string($value) || strlen($value) > 4096 || preg_match('/[\x00\r\n]/', $value)) {
			throw new NpcLivestatusException('Invalid Livestatus value');
		}

		return $value;
	}

	/**
	 * A Filter line, for example "Filter: host_name = web1".
	 */
	public static function filter($column, $operator, $value) {
		return 'Filter: ' . self::condition($column, $operator, $value);
	}

	/**
	 * A Stats line, for example "Stats: state = 2".
	 */
	public static function stats($column, $operator, $value) {
		return 'Stats: ' . self::condition($column, $operator, $value);
	}

	/**
	 * A combining or other plain header line, for example "Or: 2".
	 *
	 * @throws NpcLivestatusException
	 */
	public static function header($name, $value) {
		if (!in_array($name, self::HEADERS, true)) {
			throw new NpcLivestatusException('Invalid Livestatus header');
		}

		return $name . ': ' . self::value($value);
	}

	/**
	 * A complete GET request.
	 *
	 * @param string $table   Livestatus table
	 * @param array  $columns Column names, in the order of the answer's fields
	 * @param array  $lines   Lines from filter(), stats() and header()
	 * @param int    $limit   Most rows to return, 0 for no Limit line
	 *
	 * @return string
	 */
	public static function get($table, array $columns, array $lines = array(), $limit = 0) {
		$query = 'GET ' . self::name($table) . "\n";

		if (cacti_sizeof($columns)) {
			$query .= 'Columns: ' . implode(' ', array_map(array('NpcLql', 'name'), $columns)) . "\n";
		}

		foreach ($lines as $line) {
			if (!is_string($line) || preg_match('/[\x00\r\n]/', $line)) {
				throw new NpcLivestatusException('Invalid Livestatus line');
			}

			$query .= $line . "\n";
		}

		$limit = (int) $limit;

		if ($limit > 0) {
			$query .= 'Limit: ' . $limit . "\n";
		}

		return $query . "OutputFormat: json\nColumnHeaders: off\nResponseHeader: fixed16\n\n";
	}

	private static function condition($column, $operator, $value) {
		if (!in_array($operator, self::OPERATORS, true)) {
			throw new NpcLivestatusException('Invalid Livestatus operator');
		}

		$value = self::value($value);

		return self::name($column) . ' ' . $operator . ($value === '' ? '' : ' ' . $value);
	}
}

/**
 * One connection per request to a Livestatus socket.
 */
class NpcLivestatusClient {
	/** Largest answer that is read, in bytes. */
	const DEFAULT_MAX_BYTES = 16777216;

	private $address;
	private $timeout;
	private $maxBytes;

	/**
	 * @param string $address  Socket path, host:port or [IPv6]:port
	 * @param int    $timeout  Seconds for connecting, sending and reading
	 * @param int    $maxBytes Largest answer that is read
	 *
	 * @throws NpcLivestatusException when the address is not valid
	 */
	public function __construct($address, $timeout = 10, $maxBytes = self::DEFAULT_MAX_BYTES) {
		$parsed = npc_livestatus_parse_address($address);

		if ($parsed === null) {
			throw new NpcLivestatusException('The Livestatus address is not a socket path or host:port');
		}

		$this->address  = $parsed;
		$this->timeout  = max(1, min(60, (int) $timeout));
		$this->maxBytes = max(16, (int) $maxBytes);
	}

	/**
	 * Run a GET query built by NpcLql::get().
	 *
	 * @return array The rows of the answer as lists of values
	 *
	 * @throws NpcLivestatusException
	 */
	public function query($lql) {
		$deadline = microtime(true) + $this->timeout;
		$socket   = $this->connect();

		try {
			$this->write($socket, $lql, $deadline);

			$header = $this->read($socket, 16, $deadline);

			if (!preg_match('/^([0-9]{3}) {1,11}([0-9]{1,11})\n$/', $header, $match) || strlen($header) !== 16) {
				throw new NpcLivestatusException('Livestatus sent a malformed response header');
			}

			$length = (int) $match[2];

			if ($length > $this->maxBytes) {
				throw new NpcLivestatusException('The Livestatus answer is larger than ' . $this->maxBytes . ' bytes');
			}

			$body = $this->read($socket, $length, $deadline);
		} finally {
			fclose($socket);
		}

		if ($match[1] !== '200') {
			throw new NpcLivestatusException('Livestatus error ' . $match[1] . ': ' . substr(trim(preg_replace('/[\x00-\x1f]+/', ' ', $body)), 0, 200));
		}

		$rows = json_decode($body, true);

		if (!is_array($rows)) {
			throw new NpcLivestatusException('Livestatus sent an answer that is not JSON');
		}

		return $rows;
	}

	/**
	 * Run a GET query and name the fields of every row.
	 *
	 * @return array Rows as column => value
	 *
	 * @throws NpcLivestatusException
	 */
	public function fetch($table, array $columns, array $lines = array(), $limit = 0) {
		$rows   = $this->query(NpcLql::get($table, $columns, $lines, $limit));
		$result = array();

		foreach ($rows as $row) {
			if (!is_array($row) || count($row) !== count($columns)) {
				throw new NpcLivestatusException('A Livestatus row does not match its columns');
			}

			$result[] = array_combine($columns, $row);
		}

		return $result;
	}

	/**
	 * Send one external command, for example
	 * "[1700000000] ACKNOWLEDGE_HOST_PROBLEM;web1;1;1;0;ann;Working on it".
	 * Livestatus does not answer commands.
	 *
	 * @throws NpcLivestatusException
	 */
	public function command($command) {
		if (!is_string($command) || !preg_match('/^\[[0-9]+\] [A-Z][A-Z0-9_]*(;[^\x00\r\n]*)?$/D', $command)) {
			throw new NpcLivestatusException('Invalid external command');
		}

		$deadline = microtime(true) + $this->timeout;
		$socket   = $this->connect();

		try {
			$this->write($socket, 'COMMAND ' . $command . "\n\n", $deadline);
		} finally {
			fclose($socket);
		}

		return true;
	}

	/**
	 * @throws NpcLivestatusException
	 */
	private function connect() {
		if ($this->address['type'] === 'unix') {
			/* Only ever talk to a socket, never to a file the path happens to name. */
			if (!file_exists($this->address['path']) || filetype($this->address['path']) !== 'socket') {
				throw new NpcLivestatusException('The Livestatus path is not a socket');
			}

			$target = 'unix://' . $this->address['path'];
		} else {
			$target = 'tcp://' . $this->address['host'] . ':' . $this->address['port'];
		}

		/* A failed connect is reported through the exception, not as a warning. */
		set_error_handler(function () {
			return true;
		});

		try {
			$socket = stream_socket_client($target, $errno, $error, $this->timeout);
		} finally {
			restore_error_handler();
		}

		if ($socket === false) {
			throw new NpcLivestatusException('Unable to connect to Livestatus: ' . $error);
		}

		return $socket;
	}

	/**
	 * @throws NpcLivestatusException
	 */
	private function write($socket, $data, $deadline) {
		while ($data !== '') {
			$this->waitFor($socket, $deadline);

			set_error_handler(function () {
				return true;
			});

			try {
				$written = fwrite($socket, $data);
			} finally {
				restore_error_handler();
			}

			if ($written === false || $written === 0) {
				throw new NpcLivestatusException('Unable to send the request to Livestatus');
			}

			$data = (string) substr($data, $written);
		}
	}

	/**
	 * Read exactly $length bytes before the deadline.
	 *
	 * @throws NpcLivestatusException
	 */
	private function read($socket, $length, $deadline) {
		$data = '';

		while (strlen($data) < $length) {
			$this->waitFor($socket, $deadline);

			$chunk = fread($socket, min(65536, $length - strlen($data)));
			$meta  = stream_get_meta_data($socket);

			if ($meta['timed_out']) {
				throw new NpcLivestatusException('Livestatus did not answer in time');
			}

			if ($chunk === false || ($chunk === '' && feof($socket))) {
				throw new NpcLivestatusException('Livestatus closed the connection early');
			}

			$data .= $chunk;
		}

		return $data;
	}

	/**
	 * Let the next read or write wait no longer than the deadline. Once it has
	 * passed, the wait is one millisecond, so the read or write times out.
	 */
	private function waitFor($socket, $deadline) {
		$left = max(0.001, $deadline - microtime(true));

		stream_set_timeout($socket, (int) floor($left), (int) (($left - floor($left)) * 1000000));
	}
}
