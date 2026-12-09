<?php
/**
 *
 * Fiuu payment plugin
 *
 * @author Fiuu Teams
 * @author Fiuu Teams
 * @version $Id: molpay.php 5427 2014-12-30 01:12:00 $
 * @package VirtueMart
 * @subpackage payment
 * Copyright (C) 2011 - 2024 Fiuu Team. All rights reserved.
 * @license http://www.gnu.org/licenses/gpl-3.0.html GNU/GPL
 * VirtueMart is free software. This version may have been modified pursuant
 * to the GNU General Public License, and as distributed it includes or
 * is derivative of works licensed under the GNU General Public License or
 * other free or open source software licenses.
 * See /administrator/components/com_virtuemart/COPYRIGHT.php for copyright notices and details.
 *
 * http://virtuemart.net
 */

defined('_JEXEC') or die('Restricted access');
if (!class_exists('vmPSPlugin')) {
	require(JPATH_VM_PLUGINS . DS . 'vmpsplugin.php');
}

class plgVMPaymentMolpay extends vmPSPlugin {
	// instance of class
	public static $_this = false;

	function __construct(&$subject, $config) {
		parent::__construct($subject, $config);

		$this->_loggable = true;
		$this->_tablepkey = 'id';
		$this->_tableId = 'id';
		$this->tableFields = array_keys($this->getTableSQLFields());

		$varsToPush = array(
			'molpay_merchantid' => array('', 'char'),
			'molpay_verifykey' => array('', 'char'),
			'molpay_secretkey' => array('', 'char'),
			'molpay_extended_vcode' => array('', 'char'),
			'molpay_account_type' => array('', 'char'),
			'status_pending' => array('', 'char'),
			'status_success' => array('', 'char'),
			'status_canceled' => array('', 'char'),
			'payment_logos' => array('', 'char'),

			//Restrictions
			'min_amount' => array('', 'float'),
			'max_amount' => array('', 'float'),

			//discount
			'cost_per_transaction' => array('', 'float'),
			'cost_percent_total' => array('', 'char'),
		);

		$this->setConfigParameterable($this->_configTableFieldName, $varsToPush);
	}

	protected function getVmPluginCreateTableSQL() {
		return $this->createTableSQL('Payment Fiuu Table');
	}

	function getTableSQLFields() {
		$SQLfields = array(
			'id' => 'int(11) unsigned NOT NULL AUTO_INCREMENT',
			'virtuemart_order_id' => 'int(11) UNSIGNED NOT NULL',
			'order_number' => 'char(32) DEFAULT NULL',
			'virtuemart_paymentmethod_id' => 'int(11) UNSIGNED DEFAULT NULL',
			'payment_name' => 'char(255) NOT NULL DEFAULT \'\' ',
			'payment_order_total' => 'decimal(15,5) NOT NULL DEFAULT \'0.00000\' ',
			'payment_currency' => 'char(3) ',
			'molpay_response_transaction_id' => 'char(128)',
			'molpayresponse_raw' => 'text'
		);
		return $SQLfields;
	}

	function plgVmConfirmedOrder($cart, $order) {
		if (!($method = $this->getVmPluginMethod($order['details']['BT']->virtuemart_paymentmethod_id))) {
			return null; // Another method was selected, do nothing
		}

		if (!$this->selectedThisElement($method->payment_element)) {
			return false;
		}

		$session = JFactory::getSession();
		$return_context = $session->getId();

		if (!class_exists('VirtueMartModelOrders')) {
			require(JPATH_VM_ADMINISTRATOR . DS . 'models' . DS . 'orders.php');
		}

		if (!class_exists('VirtueMartModelCurrency')) {
			require(JPATH_VM_ADMINISTRATOR . DS . 'models' . DS . 'currency.php');
		}

		$new_status = '';

		$usrBT = $order['details']['BT'];
		$address = ((isset($order['details']['ST'])) ? $order['details']['ST'] : $order['details']['BT']);

		$vendorModel = VmModel::getModel('Vendor');
		$vendorModel->setId(1);
		$vendor = $vendorModel->getVendor();
		$this->getPaymentCurrency($method);
		$q = 'SELECT `currency_code_3` FROM `#__virtuemart_currencies` WHERE `virtuemart_currency_id`="' . $method->payment_currency . '" ';
		$db = JFactory::getDBO();
		$db->setQuery($q);
		$currency_code_3 = $db->loadResult();

		$paymentCurrency = CurrencyDisplay::getInstance($method->payment_currency);
		$totalInPaymentCurrency = str_replace(',','',number_format($paymentCurrency->convertCurrencyTo($method->payment_currency, $order['details']['BT']->order_total, false),'2','.',''));
		$cd = CurrencyDisplay::getInstance($cart->pricesCurrency);

		//to get RM
		$countryquery = 'SELECT `country_2_code` FROM `#__virtuemart_countries` WHERE `virtuemart_country_id`="' . $address->virtuemart_country_id . '" ';
		$dbs = JFactory::getDBO();
		$dbs->setQuery($countryquery);
		$country = $dbs->loadResult();

		//vcode
		if ($method->molpay_extended_vcode == "1") {
			$vcode = md5($totalInPaymentCurrency . $method->molpay_merchantid . $order['details']['BT']->order_number . $method->molpay_verifykey . $currency_code_3);
		} else {
			$vcode = md5($totalInPaymentCurrency . $method->molpay_merchantid . $order['details']['BT']->order_number . $method->molpay_verifykey);
		}

		//account type
		$account_type_url = "https://pay.fiuu.com";
		if ($method->molpay_account_type == 'sandbox') {
			$account_type_url = "https://sandbox-payment.fiuu.com";
		}

		//mart name
		$martquery = 'SELECT `vendor_store_name` FROM `#__virtuemart_vendors_en_gb` WHERE `virtuemart_vendor_id`="' . $method->virtuemart_vendor_id . '" ';
		$dbs = JFactory::getDBO();
		$dbs->setQuery($martquery);
		$martname = $dbs->loadResult();

		//data need to send to Fiuu
		$post_variables = Array(
			'vcode' => $vcode,
			'bill_name' => $address->first_name." ".$address->last_name,
			'bill_email' => $usrBT->email,
			'bill_mobile' => $address->phone_1,
			'country' => $country,
			'orderid' => $order['details']['BT']->order_number,
			"amount" => $totalInPaymentCurrency,
			"cur" => $currency_code_3,
			"bill_desc" => "Buy products from ".$martname.". Order No: ".$order['details']['BT']->order_number,
			"returnurl" => JROUTE::_(JURI::root() . 'index.php?option=com_virtuemart&view=pluginresponse&task=pluginresponsereceived&pm=' . $order['details']['BT']->virtuemart_paymentmethod_id)
		);

		// Prepare data that should be stored in the database
		$dbValues['order_number'] = $order['details']['BT']->order_number;
		$dbValues['payment_name'] = $this->renderPluginName($method, $order);
		$dbValues['virtuemart_paymentmethod_id'] = $cart->virtuemart_paymentmethod_id;
		$dbValues['payment_currency'] = $method->payment_currency;
		$dbValues['payment_order_total'] = $totalInPaymentCurrency;
		$this->debugLog("before store", "plgVmConfirmedOrder", 'debug');
		$this->storePSPluginInternalData($dbValues);

		// Set the order to this method's Pending status if it has a different status
		$pending_status = $this->getPendingStatus($method);
		if ($order['details']['BT']->order_status != $pending_status) {
			$pending_order = array();
			$pending_order['order_status'] = $pending_status;
			$pending_order['virtuemart_order_id'] = $order['details']['BT']->virtuemart_order_id;
			$pending_order['customer_notified'] = 0;
			$pending_order['comments'] = '';
			VmModel::getModel('orders')->updateStatusForOneOrder($order['details']['BT']->virtuemart_order_id, $pending_order, true);
		}

		// Remember the order in the buyer's session, so only this buyer can cancel it
		JFactory::getSession()->set('order_number', $order['details']['BT']->order_number, 'vmpayment_molpay');

		// add spin image
		$html = '<form action="'.$account_type_url.'/MOLPay/pay/'.$method->molpay_merchantid.'/index.php" method="post" name="vm_molpay_form" >';
		$html .= '<input type="image" src="'.JURI::root().'plugins/vmpayment/molpay/images/Fiuu_Logo.png" name="submit" alt="Click to pay with Fiuu!" style="max-width:160px;" />';
		foreach ($post_variables as $name => $value) {
			$html .= '<input type="hidden" name="' . $name . '" value="' . htmlspecialchars($value) . '" />';
		}

		$html .= '</form>';

		$html .= ' <script type="text/javascript">';
		$html .= ' document.vm_molpay_form.submit();';
		$html .= ' </script>';

		// 	2 = don't delete the cart, don't send email and don't redirect
		return $this->processConfirmedOrderPaymentResponse(2, $cart, $order, $html, $dbValues['payment_name'], $new_status);
	}

	/**
	 * Pending status configured for this method; VirtueMart's Pending (P) if not set
	 */
	private function getPendingStatus($method) {
		return (isset($method->status_pending) && $method->status_pending !== '') ? $method->status_pending : 'P';
	}

	function plgVmgetPaymentCurrency($virtuemart_paymentmethod_id, &$paymentCurrencyId) {
		if (!($method = $this->getVmPluginMethod($virtuemart_paymentmethod_id))) {
			return null; // Another method was selected, do nothing
		}

		if (!$this->selectedThisElement($method->payment_element)) {
			return false;
		}

		$this->getPaymentCurrency($method);
		$paymentCurrencyId = $method->payment_currency;
	}

	function plgVmOnPaymentResponseReceived(&$html) {
		$payment_data = JRequest::get('post');

		// Log only the fields needed to trace the payment, not the full response
		$logged_payment_data = array();
		foreach (array('orderid', 'tranID', 'status', 'amount', 'currency', 'nbcb') as $logged_field) {
			if (isset($payment_data[$logged_field])) {
				$logged_payment_data[$logged_field] = $payment_data[$logged_field];
			}
		}

		$this->debugLog($logged_payment_data, "plgVmOnPaymentResponseReceived", 'debug');

		// No order number in the response: not handled by this plugin
		if (!isset($payment_data['orderid']) || $payment_data['orderid'] === '') {
			return null;
		}

		$order_number = $payment_data['orderid'];

		$db = JFactory::getDBO();
		$query = 'SELECT ' . $this->_tablename . '.`virtuemart_paymentmethod_id` FROM ' . $this->_tablename. " WHERE  `order_number`= " . $db->quote($order_number);
		$db->setQuery($query);
		$virtuemart_paymentmethod_id = $db->loadResult();

		// the payment itself should send the parameter needed.
		$virtuemart_paymentmethod_ids = JRequest::getInt('pm', 0);

		$vendorId = 0;
		if (!($method = $this->getVmPluginMethod($virtuemart_paymentmethod_id))) {
			return null; // Another method was selected, do nothing
		}

		if (!$this->selectedThisElement($method->payment_element)) {
			return false;
		}

		$payment_data['treq'] = '1';
		// Return signature (skey) is signed by Fiuu with the Secret Key, not the Verify Key.
		// Fall back to the Verify Key for older accounts that have no Secret Key set.
		$signature_key = (isset($method->molpay_secretkey) && $method->molpay_secretkey !== '') ? $method->molpay_secretkey : $method->molpay_verifykey;
		$nbcb = (isset($payment_data['nbcb']) ? $payment_data['nbcb'] : 0);
		$tranID = (isset($payment_data['tranID']) ? $payment_data['tranID'] : '');
		$status = (isset($payment_data['status']) ? $payment_data['status'] : '');
		$domain = (isset($payment_data['domain']) ? $payment_data['domain'] : '');
		$amount = (isset($payment_data['amount']) ? $payment_data['amount'] : '');
		$currency = (isset($payment_data['currency']) ? $payment_data['currency'] : '');
		$appcode = (isset($payment_data['appcode']) ? $payment_data['appcode'] : '');
		$paydate = (isset($payment_data['paydate']) ? $payment_data['paydate'] : '');
		$received_signature = (isset($payment_data['skey']) ? $payment_data['skey'] : ''); // signature Fiuu sent

		// Recreate Fiuu's signature from the payment details and the signature key
		$payment_details_hash = md5($tranID.$order_number.$status.$domain.$amount.$currency);
		$expected_signature = md5($paydate.$domain.$payment_details_hash.$appcode.$signature_key);

		// Invalid signature: leave the order untouched (strict, constant-time compare)
		if (!JCrypt::timingSafeCompare($expected_signature, (string) $received_signature)) {
			$this->debugLog("Invalid signature key for order " . $order_number, "plgVmOnPaymentResponseReceived", 'debug');
			if ($virtuemart_paymentmethod_ids) {
				echo "<div style='color:red'>Invalid payment signature. Please contact the store.</div>";
			}

			return false;
		}

		// Response domain must match the configured merchant ID
		if ((string) $domain !== trim($method->molpay_merchantid)) {
			$this->debugLog("Merchant ID mismatch for order " . $order_number, "plgVmOnPaymentResponseReceived", 'debug');
			if ($virtuemart_paymentmethod_ids) {
				echo "<div style='color:red'>Invalid payment response. Please contact the store.</div>";
			}

			return false;
		}

		if (!class_exists('VirtueMartCart')) {
			require(JPATH_VM_SITE . DS . 'helpers' . DS . 'cart.php');
		}

		if (!class_exists('shopFunctionsF')) {
			require(JPATH_VM_SITE . DS . 'helpers' . DS . 'shopfunctionsf.php');
		}

		if (!class_exists('VirtueMartModelOrders')) {
			require(JPATH_VM_ADMINISTRATOR . DS . 'models' . DS . 'orders.php');
		}

		$virtuemart_order_id = VirtueMartModelOrders::getOrderIdByOrderNumber($order_number);
		if (!$virtuemart_order_id) {
			return false;
		}

		$payment_name = $this->renderPluginName($method);

		// Successful payment: paid amount and currency must match the order (Fiuu returns MYR as "RM")
		if ($status == "00") {
			// The order's saved Fiuu payment record: expected total and currency ID
			$order_payment_query = 'SELECT ' . $this->_tablename . '.`payment_order_total`, ' . $this->_tablename . '.`payment_currency` FROM ' . $this->_tablename. " WHERE  `virtuemart_order_id`= " . (int) $virtuemart_order_id;
			$db->setQuery($order_payment_query);
			$order_payment = $db->loadObject();
			$order_currency_code = '';
			if ($order_payment) {
				// 3-letter code (e.g. MYR) of the order's currency ID
				$currency_code_query = 'SELECT `currency_code_3` FROM `#__virtuemart_currencies` WHERE `virtuemart_currency_id`="' . (int) $order_payment->payment_currency . '" ';
				$db->setQuery($currency_code_query);
				$order_currency_code = strtoupper((string) $db->loadResult());
			}

			$paid_currency_code = strtoupper((string) $currency);
			if ($paid_currency_code == 'RM') {
				$paid_currency_code = 'MYR';
			}

			if (!$order_payment || abs((float) $amount - (float) $order_payment->payment_order_total) >= 0.01 || $paid_currency_code !== $order_currency_code) {
				$this->debugLog("Amount or currency mismatch for order " . $order_number . " (got " . $amount . " " . $currency . ")", "plgVmOnPaymentResponseReceived", 'debug');
				if ($virtuemart_paymentmethod_ids) {
					echo "<div style='color:red'>Invalid payment amount or currency. Please contact the store.</div>";
				}

				return false;
			}
		}

		// Current order status: only a pending order may be cancelled or left pending by a response
		$modelOrder = VmModel::getModel('orders');
		$order_details = $modelOrder->getOrder($virtuemart_order_id);
		$order_is_pending = !empty($order_details['details']['BT']) && $order_details['details']['BT']->order_status == $this->getPendingStatus($method);

		// Status 00 updates the order only when it is pending or cancelled; other order statuses are left unchanged
		$order_is_canceled = !empty($order_details['details']['BT']) && $order_details['details']['BT']->order_status == $method->status_canceled;

		// A cancelled order whose saved response is this same transaction, already paid, is not confirmed again
		if ($order_is_canceled && $tranID !== '') {
			$saved_response_query = 'SELECT ' . $this->_tablename . '.`molpay_response_transaction_id`, ' . $this->_tablename . '.`molpayresponse_raw` FROM ' . $this->_tablename. " WHERE  `virtuemart_order_id`= " . (int) $virtuemart_order_id;
			$db->setQuery($saved_response_query);
			$saved_response = $db->loadObject();
			if ($saved_response && (string) $saved_response->molpay_response_transaction_id === (string) $tranID && in_array('status=00', explode('|', (string) $saved_response->molpayresponse_raw), true)) {
				$this->debugLog("Order " . $order_number . " cancelled, status 00 for transaction " . $tranID . " already applied, not applied again", "plgVmOnPaymentResponseReceived", 'debug');
				$order_is_canceled = false;
			}
		}

		$order_can_confirm = $order_is_pending || $order_is_canceled;

		// Acknowledge the verified return to Fiuu (IPN). Callbacks are acknowledged with CBTOKEN below.
		if ($virtuemart_paymentmethod_ids && $nbcb != 1) {
			$account_type_url = "https://pay.fiuu.com";
			if ($method->molpay_account_type == 'sandbox') {
				$account_type_url = "https://sandbox-payment.fiuu.com";
			}

			$ipn_data = $_POST;
			$ipn_data['treq'] = '1';
			$ipn_body = http_build_query($ipn_data);
			$ipn_url = $account_type_url . "/MOLPay/API/chkstat/returnipn.php";
			$ipn_request = curl_init();
			curl_setopt($ipn_request, CURLOPT_POST, 1);
			curl_setopt($ipn_request, CURLOPT_POSTFIELDS, $ipn_body);
			curl_setopt($ipn_request, CURLOPT_URL, $ipn_url);
			curl_setopt($ipn_request, CURLOPT_HEADER, 1);
			curl_setopt($ipn_request, CURLINFO_HEADER_OUT, TRUE);
			curl_setopt($ipn_request, CURLOPT_RETURNTRANSFER, 1);
			// Verify the server certificate with Joomla's CA bundle
			curl_setopt($ipn_request, CURLOPT_SSL_VERIFYPEER, TRUE);
			curl_setopt($ipn_request, CURLOPT_SSL_VERIFYHOST, 2);
			foreach (array('/src/Http/Transport/cacert.pem', '/joomla/http/transport/cacert.pem') as $ca_bundle) {
				if (is_file(JPATH_LIBRARIES . $ca_bundle)) {
					curl_setopt($ipn_request, CURLOPT_CAINFO, JPATH_LIBRARIES . $ca_bundle);
					break;
				}
			}

			curl_setopt($ipn_request, CURLOPT_CONNECTTIMEOUT, 10);
			curl_setopt($ipn_request, CURLOPT_TIMEOUT, 20);
			$ipn_response = curl_exec($ipn_request);
			if ($ipn_response === false) {
				$this->debugLog("IPN for order " . $order_number . " failed: " . curl_error($ipn_request), "plgVmOnPaymentResponseReceived", 'debug');
			}

			curl_close($ipn_request);
		}

		//normal return
		if ($virtuemart_paymentmethod_ids) {
			if ($status == "00" && !$order_can_confirm) {
				// Status 00, order not pending or cancelled: show the payment summary, order status unchanged
				$this->debugLog("Order " . $order_number . " not pending, status 00 not applied again", "plgVmOnPaymentResponseReceived", 'debug');
				if (!class_exists('VirtueMartCart')) {
					require(JPATH_VM_SITE . DS . 'helpers' . DS . 'cart.php');
				}

				VirtueMartCart::getCart()->emptyCart();

				$html = $this->getSuccessHtml($payment_name, $order_number, $currency, $amount);
				return $html;
			} else if ($status == "00") {
				if (!class_exists('VirtueMartCart')) {
					require(JPATH_VM_SITE . DS . 'helpers' . DS . 'cart.php');
				}

				$cart = VirtueMartCart::getCart();

				if (!class_exists('VirtueMartModelOrders')) {
					require(JPATH_VM_ADMINISTRATOR . DS . 'models' . DS . 'orders.php');
				}

				$modelOrder = VmModel::getModel('orders');
				$orderitems = $modelOrder->getOrder($virtuemart_order_id);

				$new_status = $method->status_success;

				$orders["order_status"] = $new_status;
				$orders["virtuemart_order_id"] = $virtuemart_order_id;
				$orders["customer_notified"] = 1;
				$orders["comments"] = '';

				$PSPquery = "SELECT `virtuemart_order_id`, `order_number`, `virtuemart_paymentmethod_id`, `payment_name`, `payment_order_total`, `payment_currency` "
					. "  FROM ".$this->_tablename
					. " WHERE `virtuemart_order_id` = '" . $virtuemart_order_id . "'";
				$dbs = JFactory::getDBO();
				$dbs->setQuery($PSPquery);
				$PSPRecords = $dbs->loadObjectList();
				foreach (get_object_vars($PSPRecords[0]) as $k => $v) {
					$response_fields[$k] = $v;
				}

				$response_fields['molpay_response_transaction_id'] = $tranID;
				$response_raw = array();
				foreach ($payment_data as $k => $v) {
					$response_raw[] = $k."=".$v;
				}

				$response_fields['molpayresponse_raw'] = implode("|", $response_raw);
				$this->storePSPluginInternalData($response_fields, 'virtuemart_order_id', TRUE);

				$modelOrder->updateStatusForOneOrder($virtuemart_order_id, $orders, true);
				$cart->emptyCart();

				$html = $this->getSuccessHtml($payment_name, $order_number, $currency, $amount);
				return $html;
			} else if ($status == "22") {
				// Pending payment (e.g. pay later): keep the order pending; the callback confirms it later
				if (!class_exists('VirtueMartCart')) {
					require(JPATH_VM_SITE . DS . 'helpers' . DS . 'cart.php');
				}

				$cart = VirtueMartCart::getCart();
				$cart->emptyCart();

				$html = "<div>Payment is pending. Your order will be updated once the payment is confirmed.</div>";
				return $html;
			} else if (!$order_is_pending) {
				// Order is no longer pending (e.g. already confirmed): do not cancel it
				$this->debugLog("Order " . $order_number . " not pending, status " . $status . " ignored", "plgVmOnPaymentResponseReceived", 'debug');

				$html = "<div>Payment was not completed. The status of order " . htmlspecialchars($order_number) . " has not been changed.</div>";
				return $html;
			} else {
				echo "<div style='color:red'>Payment Failed. Please Make Payment Again!</div>";

				if (!class_exists('VirtueMartModelOrders')) {
					require(JPATH_VM_ADMINISTRATOR . DS . 'models' . DS . 'orders.php');
				}

				$modelOrder = VmModel::getModel('orders');
				$orderitems = $modelOrder->getOrder($virtuemart_order_id);

				$new_status = $method->status_canceled;

				$orders["order_status"] = $new_status;
				$orders["virtuemart_order_id"] = $virtuemart_order_id;
				$orders["customer_notified"] = 0;
				$orders["comments"] = '';

				$PSPquery = "SELECT `virtuemart_order_id`, `order_number`, `virtuemart_paymentmethod_id`, `payment_name`, `payment_order_total`, `payment_currency` "
					. "  FROM ".$this->_tablename
					. " WHERE `virtuemart_order_id` = '" . $virtuemart_order_id . "'";
				$dbs = &JFactory::getDBO();
				$dbs->setQuery($PSPquery);
				$PSPRecords = $dbs->loadObjectList();
				foreach (get_object_vars($PSPRecords[0]) as $k => $v) {
					$response_fields[$k] = $v;
				}

				$response_fields['molpay_response_transaction_id'] = $tranID;
				$response_raw = array();
				foreach ($payment_data as $k => $v) {
					$response_raw[] = $k."=".$v;
				}

				$response_fields['molpayresponse_raw'] = implode("|", $response_raw);
				$this->storePSPluginInternalData($response_fields, 'virtuemart_order_id', TRUE);

				$modelOrder->updateStatusForOneOrder($virtuemart_order_id, $orders, true);
			}
		}

		//callback
		if ($nbcb && $nbcb == 1) {
			echo "CBTOKEN:MPSTATOK";

			if ($status == "00" && !$order_can_confirm) {
				// Status 00, order not pending or cancelled: order status unchanged
				$this->debugLog("Order " . $order_number . " not pending, status 00 not applied again", "plgVmOnPaymentResponseReceived", 'debug');
			} else if ($status == "00") {
				if (!class_exists('VirtueMartCart')) {
					require(JPATH_VM_SITE . DS . 'helpers' . DS . 'cart.php');
				}

				$cart = VirtueMartCart::getCart();

				if (!class_exists('VirtueMartModelOrders')) {
					require(JPATH_VM_ADMINISTRATOR . DS . 'models' . DS . 'orders.php');
				}

				$modelOrder = VmModel::getModel('orders');
				$orderitems = $modelOrder->getOrder($virtuemart_order_id);

				$new_status = $method->status_success;

				$orders["order_status"] = $new_status;
				$orders["virtuemart_order_id"] = $virtuemart_order_id;
				$orders["customer_notified"] = 1;
				$orders["comments"] = 'Update using Callback';

				$PSPquery = "SELECT `virtuemart_order_id`, `order_number`, `virtuemart_paymentmethod_id`, `payment_name`, `payment_order_total`, `payment_currency` "
					. "  FROM ".$this->_tablename
					. " WHERE `virtuemart_order_id` = '" . $virtuemart_order_id . "'";
				$dbs = &JFactory::getDBO();
				$dbs->setQuery($PSPquery);
				$PSPRecords = $dbs->loadObjectList();
				foreach (get_object_vars($PSPRecords[0]) as $k => $v) {
					$response_fields[$k] = $v;
				}

				$response_fields['molpay_response_transaction_id'] = $tranID;
				$response_raw = array();
				foreach ($payment_data as $k => $v) {
					$response_raw[] = $k."=".$v;
				}

				$response_fields['molpayresponse_raw'] = implode("|", $response_raw);
				$this->storePSPluginInternalData($response_fields, 'virtuemart_order_id', TRUE);

				$modelOrder->updateStatusForOneOrder($virtuemart_order_id, $orders);
				$cart->emptyCart();
			} else if ($status == "22") {
				// Pending payment: keep the order pending until Fiuu sends the final status
				$this->debugLog("Order " . $order_number . " pending (status 22)", "plgVmOnPaymentResponseReceived", 'debug');
			} else if (!$order_is_pending) {
				// Order is no longer pending (e.g. already confirmed): do not cancel it
				$this->debugLog("Order " . $order_number . " not pending, status " . $status . " ignored", "plgVmOnPaymentResponseReceived", 'debug');
			} else {
				if (!class_exists('VirtueMartModelOrders')) {
					require(JPATH_VM_ADMINISTRATOR . DS . 'models' . DS . 'orders.php');
				}

				$modelOrder = VmModel::getModel('orders');
				$orderitems = $modelOrder->getOrder($virtuemart_order_id);

				$new_status = $method->status_canceled;

				$orders["order_status"] = $new_status;
				$orders["virtuemart_order_id"] = $virtuemart_order_id;
				$orders["customer_notified"] = 0;
				$orders["comments"] = 'Update using Callback';

				$PSPquery = "SELECT `virtuemart_order_id`, `order_number`, `virtuemart_paymentmethod_id`, `payment_name`, `payment_order_total`, `payment_currency` "
					. "  FROM ".$this->_tablename
					. " WHERE `virtuemart_order_id` = '" . $virtuemart_order_id . "'";
				$dbs = &JFactory::getDBO();
				$dbs->setQuery($PSPquery);
				$PSPRecords = $dbs->loadObjectList();
				foreach (get_object_vars($PSPRecords[0]) as $k => $v) {
					$response_fields[$k] = $v;
				}

				$response_fields['molpay_response_transaction_id'] = $tranID;
				$response_raw = array();
				foreach ($payment_data as $k => $v) {
					$response_raw[] = $k."=".$v;
				}

				$response_fields['molpayresponse_raw'] = implode("|", $response_raw);
				$this->storePSPluginInternalData($response_fields, 'virtuemart_order_id', TRUE);

				$modelOrder->updateStatusForOneOrder($virtuemart_order_id, $orders);
			}
		}
	}

	/**
	 * Payment summary for a successful payment.
	 * $payment_name is HTML from VirtueMart; the response values are escaped.
	 */
	private function getSuccessHtml($payment_name, $order_number, $currency, $amount) {
		$html = '<table width="50%">' . "\n";
		$html .= '<tr><td width="25%">Payment Name</td><td width="25%">' . $payment_name . '</td></tr>';
		$html .= '<tr><td>Order Number</td><td>' . htmlspecialchars($order_number) . '</td></tr>';
		$html .= '<tr><td>Amount</td><td>' . htmlspecialchars($currency . ' ' . $amount) . '</td></tr>';
		$html .= '</table>' . "\n";
		return $html;
	}

	function plgVmOnUserPaymentCancel() {
		if (!class_exists('VirtueMartModelOrders')) {
			require(JPATH_VM_ADMINISTRATOR . DS . 'models' . DS . 'orders.php');
		}

		$order_number = JRequest::getVar('on');
		if (!$order_number) {
			return false;
		}

		$db = JFactory::getDBO();
		// The Fiuu payment record for this order number: order ID and payment method
		$order_payment_query = 'SELECT ' . $this->_tablename . '.`virtuemart_order_id`, ' . $this->_tablename . '.`virtuemart_paymentmethod_id` FROM ' . $this->_tablename. " WHERE  `order_number`= " . $db->quote($order_number);

		$db->setQuery($order_payment_query);
		$order_payment = $db->loadObject();
		if (!$order_payment || !$order_payment->virtuemart_order_id) {
			return null;
		}

		// Cancel only from the session that placed the order
		$session = JFactory::getSession();
		if ($session->get('order_number', '', 'vmpayment_molpay') !== $order_number) {
			JFactory::getApplication()->enqueueMessage('Order ' . htmlspecialchars($order_number) . ' could not be cancelled here. Please contact the store.', 'warning');
			return null;
		}

		$virtuemart_order_id = $order_payment->virtuemart_order_id;

		// Only a pending order can be cancelled
		if (!($method = $this->getVmPluginMethod($order_payment->virtuemart_paymentmethod_id))) {
			return null;
		}

		$modelOrder = VmModel::getModel('orders');
		$order = $modelOrder->getOrder($virtuemart_order_id);
		if (empty($order['details']['BT']) || $order['details']['BT']->order_status != $this->getPendingStatus($method)) {
			JFactory::getApplication()->enqueueMessage('Order ' . htmlspecialchars($order_number) . ' is no longer pending and was not cancelled.', 'warning');
			return null;
		}

		$this->handlePaymentUserCancel($virtuemart_order_id);
		$session->clear('order_number', 'vmpayment_molpay');
		return true;
	}

	/**
	 * Display stored payment data for an order
	 * @see components/com_virtuemart/helpers/vmPSPlugin::plgVmOnShowOrderBEPayment()
	 */
	function plgVmOnShowOrderBEPayment($virtuemart_order_id, $payment_method_id) {
		if (!$this->selectedThisByMethodId($payment_method_id)) {
			return null; // Another method was selected, do nothing
		}

		$db = JFactory::getDBO();
		$q = 'SELECT * FROM `' . $this->_tablename . '` '
			. 'WHERE `virtuemart_order_id` = ' . $virtuemart_order_id;
		$db->setQuery($q);
		if (!($paymentTable = $db->loadObject())) {
			return '';
		}

		$this->getPaymentCurrency($paymentTable);
		$q = 'SELECT `currency_code_3` FROM `#__virtuemart_currencies` WHERE `virtuemart_currency_id`="' . $paymentTable->payment_currency . '" ';
		$db = &JFactory::getDBO();
		$db->setQuery($q);
		$currency_code_3 = $db->loadResult();
		$html = '<table class="adminlist">' . "\n";
		$html .= $this->getHtmlHeaderBE();
		$html .= '<tr><td width="50%">Payment Name:</td><td>'.$paymentTable->payment_name.'</td></tr>';
		$html .= '<tr><td width="50%">Transaction ID:</td><td>'.htmlspecialchars($paymentTable->molpay_response_transaction_id).'</td></tr>';
		$html .= '<tr><td width="50%" valign=top>Response RAW:</td><td>'.str_replace("|","<br />",htmlspecialchars($paymentTable->molpayresponse_raw)).'</td></tr>';
		$html .= '</table>' . "\n";
		return $html;
	}

	function getCosts(VirtueMartCart $cart, $method, $cart_prices) {
		if (preg_match('/%$/', $method->cost_percent_total)) {
			$cost_percent_total = substr($method->cost_percent_total, 0, -1);
		} else {
			$cost_percent_total = $method->cost_percent_total;
		}

		// Empty fee settings count as 0 (PHP 8 throws a TypeError on arithmetic with an empty string)
		return ((float) $method->cost_per_transaction + ($cart_prices['salesPrice'] * (float) $cost_percent_total * 0.01));
	}

	/**
	 * Check if the payment conditions are fulfilled for this payment method
	 * @author: Valerie Isaksen
	 *
	 * @param $cart_prices: cart prices
	 * @param $payment
	 * @return true: if the conditions are fulfilled, false otherwise
	 *
	 */
	protected function checkConditions($cart, $method, $cart_prices) {
		$address = (($cart->ST == 0) ? $cart->BT : $cart->ST);

		$amount = $cart_prices['salesPrice'];
		$amount_cond = ($amount >= $method->min_amount AND $amount <= $method->max_amount
			OR
			($method->min_amount <= $amount AND ($method->max_amount == 0)));

		$countries = array();
		if (!empty($method->countries)) {
			if (!is_array($method->countries)) {
				$countries[0] = $method->countries;
			} else {
				$countries = $method->countries;
			}
		}

		// probably did not gave his BT:ST address
		if (!is_array($address)) {
			$address = array();
			$address['virtuemart_country_id'] = 0;
		}

		if (!isset($address['virtuemart_country_id'])) {
			$address['virtuemart_country_id'] = 0;
		}

		if (in_array($address['virtuemart_country_id'], $countries) || count($countries) == 0) {
			if ($amount_cond) {
				return true;
			}
		}

		return false;
	}

	/**
	 * We must reimplement this triggers for joomla 1.7
	 */

	/**
	 * Create the table for this plugin if it does not yet exist.
	 * This functions checks if the called plugin is active one.
	 * When yes it is calling the standard method to create the tables
	 * @author Val�rie Isaksen
	 *
	 */
	function plgVmOnStoreInstallPaymentPluginTable($jplugin_id) {
		return $this->onStoreInstallPluginTable($jplugin_id);
	}

	/**
	 * This event is fired after the payment method has been selected. It can be used to store
	 * additional payment info in the cart.
	 *
	 * @author Max Milbers
	 * @author Val�rie isaksen
	 *
	 * @param VirtueMartCart $cart: the actual cart
	 * @return null if the payment was not selected, true if the data is valid, error message if the data is not vlaid
	 *
	 */
	public function plgVmOnSelectCheckPayment(VirtueMartCart $cart) {
		return $this->OnSelectCheck($cart);
	}

	/**
	 * plgVmDisplayListFEPayment
	 * This event is fired to display the pluginmethods in the cart (edit shipment/payment) for exampel
	 *
	 * @param object $cart Cart object
	 * @param integer $selected ID of the method selected
	 * @return boolean True on succes, false on failures, null when this plugin was not selected.
	 * On errors, JError::raiseWarning (or JError::raiseError) must be used to set a message.
	 *
	 * @author Valerie Isaksen
	 * @author Max Milbers
	 */
	public function plgVmDisplayListFEPayment(VirtueMartCart $cart, $selected = 0, &$htmlIn) {
		return $this->displayListFE($cart, $selected, $htmlIn);
	}

	/*
	 * plgVmonSelectedCalculatePricePayment
	 * Calculate the price (value, tax_id) of the selected method
	 * It is called by the calculator
	 * This function does NOT to be reimplemented. If not reimplemented, then the default values from this function are taken.
	 * @author Valerie Isaksen
	 * @cart: VirtueMartCart the current cart
	 * @cart_prices: array the new cart prices
	 * @return null if the method was not selected, false if the shiiping rate is not valid any more, true otherwise
	 *
	 *
	 */
	public function plgVmonSelectedCalculatePricePayment(VirtueMartCart $cart, array &$cart_prices, &$cart_prices_name) {
		return $this->onSelectedCalculatePrice($cart, $cart_prices, $cart_prices_name);
	}

	/**
	 * plgVmOnCheckAutomaticSelectedPayment
	 * Checks how many plugins are available. If only one, the user will not have the choice. Enter edit_xxx page
	 * The plugin must check first if it is the correct type
	 * @author Valerie Isaksen
	 * @param VirtueMartCart cart: the cart object
	 * @return null if no plugin was found, 0 if more then one plugin was found,  virtuemart_xxx_id if only one plugin is found
	 *
	 */
	function plgVmOnCheckAutomaticSelectedPayment(VirtueMartCart $cart, array $cart_prices = array()) {
		return $this->onCheckAutomaticSelected($cart, $cart_prices);
	}

	/**
	 * This method is fired when showing the order details in the frontend.
	 * It displays the method-specific data.
	 *
	 * @param integer $order_id The order ID
	 * @return mixed Null for methods that aren't active, text (HTML) otherwise
	 * @author Max Milbers
	 * @author Valerie Isaksen
	 */
	public function plgVmOnShowOrderFEPayment($virtuemart_order_id, $virtuemart_paymentmethod_id, &$payment_name) {
		$this->onShowOrderFE($virtuemart_order_id, $virtuemart_paymentmethod_id, $payment_name);
	}

	/**
	 * This event is fired during the checkout process. It can be used to validate the
	 * method data as entered by the user.
	 *
	 * @return boolean True when the data was valid, false otherwise. If the plugin is not activated, it should return null.
	 * @author Max Milbers

	public function plgVmOnCheckoutCheckDataPayment($psType, VirtueMartCart $cart) {
		return null;
	}
	 */

	/**
	 * This method is fired when showing when priting an Order
	 * It displays the the payment method-specific data.
	 *
	 * @param integer $_virtuemart_order_id The order ID
	 * @param integer $method_id  method used for this order
	 * @return mixed Null when for payment methods that were not selected, text (HTML) otherwise
	 * @author Valerie Isaksen
	 */
	function plgVmonShowOrderPrintPayment($order_number, $method_id) {
		return $this->onShowOrderPrint($order_number, $method_id);
	}

	/**
	 * Save updated order data to the method specific table
	 *
	 * @param array $_formData Form data
	 * @return mixed, True on success, false on failures (the rest of the save-process will be
	 * skipped!), or null when this method is not actived.
	 * @author Oscar van Eijk

	public function plgVmOnUpdateOrderPayment($_formData) {
		return null;
	}
	 */
	/**
	 * Save updated orderline data to the method specific table
	 *
	 * @param array $_formData Form data
	 * @return mixed, True on success, false on failures (the rest of the save-process will be
	 * skipped!), or null when this method is not actived.
	 * @author Oscar van Eijk

	public function plgVmOnUpdateOrderLine($_formData) {
		return null;
	}
	 */
	/**
	 * plgVmOnEditOrderLineBE
	 * This method is fired when editing the order line details in the backend.
	 * It can be used to add line specific package codes
	 *
	 * @param integer $_orderId The order ID
	 * @param integer $_lineId
	 * @return mixed Null for method that aren't active, text (HTML) otherwise
	 * @author Oscar van Eijk

	public function plgVmOnEditOrderLineBE($_orderId, $_lineId) {
		return null;
	}
	 */

	/**
	 * This method is fired when showing the order details in the frontend, for every orderline.
	 * It can be used to display line specific package codes, e.g. with a link to external tracking and
	 * tracing systems
	 *
	 * @param integer $_orderId The order ID
	 * @param integer $_lineId
	 * @return mixed Null for method that aren't active, text (HTML) otherwise
	 * @author Oscar van Eijk

	public function plgVmOnShowOrderLineFE($_orderId, $_lineId) {
		return null;
	}

	function plgVmDeclarePluginParamsPayment($name, $id, &$data) {
		return $this->declarePluginParams('payment', $name, $id, $data);
	}
	 */
	function plgVmDeclarePluginParamsPaymentVM3(&$data) {
		$plugin_params_declared = $this->declarePluginParams('payment', $data);

		// Warn when the Secret Key is not set
		if ($plugin_params_declared) {
			$saved_secret_key = '';
			if (!empty($data->payment_params) && preg_match('/(^|\|)molpay_secretkey="([^"]*)"/', $data->payment_params, $secret_key_match)) {
				$saved_secret_key = trim($secret_key_match[2]);
			}

			if ($saved_secret_key === '') {
				JFactory::getApplication()->enqueueMessage(JText::_('VMPAYMENT_MOLPAY_SECRET_KEY_MISSING'), 'warning');
			}
		}

		return $plugin_params_declared;
	}

	function plgVmSetOnTablePluginParamsPayment($name, $id, &$table) {
		return $this->setOnTablePluginParams($name, $id, $table);
	}
}

// No closing tag
