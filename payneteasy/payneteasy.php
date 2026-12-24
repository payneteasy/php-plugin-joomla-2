<?php
/**
 *  @author    PaynetEasy
 *  @copyright Copyright (C) 2007-2026 PaynetEasy
 *  @license   GNU General Public License version 2 or later; see LICENSE.txt
 */

defined('_JEXEC') or die;

require_once VMPATH_PLUGINLIBS .'/vmpsplugin.php';
include_once 'Payneteasy.lib.php';

use Payneteasy\PneApi;
use Payneteasy\PneConfig;
use Payneteasy\PneException;
use Payneteasy\PneUnknownResultException;

class plgVmPaymentPayneteasy extends vmPSPlugin {
	// TRUE when a signed notification could not be processed now (the status of its attempt is not read or not final,
	// the database failed): it is answered 503, so the gateway sends it again
	private bool $retryCallback = false;

	// TRUE when the notification names a payment that is not an attempt of the order: it is answered 400
	private bool $rejectCallback = false;

	private const ELEMENT_NAME = 'payneteasy';

	// Status of a paid order: Confirmed, the standard VirtueMart status of a payment
	// received (Completed and Shipped are set by the shop later)
	private const STATUS_PAID = 'C';

	// Seconds between two status requests of one order made for the customer (the waiting page asks about every 4 seconds)
	private const STATUS_INTERVAL = 3;

	// The waiting page of the customer refreshes itself this many times, then shows the "result not known" text
	private const TICKER_ROUNDS = 40;

	// The gateway client of each payment method: [ method id => PneApi ]
	private static array $Api = [];

	public function __construct(&$subject, $config) {
		parent::__construct($subject, $config);

		[ $this->_tablepkey, $this->_tableId, $this->tableFields ] = [ 'id', 'id', array_keys($this->getTableSQLFields()) ];

		$varsToPush = $this->getVarsToPush();
		$this->addVarsToPushCore($varsToPush, 1);
		$this->setConfigParameterable($this->_configTableFieldName, $varsToPush);
	}

	public function getTableSQLFields() {
		return [
			'id' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
			'virtuemart_order_id' => 'INT UNSIGNED',
			'virtuemart_paymentmethod_id' => 'INT UNSIGNED',
			'payment_name' => 'VARCHAR(16)',
			'payneteasy_order_id' => 'VARCHAR(48)',
			'payneteasy_status' => 'VARCHAR(48)',
			'payneteasy_descriptor' => 'VARCHAR(128)' ];
	}

	private static function _T(string $arg): string
		{ return JText::_('PAYNETEASY_'.strtoupper($arg)); }

	// TRUE when the current request came over https
	private static function isHttps(): bool
		{ return \Joomla\CMS\Uri\Uri::getInstance()->isSsl(); }

	private static function Api($Method): PneApi {
		$id = (int)($Method->virtuemart_paymentmethod_id ?? 0);

		if (!isset(self::$Api[$id]))
			self::$Api[$id] = new PneApi( PneConfig::fetchkey_only(fn($k) => strpos($k, 'IS_') === 0 ? (bool)($Method->$k ?? null) : ($Method->$k ?? null)) );

		return self::$Api[$id];
	}

	// The gateway settings an attempt is made with: an attempt made with another mode or endpoint (group) can not be
	// checked with the settings of the method now
	private static function endpointTag($Method): string {
		return substr(join(' ', [ !empty($Method->IS_LIVE) ? 'live' : 'sandbox', !empty($Method->IS_MULTICURR) ? 'group' : 'endpoint',
			(string)($Method->{!empty($Method->IS_LIVE) ? 'LIVE_END_POINT' : 'SANDBOX_END_POINT'} ?? '') ]), 0, 255);
	}

	// FALSE for an attempt stored with other gateway settings than the method has now; attempts stored without them count as made with these
	private static function sameEndpoint(?array $row, $Method): bool
		{ return '' === ($tag = (string)($row['endpoint'] ?? '')) || $tag === self::endpointTag($Method); }

	// A gateway notification of this order: signed with the control key of the method
	private static function isSignedCallback(stdClass $BT, $Method): bool {
		return self::reqStr('client_orderid') === (string)$BT->order_number
			&& self::Api($Method)->is_signed_callback(self::reqStr('status'), self::reqStr('orderid'), self::reqStr('client_orderid'), self::reqStr('control'));
	}

	// The notification reports a final status of its payment
	private static function notifiedFinal(): bool
		{ return in_array(self::reqStr('status'), [ 'approved', 'declined', 'filtered', 'error' ], true); }

	// The customer's return address; the gateway's server callback has its own address (callback=1) with the same key
	private function returnUrl(stdClass $Details, bool $callback=false): string {
		return JRoute::_(JURI::root() .'index.php?option=com_virtuemart&view=pluginresponse&task=pluginresponsereceived'
			."&orderId={$Details->virtuemart_order_id}&methodId={$Details->virtuemart_paymentmethod_id}"
			.'&key='.self::returnKey((int)$Details->virtuemart_order_id, (string)$Details->order_number)
			.($callback ? '&callback=1' : ''));
	}

	// The return address is known to the customer and the gateway only
	private static function returnKey(int $orderId, string $order_number): string
		{ return substr(hash_hmac('sha256', "payneteasy|$orderId|$order_number", (string)JFactory::getApplication()->get('secret')), 0, 32); }

	// Non-scalar request values (key[]=x) are ignored
	private static function reqStr(string $name): string
		{ return is_scalar($v = vRequest::getString($name, '')) ? (string)$v : ''; }

	private static function reqInt(string $name): int
		{ return is_scalar($v = vRequest::getInt($name, 0)) ? (int)$v : 0; }

	// One row per payment attempt, kept by order number: with "reuse pending orders"
	// VirtueMart replaces a pending order with a new one that keeps the number.
	private static function attemptsTable(): string {
		static $name;

		if (!isset($name)) {
			$db = JFactory::getDbo();
			$db->setQuery('CREATE TABLE IF NOT EXISTS '.$db->quoteName($name = '#__virtuemart_payment_plg_payneteasy_attempts').' ('
				.'`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `order_number` VARCHAR(64) NOT NULL, `virtuemart_order_id` INT UNSIGNED NOT NULL,'
				.' `payneteasy_order_id` VARCHAR(48) NOT NULL, `created_on` DATETIME NOT NULL,'
				.' PRIMARY KEY (`id`), KEY `order_number` (`order_number`), KEY `virtuemart_order_id` (`virtuemart_order_id`)) DEFAULT CHARSET=utf8mb4')->execute();

			// The payment form of an attempt with its amount: an open form is used again instead of a new sale;
			// the gateway settings the attempt was made with
			$columns = $db->setQuery('SHOW COLUMNS FROM '.$db->quoteName($name))->loadColumn() ?: [];
			foreach ([ 'redirect_url' => 'VARCHAR(1024) NULL', 'amount' => 'VARCHAR(32) NULL', 'currency' => 'CHAR(3) NULL', 'endpoint' => 'VARCHAR(255) NULL' ] as $column => $type) {
				if (in_array($column, $columns, true))
					continue;

				try
					{ $db->setQuery('ALTER TABLE '.$db->quoteName($name).' ADD `'.$column.'` '.$type)->execute(); }
				catch (\Throwable $e) {
					// A parallel request may have added the column first: only a column that is still missing is an error
					$columns = $db->setQuery('SHOW COLUMNS FROM '.$db->quoteName($name))->loadColumn() ?: [];
					if (!in_array($column, $columns, true))
						throw $e;
				}
			}
		}

		return $name;
	}

	// The mark of a card sale whose result is not known (gateway id 0): written BEFORE the sale request,
	// removed when the request did not leave or was refused, replaced by the real attempt when the sale is created
	private static function addMarker(stdClass $Details, $Method): int {
		$db = JFactory::getDbo();
		$db->setQuery('INSERT INTO '.$db->quoteName(self::attemptsTable()).' (`order_number`, `virtuemart_order_id`, `payneteasy_order_id`, `created_on`, `endpoint`) VALUES ('
			.join(',', [ $db->quote($Details->order_number), (int)$Details->virtuemart_order_id, $db->quote('0'), $db->quote(JFactory::getDate()->toSql()),
				$db->quote(self::endpointTag($Method)) ]).')')->execute();

		if (($id = (int)$db->insertid()) <= 0)
			throw new \Exception('The mark of the sale was not stored');

		return $id;
	}

	private static function removeMarker(int $id): void {
		$db = JFactory::getDbo();
		$db->setQuery('DELETE FROM '.$db->quoteName(self::attemptsTable()).' WHERE `id`='.$id.' AND `payneteasy_order_id`='.$db->quote('0'))->execute();
	}

	private static function hasMarker(string $order_number): bool {
		$db = JFactory::getDbo();

		return (bool)$db->setQuery('SELECT COUNT(*) FROM '.$db->quoteName(self::attemptsTable())
			.' WHERE `order_number`='.$db->quote($order_number).' AND `payneteasy_order_id`='.$db->quote('0'))->loadResult();
	}

	// $form: redirect_url, amount, currency, endpoint (gateway settings) of the attempt; marker_id: the mark written before this sale;
	// adopt: the id comes from a signed gateway notification and takes the newest mark of the order, if there is one
	private static function addAttempt(stdClass $Details, string $paynet_id, array $form = []): void {
		[ $db, $table ] = [ JFactory::getDbo(), self::attemptsTable() ];

		if ($paynet_id === '' || $db->setQuery('SELECT COUNT(*) FROM '.$db->quoteName($table)
				.' WHERE `order_number`='.$db->quote($Details->order_number).' AND `payneteasy_order_id`='.$db->quote($paynet_id))->loadResult())
			return;

		$marker = (int)($form['marker_id'] ?? 0);

		if (!$marker && !empty($form['adopt']))
			$marker = (int)$db->setQuery('SELECT `id` FROM '.$db->quoteName($table).' WHERE `order_number`='.$db->quote($Details->order_number)
				.' AND `payneteasy_order_id`='.$db->quote('0').' ORDER BY `id` DESC', 0, 1)->loadResult();

		if ($marker) {
			$db->setQuery('UPDATE '.$db->quoteName($table).' SET `payneteasy_order_id`='.$db->quote($paynet_id)
				.', `redirect_url`='.(isset($form['redirect_url']) ? $db->quote($form['redirect_url']) : 'NULL')
				.', `amount`='.(isset($form['amount']) ? $db->quote($form['amount']) : 'NULL')
				.', `currency`='.(isset($form['currency']) ? $db->quote($form['currency']) : 'NULL')
				.', `endpoint`='.(isset($form['endpoint']) ? $db->quote($form['endpoint']) : 'NULL')
				." WHERE `id`=$marker AND `payneteasy_order_id`=".$db->quote('0'))->execute();

			if ($db->getAffectedRows() > 0)
				return;
		}

		$db->setQuery('INSERT INTO '.$db->quoteName($table).' (`order_number`, `virtuemart_order_id`, `payneteasy_order_id`, `created_on`, `redirect_url`, `amount`, `currency`, `endpoint`) VALUES ('
			.join(',', [ $db->quote($Details->order_number), (int)$Details->virtuemart_order_id, $db->quote($paynet_id), $db->quote(JFactory::getDate()->toSql()),
				isset($form['redirect_url']) ? $db->quote($form['redirect_url']) : 'NULL',
				isset($form['amount']) ? $db->quote($form['amount']) : 'NULL',
				isset($form['currency']) ? $db->quote($form['currency']) : 'NULL',
				isset($form['endpoint']) ? $db->quote($form['endpoint']) : 'NULL' ]).')')->execute();
	}

	// The stored attempts of the order: [ gateway id => row ], newest first
	private static function attemptRows(string $order_number): array {
		$db = JFactory::getDbo();

		return $db->setQuery('SELECT `payneteasy_order_id`, `redirect_url`, `amount`, `currency`, `endpoint` FROM '.$db->quoteName(self::attemptsTable())
			.' WHERE `order_number`='.$db->quote($order_number).' ORDER BY `id` DESC')->loadAssocList('payneteasy_order_id') ?: [];
	}

	// A stored attempt made with other gateway settings (mode, endpoint or group changed since) can not be checked with
	// the settings of the method now: class 'foreign' (its result is not known, the merchant checks it)
	private function checkStored(stdClass $BT, $Method, string $id, ?array $row): array
		{ return self::sameEndpoint($row, $Method) ? $this->checkAttempt($BT, $Method, $id) : [ 'foreign', [] ]; }

	/**
	 * What the gateway says about one attempt of the order now: [ class, status answer ]. Classes:
	 * 'paid' (approved sale for the order amount and currency), 'mismatch' (approved sale for another amount or currency),
	 * 'declined' (final refusal of the sale), 'returned' (approved refund, chargeback or another operation that is not
	 * a sale), 'other' (refused operation that is not a sale), 'processing' (not final yet), 'unreadable' (the status
	 * request failed or the answer has no status), 'unverified' (the answer is not about this attempt of this order).
	 * checkStored() adds 'foreign' (made with earlier gateway settings).
	 */
	private function checkAttempt(stdClass $BT, $Method, string $id): array {
		try
			{ $aResult = self::Api($Method)->status([ 'client_orderid' => $BT->order_number, 'orderid' => $id ]); }
		catch (\Throwable $e) {
			error_log("Payneteasy: the status of the payment $id of order {$BT->order_number} was not read (".get_class($e).' '.$e->getCode().')');
			return [ 'unreadable', [] ];
		}

		// The gateway answers for any id, also of another order, and with the status "error" for an id it does not know
		if (($aResult['merchant-order-id'] ?? '') !== (string)$BT->order_number || ($aResult['paynet-order-id'] ?? '') !== $id)
			return [ 'unverified', $aResult ];

		$status = strtolower(trim((string)($aResult['status'] ?? '')));
		// Only a sale is a payment of the order (the status of a sale may come without the operation)
		$sale = in_array(strtolower(trim((string)($aResult['transaction-type'] ?? ''))), [ '', 'sale' ], true);

		if ('approved' === $status)
			return [ $sale ? (self::isPaidInFull($BT, $aResult) ? 'paid' : 'mismatch') : 'returned', $aResult ];

		if (in_array($status, [ 'declined', 'filtered', 'error' ], true))
			return [ $sale ? 'declined' : 'other', $aResult ];

		return [ '' === $status ? 'unreadable' : 'processing', $aResult ];
	}

	// The lock of the order: one sale or response of the order at a time
	private static function orderLock(string $order_number): string
		{ return 'payneteasy_'.substr(hash('sha256', $order_number), 0, 40); }

	/**
	 * What the gateway knows about the earlier attempts of the order, asked before a new sale:
	 * 'paid' (an attempt is an approved sale), 'form' with the url of the open payment form of the latest attempt
	 * (same amount and currency), 'pending' (an attempt may be paid, is open, was returned or can not be checked, also
	 * one made with earlier gateway settings), '' (a new sale may start: every attempt is a confirmed refusal of its sale,
	 * or an abandoned payment form). The third value is TRUE when a payment form of the order is still open.
	 */
	private function earlierAttempts(stdClass $Details, $Method): array {
		$rows = self::attemptRows((string)$Details->order_number);
		$currency = strtoupper((string)ShopFunctions::getCurrencyByID($Details->order_currency, 'currency_code_3'));
		[ $pending, $form, $open ] = [ false, null, false ];

		// A card sale of the order whose result is not known: the gateway is asked for it by the order number;
		// no new sale while its result is not known
		if (self::hasMarker((string)$Details->order_number))
			$this->resolveMarker($Details, $Method);

		if (self::hasMarker((string)$Details->order_number)) {
			error_log("Payneteasy: order {$Details->order_number} is blocked for new card sales: the result of an earlier sale is not known");
			return [ 'pending', null, false ];
		}

		foreach (array_values($this->attemptIds($Details)) as $i => $id) {
			$row = $rows[$id] ?? null;
			[ $class ] = $this->checkStored($Details, $Method, (string)$id, $row);

			// An approved sale (also for another amount): no new sale, the return page shows its result
			if (in_array($class, [ 'paid', 'mismatch' ], true))
				return [ 'paid', null, false ];

			// Only a confirmed refusal of the sale of this attempt lets a new sale start
			if ('declined' === $class)
				continue;

			// The open payment form of the latest attempt, for the same amount and currency as the order now
			if ('processing' === $class && $Method->IS_FORM) {
				if (0 === $i && strpos((string)($row['redirect_url'] ?? ''), 'https://') === 0
						&& is_numeric($row['amount'] ?? null) && (int)round((float)$row['amount'] * 100) === (int)round((float)$Details->order_total * 100)
						&& strtoupper((string)($row['currency'] ?? '')) === $currency)
					$form = $row['redirect_url'];

				// A payment form left unpaid (or one for another amount) does not stop a new sale, but it may still be paid
				$open = true;
				continue;
			}

			// A card payment in progress, a returned payment, a status that can not be read, an answer that is not about
			// this attempt or an attempt made with earlier gateway settings: the result is not known, no new sale
			$pending = true;
		}

		if ($pending)
			return [ 'pending', null, $open ];

		return isset($form) ? [ 'form', $form, $open ] : [ '', null, $open ];
	}

	/**
	 * A card sale of the order without an answer (a mark without a gateway id): the gateway is asked for the sale by
	 * the order number. A sale of this order and its amount that the order does not know yet gets the mark. When the
	 * gateway has no other sale of the order and the mark is at least 30 minutes old, the marks are removed and the
	 * order may be paid again. Any other answer (several sales with this number, no answer) leaves the mark.
	 */
	private function resolveMarker(stdClass $BT, $Method): bool {
		[ $db, $table, $number ] = [ JFactory::getDbo(), self::attemptsTable(), (string)$BT->order_number ];
		$marks = $db->setQuery('SELECT `id`, `created_on`, `endpoint` FROM '.$db->quoteName($table).' WHERE `order_number`='.$db->quote($number)
			.' AND `payneteasy_order_id`='.$db->quote('0').' ORDER BY `id` DESC')->loadAssocList('id') ?: [];

		if (!($mark = reset($marks)))
			return false;

		// A card sale without an answer made with other gateway settings can not be looked up with these (the answer of
		// this endpoint, also "not found", says nothing about it): its result stays unknown, the merchant checks it
		foreach ($marks as $other)
			if (!self::sameEndpoint($other, $Method)) {
				self::noteOnce($BT, self::_T('PAYMENT_MARK_FOREIGN'));
				return false;
			}

		try
			{ $aResult = self::Api($Method)->statusByOrder($number); }
		catch (\Throwable $e) {
			error_log("Payneteasy: the sale of order $number was not looked up (".get_class($e).')');
			return false;
		}

		if (($aResult['merchant-order-id'] ?? '') !== $number)
			return false;

		$id = (string)($aResult['paynet-order-id'] ?? '');
		$known = in_array($id, $this->attemptIds($BT), true);

		if (preg_match('/^[1-9]\d{0,23}$/', $id) && !$known) {
			// Only the sale itself
			if (strtolower(trim((string)($aResult['transaction-type'] ?? ''))) !== 'sale') {
				error_log("Payneteasy: the operation $id found by the number of order $number is not a sale: it is not attached");
				return false;
			}

			// The same order number may belong to another shop on the endpoint or to an old database: only a sale of the
			// amount and currency of this order, created around the time of its mark, is taken
			$markTime = JFactory::getDate((string)$mark['created_on'])->toUnix();
			$created = strtotime((string)($aResult['transaction-date'] ?? ''));

			if (!self::isPaidInFull($BT, $aResult) || !$created || $created < $markTime - 600 || $created > $markTime + 3600) {
				self::noteOnce($BT, "PaynetEasy: the payment $id with the number of this order was found in the gateway, but its amount, currency or time does not match the request of this order. It was not attached: check the payments in the PaynetEasy account.");
				return false;
			}

			self::addAttempt($BT, $id, [ 'marker_id' => (int)$mark['id'], 'amount' => (string)($aResult['amount'] ?? ''), 'currency' => strtoupper(substr((string)($aResult['currency'] ?? ''), 0, 3)), 'endpoint' => self::endpointTag($Method) ]);
			self::noteOnce($BT, "PaynetEasy: the card payment $id of this order, whose request got no answer, was found in the gateway and attached to the order.");

			return false;
		}

		// The only sale of this number is an attempt the order knows: the request without an answer made no sale
		$error = trim((string)($aResult['error-message'] ?? ''));
		// (several sales with this number are answered without an id)
		$none = $known || (($aResult['status'] ?? '') === 'error' && $error === 'ORDER_NOT_FOUND');

		if (!$none) {
			error_log("Payneteasy: the sale of order $number was not found by its number: ".preg_replace('/[^A-Za-z0-9_ .:-]/', '', substr(($aResult['status'] ?? '').' '.($aResult['error-message'] ?? ''), 0, 120)));
			return false;
		}

		if (time() - JFactory::getDate((string)$mark['created_on'])->toUnix() < 1800)
			return false;

		$db->setQuery('DELETE FROM '.$db->quoteName($table).' WHERE `order_number`='.$db->quote($number).' AND `payneteasy_order_id`='.$db->quote('0'))->execute();
		self::noteOnce($BT, 'PaynetEasy: the card payment request of this order got no answer, and 30 minutes later the gateway has no payment of it. The order can be paid again.');

		return true;
	}

	/**
	 * The gateway notifies an attempt of an order that does not wait for payment any more (paid by another attempt or
	 * another way, canceled, refunded). The gateway is asked for this attempt: an approved sale that is not the
	 * recorded payment of the order, or any refund, chargeback or other operation of it, gets one note for the merchant.
	 * While the status of the attempt can not be read or is not final, or the note is not saved, the gateway is asked
	 * to repeat its notification; an id that is not an attempt of the order is answered 400.
	 */
	private function noteOtherPayment(stdClass $BT, $Method): void {
		try
			{ $this->checkOtherPayment($BT, $Method); }
		catch (\Throwable $e) {
			error_log('Payneteasy: the notification of order '.(string)$BT->order_number.' was not checked ('.get_class($e).' '.$e->getCode().')');
			$this->retryCallback = true;
		}
	}

	private function checkOtherPayment(stdClass $BT, $Method): void {
		$id = self::reqStr('orderid');
		$known = in_array($id, $this->attemptIds($BT), true);

		// Only an attempt of this order counts; an id the order does not know only while the order has a card sale
		// without an answer (the order number alone may be shared with another shop on the endpoint)
		if (!preg_match('/^[1-9]\d{0,23}$/', $id) || (!$known && !self::hasMarker((string)$BT->order_number))) {
			$this->rejectCallback = true;
			return;
		}

		// An attempt made with other gateway settings can not be checked with these: one note for the merchant (below)
		[ $class, $aResult ] = $this->checkStored($BT, $Method, $id, self::attemptRows((string)$BT->order_number)[$id] ?? null);

		// An unknown id the gateway does not confirm for this order is not an attempt of the order
		if (!$known && 'unverified' === $class) {
			$this->rejectCallback = true;
			return;
		}

		// The status of the notified attempt is not known or not final yet: the gateway repeats its final notification
		if (in_array($class, [ 'unreadable', 'unverified', 'processing' ], true)) {
			$this->retryCallback = self::notifiedFinal();
			return;
		}

		// A refused sale is not a payment
		if ('declined' === $class)
			return;

		// The payment that paid this order is not another payment
		if (in_array($class, [ 'paid', 'mismatch' ], true) && $this->isRecordedPayment($BT, $id))
			return;

		// The notification is answered as processed only when the note is stored
		if (!$this->noteAttempts($BT, [ $id => [ $class, $aResult ] ], true))
			$this->retryCallback = true;
	}

	// TRUE when the payment is the recorded payment of the order: any stored row of the order with this gateway id has an
	// approved status (read from the plugin table directly, named by VirtueMart after the element: older VirtueMart
	// cores may return another row of the order)
	private function isRecordedPayment(stdClass $BT, string $id): bool {
		$db = JFactory::getDbo();

		return (int)$db->setQuery('SELECT COUNT(*) FROM '.$db->quoteName('#__virtuemart_payment_plg_'.self::ELEMENT_NAME)
			.' WHERE `virtuemart_order_id`='.(int)$BT->virtuemart_order_id.' AND `payneteasy_order_id`='.$db->quote($id)
			.' AND `payneteasy_status` LIKE '.$db->quote('% approved'))->loadResult() > 0;
	}

	/**
	 * One private note for the merchant per payment id, operation and status of the checked attempts that the order does
	 * not take automatically: [ id => [ class, status answer ] ] from checkAttempt(). $paid: the order is paid (by
	 * another attempt or another way), so an approved sale is an extra payment. Returns FALSE when a note is not stored.
	 */
	private function noteAttempts(stdClass $BT, array $checks, bool $paid): bool {
		$ok = true;

		foreach ($checks as $id => [ $class, $aResult ]) {
			$id = (string)$id;
			$amount = trim(($aResult['amount'] ?? '').' '.($aResult['currency'] ?? ''));

			if (in_array($class, [ 'paid', 'mismatch' ], true) && $paid)
				$text = sprintf(self::_T('PAYMENT_OTHER'), $id, $amount);
			elseif ('mismatch' === $class)
				$text = sprintf(self::_T('PAYMENT_MISMATCH'), $amount,
					round((float)$BT->order_total, 2).' '.ShopFunctions::getCurrencyByID($BT->order_currency, 'currency_code_3'));
			elseif ('returned' === $class)
				$text = sprintf(self::_T('PAYMENT_REVERSED'), $id);
			elseif ('other' === $class)
				$text = sprintf(self::_T('PAYMENT_OPERATION'), $id);
			elseif ('unverified' === $class)
				[ $text, $aResult ] = [ sprintf(self::_T('PAYMENT_UNVERIFIED'), $id), [ 'transaction-type' => 'status', 'status' => 'unverified' ] ];
			elseif ('foreign' === $class)
				[ $text, $aResult ] = [ sprintf(self::_T('PAYMENT_FOREIGN'), $id), [ 'transaction-type' => 'settings', 'status' => 'changed' ] ];
			else
				continue;

			$ok = self::noteAttempt($BT, $id, $aResult, $text) && $ok;
		}

		return $ok;
	}

	// The note of one payment, once per payment id, operation and status: the note starts with a mark that does not
	// depend on the language (an approved sale keeps the mark "PaynetEasy <id>: " of the earlier versions)
	private static function noteAttempt(stdClass $BT, string $id, array $aResult, string $text): bool {
		$clean = fn(string $v) => substr(preg_replace('/[^a-z_-]+/', '', strtolower(trim($v))), 0, 24);
		$operation = $clean((string)($aResult['transaction-type'] ?? '')) ?: 'sale';
		$status = $clean((string)($aResult['status'] ?? '')) ?: 'unknown';
		$mark = 'sale approved' === "$operation $status" ? "PaynetEasy $id: " : "PaynetEasy $id $operation $status: ";

		try {
			$db = JFactory::getDbo();
			$count = fn() => (int)$db->setQuery('SELECT COUNT(*) FROM '.$db->quoteName('#__virtuemart_order_histories').' WHERE `virtuemart_order_id`='
				.(int)$BT->virtuemart_order_id.' AND `comments` LIKE '.$db->quote($db->escape($mark, true).'%', false))->loadResult();

			if ($count() > 0)
				return true;

			// The history entry keeps the status the order has now (it may have just been changed by another attempt)
			$orderStatus = (string)($db->setQuery('SELECT `order_status` FROM '.$db->quoteName('#__virtuemart_orders')
				.' WHERE `virtuemart_order_id`='.(int)$BT->virtuemart_order_id)->loadResult() ?: $BT->order_status);
			VmModel::getModel('orders')->_updateOrderHist((int)$BT->virtuemart_order_id, $orderStatus, 0, $mark.$text);

			if ($count() < 1)
				throw new \RuntimeException('The note is not stored');

			return true;
		}
		catch (\Throwable $e) {
			error_log('Payneteasy: the note of order '.(string)$BT->order_number.' was not saved ('.get_class($e).' '.$e->getCode().')');
			return false;
		}
	}

	/**
	 * A signed notification names an id the order does not know (the answer to the sale request was lost, or the attempt
	 * was not recorded): it becomes an attempt of the order when the gateway confirms it belongs to this order.
	 * Returns its check from checkAttempt(), or NULL when it is not an attempt of the order (answered 400) or its status
	 * can not be read (answered 503).
	 */
	private function adoptNotified(stdClass $BT, $Method, string $id): ?array {
		if (!preg_match('/^[1-9]\d{0,23}$/', $id)) {
			$this->rejectCallback = true;
			return null;
		}

		$check = $this->checkAttempt($BT, $Method, $id);

		if ('unreadable' === $check[0]) {
			$this->retryCallback = true;
			return null;
		}

		if ('unverified' === $check[0] || !isset($check[1]['transaction-type'])) {
			$this->rejectCallback = true;
			return null;
		}

		self::addAttempt($BT, $id, [ 'adopt' => true, 'endpoint' => self::endpointTag($Method) ]);

		return $check;
	}

	// A note in the order history for the merchant (the customer is not notified), once per text
	private static function noteOnce(stdClass $BT, string $text): void {
		try {
			$db = JFactory::getDbo();

			if ((int)$db->setQuery('SELECT COUNT(*) FROM '.$db->quoteName('#__virtuemart_order_histories').' WHERE `virtuemart_order_id`='
					.(int)$BT->virtuemart_order_id.' AND `comments`='.$db->quote($text))->loadResult() > 0)
				return;

			VmModel::getModel('orders')->_updateOrderHist((int)$BT->virtuemart_order_id, (string)$BT->order_status, 0, $text);
		}
		catch (\Throwable $e)
			{ error_log('Payneteasy: the note of order '.(string)$BT->order_number.' was not saved ('.get_class($e).')'); }
	}

	// Gateway ids of all payment attempts of the order, newest first
	private function attemptIds(stdClass $BT): array {
		$db = JFactory::getDbo();
		$ids = $db->setQuery('SELECT `payneteasy_order_id` FROM '.$db->quoteName(self::attemptsTable())
			.' WHERE `order_number`='.$db->quote($BT->order_number).' ORDER BY `id` DESC')->loadColumn() ?: [];

		// attempts stored before the attempts table existed
		foreach (array_reverse($this->getDatasByOrderId($BT->virtuemart_order_id) ?: []) as $Row)
			$ids[] = (string)$Row->payneteasy_order_id;

		return array_values(array_unique(array_filter($ids)));
	}

	// The order of the request; a pending order replaced by VirtueMart leads to its successor with the same number
	private function currentOrder(int $orderId): ?array {
		if ($orderId <= 0)
			return null;

		if (($aOrder = VmModel::getModel('orders')->getOrder($orderId)) && !empty($aOrder['details']['BT']))
			return $aOrder;

		$db = JFactory::getDbo();
		$number = $db->setQuery('SELECT `order_number` FROM '.$db->quoteName(self::attemptsTable())
			." WHERE `virtuemart_order_id`=$orderId ORDER BY `id` DESC", 0, 1)->loadResult();

		if ($number && ($id = (int)VirtueMartModelOrders::getOrderIdByOrderNumber($number))
				&& ($aOrder = VmModel::getModel('orders')->getOrder($id)) && !empty($aOrder['details']['BT']))
			return $aOrder;

		return null;
	}

	// Order-specific content is shown only to the customer of the order:
	// the key of the return address, the logged-in user or the cart of the session.
	private static function isCustomer(stdClass $BT, int $reqOrderId): bool {
		if (hash_equals(self::returnKey($reqOrderId, (string)$BT->order_number), self::reqStr('key')))
			return true;

		if (($User = JFactory::getApplication()->getIdentity()) && (int)$User->id && (int)$User->id === (int)$BT->virtuemart_user_id)
			return true;

		return self::isCartOf($BT);
	}

	private static function isCartOf(stdClass $BT): bool {
		$Cart = VirtueMartCart::getCart();

		return (int)$Cart->virtuemart_order_id === (int)$BT->virtuemart_order_id
			|| ((string)$Cart->order_number !== '' && (string)$Cart->order_number === (string)$BT->order_number);
	}

	private static function isPaidInFull(stdClass $BT, array $aResult): bool {
		return is_numeric($amount = trim((string)($aResult['amount'] ?? '')))
			&& strtoupper(trim((string)($aResult['currency'] ?? ''))) === strtoupper((string)ShopFunctions::getCurrencyByID($BT->order_currency, 'currency_code_3'))
			&& (int)round((float)$amount * 100) === (int)round((float)$BT->order_total * 100);
	}

	// $Details: the address of the order (shipping, else billing); $BT: the billing details, which always have the e-mail
	private function saleData(VirtueMartCart $Cart, stdClass $Details, stdClass $BT): array {
		$ret_url = $this->returnUrl($Details);

		$data = [
			'client_orderid' => $Details->order_number,
			'order_desc' => sprintf(self::_T('ORDER_DESC'), VmModel::getModel('Vendor')->getVendor($Details->virtuemart_vendor_id)->vendor_store_name, $Details->order_number),
			'amount' => $Details->order_total,
			'currency' => ShopFunctions::getCurrencyByID($Details->order_currency, 'currency_code_3'),
			'address1' => $Details->address_1,
			'city' => $Details->city,
			'zip_code' => $Details->zip,
			'country' => ShopFunctions::getCountryByID($Details->virtuemart_country_id, 'country_2_code'),
			'state' => isset($Details->virtuemart_state_id) ? ShopFunctions::getStateByID($Details->virtuemart_state_id, 'state_2_code') : '',
			'phone' => (string)(($BT->phone_1 ?? '') ?: ($BT->phone_2 ?? '')),
			'email' => (string)($BT->email ?? ''),
			'ipaddress' => (string)($BT->ip_address ?? $Details->ip_address ?? ''),
			'first_name' => $Details->first_name,
			'last_name' => $Details->last_name,
			'redirect_success_url' => $ret_url,
			'redirect_fail_url' => $ret_url,
			'redirect_url' => $ret_url,
			'server_callback_url' => $this->returnUrl($Details, true) ];

		return $data;
	}

	// The token of the card fields: random, kept in the Joomla session, the same for the whole session (the checkout may
	// show the payment methods again). The VirtueMart confirmation of the order has no token of its own.
	private static function cardToken(): string {
		$Session = JFactory::getApplication()->getSession();
		$token = $Session->get('payneteasy.card_token');

		if (!is_string($token) || !preg_match('/^[0-9a-f]{32}$/', $token))
			$Session->set('payneteasy.card_token', $token = bin2hex(random_bytes(16)));

		return $token;
	}

	// TRUE when the confirmation came from the card fields of this session: card data is taken only with their token
	// (posted, not in the address), so a request from another site does not start a card payment
	private static function isCardTokenValid(): bool {
		$token = JFactory::getApplication()->getSession()->get('payneteasy.card_token');
		$given = JFactory::getApplication()->getInput()->post->getString('pne_card_token', '');

		return is_string($token) && preg_match('/^[0-9a-f]{32}$/', $token) && is_string($given) && hash_equals($token, $given);
	}

	private function cardData(): array {
		return [
			'credit_card_number' => preg_replace('/\D+/', '', self::reqStr('credit_card_number')),
			'card_printed_name'  => trim(self::reqStr('card_printed_name')),
			'expire_month'       => sprintf('%02d', (int)self::reqStr('expire_month')),
			'expire_year'        => self::reqStr('expire_year'),
			'cvv2'               => self::reqStr('cvv2') ];
	}

	private function Details($aOrder, bool $withPayneteasy=false): stdClass  {
		if (isset($aOrder['details']['ST']))
			$Details = $aOrder['details']['ST'];
		elseif (isset($aOrder['details']['BT']))
			$Details = $aOrder['details']['BT'];
		else
			throw new \Exception('Details are not found in the aOrder');

		if ($withPayneteasy) {
			$data = $this->getDataByOrderId($Details->virtuemart_order_id);
			foreach (explode(' ', 'payment_name payneteasy_order_id payneteasy_status payneteasy_descriptor') as $field)
				$Details->$field = $data->$field;
		}

		return $Details;
	}

	private function updateDetails(stdClass $Details, array $aResult, array $form = []) {
		self::addAttempt($Details, (string)($aResult['paynet-order-id'] ?? $aResult['orderid'] ?? ''), $form);

		$this->storePSPluginInternalData([
			'virtuemart_order_id'         => $Details->virtuemart_order_id,
			'virtuemart_paymentmethod_id' => $Details->virtuemart_paymentmethod_id,
			'payment_name'                => self::_T('PAYMENT_NAME'),
			'payneteasy_order_id'         => $aResult['paynet-order-id'] ?? $aResult['orderid'] ?? '',
			'payneteasy_status'           => ($aResult['type'] ?? '').' '.($aResult['status'] ?? ''),
			'payneteasy_descriptor'       => $aResult['descriptor'] ?? '' ]);
	}

	private function aOrder($orderId): array {
		if (!($aOrder = VmModel::getModel('orders')->getOrder($orderId)))
			throw new \Exception("Invalid order id $orderId");

		return $aOrder;
	}

	// Sets the status of the order with a fixed text (a language key without the PAYNETEASY_ prefix); returns the text
	private function updateOrder_html(stdClass $Details, string $status, string $text): string {
		[ $upd['virtuemart_order_id'], $upd['order_status'], $upd['customer_notified'], $upd['comments'] ]
			= [ $Details->virtuemart_order_id, $status, (int)($status == self::STATUS_PAID), self::_T($text) ];

		VmModel::getModel('orders')->updateStatusForOneOrder($Details->virtuemart_order_id, $upd);

		return $upd['comments'];
	}



	public function plgVmConfirmedOrder(VirtueMartCart $Cart, array $aOrder) {
		if (!($Method = $this->getVmPluginMethod($Cart->virtuemart_paymentmethod_id)))
			return null;

		if (!$this->selectedThisElement($Method->payment_element))
			return false;

		// TRUE while a card sale request may have reached the gateway without a clear answer
		$sent = false;

		try {
			$redirect = $this->startPayment($Cart, $aOrder, $Method, $sent);
		}
		catch (\Throwable $e) {
			// Any failure: the customer gets a fixed text, the details go to the log only
			error_log('Payneteasy: the payment of order '.(string)($aOrder['details']['BT']->order_number ?? '').' was not started ('.get_class($e).' '.$e->getCode().')');
			vRequest::setVar('html', self::_T($sent ? 'PAYMENT_UNKNOWN' : 'PAYMENT_NOT_STARTED'));
			return null;
		}

		if (null === $redirect)
			return null;

		JFactory::getApplication()->redirect($redirect);
	}

	// The payment was not started: the order is declined only when no earlier attempt of it may still be paid (an open
	// payment form, also one for another amount); otherwise it keeps its status. Returns the text of the customer.
	private function notStarted(stdClass $Details, bool $open): string
		{ return $open ? self::_T('PAYMENT_NOT_STARTED') : $this->updateOrder_html($Details, 'D', 'PAYMENT_NOT_STARTED'); }

	// Starts the payment of the order: returns the address the customer is sent to, or NULL when the page text is set
	private function startPayment(VirtueMartCart $Cart, array $aOrder, $Method, bool &$sent): ?string {
		$Details = $this->Details($aOrder);
		// The e-mail, phone and address of the customer are taken from the billing details
		$BT = $aOrder['details']['BT'] ?? $Details;

		// One sale or response of the order at a time: a repeated confirmation waits for the first one
		$Db = JFactory::getDbo();
		$lock = self::orderLock((string)$Details->order_number);

		if ((string)$Db->setQuery('SELECT GET_LOCK('.$Db->quote($lock).', 30)')->loadResult() !== '1') {
			vRequest::setVar('html', self::_T('PAYMENT_UNKNOWN'));
			return null;
		}

		try {
			// An earlier attempt of the order is paid, still in progress or can not be checked: no second sale,
			// the customer gets its result page (or its open payment form)
			[ $earlier, $formUrl, $open ] = $this->earlierAttempts($Details, $Method);

			if ('' !== $earlier) {
				[ $Cart->_confirmDone, $Cart->_dataValidated ] = [ false, false ];
				$Cart->setCartIntoSession();
				return $formUrl ?? $this->returnUrl($Details);
			}

			// Card data is taken only over https
			if (!$Method->IS_FORM && !self::isHttps()) {
				vRequest::setVar('html', self::_T('PAYMENT_HTTPS_REQUIRED'));
				return null;
			}

			// Card data is taken only from the card fields of this session (their token): a confirmation without it
			// starts no sale, the payment was not started
			if (!$Method->IS_FORM && !self::isCardTokenValid()) {
				error_log('Payneteasy: the card payment of order '.$Details->order_number.' was not started: the card fields token is missing or wrong');
				vRequest::setVar('html', $this->notStarted($Details, $open));
				return null;
			}

			$marker = 0;

			try {
				// The mark of a card sale is written before the request: if no answer comes back, the card may have been charged
				if (!$Method->IS_FORM)
					$marker = self::addMarker($Details, $Method);

				$saleData = array_merge($this->saleData($Cart, $Details, $BT), $Method->IS_FORM ? [] : $this->cardData());
				$Api = self::Api($Method);
				$sent = !$Method->IS_FORM;
				$aResult = $Api->sale($saleData);
			}
			catch (\Throwable $e) {
				// No answer from the gateway, or a failure after the card sale request left that is not a refusal of the
				// gateway (e.g. an unreadable answer): the sale may have been made, the mark stays and the order stays pending.
				// In form mode no card was entered yet: nothing can have been paid.
				if ($marker && $sent && ($e instanceof PneUnknownResultException || !($e instanceof PneException))) {
					error_log('Payneteasy: '.get_class($e).' after the card sale request of order '.$Details->order_number);
					VmModel::getModel('orders')->_updateOrderHist($Details->virtuemart_order_id, $Details->order_status ?? 'P', 0, self::_T('PAYMENT_UNKNOWN'));
					vRequest::setVar('html', self::_T('PAYMENT_UNKNOWN'));
					return null;
				}

				// The request did not leave or was refused by the gateway: nothing was sold, the payment was not started
				$sent = false;
				error_log('Payneteasy: the sale of order '.$Details->order_number.' was not started ('.get_class($e).')');
				if ($marker)
					self::removeMarker($marker);

				vRequest::setVar('html', $this->notStarted($Details, $open));
				return null;
			}

			// A sale answered without a gateway id
			if (!preg_match('/^[1-9]\d*$/', (string)($aResult['paynet-order-id'] ?? ''))) {
				// A refusal of the request (and any answer without an id in form mode, where no card was entered):
				// the payment was not started
				if (!$marker || in_array($aResult['type'] ?? '', [ 'error', 'validation-error' ], true)) {
					$sent = false;
					error_log('Payneteasy: the sale of order '.$Details->order_number.' was refused: '.preg_replace('/[^A-Za-z0-9_ .:-]/', '', substr((string)($aResult['type'] ?? ''), 0, 40)));
					if ($marker)
						self::removeMarker($marker);
					vRequest::setVar('html', $this->notStarted($Details, $open));
				}
				else {
					// Not a clear refusal: the sale may have been made, the mark stays
					VmModel::getModel('orders')->_updateOrderHist($Details->virtuemart_order_id, $Details->order_status ?? 'P', 0, self::_T('PAYMENT_UNKNOWN'));
					vRequest::setVar('html', self::_T('PAYMENT_UNKNOWN'));
				}

				return null;
			}

			// The customer is sent only to an https payment form
			$formUrl = (string)($aResult['redirect-url'] ?? '');
			if ('' !== $formUrl && strpos($formUrl, 'https://') !== 0) {
				error_log('Payneteasy: the payment form of order '.$Details->order_number.' has no https address');
				$formUrl = '';
			}

			[ $Cart->_confirmDone, $Cart->_dataValidated ] = [ false, false ];

			$Cart->setCartIntoSession();
			try
				{ $this->updateDetails($Details, $aResult, [ 'redirect_url' => '' !== $formUrl ? $formUrl : null, 'amount' => (string)$saleData['amount'], 'currency' => (string)$saleData['currency'], 'marker_id' => $marker, 'endpoint' => self::endpointTag($Method) ]); }
			catch (\Throwable $e) {
				// The sale is made: the customer is not shown a database error. The gateway's notification
				// (or the return of the customer) brings the attempt to the order.
				error_log('Payneteasy: the attempt of order '.$Details->order_number.' was not recorded: '.get_class($e));
			}
			unset($saleData);

			// A payment form without an https address can not be shown: no card was entered, the payment was not started
			if ($Method->IS_FORM && '' === $formUrl) {
				vRequest::setVar('html', $this->notStarted($Details, $open));
				return null;
			}

			return '' !== $formUrl ? $formUrl : $this->returnUrl($Details);
		}
		finally
			{ $Db->setQuery('SELECT RELEASE_LOCK('.$Db->quote($lock).')')->execute(); }
	}

	public function plgVmOnPaymentResponseReceived(string &$html, &$paymentResponse) {
		[ $reqOrderId, $methodId ] = [ self::reqInt('orderId'), self::reqInt('methodId') ];
		$isCallback = self::reqInt('callback') === 1;

		if (!($Method = $this->getVmPluginMethod($methodId)))
			return null;

		if (!$this->selectedThisElement($Method->payment_element))
			return false;

		// Anyone can open this address: unless the customer of the order asks, the answer says nothing about the order
		[ $thanks, $paymentResponse, $html ] = [ $paymentResponse, '', self::_T('PAYMENT_NEUTRAL') ];
		$BT = null;

		try {
			$aOrder = $this->currentOrder($reqOrderId);
			$BT = $aOrder['details']['BT'] ?? null;

			// A gateway notification carries the key of the order and the gateway signature. The key alone is known to
			// the customer too: without a valid signature the request is handled as a customer return and answered 400
			if ($isCallback && !($BT && hash_equals(self::returnKey($reqOrderId, (string)$BT->order_number), self::reqStr('key'))
					&& self::isSignedCallback($BT, $Method))) {
				error_log('Payneteasy: a notification without a valid signature is handled as a customer return');
				JFactory::getApplication()->setHeader('status', 400, true);
				$isCallback = false;
			}

			// The same signed notification (the same control code) is processed at most once in STATUS_INTERVAL seconds:
			// a repeat inside the window is asked to come later. Other notifications are not limited.
			if ($isCallback && !self::claimWindow('notification|'.strtolower(self::reqStr('control')))) {
				$this->retryCallback = true;
				$this->answerCallback(self::STATUS_INTERVAL);
			}

			// Unknown order: the same answer as for any other order
			if (!$BT)
				return;

			// An order paid with another method now: a signed notification about an attempt of it is told to the merchant
			// once, the order is not changed
			if ((int)$BT->virtuemart_paymentmethod_id !== (int)$Method->virtuemart_paymentmethod_id) {
				if ($isCallback)
					$this->answerOtherMethod($reqOrderId, $Method, $BT);

				return;
			}

			// A request that is neither a signed notification nor from the customer of the order (the key of the return
			// address, the logged-in customer, the cart of the session) changes nothing and asks the gateway nothing
			if (!$isCallback && !self::isCustomer($BT, $reqOrderId))
				return;

			// One response per order at a time: a parallel response waits for the lock and then reads the order as it is
			$Db = JFactory::getDbo();
			$lock = self::orderLock((string)$BT->order_number);

			// the gateway's notification waits longer than a sale request can run (60 seconds)
			if ((string)$Db->setQuery('SELECT GET_LOCK('.$Db->quote($lock).', '.($isCallback ? 75 : 30).')')->loadResult() !== '1') {
				// Another response of the order is still running (a card sale may hold the lock for a minute): the order is
				// not changed here, the customer waits, the gateway is asked to repeat its notification
				if ($isCallback) {
					$this->retryCallback = true;
					$this->answerCallback();
				}

				$html = self::tickerHtml($reqOrderId, $methodId, self::returnKey($reqOrderId, (string)$BT->order_number));
				return;
			}

			try
				{ $raw = $this->processResponse($reqOrderId, $methodId, $Method, $thanks, $isCallback, $html, $paymentResponse); }
			finally
				{ $Db->setQuery('SELECT RELEASE_LOCK('.$Db->quote($lock).')')->execute(); }
		}
		catch (\Throwable $e) {
			// Any failure: the gateway is asked to repeat its notification; the customer of the order is told that the
			// result is not known yet, the details go to the log only
			error_log('Payneteasy: the response of order '.(string)($BT->order_number ?? $reqOrderId).' was not processed ('.get_class($e).' '.$e->getCode().')');

			if ($isCallback) {
				$this->retryCallback = true;
				$this->answerCallback();
			}

			try
				{ $html = $BT && self::isCustomer($BT, $reqOrderId) ? self::_T('PAYMENT_CONTACT') : self::_T('PAYMENT_NEUTRAL'); }
			catch (\Throwable $e)
				{ $html = self::_T('PAYMENT_NEUTRAL'); }

			$paymentResponse = '';
			return;
		}

		// The gateway's notification is answered with a short text, without a redirect
		if ($isCallback)
			$this->answerCallback();

		if (null !== $raw) {
			echo $raw;
			JFactory::getApplication()->close();
		}
	}

	// A signed notification about an attempt of an order that is paid with another method now
	private function answerOtherMethod(int $reqOrderId, $Method, stdClass $BT): void {
		$Db = JFactory::getDbo();
		$lock = self::orderLock((string)$BT->order_number);

		if ((string)$Db->setQuery('SELECT GET_LOCK('.$Db->quote($lock).', 75)')->loadResult() !== '1') {
			$this->retryCallback = true;
			$this->answerCallback();
		}

		try {
			// The order is read again under the lock: if it has this method again, the repeated notification
			// takes the usual way
			if (!($aOrder = $this->currentOrder($reqOrderId)))
				$this->rejectCallback = true;
			elseif ((int)$aOrder['details']['BT']->virtuemart_paymentmethod_id === (int)$Method->virtuemart_paymentmethod_id)
				$this->retryCallback = true;
			else
				$this->noteOtherPayment($aOrder['details']['BT'], $Method);
		}
		finally
			{ $Db->setQuery('SELECT RELEASE_LOCK('.$Db->quote($lock).')')->execute(); }

		$this->answerCallback();
	}

	// The gateway's notification gets this answer, it is not a page for the customer: 200 when it is processed (also
	// when it is left to the merchant with a note), 503 when it has to be repeated, 400 when it names a payment that
	// is not an attempt of the order; $retryAfter: the seconds the gateway waits before it repeats
	private function answerCallback(int $retryAfter = 60): void {
		header('Content-Type: text/plain; charset=UTF-8');

		if ($this->retryCallback) {
			http_response_code(503);
			header('Retry-After: '.$retryAfter);
		}
		elseif ($this->rejectCallback)
			http_response_code(400);

		echo $this->retryCallback || $this->rejectCallback ? 'error' : 'OK';
		JFactory::getApplication()->close();
	}

	// Processes one response for the order; returns the gateway page for the customer, if there is one
	private function processResponse(int $reqOrderId, int $methodId, $Method, $thanks, bool $isCallback, string &$html, &$paymentResponse): ?string {
		// The order is read again: a parallel response may have changed it while this one waited for the lock
		if (!($aOrder = $this->currentOrder($reqOrderId))) {
			$this->rejectCallback = $isCallback;
			return null;
		}

		// The order was paid with another method while this notification waited for the lock: an approved payment of
		// its attempt is told to the merchant once, the order is not changed
		if ((int)($BT = $aOrder['details']['BT'])->virtuemart_paymentmethod_id !== (int)$Method->virtuemart_paymentmethod_id) {
			if ($isCallback)
				$this->noteOtherPayment($BT, $Method);

			return null;
		}

		$isCustomer = !$isCallback && self::isCustomer($BT, $reqOrderId);
		$key = self::returnKey($reqOrderId, (string)$BT->order_number);

		// Change the status only of an order waiting for payment
		if (!in_array($BT->order_status, [ 'P', 'U' ], true)) {
			// A notification for an order that does not wait for payment any more: a payment of the gateway that is not
			// the recorded payment of the order, or a refund of it, is told to the merchant once
			if ($isCallback)
				$this->noteOtherPayment($BT, $Method);

			if ($isCustomer && ($result = [ 'F'=>'APPROVED', 'C'=>'APPROVED', 'S'=>'APPROVED', 'D'=>'DECLINED' ][$BT->order_status] ?? null))
				[ $paymentResponse, $html ] = $this->resultPage($BT, self::_T("PAYMENT_$result"), 'APPROVED' == $result ? $thanks : '');

			return null;
		}

		// For the customer the gateway is asked about the order not more often than once in STATUS_INTERVAL
		// seconds; the gateway's notifications are not limited here (a repeat of the same one is, see above). A customer
		// return signed by the gateway has its own window, by its control code, and does not take the window of the
		// order. In between the customer sees the waiting page.
		if (!$isCallback && !self::claimWindow(self::isSignedCallback($BT, $Method)
				? 'return|'.strtolower(self::reqStr('control')) : 'order|'.(string)$BT->order_number)) {
			$html = self::tickerHtml($reqOrderId, $methodId, $key);
			return null;
		}

		// A card sale without an answer: the gateway is asked for it by the order number first; a notification
		// of the gateway names its sale itself and is checked by its id below
		$freed = !$isCallback && self::hasMarker((string)$BT->order_number) && $this->resolveMarker($BT, $Method);

		// The attempt a signed notification names; an id the order does not know becomes an attempt of the order only
		// when the gateway confirms it belongs to this order
		$notified = $isCallback ? self::reqStr('orderid') : '';
		[ $adopted, $checks ] = [ [], [] ];

		if ($isCallback && !in_array($notified, $this->attemptIds($BT), true)) {
			if (!($check = $this->adoptNotified($BT, $Method, $notified)))
				return null;

			$adopted[$notified] = $check;
		}

		// All attempts of the order are checked, newest first; the gateway is always asked, nothing is taken from the request
		$rows = self::attemptRows((string)$BT->order_number);
		// An attempt made with other gateway settings is 'foreign': not known, noted once, the order is not declined
		foreach ($this->attemptIds($BT) as $id)
			$checks[$id] = $adopted[$id] ?? $this->checkStored($BT, $Method, (string)$id, $rows[$id] ?? null);

		$classes = array_map(fn($check) => $check[0], $checks);
		$marker = self::hasMarker((string)$BT->order_number);

		// The status of the notified attempt itself is not known or not final while the notification reports a final
		// status: the gateway repeats it. Other attempts that can not be checked do not matter here.
		if ($isCallback && in_array($classes[$notified] ?? '', [ 'unreadable', 'unverified', 'processing' ], true) && self::notifiedFinal())
			$this->retryCallback = true;

		// 1. An approved sale that covers the order amount and currency pays the order; the first one found wins. Other
		// approvals and operations of the order get one note each.
		if (false !== ($paidId = array_search('paid', $classes, true))) {
			$this->updateDetails($BT, $checks[$paidId][1]);
			$text = $this->updateOrder_html($BT, self::STATUS_PAID, 'PAYMENT_APPROVED');

			$others = $checks;
			unset($others[$paidId]);
			if (!$this->noteAttempts($BT, $others, true) && $isCallback)
				$this->retryCallback = true;

			if ($isCustomer)
				[ $paymentResponse, $html ] = $this->resultPage($BT, $text, $thanks);

			return null;
		}

		// 2. Every attempt of the order is a confirmed refusal of its sale (and no card sale is without an answer):
		// the order is declined
		if ($checks && !$marker && !array_diff($classes, [ 'declined' ])) {
			$last = reset($checks)[1];
			$this->updateDetails($BT, $last);
			$text = $this->updateOrder_html($BT, 'D', 'error' === strtolower((string)($last['status'] ?? '')) ? 'PAYMENT_ERROR' : 'PAYMENT_DECLINED');

			if ($isCustomer)
				[ $paymentResponse, $html ] = $this->resultPage($BT, $text, '');

			return null;
		}

		// Anything else is not decided automatically: the order is left as it is, the merchant gets one note per payment
		// (approved for another amount, returned, another operation, an answer that is not about the attempt, an attempt
		// made with earlier gateway settings). An answer that is not about the only attempt of the order is not noted: its
		// result is simply not known yet, as for a status request that failed.
		$notes = count($checks) > 1 ? $checks : array_filter($checks, fn($check) => 'unverified' !== $check[0]);
		if (!$this->noteAttempts($BT, $notes, false) && $isCallback)
			$this->retryCallback = true;

		if (!$isCustomer)
			return null;

		if (in_array('mismatch', $classes, true))
			$html = self::_T('PAYMENT_CHECK');
		elseif (array_intersect($classes, [ 'returned', 'other', 'foreign' ]))
			$html = self::_T('PAYMENT_CONTACT');
		// The mark of a card sale whose result is not known: the order is not declined by an older attempt
		elseif ($marker)
			$html = self::_T('PAYMENT_UNKNOWN');
		// The result is not known yet (also an answer that is not about the attempt): the waiting page, with a refresh limit
		elseif (array_intersect($classes, [ 'processing', 'unreadable', 'unverified' ])) {
			// The 3-D Secure page of the gateway for the newest attempt: only for the customer of the order
			$newest = reset($checks);
			if ('processing' === $newest[0] && isset($newest[1]['html']) && is_string($newest[1]['html']) && '' !== $newest[1]['html'])
				return $newest[1]['html'];

			$html = self::tickerHtml($reqOrderId, $methodId, $key);
		}
		// The gateway has no sale of the lost request: the payment did not happen, the customer may pay again
		elseif ($freed)
			$html = self::_T('PAYMENT_NOT_STARTED');

		return null;
	}

	// The result page of the customer: [ paymentResponse, html ]
	private function resultPage(stdClass $BT, string $text, string $thanks): array {
		if ($thanks !== '' && self::isCartOf($BT))
			VirtueMartCart::getCart()->emptyCart();

		return [ $thanks, $text.self::clearBrowserCartForm() ];
	}

	// The waiting page: it refreshes itself TICKER_ROUNDS times, then shows the "result not known" text with a link
	private static function tickerHtml(int $orderId, int $methodId, string $key): string {
		$round = min(max(self::reqInt('n'), 0), self::TICKER_ROUNDS);
		$url = JRoute::_(JUri::root()."index.php?option=com_virtuemart&view=pluginresponse&task=pluginresponsereceived&orderId=$orderId&methodId=$methodId&key=$key&n="
			.min($round + 1, self::TICKER_ROUNDS));

		if ($round >= self::TICKER_ROUNDS)
			return sprintf('<div style="width:100%%;text-align:center"><p>%s</p><a href="%s">%s</a></div>',
				htmlspecialchars(self::_T('PAYMENT_CONTACT'), ENT_QUOTES, 'UTF-8'), htmlspecialchars($url, ENT_QUOTES, 'UTF-8'), self::_T('CHECK_STATUS'));

		return sprintf(<<<HTML
				<div style="width:100%%;text-align:center"><h1>%s</h1><a href="%s" id="pne_ticker">%s</a></div>
				<script>(()=>{let t=document.getElementById("pne_ticker"),s=t.innerHTML,p=0
				,iv=setInterval(()=>{if(++p<=s.length){if(s[p]==" ")p++
				;t.innerHTML="<span style='color:#09C'>"+s.slice(0,p)+"</span>"+s.slice(p)}
				else{clearInterval(iv);t.click()}},300)})()</script>
			HTML,
				self::_T('PAYMENT_PROCESSING'),
				htmlspecialchars($url, ENT_QUOTES, 'UTF-8'),
				self::_T('CHECK_STATUS'));
	}

	// A window of STATUS_INTERVAL seconds per key: TRUE when the key was not claimed inside the last STATUS_INTERVAL
	// seconds (the window starts now), FALSE inside the window. Keys: the order of the customer, a signed customer
	// return, a signed notification. One small file per key in the Joomla temp folder, its name is a keyed hash (no
	// order number or control code in clear). Without a usable temp folder the requests are not limited.
	private static function claimWindow(string $key): bool {
		$mark = rtrim((string)JFactory::getApplication()->get('tmp_path', sys_get_temp_dir()), '/')
			.'/payneteasy-status-'.substr(hash_hmac('sha256', $key, (string)JFactory::getApplication()->get('secret')), 0, 32);

		// The files of old windows are removed now and then
		if (mt_rand(1, 100) === 1)
			foreach ((array)glob(dirname($mark).'/payneteasy-status-*') as $old)
				if (is_string($old) && is_file($old) && !is_link($old) && time() - (int)@filemtime($old) > 86400)
					@unlink($old);

		if (is_link($mark) || !($handle = @fopen($mark, 'c+')))
			return true;

		try {
			// Parallel requests of one key (two copies of a notification) take the window one after the other
			if (!flock($handle, LOCK_EX))
				return true;

			[ $now, $last ] = [ microtime(true), (float)stream_get_contents($handle) ];

			// A time in the future (a changed clock) does not keep the window
			if ($last > $now - self::STATUS_INTERVAL && $last <= $now + 1)
				return false;

			ftruncate($handle, 0);
			rewind($handle);
			fwrite($handle, sprintf('%.3F', $now));
			fflush($handle);

			return true;
		}
		finally {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

	private static function clearBrowserCartForm(): string
			{ return '<script>"credit_card_number card_printed_name expire_month expire_year".split(" ").forEach(k=>sessionStorage.removeItem("pne_"+k))</script>'; }

	public function plgVmOnUpdateOrderPayment(&$Order, $oldOrderStatus) {
		if (!($Method = $this->getVmPluginMethod($Order->virtuemart_paymentmethod_id)))
			return null;

		if (!$this->selectedThisElement($Method->payment_element))
			return false;
	
		return true;
	}

	public function plgVmOnShowOrderBEPayment($virtuemart_order_id, $payment_method_id) {
		if (!$this->selectedThisByMethodId ($payment_method_id))
			return null;

		if ($Data = $this->getDataByOrderId($virtuemart_order_id))
			return '<table class="adminlist table">'
				.$this->getHtmlHeaderBE()
				.$this->getHtmlRowBE('PAYNETEASY_ORDER_ID', htmlspecialchars((string)$Data->payneteasy_order_id, ENT_QUOTES, 'UTF-8'))
				.($Data->payneteasy_descriptor != '' ? $this->getHtmlRowBE('PAYNETEASY_DESCRIPTOR', htmlspecialchars((string)$Data->payneteasy_descriptor, ENT_QUOTES, 'UTF-8')) : '')
				.'</table>';

		return '';
	}

	public function plgVmgetPaymentCurrency($virtuemart_paymentmethod_id, &$paymentCurrencyId) {
		if (!($Method = $this->getVmPluginMethod($virtuemart_paymentmethod_id)))
			return null;

		if (!$this->selectedThisElement($Method->payment_element))
			return false;

		$this->getPaymentCurrency($Method);
		$paymentCurrencyId = $Method->payment_currency;
	}

	public function plgVmDisplayListFEPayment(VirtueMartCart $Cart, $selected, &$htmlIn) {
		if ($this->getPluginMethods($Cart->vendorId) == 0)
			return false;

		[ $idN, $ret ] = [ "virtuemart_{$this->_psType}method_id", false ];

		foreach ($this->methods as $Method) {
			if (isset($htmlIn[$this->_psType][$Method->$idN])) {
				$ret = true;
				continue;
			}

			if (!$this->checkConditions($Cart, $Method, $Cart->cartPrices))
				continue;

			// Wrong settings of the selected mode are not used for payments
			if (PneConfig::value_errors((array)$Method))
				continue;

			$prices = $Cart->cartPrices;
			$salesPrice = $this->setCartPrices($Cart, $prices, $Method);
			$Method->{"{$this->_psType}_name"} = $this->renderPluginName($Method);

			$html = $this->getPluginHtml($Method, $selected, $salesPrice);

			// The card fields are shown only on an https page; they carry the card token of the session
			if (!$Method->IS_FORM)
				$html .= self::isHttps() ? $this->renderByLayout('cardform', [ 'Method' => $Method, 'cardToken' => self::cardToken() ]) : '<p>'.htmlspecialchars(self::_T('PAYMENT_HTTPS_REQUIRED')).'</p>';

			$htmlIn[$this->_psType][$Method->$idN] = $html;
			$ret = true;
		}

		return $ret;
	}

	public function plgVmDeclarePluginParamsPaymentVM3(&$data)
		{ return $this->declarePluginParams('payment', $data); } 

	// What the settings save must correct once VirtueMart has stored the form (see onStoreInstallPluginTable)
	private static ?array $pendingSettings = null;

	// The Payneteasy settings of the admin form are checked when the payment method is stored.
	// VirtueMart calls this before it stores the form data as it is, so the corrections are
	// made right after the store: an empty control key field keeps the stored key, and the
	// wrong settings of the selected mode keep their stored values.
	public function plgVmSetOnTablePluginParamsPayment($name, $id, &$table) {
		$post = (array)vRequest::getPost();
		self::$pendingSettings = null;

		if ($name === self::ELEMENT_NAME && isset($post['params']) && is_array($post['params'])) {
			$methodId = (int)($post['virtuemart_paymentmethod_id'] ?? 0);
			$stored = $methodId ? self::storedParams($methodId) : [];
			$submitted = array_map(fn($v) => is_scalar($v) ? trim((string)$v) : '', $post['params']);
			$restore = [];

			// The key is not shown in the form: an empty field keeps the stored key
			foreach ([ 'SANDBOX_CONTROL_KEY', 'LIVE_CONTROL_KEY' ] as $k)
				if (($submitted[$k] ?? '') === '' && ($stored[$k] ?? '') !== '')
					[ $submitted[$k], $restore[$k] ] = [ $stored[$k], $stored[$k] ];

			$invalid = PneConfig::invalid_keys($submitted);
			foreach (array_keys($invalid) as $k)
				if (($stored[$k] ?? '') !== '')
					$restore[$k] = $stored[$k];

			// A new method, or one without valid stored values: it is stored unpublished
			$unpublish = (bool)array_diff_key($invalid, $restore) || (bool)array_filter(array_intersect_key($restore, $invalid), fn($v) => '' === $v);

			if ($invalid)
				JFactory::getApplication()->enqueueMessage('Payneteasy: '.htmlspecialchars(join('; ', $invalid), ENT_QUOTES, 'UTF-8')
					.($unpublish ? '. The payment method is unpublished until the settings are corrected.' : '. These settings were not changed: the stored values are kept.'), 'error');

			if ($restore || $unpublish)
				self::$pendingSettings = [ 'id' => $methodId, 'restore' => $restore, 'unpublish' => $unpublish ];
		}

		return $this->setOnTablePluginParams($name, $id, $table);
	}

	// VirtueMart calls this right after it has stored the payment method
	public function onStoreInstallPluginTable($jplugin_id = null) {
		$ret = parent::onStoreInstallPluginTable();

		if (null !== ($pending = self::$pendingSettings)) {
			self::$pendingSettings = null;
			self::correctStoredParams($pending);
		}

		return $ret;
	}

	// The stored settings of a Payneteasy payment method as [ key => string ]
	private static function storedParams(int $methodId): array {
		$Db = JFactory::getDbo();
		$raw = (string)$Db->setQuery($Db->getQuery(true)
			->select($Db->quoteName('payment_params'))
			->from($Db->quoteName('#__virtuemart_paymentmethods'))
			->where($Db->quoteName('virtuemart_paymentmethod_id').' = '.$methodId)
			->where($Db->quoteName('payment_element').' = '.$Db->quote(self::ELEMENT_NAME)))->loadResult();

		// VirtueMart keeps them as KEY="json value"|KEY="json value"|...
		$params = [];
		if (preg_match_all('/(?:^|\|)([A-Z_]+)=("(?:[^"\\\\]|\\\\.)*")/', $raw, $m, PREG_SET_ORDER))
			foreach ($m as [ , $k, $json ])
				$params[$k] = is_scalar($v = json_decode($json)) ? (string)$v : '';

		return $params;
	}

	// Puts the kept values back into the stored settings and unpublishes the method if needed
	private static function correctStoredParams(array $pending): void {
		$Db = JFactory::getDbo();

		// A new method has got its id when it was stored: the latest Payneteasy method
		$methodId = $pending['id'] ?: (int)$Db->setQuery($Db->getQuery(true)
			->select('MAX('.$Db->quoteName('virtuemart_paymentmethod_id').')')
			->from($Db->quoteName('#__virtuemart_paymentmethods'))
			->where($Db->quoteName('payment_element').' = '.$Db->quote(self::ELEMENT_NAME)))->loadResult();
		if (!$methodId)
			return;

		$raw = (string)$Db->setQuery($Db->getQuery(true)
			->select($Db->quoteName('payment_params'))
			->from($Db->quoteName('#__virtuemart_paymentmethods'))
			->where($Db->quoteName('virtuemart_paymentmethod_id').' = '.$methodId))->loadResult();

		foreach ($pending['restore'] as $k => $v) {
			$pair = $k.'='.json_encode((string)$v);
			$count = 0;
			$raw = preg_replace_callback('/(^|\|)'.preg_quote($k, '/').'="(?:[^"\\\\]|\\\\.)*"/', fn($m) => $m[1].$pair, $raw, 1, $count);
			if (!$count)
				$raw .= $pair.'|';
		}

		$Query = $Db->getQuery(true)
			->update($Db->quoteName('#__virtuemart_paymentmethods'))
			->set($Db->quoteName('payment_params').' = '.$Db->quote($raw))
			->where($Db->quoteName('virtuemart_paymentmethod_id').' = '.$methodId);
		if ($pending['unpublish'])
			$Query->set($Db->quoteName('published').' = 0');
		$Db->setQuery($Query)->execute();
	}

	public function plgVmOnShowOrderFEPayment($virtuemart_order_id, $virtuemart_paymentmethod_id, &$payment_name)
		{ $this->onShowOrderFE($virtuemart_order_id, $virtuemart_paymentmethod_id, $payment_name); }

	public function plgVmOnStoreInstallPaymentPluginTable($jplugin_id)
		{ return $this->onStoreInstallPluginTable($jplugin_id); }

	/*
	public function getVmPluginCreateTableSQL() { error_log($msg=__CLASS__.'::'.__FUNCTION__);die($msg); }

	public function setPluginConfig($pluginConfig) { error_log($msg=__CLASS__.'::'.__FUNCTION__);die($msg); }

	protected function getPluginConfig($key) { error_log($msg=__CLASS__.'::'.__FUNCTION__);die($msg); }

	public function plgVmOnUserPaymentCancel() { error_log($msg=__CLASS__.'::'.__FUNCTION__);die($msg); }

	public function plgVmOnPaymentNotification() { error_log($msg=__CLASS__.'::'.__FUNCTION__);die($msg); }

	public function plgVmOnCheckAutomaticSelectedPayment(VirtueMartCart $Cart, array $cart_prices, &$paymentCounter) { error_log($msg=__CLASS__.'::'.__FUNCTION__);die($msg); }

	public function plgVmOnShowOrderPrintPayment($order_number, $method_id) { error_log($msg=__CLASS__.'::'.__FUNCTION__);die($msg); }

	public function paymentrefundNotification() { error_log($msg=__CLASS__.'::'.__FUNCTION__);die($msg); }

	protected function updateDeleteOldOrderStatus($orderId, $historyStatus) { error_log($msg=__CLASS__.'::'.__FUNCTION__);die($msg); }
	*/
}
