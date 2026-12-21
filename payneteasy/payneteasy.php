<?php

defined('_JEXEC') or die;

require_once VMPATH_PLUGINLIBS .'/vmpsplugin.php';
include_once 'Payneteasy.lib.php';

use Payneteasy\PneApi;
use Payneteasy\PneConfig;
use Payneteasy\PneException;
use Payneteasy\PneUnknownResultException;

class plgVmPaymentPayneteasy extends vmPSPlugin {
	// TRUE when the gateway could not be asked while its notification was processed:
	// the notification is answered with an error, so the gateway may send it again
	private bool $retryCallback = false;

	private const ELEMENT_NAME = 'payneteasy';

	// Status of a paid order: Confirmed, the standard VirtueMart status of a payment
	// received (Completed and Shipped are set by the shop later)
	private const STATUS_PAID = 'C';

	// Seconds between two status requests of one order made for the customer (the waiting page asks about every 4 seconds)
	private const STATUS_INTERVAL = 3;

	private static PneApi $Api;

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

	private static function Api($Method): PneApi
		{ return self::$Api ??= new PneApi( PneConfig::fetchkey_only(fn($k) => strpos($k, 'IS_') === 0 ? (bool)($Method->$k ?? null) : ($Method->$k ?? null)) ); }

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

			// The payment form of an attempt with its amount: an open form is used again instead of a new sale
			$columns = $db->setQuery('SHOW COLUMNS FROM '.$db->quoteName($name))->loadColumn() ?: [];
			foreach ([ 'redirect_url' => 'VARCHAR(1024) NULL', 'amount' => 'VARCHAR(32) NULL', 'currency' => 'CHAR(3) NULL' ] as $column => $type)
				if (!in_array($column, $columns, true))
					$db->setQuery('ALTER TABLE '.$db->quoteName($name).' ADD `'.$column.'` '.$type)->execute();
		}

		return $name;
	}

	// The mark of a card sale whose result is not known (gateway id 0): written BEFORE the sale request,
	// removed when the request did not leave or was refused, replaced by the real attempt when the sale is created
	private static function addMarker(stdClass $Details): int {
		$db = JFactory::getDbo();
		$db->setQuery('INSERT INTO '.$db->quoteName(self::attemptsTable()).' (`order_number`, `virtuemart_order_id`, `payneteasy_order_id`, `created_on`) VALUES ('
			.join(',', [ $db->quote($Details->order_number), (int)$Details->virtuemart_order_id, $db->quote('0'), $db->quote(JFactory::getDate()->toSql()) ]).')')->execute();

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

	// $form: redirect_url, amount, currency of the attempt; marker_id: the mark written before this sale;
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
				." WHERE `id`=$marker AND `payneteasy_order_id`=".$db->quote('0'))->execute();

			if ($db->getAffectedRows() > 0)
				return;
		}

		$db->setQuery('INSERT INTO '.$db->quoteName($table).' (`order_number`, `virtuemart_order_id`, `payneteasy_order_id`, `created_on`, `redirect_url`, `amount`, `currency`) VALUES ('
			.join(',', [ $db->quote($Details->order_number), (int)$Details->virtuemart_order_id, $db->quote($paynet_id), $db->quote(JFactory::getDate()->toSql()),
				isset($form['redirect_url']) ? $db->quote($form['redirect_url']) : 'NULL',
				isset($form['amount']) ? $db->quote($form['amount']) : 'NULL',
				isset($form['currency']) ? $db->quote($form['currency']) : 'NULL' ]).')')->execute();
	}

	// The lock of the order: one sale or response of the order at a time
	private static function orderLock(string $order_number): string
		{ return 'payneteasy_'.substr(hash('sha256', $order_number), 0, 40); }

	/**
	 * What the gateway knows about the earlier attempts of the order, asked before a new sale:
	 * 'paid' (an attempt is approved), 'form' with the url of the open payment form of the latest attempt
	 * (same amount and currency), 'pending' (the result of an attempt is not known), '' (a new sale may start).
	 */
	private function earlierAttempts(stdClass $Details, $Method): array {
		$db = JFactory::getDbo();
		$rows = $db->setQuery('SELECT `payneteasy_order_id`, `redirect_url`, `amount`, `currency` FROM '.$db->quoteName(self::attemptsTable())
			.' WHERE `order_number`='.$db->quote($Details->order_number).' ORDER BY `id` DESC')->loadAssocList('payneteasy_order_id') ?: [];
		$currency = strtoupper((string)ShopFunctions::getCurrencyByID($Details->order_currency, 'currency_code_3'));
		[ $pending, $form, $reversed ] = [ false, null, false ];

		// A card sale of the order whose result is not known: the gateway is asked for it by the order number;
		// no new sale while its result is not known
		if (self::hasMarker((string)$Details->order_number))
			$this->resolveMarker($Details, $Method);

		if (self::hasMarker((string)$Details->order_number)) {
			error_log("Payneteasy: order {$Details->order_number} is blocked for new card sales: the result of an earlier sale is not known");
			return [ 'pending', null ];
		}

		foreach (array_values($this->attemptIds($Details)) as $i => $id) {
			try
				{ $aResult = self::Api($Method)->status([ 'client_orderid' => $Details->order_number, 'orderid' => $id ]); }
			catch (Exception $e)
				{ $aResult = []; }

			// The gateway answers for any id: only an answer about this order counts; no answer at all means the result is not known
			if ($aResult && (($aResult['merchant-order-id'] ?? '') !== (string)$Details->order_number || ($aResult['paynet-order-id'] ?? '') !== $id))
				continue;

			$status = trim((string)($aResult['status'] ?? ''));

			// The money of this sale was returned at the gateway (a refund or a chargeback): it is not a payment, and
			// no new sale is sent until the shop has checked it
			if ('approved' == $status && in_array(strtolower(trim((string)($aResult['transaction-type'] ?? ''))), [ 'reversal', 'chargeback' ], true)) {
				$reversed = true;
				continue;
			}

			if ('approved' == $status)
				return [ 'paid', null ];

			if (in_array($status, [ 'declined', 'filtered', 'error' ], true))
				continue;

			// The open payment form of the latest attempt, for the same amount and currency as the order now
			$row = $rows[$id] ?? [];
			if (0 === $i && $Method->IS_FORM && 'processing' == $status
					&& strpos((string)($row['redirect_url'] ?? ''), 'https://') === 0
					&& is_numeric($row['amount'] ?? null) && (int)round((float)$row['amount'] * 100) === (int)round((float)$Details->order_total * 100)
					&& strtoupper((string)($row['currency'] ?? '')) === $currency)
				$form = $row['redirect_url'];
			else
				$pending = true;
		}

		// A returned sale needs the shop's check first: its open form is not offered again
		if (isset($form) && !$reversed)
			return [ 'form', $form ];

		// A payment form that was left unpaid (or one for another amount) does not stop a new sale;
		// a card payment with an unknown result does
		return [ ($pending && !$Method->IS_FORM) || $reversed ? 'pending' : '', null ];
	}

	/**
	 * A card sale of the order without an answer (a mark without a gateway id): the gateway is asked for the sale by
	 * the order number. A sale of this order and its amount that the order does not know yet gets the mark. When the
	 * gateway has no other sale of the order and the mark is at least 30 minutes old, the marks are removed and the
	 * order may be paid again. Any other answer (several sales with this number, no answer) leaves the mark.
	 */
	private function resolveMarker(stdClass $BT, $Method): bool {
		[ $db, $table, $number ] = [ JFactory::getDbo(), self::attemptsTable(), (string)$BT->order_number ];
		$mark = $db->setQuery('SELECT `id`, `created_on` FROM '.$db->quoteName($table).' WHERE `order_number`='.$db->quote($number)
			.' AND `payneteasy_order_id`='.$db->quote('0').' ORDER BY `id` DESC', 0, 1)->loadAssoc();

		if (!$mark)
			return false;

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

			self::addAttempt($BT, $id, [ 'marker_id' => (int)$mark['id'], 'amount' => (string)($aResult['amount'] ?? ''), 'currency' => strtoupper(substr((string)($aResult['currency'] ?? ''), 0, 3)) ]);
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
	 * another way, canceled, refunded). The gateway is asked for this attempt; an approved payment of this order that
	 * is not the recorded payment of the order gets one note for the merchant. While the status is not final, the status
	 * request fails or the note is not saved, the gateway is asked to repeat its notification.
	 */
	private function noteOtherPayment(stdClass $BT, $Method): void {
		try
			{ $this->checkOtherPayment($BT, $Method); }
		catch (\Throwable $e) {
			error_log('Payneteasy: the notification of order '.(string)$BT->order_number.' was not checked ('.get_class($e).')');
			$this->retryCallback = true;
		}
	}

	private function checkOtherPayment(stdClass $BT, $Method): void {
		if (!preg_match('/^[1-9]\d{0,23}$/', $id = self::reqStr('orderid')))
			return;

		// Only an attempt of this order counts; an id the order does not know only while the order has a card sale
		// without an answer (the order number alone may be shared with another shop on the endpoint)
		if (!in_array($id, $this->attemptIds($BT), true) && !self::hasMarker((string)$BT->order_number))
			return;

		// The payment that paid this order is not another payment
		$data = $this->getDataByOrderId($BT->virtuemart_order_id);
		if ($id === (string)($data->payneteasy_order_id ?? '') && preg_match('/ approved$/', (string)($data->payneteasy_status ?? '')))
			return;

		$db = JFactory::getDbo();
		// One note per payment: the note starts with a mark of the payment that does not depend on the language
		$mark = "PaynetEasy $id: ";
		try {
			if ((int)$db->setQuery('SELECT COUNT(*) FROM '.$db->quoteName('#__virtuemart_order_histories').' WHERE `virtuemart_order_id`='
					.(int)$BT->virtuemart_order_id.' AND `comments` LIKE '.$db->quote($db->escape($mark, true).'%', false))->loadResult() > 0)
				return;
		}
		catch (\Throwable $e) {
			$this->retryCallback = true;
			return;
		}

		try
			{ $aResult = self::Api($Method)->status([ 'client_orderid' => $BT->order_number, 'orderid' => $id ]); }
		catch (Exception $e) {
			$this->retryCallback = true;
			return;
		}

		// A final refusal (also the answer for an id the gateway does not know) is not a payment
		$status = trim((string)($aResult['status'] ?? ''));
		if (in_array($status, [ 'declined', 'filtered', 'error' ], true))
			return;

		// An answer without the ids or the status can not be checked: the gateway is asked to repeat its notification
		if ('' === trim((string)($aResult['merchant-order-id'] ?? '')) || '' === trim((string)($aResult['paynet-order-id'] ?? '')) || '' === $status) {
			$this->retryCallback = true;
			return;
		}

		// The gateway answers for any id: only an answer about this attempt of this order counts
		if ((string)$aResult['merchant-order-id'] !== (string)$BT->order_number || (string)$aResult['paynet-order-id'] !== $id)
			return;

		if ('approved' !== $status) {
			$this->retryCallback = true;
			return;
		}

		// Only an approved sale is a payment (not a return or cancel of the money); an answer without the operation
		// can not be checked
		$operation = strtolower(trim((string)($aResult['transaction-type'] ?? '')));
		if ('' === $operation) {
			$this->retryCallback = true;
			return;
		}
		if ('sale' !== $operation)
			return;

		try {
			// The history entry keeps the status the order has now (it may have just been confirmed by another attempt)
			$orderStatus = (string)($db->setQuery('SELECT `order_status` FROM '.$db->quoteName('#__virtuemart_orders')
				.' WHERE `virtuemart_order_id`='.(int)$BT->virtuemart_order_id)->loadResult() ?: $BT->order_status);
			VmModel::getModel('orders')->_updateOrderHist((int)$BT->virtuemart_order_id, $orderStatus, 0,
				$mark.sprintf(self::_T('PAYMENT_OTHER'), $id, trim(($aResult['amount'] ?? '').' '.($aResult['currency'] ?? ''))));

			// The notification is answered as processed only when the note is stored
			if ((int)$db->setQuery('SELECT COUNT(*) FROM '.$db->quoteName('#__virtuemart_order_histories').' WHERE `virtuemart_order_id`='
					.(int)$BT->virtuemart_order_id.' AND `comments` LIKE '.$db->quote($db->escape($mark, true).'%', false))->loadResult() < 1)
				throw new \RuntimeException('The note is not stored');
		}
		catch (\Throwable $e) {
			error_log('Payneteasy: the note of order '.(string)$BT->order_number.' was not saved ('.get_class($e).')');
			$this->retryCallback = true;
		}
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

	private function saleData(VirtueMartCart $Cart, stdClass $Details): array {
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
			'phone' => $Details->phone_1 ?: '',
			'email' => $Details->email,
			'ipaddress' => $Details->ip_address,
			'first_name' => $Details->first_name,
			'last_name' => $Details->last_name,
			'redirect_success_url' => $ret_url,
			'redirect_fail_url' => $ret_url,
			'redirect_url' => $ret_url,
			'server_callback_url' => $this->returnUrl($Details, true) ];

		return $data;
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
			'payneteasy_status'           => "{$aResult['type']} ".($aResult['status'] ?? ''),
			'payneteasy_descriptor'       => $aResult['descriptor'] ?? '' ]);
	}

	private function aOrder($orderId): array {
		if (!($aOrder = VmModel::getModel('orders')->getOrder($orderId)))
			throw new \Exception("Invalid order id $orderId");

		return $aOrder;
	}

	private function updateOrder_html(stdClass $Details, TablePaymentmethods $Method, string $status, bool $is_error=false): string {
		[ $upd['virtuemart_order_id'], $upd['order_status'], $upd['customer_notified'], $upd['comments'] ]
			= [ $Details->virtuemart_order_id, $status, (int)($status == self::STATUS_PAID), self::_T('PAYMENT_' .['D'=>'DECLINED',self::STATUS_PAID=>'APPROVED','E'=>'ERROR'][$is_error ? 'E' : $status]) ];

		VmModel::getModel('orders')->updateStatusForOneOrder($Details->virtuemart_order_id, $upd);

		return $upd['comments'];
	}



	public function plgVmConfirmedOrder(VirtueMartCart $Cart, array $aOrder) {
		if (!($Method = $this->getVmPluginMethod($Cart->virtuemart_paymentmethod_id)))
			return null;

		if (!$this->selectedThisElement($Method->payment_element))
			return false;

		$Details = $this->Details($aOrder);

		// One sale or response of the order at a time: a repeated confirmation waits for the first one
		$Db = JFactory::getDbo();
		$lock = self::orderLock((string)$Details->order_number);

		if ((string)$Db->setQuery('SELECT GET_LOCK('.$Db->quote($lock).', 30)')->loadResult() !== '1') {
			vRequest::setVar('html', self::_T('PAYMENT_UNKNOWN'));
			return null;
		}

		try {
			// An earlier attempt of the order is paid or still in progress: no second sale,
			// the customer gets its result page (or its open payment form)
			[ $earlier, $formUrl ] = $this->earlierAttempts($Details, $Method);

			if ('' !== $earlier) {
				[ $Cart->_confirmDone, $Cart->_dataValidated ] = [ false, false ];
				$Cart->setCartIntoSession();
				$redirect = $formUrl ?? $this->returnUrl($Details);
			}
			elseif (!$Method->IS_FORM && !self::isHttps()) {
				// Card data is taken only over https
				vRequest::setVar('html', self::_T('PAYMENT_HTTPS_REQUIRED'));
				return null;
			}
			else {
				[ $marker, $requested ] = [ 0, false ];

				try {
					// The mark of a card sale is written before the request: if no answer comes back, the card may have been charged
					if (!$Method->IS_FORM)
						$marker = self::addMarker($Details);

					$saleData = array_merge($this->saleData($Cart, $Details), $Method->IS_FORM ? [] : $this->cardData());
					$Api = self::Api($Method);
					$requested = true;
					$aResult = $Api->sale($saleData);
				}
				catch (PneUnknownResultException $e) {
					// No answer from the gateway: the sale may have gone through, the mark stays and the order stays pending
					VmModel::getModel('orders')->_updateOrderHist($Details->virtuemart_order_id, $Details->order_status ?? 'P', 0, self::_T('PAYMENT_UNKNOWN'));
					vRequest::setVar('html', self::_T('PAYMENT_UNKNOWN'));
					return null;
				}
				catch (\Throwable $e) {
					// A failure after the request left that is not a gateway exception (e.g. an unreadable answer):
					// the sale may have been made, the mark stays
					if ($marker && $requested && !($e instanceof PneException)) {
						error_log('Payneteasy: '.get_class($e).' after the card sale request of order '.$Details->order_number);
						VmModel::getModel('orders')->_updateOrderHist($Details->virtuemart_order_id, $Details->order_status ?? 'P', 0, self::_T('PAYMENT_UNKNOWN'));
						vRequest::setVar('html', self::_T('PAYMENT_UNKNOWN'));
						return null;
					}

					// The request did not leave or was refused: nothing was sold
					if ($marker)
						self::removeMarker($marker);

					vRequest::setVar('html', $this->updateOrder_html($Details, $Method, 'D', !$requested));
					return null;
				}

				// A card sale answered without a gateway id
				if ($marker && !preg_match('/^[1-9]\d*$/', (string)($aResult['paynet-order-id'] ?? ''))) {
					if (in_array($aResult['type'] ?? '', [ 'error', 'validation-error' ], true)) {
						self::removeMarker($marker);
						vRequest::setVar('html', $this->updateOrder_html($Details, $Method, 'D'));
					}
					else {
						// Not a clear refusal: the sale may have been made, the mark stays
						VmModel::getModel('orders')->_updateOrderHist($Details->virtuemart_order_id, $Details->order_status ?? 'P', 0, self::_T('PAYMENT_UNKNOWN'));
						vRequest::setVar('html', self::_T('PAYMENT_UNKNOWN'));
					}

					return null;
				}

				[ $Cart->_confirmDone, $Cart->_dataValidated ] = [ false, false ];

				$Cart->setCartIntoSession();
				try
					{ $this->updateDetails($Details, $aResult, [ 'redirect_url' => $aResult['redirect-url'] ?? null, 'amount' => (string)$saleData['amount'], 'currency' => (string)$saleData['currency'], 'marker_id' => $marker ]); }
				catch (\Throwable $e) {
					// The sale is made: the customer is not shown a database error. The gateway's notification
					// (or the return of the customer) brings the attempt to the order.
					error_log('Payneteasy: the attempt of order '.$Details->order_number.' was not recorded: '.get_class($e));
				}
				unset($saleData);

				$redirect = $aResult['redirect-url'] ?? $this->returnUrl($Details);
			}
		}
		finally
			{ $Db->setQuery('SELECT RELEASE_LOCK('.$Db->quote($lock).')')->execute(); }

		JFactory::getApplication()->redirect($redirect);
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

		// Unknown order or an order paid with another method: the same answer as for any other order
		if (!($aOrder = $this->currentOrder($reqOrderId))
				|| (int)$aOrder['details']['BT']->virtuemart_paymentmethod_id !== (int)$Method->virtuemart_paymentmethod_id) {
			// The gateway's notification (with the key of the order) about a recorded attempt of an order that is paid with
			// another method now: an approved payment of that attempt is told to the merchant once, the order is not changed
			if ($isCallback && $aOrder && hash_equals(self::returnKey($reqOrderId, (string)$aOrder['details']['BT']->order_number), self::reqStr('key'))) {
				$Db = JFactory::getDbo();
				$lock = self::orderLock((string)$aOrder['details']['BT']->order_number);

				if ((string)$Db->setQuery('SELECT GET_LOCK('.$Db->quote($lock).', 75)')->loadResult() !== '1')
					self::answerCallback(true);

				try {
					// The order is read again under the lock: if it has this method again, the repeated notification
					// takes the usual way
					if (!($aOrder = $this->currentOrder($reqOrderId)))
						$this->retryCallback = false;
					elseif ((int)$aOrder['details']['BT']->virtuemart_paymentmethod_id === (int)$Method->virtuemart_paymentmethod_id)
						$this->retryCallback = true;
					else
						$this->noteOtherPayment($aOrder['details']['BT'], $Method);
				}
				catch (\Throwable $e)
					{ $this->retryCallback = true; }
				finally
					{ $Db->setQuery('SELECT RELEASE_LOCK('.$Db->quote($lock).')')->execute(); }

				self::answerCallback($this->retryCallback);
			}

			if ($isCallback)
				self::answerCallback();

			return;
		}

		// A request that is neither the customer's return nor the gateway's notification (both carry the key
		// of the order), nor from the logged-in customer of the order, changes nothing and asks the gateway nothing
		if (!self::isCustomer($aOrder['details']['BT'], $reqOrderId)
				&& !($isCallback && hash_equals(self::returnKey($reqOrderId, (string)$aOrder['details']['BT']->order_number), self::reqStr('key')))) {
			if ($isCallback)
				self::answerCallback();

			return;
		}

		// One response per order at a time: a parallel response waits for the lock and then reads the order as it is
		$Db = JFactory::getDbo();
		$lock = self::orderLock((string)$aOrder['details']['BT']->order_number);

		// the gateway's notification waits longer than a sale request can run (60 seconds)
		if ((string)$Db->setQuery('SELECT GET_LOCK('.$Db->quote($lock).', '.($isCallback ? 75 : 30).')')->loadResult() !== '1') {
			// Another response of the order is still running (a card sale may hold the lock for a minute): the order is
			// not changed here, the customer waits, the gateway is asked to repeat its notification
			if ($isCallback)
				self::answerCallback(true);

			if (!$isCallback && self::isCustomer($aOrder['details']['BT'], $reqOrderId))
				$html = self::tickerHtml($reqOrderId, $methodId, self::returnKey($reqOrderId, (string)$aOrder['details']['BT']->order_number));

			return;
		}

		try
			{ $raw = $this->processResponse($reqOrderId, $methodId, $Method, $thanks, $isCallback, $html, $paymentResponse); }
		finally
			{ $Db->setQuery('SELECT RELEASE_LOCK('.$Db->quote($lock).')')->execute(); }

		// The gateway's notification is answered with a short text, without a redirect
		if ($isCallback)
			self::answerCallback($this->retryCallback);

		if (null !== $raw) {
			echo $raw;
			JFactory::getApplication()->close();
		}
	}

	// The gateway's notification gets this answer, it is not a page for the customer
	private static function answerCallback(bool $retry = false): void {
		header('Content-Type: text/plain; charset=UTF-8');

		if ($retry)
			http_response_code(503);

		echo $retry ? 'error' : 'OK';
		JFactory::getApplication()->close();
	}

	// Processes one response for the order; returns the gateway page for the customer, if there is one
	private function processResponse(int $reqOrderId, int $methodId, $Method, $thanks, bool $isCallback, string &$html, &$paymentResponse): ?string {
		// The order is read again: a parallel response may have changed it while this one waited for the lock
		if (!($aOrder = $this->currentOrder($reqOrderId)))
			return null;

		// The order was paid with another method while this notification waited for the lock: an approved payment of
		// its attempt is told to the merchant once, the order is not changed
		if ((int)($BT = $aOrder['details']['BT'])->virtuemart_paymentmethod_id !== (int)$Method->virtuemart_paymentmethod_id) {
			if ($isCallback && hash_equals(self::returnKey($reqOrderId, (string)$BT->order_number), self::reqStr('key')))
				$this->noteOtherPayment($BT, $Method);

			return null;
		}

		// The gateway's notification has to carry the return key of the order
		if ($isCallback && !hash_equals(self::returnKey($reqOrderId, (string)$BT->order_number), self::reqStr('key')))
			return null;

		$isCustomer = !$isCallback && self::isCustomer($BT, $reqOrderId);

		// Change the status only of an order waiting for payment
		if (!in_array($BT->order_status, [ 'P', 'U' ], true)) {
			// A notification for an order that does not wait for payment any more: a payment of the gateway that is not
			// the recorded payment of the order is told to the merchant once
			if ($isCallback)
				$this->noteOtherPayment($BT, $Method);

			if ($isCustomer && ($result = [ 'F'=>'APPROVED', 'C'=>'APPROVED', 'S'=>'APPROVED', 'D'=>'DECLINED' ][$BT->order_status] ?? null))
				[ $paymentResponse, $html ] = $this->resultPage($BT, self::_T("PAYMENT_$result"), 'APPROVED' == $result ? $thanks : '');

			return null;
		}

		// For the customer the gateway is asked about the order not more often than once in STATUS_INTERVAL
		// seconds; the gateway's notifications are not limited. In between the customer sees the waiting page.
		if (!$isCallback && !self::mayAskGateway((string)$BT->order_number)) {
			if ($isCustomer)
				$html = self::tickerHtml($reqOrderId, $methodId, self::returnKey($reqOrderId, (string)$BT->order_number));

			return null;
		}

		// A card sale without an answer: the gateway is asked for it by the order number first; a notification
		// of the gateway names its sale itself and is checked by its id below
		$freed = !$isCallback && self::hasMarker((string)$BT->order_number) && $this->resolveMarker($BT, $Method);

		// All attempts of the order are checked, newest first: an approved one wins.
		// The gateway is always asked, nothing is taken from the request.
		$ids = $this->attemptIds($BT);

		// The id given by the gateway callback (e.g. the answer to the sale request was lost) counts only if the gateway knows it for this order
		$reqId = preg_match('/^\d{1,24}$/', $reqId = self::reqStr('orderid')) && !in_array($reqId, $ids, true) ? $reqId : null;

		[ $approved, $mismatch, $last, $is_pending, $form, $failed, $reversed ] = [ null, null, null, false, null, false, null ];

		foreach (array_merge($ids, (array)$reqId) as $i => $id) {
			try
				{ $aResult = self::Api($Method)->status([ 'client_orderid' => $BT->order_number, 'orderid' => $id ]); }
			catch (Exception $e)
				{ [ $aResult, $failed ] = [ [], true ]; }

			$status = trim((string)($aResult['status'] ?? ''));

			// The gateway answers for any id, also of another order, and with the status "error" for an id it does not know
			$is_ours = ($aResult['merchant-order-id'] ?? '') === (string)$BT->order_number && ($aResult['paynet-order-id'] ?? '') === $id;

			if ($id === $reqId) {
				if (!$is_ours || !isset($aResult['transaction-type']))
					continue;

				self::addAttempt($BT, $id, [ 'adopt' => true ]);
			}
			elseif (!$is_ours)
				$status = '';

			// An approved return of the money (a refund or a chargeback made at the gateway) is the last operation of
			// the sale: it is not a payment of the order
			if ('approved' == $status && in_array(strtolower(trim((string)($aResult['transaction-type'] ?? ''))), [ 'reversal', 'chargeback' ], true)) {
				$reversed ??= $aResult;
				continue;
			}

			if ('approved' == $status && self::isPaidInFull($BT, $aResult)) {
				$approved = $aResult;
				break;
			}

			if ('approved' == $status)
				$mismatch ??= $aResult;
			elseif (in_array($status, [ 'declined', 'filtered', 'error' ], true))
				$last ??= $aResult;
			else {
				// "processing", an unknown status or a failed status request (no status): the result is not known yet
				$is_pending = true;

				if (0 === $i && $is_ours && isset($aResult['html']))
					$form = $aResult['html'];
			}
		}

		// A status request failed and no attempt is approved: the gateway is asked to repeat its notification
		if ($isCallback && $failed && !$approved)
			$this->retryCallback = true;

		if ($approved) {
			$this->updateDetails($BT, $approved);
			$text = $this->updateOrder_html($BT, $Method, self::STATUS_PAID);

			// The notification is about another attempt that may be approved too (two payments of the order): it is
			// checked as for an order that does not wait for payment any more
			if ($isCallback && self::reqStr('orderid') !== (string)($approved['paynet-order-id'] ?? ''))
				$this->noteOtherPayment($BT, $Method);

			if ($isCustomer)
				[ $paymentResponse, $html ] = $this->resultPage($BT, $text, $thanks);

			return null;
		}

		// Approved, but not for the amount and currency of the order: the order is not confirmed, the merchant is told once
		if ($mismatch) {
			if ('amount mismatch' != ($this->getDataByOrderId($BT->virtuemart_order_id)->payneteasy_status ?? '')) {
				$this->updateDetails($BT, array_merge($mismatch, [ 'type' => 'amount', 'status' => 'mismatch' ]));
				VmModel::getModel('orders')->_updateOrderHist($BT->virtuemart_order_id, $BT->order_status, 0, sprintf(self::_T('PAYMENT_MISMATCH'),
					trim(($mismatch['amount'] ?? '').' '.($mismatch['currency'] ?? '')),
					round((float)$BT->order_total, 2).' '.ShopFunctions::getCurrencyByID($BT->order_currency, 'currency_code_3')));
			}

			if ($isCustomer)
				$html = self::_T('PAYMENT_CHECK');

			return null;
		}

		// The mark of a card sale whose result is not known: the order is not declined by an older attempt
		if (self::hasMarker((string)$BT->order_number)) {
			if ($isCustomer)
				$html = self::_T('PAYMENT_UNKNOWN');

			return null;
		}

		// The money of a sale was returned at the gateway: the order is not paid and not declined (also not by another
		// attempt, also while another attempt is open), the merchant is told once
		if ($reversed) {
			if ('payment reversed' != ($this->getDataByOrderId($BT->virtuemart_order_id)->payneteasy_status ?? '')) {
				$this->updateDetails($BT, array_merge($reversed, [ 'type' => 'payment', 'status' => 'reversed' ]));
				VmModel::getModel('orders')->_updateOrderHist($BT->virtuemart_order_id, $BT->order_status, 0,
					sprintf(self::_T('PAYMENT_REVERSED'), (string)($reversed['paynet-order-id'] ?? '')));
			}

			// A status request failed: the gateway is asked to repeat its notification
			if ($isCallback && $failed)
				$this->retryCallback = true;

			if ($isCustomer)
				$html = self::_T('PAYMENT_CONTACT');

			return null;
		}

		// Only a final gateway status changes the order: while the result of any attempt is not known, it waits for payment
		if ($is_pending) {
			// A status request failed: the gateway is asked to repeat its notification
			if ($isCallback && $failed)
				$this->retryCallback = true;

			// The 3-D Secure page of the gateway: only for the customer of the order
			if ($isCustomer && isset($form))
				return $form;

			if ($isCustomer)
				$html = self::tickerHtml($reqOrderId, $methodId, self::returnKey($reqOrderId, (string)$BT->order_number));

			return null;
		}

		if (!$last) {
			// Only the mark of a card sale is known: its result is not known yet
			if ($isCustomer && self::hasMarker((string)$BT->order_number))
				$html = self::_T('PAYMENT_UNKNOWN');
			// The gateway has no sale of the lost request: the payment did not happen, the customer may pay again
			elseif ($isCustomer && $freed)
				$html = self::_T('PAYMENT_ERROR');

			return null;
		}

		$this->updateDetails($BT, $last);
		$text = $this->updateOrder_html($BT, $Method, 'D', 'error' == $last['status']);

		if ($isCustomer)
			[ $paymentResponse, $html ] = $this->resultPage($BT, $text, '');
		return null;
	}

	// The result page of the customer: [ paymentResponse, html ]
	private function resultPage(stdClass $BT, string $text, string $thanks): array {
		if ($thanks !== '' && self::isCartOf($BT))
			VirtueMartCart::getCart()->emptyCart();

		return [ $thanks, $text.self::clearBrowserCartForm() ];
	}

	private static function tickerHtml(int $orderId, int $methodId, string $key): string {
		return sprintf(<<<HTML
				<div style="width:100%%;text-align:center"><h1>%s</h1><a href="%s" id="pne_ticker">%s</a></div>
				<script>(()=>{let t=document.getElementById("pne_ticker"),s=t.innerHTML,p=0
				,iv=setInterval(()=>{if(++p<=s.length){if(s[p]==" ")p++
				;t.innerHTML="<span style='color:#09C'>"+s.slice(0,p)+"</span>"+s.slice(p)}
				else{clearInterval(iv);t.click()}},300)})()</script>
			HTML,
				self::_T('PAYMENT_PROCESSING'),
				JRoute::_(JUri::root()."index.php?option=com_virtuemart&view=pluginresponse&task=pluginresponsereceived&orderId=$orderId&methodId=$methodId&key=$key"),
				self::_T('CHECK_STATUS'));
	}

	// True when the gateway may be asked about the order now; the time of the request is kept in a file of the Joomla temp folder.
	// Runs under the lock of the order. Without a writable temp folder the requests are not limited.
	private static function mayAskGateway(string $orderNumber): bool {
		$mark = rtrim((string)JFactory::getApplication()->get('tmp_path', sys_get_temp_dir()), '/').'/payneteasy-status-'.substr(hash('sha256', $orderNumber), 0, 32);

		clearstatcache(true, $mark);
		if (is_file($mark) && time() - (int)@filemtime($mark) < self::STATUS_INTERVAL)
			return false;

		@touch($mark);

		// The files of old orders are removed now and then
		if (mt_rand(1, 100) === 1)
			foreach ((array)glob(dirname($mark).'/payneteasy-status-*') as $old)
				if (is_file($old) && time() - (int)@filemtime($old) > 86400)
					@unlink($old);

		return true;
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

			// The card fields are shown only on an https page
			if (!$Method->IS_FORM)
				$html .= self::isHttps() ? $this->renderByLayout('cardform', [ 'Method' => $Method ]) : '<p>'.htmlspecialchars(self::_T('PAYMENT_HTTPS_REQUIRED')).'</p>';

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
