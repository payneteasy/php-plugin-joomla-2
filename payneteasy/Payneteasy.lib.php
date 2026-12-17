<?php
/**
 *  @author    Payneteasy
 *  @copyright 2007-2026 Payneteasy
 *  @license   Property of Payneteasy
 */

declare(strict_types=1);

namespace Payneteasy {
	function trace($arg, string $prefix=''): void {
		if (is_object($arg))
			$arg = get_object_vars($arg);

		// Log only technical fields
		static $logged = [ 'amount', 'client_orderid', 'currency', 'error-code', 'error-message', 'merchant-order-id',
			'orderid', 'paynet-order-id', 'serial-number', 'status', 'type' ];

		ksort($arg);
		foreach ($arg as $key => $value) {
			if (!in_array($key, $logged, true) || !is_scalar($value))
				continue;

			error_log("$prefix'$key' => '$value'");
		}
	}

	class PneException extends \Exception {
		public function __construct(string $message, $a1=null, $a2=null, $hdr=null) {
			parent::__construct($message, 0, null);

			error_log("{$this->message} in {$this->file}:{$this->line}");

			if (isset($a1)) {
				if (isset($hdr))
					trace($hdr, ' -- ');

				trace($a1, isset($a2) ? ' --> ' : ' -- ');

				if (isset($a2)) {
					trace($a2, ' <-- ');
				}
			}
		}
	}

	# No usable answer to a request that may have reached the gateway (timeout, broken connection, server error): its result is not known
	class PneUnknownResultException extends PneException {}

	class PneConfigException extends \Exception {
		public function __construct(string $message, bool $verbose) {
			parent::__construct($message, 0, null);

			if ($verbose)
				error_log("{$this->message} in {$this->file}:{$this->line}");
		}
	}

	class PneConfig {
		private const HIDDEN = true;

		# login: 2 to 64 characters, a letter first, then letters, digits, '_' or '-'
		private const LOGIN_RE = '/^[a-z][\\w-]{0,62}\\w$/i';

		private bool $changed = false;
		private $on_save, $on_input_key, $on_uninstall, $cfg = [
			# [ value, regexp, shown name, is_hidden  ]
			'SANDBOX_URL' => [ '', '|^https://(?:\\w+(?:-\\w+)*\\.)+\\w+/$|', 'Sandbox URL' ],
			'SANDBOX_END_POINT' => [ '', '/^\d+$/', 'Sandbox End point Id' ],
			'SANDBOX_LOGIN' => [ '', self::LOGIN_RE, 'Sandbox Login' ],
			'SANDBOX_CONTROL_KEY' => [ '', '/^[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}$/i', 'Sandbox Control key' ],
			'LIVE_URL' => [ '', '|^https://(?:\\w+(?:-\\w+)*\\.)+\\w+/$|', 'Live URL' ],
			'LIVE_END_POINT' => [ '', '/^\d+$/', 'Live End point Id' ],
			'LIVE_LOGIN' => [ '', self::LOGIN_RE, 'Live Login' ],
			'LIVE_CONTROL_KEY' => [ '', '/^[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}$/i', 'Live Control key' ],
			'IS_MULTICURR' => [ '0' ],
			'IS_LIVE' => [ '0' ],
			'IS_FORM' => [ '0' ],
			'IS_SSN_REQUIRED' => [ '0' ],
			'DEBUG_TRACE' => [ '0' ] ];

		private function __construct() {}

		# config storage mostly handled by environment, so need only key fetches for mapping
		public static function fetchkey_only(callable $on_fetch_key): PneConfig {
			$new = new self();

			foreach (array_keys($new->cfg) as $k)
				$new->cfg[$k][0] = (string)$on_fetch_key($k);

			return $new;
		}

		# config storage weakly handled by environment
		public static function handler(callable $on_load, callable $on_save, callable $on_input_key, callable $on_uninstall, array $extra=[], array $hidden=[]): PneConfig {
			$new = new self();

			[ $new->on_save, $new->on_input_key, $new->on_uninstall ]  = [ $on_save, $on_input_key, $on_uninstall ];

			foreach ($extra as $k)
				$new->cfg[ $new->allowed_key($k, true) ] = [ '' ];

			foreach ($hidden as $k)
				$new->cfg[ $new->allowed_key($k, true) ] = [ '', null, null, self::HIDDEN ];

			$loaded = self::unserialize_settings((string)$on_load());
			if (is_array($loaded))
				foreach ($loaded as $k => $v)
					if (isset($new->cfg[$k]) && is_scalar($v))
						$new->cfg[$k][0] = (string)$v;

			return $new;
		}

		# Stored settings are a serialized array of scalars: no objects are created from them, a damaged value gives null
		private static function unserialize_settings(string $raw): ?array {
			if (!str_starts_with($raw, 'a:'))
				return null;

			set_error_handler(static fn() => true);
			try
				{ $loaded = unserialize($raw, [ 'allowed_classes' => false ]); }
			finally
				{ restore_error_handler(); }

			return is_array($loaded) ? $loaded : null;
		}

		# Checks the values of the selected mode (Sandbox or Live, by IS_LIVE); returns the messages of the wrong ones.
		# Used for the admin form before it is stored, and before the payment method is offered at checkout.
		public static function value_errors(array $values): array
			{ return array_values(self::invalid_keys($values)); }

		# The wrong settings of the selected mode as [ setting key => message ]
		public static function invalid_keys(array $values): array {
			$rules = [
				'URL' => [ '|^https://(?:\\w+(?:-\\w+)*\\.)+\\w+/$|', 'gateway URL must be an https address ending with /' ],
				'END_POINT' => [ '/^\\d{1,10}$/', 'endpoint ID must be a number' ],
				'LOGIN' => [ self::LOGIN_RE, 'login must be 2 to 64 characters: letters, digits, "_" or "-", starting with a letter' ],
				'CONTROL_KEY' => [ '/^[\\da-f]{8}(?:-[\\da-f]{4}){3}-[\\da-f]{12}$/i', 'control key has an invalid format' ] ];

			$errors = [];
			$is_live = is_scalar($values['IS_LIVE'] ?? null) && (bool)$values['IS_LIVE'];
			[ $section, $title ] = $is_live ? [ 'LIVE', 'Live' ] : [ 'SANDBOX', 'Sandbox' ];
			foreach ($rules as $key => [ $re, $msg ]) {
				$v = is_scalar($values[$section.'_'.$key] ?? null) ? trim((string)$values[$section.'_'.$key]) : '';

				if (!preg_match($re, $v))
					$errors[$section.'_'.$key] = "$title $msg";
			}

			return $errors;
		}

		public function __get(string $k)
			{ return $this->cfg[ $this->allowed_key($k) ][0] ?? ''; }

		public function __set(string $k, string $v) {
			if (null != ($re = ($this->cfg[ $this->allowed_key($k) ][1] ?? null)))
				if (!preg_match($re, $v))
					throw new PneConfigException($this->cfg[$k][2].' has invalid format', false);

			if ($this->cfg[$k][0] != (string)$v)
				[ $this->cfg[$k][0], $this->changed ] = [ (string)$v, true ];
		}

		# checks for existence or dups
		private function allowed_key(string $k, bool $check_dup=false): string {
			if ($check_dup == isset($this->cfg[$k]))
				throw new PneConfigException(($check_dup ? 'duplicate' : 'inallowed')." config key '$k'", true);

			return $k;
		}

		public function save(): bool {
			if (!$this->changed)
				return false;

			foreach ($this->cfg as $k => $v)
				$saving[$k] = $v[0];

			($this->on_save)(serialize($saving));

			$this->changed = false;

			return true;
		}

		public function uninstall(): void
			{ ($this->on_uninstall)(); }

		public function form_keys(): array
			{ return array_keys($this->cfg); }

		public function form_values(): array
			{ return array_reduce(array_map(fn($k) => [ $k => $this->cfg[$k][0] ], array_keys($this->cfg)), 'array_merge', []); }

		public function save_input(&$has_changes): array {
			$errors = [];

			foreach ($this->cfg as $k => $v)
				if (!($v[3] ?? false)) # skip HIDDENs
					try
						{ $this->$k = (string)($this->on_input_key)($k); }
					catch (PneConfigException $E)
						{ $errors[] = $E->getMessage(); }

			$has_changes = $this->save();

			return $errors;
		}

		public function value_error($k, $v): string {
			if (isset($this->cfg[$k]) && null != ($re = ($this->cfg[$k][1] ?? null)))
				if (!preg_match($re, $v))
					return $this->cfg[$k][2].' has invalid format';

			return '';
		}
	}

	class PneApi {
		private const URL = 'paynet/api/v2/';
		private const USERAGENT = 'Payneteasy-Client/2.0';

		private const DEBUG_MODE = false; # this is used to show admin controls (or do SetEnv DEBUG_MODE 1) in devel environment

		# these are debug mode flags in admin section
		public const DEBUG_TRACE_REQUESTS = 0b01;

		private string $gate, $login, $control_key, $end_point;
		private bool $is_form, $is_multicurr;
		private int $debug_flags;

		public function __construct(PneConfig $Cfg) {
			[ $this->gate, $this->login, $this->control_key, $this->end_point ]
				= array_map(fn($k) => $Cfg->{($Cfg->IS_LIVE ? 'LIVE_' : 'SANDBOX_').$k}, ['URL','LOGIN','CONTROL_KEY','END_POINT']);
			[ $this->is_form, $this->is_multicurr, $this->debug_flags ]
				= [ (bool)$Cfg->IS_FORM, (bool)$Cfg->IS_MULTICURR, self::is_debug_mode() ? (int)$Cfg->DEBUG_TRACE : 0 ];
		}

		public static function is_debug_mode(): bool
			{ return self::DEBUG_MODE || ($_SERVER['DEBUG_MODE'] ?? false); }

		public static function got_upgrade(string $repo, string $curr_ver, string $stored_ver_date, callable $on_upd): bool {
			if ($stored_ver_date == "$curr_ver ".date('Y-m-d')) # check is daily
				return false;

			[ $stored_ver ] = explode(' ', $stored_ver_date ?: '0');

			if ($stored_ver && $stored_ver != $curr_ver)
				return true;

			$Curl = curl_init($url = sprintf('https://api.github.com/repos/%s/releases/latest', $repo));
			curl_setopt_array($Curl, [ CURLOPT_USERAGENT => self::USERAGENT, CURLOPT_RETURNTRANSFER => 1, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20 ]);

			$response = curl_exec($Curl);

			if ($err = curl_error($Curl))
				$errmsg = "Version request error, CURL message: $err";
			elseif (($err = curl_getinfo($Curl, CURLINFO_HTTP_CODE)) != 200)
				$errmsg = "Version request error, HTTP code: '{$err}'";

			if (!empty($errmsg))
				throw new PneException($errmsg);
			elseif (empty($response))
				throw new PneException('Version response is empty');

			curl_close($Curl);

			if (!preg_match('/\bv?(?:\d+\.){1,2}\d+$/', ($tag = array_reverse(preg_split('/ +/', (json_decode($response, true)['name'])))[0]), $match))
				throw new PneException("Version tag is malformed: '$tag'");

			$on_upd($match[0].' '.date('Y-m-d'));

			return version_compare($match[0], $curr_ver, '>');
		}

		public function is_auth_valid(): bool {
			$test = $this->status([ 'client_orderid' => 1, 'orderid' => 1 ]);
			return $test['status'] == 'approved';
		}

		public function is_form(): bool
			{ return (bool)$this->is_form; }

		public function sale(array $data): array
			{ return $this->execute($this->is_form ? 'sale-form' : 'sale', $this->signed($data)); }

		// The refund is signed with login, order ids, amount in minor units and currency
		public function return(array $data): array
			{ return $this->execute('return', $this->signed($data, "{$this->login}{$data['client_orderid']}{$data['orderid']}".(int)round((float)$data['amount'] * 100)."{$data['currency']}{$this->control_key}")); }

		public function status(array $data): array
			{ return $this->execute('status', $this->signed($data, "{$this->login}{$data['client_orderid']}{$data['orderid']}{$this->control_key}")); }

		# The status of the sale of an order by the order number alone (a sale whose answer was lost has no gateway id):
		# the gateway names the sale, answers ORDER_NOT_FOUND when it has none and AMBIGUOUS_CLIENT_ORDER_ID for several
		public function statusByOrder(string $client_orderid): array
			{ return $this->execute('status', $this->signed([ 'client_orderid' => $client_orderid ], "{$this->login}{$client_orderid}{$this->control_key}")); }

		private function signed(array $data, ?string $str=null, bool $add_login=false): array {
			if (isset($str) || $add_login)
				$data['login'] = $this->login;

			// The amount in minor units as an integer: a float product like 19.99 * 100 may print as 1998.9999999999998
			$data['control'] = sha1($str ?? "{$this->end_point}{$data['client_orderid']}".(int)round((float)$data['amount'] * 100)."{$data['email']}{$this->control_key}");
			return $data;
		}

		private function execute(string $action, array $data): array {
			$url = $this->gate . self::URL . $action . ($this->is_multicurr ? '/group/' : '/') . $this->end_point;

			if ($this->debug_flags & self::DEBUG_TRACE_REQUESTS) {
				trace([ 'REQUEST' => $url ], ' -- ');
				trace($data, ' -> ');
			}

			$Curl = curl_init($url);
			curl_setopt_array($Curl, [
				CURLOPT_HEADER					=> 0,
				CURLOPT_USERAGENT				=> self::USERAGENT,
				CURLOPT_SSL_VERIFYHOST	=> 2,
				CURLOPT_SSL_VERIFYPEER	=> 1,
				CURLOPT_PROTOCOLS				=> CURLPROTO_HTTPS,
				CURLOPT_CONNECTTIMEOUT	=> 10,
				CURLOPT_TIMEOUT					=> 60,
				CURLOPT_POST						=> 1,
				CURLOPT_RETURNTRANSFER	=> 1,
				CURLOPT_POSTFIELDS			=> http_build_query($data) ]);

			if (self::is_debug_mode())
				curl_setopt($Curl, CURLOPT_CONNECTTIMEOUT, 10);

			$response = curl_exec($Curl);
			$errno = curl_errno($Curl);
			$http = (int)curl_getinfo($Curl, CURLINFO_HTTP_CODE);

			# Only https is allowed: nothing leaves before the TLS handshake is finished, so the request
			# may have reached the gateway only after it. The gateway's own refusals and permanent redirects
			# mean that the request was not accepted.
			$sent = curl_getinfo($Curl, CURLINFO_APPCONNECT_TIME) > 0;

			if ($err = curl_error($Curl))
				$errmsg = "Card processing error, CURL error: '$err'";
			elseif ($http != 200) {
				$errmsg = "Card processing error, HTTP code: '$http'";

				if (in_array($http, [ 301, 307, 308, 401, 403, 404, 405, 411, 413, 414, 429 ], true))
					$sent = false;
			}

			# curl_close() does nothing since PHP 8.0 and is deprecated since 8.5
			if (PHP_VERSION_ID < 80000)
				curl_close($Curl);

			# timeout, empty reply, broken connection or an error answer of a request that may have been
			# processed: the result is not known
			if ((!empty($errmsg) || empty($response)) && $sent)
				throw new PneUnknownResultException($errmsg ?? 'Card processing response is empty', $data);
			elseif (!empty($errmsg))
				throw new PneException($errmsg, $data);
			elseif (empty($response))
				throw new PneException('Card processing response is empty', $data);

			parse_str($response, $result);
			array_walk($result, fn(&$v) => $v = rtrim($v));

			if ($this->debug_flags & self::DEBUG_TRACE_REQUESTS) {
				trace([ 'RESULT' => $action ], ' -- ');
				trace($result, ' <- ');
			}

			if ($result['type'] == 'validation-error')
				throw new PneException("Card processing returned error: '{$result['error-message']}'", $data, $result, [ 'URL' => $url ]);

			return $result;
		}
	}
}
