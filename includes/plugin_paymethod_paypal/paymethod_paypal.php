<?php

require_once( dirname( __FILE__ ) . '/orders.php' );
require_once( dirname( __FILE__ ) . '/recurring.php' );

//306412171 ucm_1306412206_per@gmail.com


class module_paymethod_paypal extends module_base
{
	public static function can_i( $actions, $name = false, $category = false, $module = false ) {
		if ( ! $module ) {
			$module = __CLASS__;
		}

		return parent::can_i( $actions, $name, $category, $module );
	}

	public static function get_class() {
		return __CLASS__;
	}

	public function __construct() {
		$this->module_name     = 'paymethod_paypal';
		$this->module_position = 390;
		$this->version         = 2.263;
		// 2.263 - 2026-12-30 - no call to curl_close(), deprecated in PHP 8.5 and a no-op since 8.0
	}

	function init() {
		// 2.262 - 2026-10-17 - 4.0.0 relaunch: PayPal Orders v2, IPN posted to the documented host, subscription billing dates match
		// 2.261 - 2017-02-27 - config fix
		// 2.260 - 2017-01-05 - php7 support
		// 2.259 - 2015-03-14 - better default payment method options
		// 2.258 - 2014-12-22 - paypal fee bug fix in subscriptions
		// 2.257 - 2014-09-05 - paypal trial period feature
		// 2.256 - 2014-06-27 - more paypal settings
		// 2.255 - 2014-06-23 - paypal fee reverse calculation support
		// 2.254 - 2014-06-11 - added payment_method_paypal_force_subscription advanced setting
		// 2.253 - 2014-03-12 - paypal fee + currency restriction
		// 2.252 - 2014-03-10 - paypal fee support
		// 2.251 - 2014-01-20 - paypal automatic subscription payments
		// 2.25 - 2014-01-18 - starting work on automatic recurring payments
		// 2.24 - 2013-09-20 - paypal invoice payment fix for invoices without assigned contacts
		// 2.23 - 2013-07-29 - new _UCM_SECRET hash in config.php
		// 2.22 - 2013-04-16 - added paypal page style
		// 2.21 - perm fix
	}

	public function pre_menu() {

		if ( module_config::can_i( 'view', 'Settings' ) ) {
			$this->links[] = array(
				"name"                => "PayPal",
				"p"                   => "paypal_settings",
				'holder_module'       => 'config', // which parent module this link will sit under.
				'holder_module_page'  => 'config_payment',  // which page this link will be automatically added to.
				'menu_include_parent' => 1,
			);
		}
	}

	public static function is_sandbox() {
		return module_config::c( 'payment_method_paypal_sandbox', 0 );
	}

	/**
	 * The REST credentials, if this install has them.
	 *
	 * Website Payments Standard needed only a PayPal email address. Orders v2 needs a
	 * client ID and secret from a REST app, which no existing install has and which
	 * cannot be derived from an email address. That is the whole migration problem for
	 * this gateway: see use_orders_v2().
	 *
	 * @return array
	 */
	public static function rest_credentials() {
		return array(
			'client_id' => trim( (string) module_config::c( 'payment_method_paypal_client_id', '' ) ),
			'secret'    => trim( (string) module_config::c( 'payment_method_paypal_secret', '' ) ),
			'sandbox'   => (bool) self::is_sandbox(),
		);
	}

	/**
	 * Should this install take payments through Orders v2?
	 *
	 * Only once an admin has entered REST credentials. Every one of the 5,000 installs
	 * upgrades without them, and switching on a flow they cannot use would break PayPal
	 * for all of them at once - PayPal is the one payment method that is on by default.
	 * So both paths ship, and this is the switch between them.
	 *
	 * @return bool
	 */
	public static function use_orders_v2() {
		$credentials = self::rest_credentials();

		return $credentials['client_id'] !== '' && $credentials['secret'] !== '';
	}

	/**
	 * Where PayPal's webhook should be pointed. Shown on the settings page, because it
	 * depends on how _EXTERNAL_TUNNEL is configured on this particular install.
	 *
	 * @return string
	 */
	public static function webhook_url() {
		return full_link( _EXTERNAL_TUNNEL . '?m=paymethod_paypal&h=webhook' );
	}

	/**
	 * The endpoint the payment page calls to capture an approved order.
	 *
	 * @param int  $invoice_payment_id
	 * @param bool $h
	 *
	 * @return string
	 */
	public static function link_capture( $invoice_payment_id, $h = false ) {
		if ( $h ) {
			return md5( 'paypal order capture ' . _UCM_SECRET . ' ' . (int) $invoice_payment_id );
		}

		return full_link( _EXTERNAL_TUNNEL . '?m=paymethod_paypal&h=capture&i=' . (int) $invoice_payment_id . '&hash=' . self::link_capture( $invoice_payment_id, true ) );
	}

	/**
	 * Create an order and show the payer the PayPal buttons.
	 *
	 * The buttons are the only part of this that happens in the browser. The order is
	 * created server side, captured server side, and verified server side, so nothing
	 * the page sends back is taken at face value.
	 *
	 * Never returns on the success path.
	 *
	 * @param int    $invoice_id
	 * @param float  $payment_amount
	 * @param int    $invoice_payment_id
	 * @param int    $currency_id
	 * @param string $description
	 *
	 * @return bool
	 */
	public static function start_orders_v2_payment( $invoice_id, $payment_amount, $invoice_payment_id, $currency_id, $description ) {
		$currency      = module_config::get_currency( $currency_id );
		$currency_code = isset( $currency['code'] ) ? strtoupper( $currency['code'] ) : 'USD';
		$credentials   = self::rest_credentials();

		$order = ucm_paypal_orders::create_order( $credentials, array(
			'amount'             => $payment_amount,
			'currency'           => $currency_code,
			'description'        => $description,
			'invoice_payment_id' => $invoice_payment_id,
			'invoice_id'         => $invoice_id,
		) );

		if ( ! $order['ok'] ) {
			module_invoice::add_payment_data( $invoice_payment_id, 'log', 'PayPal would not create an order: ' . $order['error'] );
			send_error( 'PayPal order could not be created for invoice payment ' . (int) $invoice_payment_id . ': ' . $order['error'] );
			echo htmlspecialchars( _l( 'Sorry, we could not start this payment. Please try again, or contact us.' ) );
			exit;
		}

		module_invoice::add_payment_data( $invoice_payment_id, 'log', 'PayPal order ' . $order['id'] . ' created for ' . ucm_paypal_orders::format_amount( $payment_amount, $currency_code ) . ' ' . $currency_code . '.' );
		// Recorded separately from the log so the capture endpoint can find it without
		// having to believe the browser about which order it is capturing.
		module_invoice::add_payment_data( $invoice_payment_id, 'paypal_order_id', $order['id'] );

		$paypal_order_id   = $order['id'];
		$paypal_client_id  = $credentials['client_id'];
		$paypal_capture_url = self::link_capture( $invoice_payment_id );
		$paypal_cancel_url = module_invoice::link_public( $invoice_id );

		$template = new module_template();
		ob_start();
		include( module_theme::include_ucm( 'includes/plugin_paymethod_paypal/pages/paypal_buttons.php' ) );
		$template->content = ob_get_clean();
		echo $template->render( 'pretty_html' );
		exit;
	}

	/**
	 * The PayPal order id this payment was started with, as we recorded it at the time.
	 *
	 * @param int $invoice_payment_id
	 *
	 * @return string
	 */
	public static function stored_order_id( $invoice_payment_id ) {
		$payment = get_single( 'invoice_payment', 'invoice_payment_id', (int) $invoice_payment_id );
		if ( ! $payment ) {
			return '';
		}
		$data = @unserialize( (string) $payment['data'], array( 'allowed_classes' => false ) );
		if ( ! is_array( $data ) || empty( $data['paypal_order_id'] ) || ! is_array( $data['paypal_order_id'] ) ) {
			return '';
		}

		return (string) end( $data['paypal_order_id'] );
	}

	/**
	 * Capture an approved order and record the payment.
	 *
	 * Safe to call more than once: PayPal answers a second capture of the same order
	 * with ORDER_ALREADY_CAPTURED, and the order is then read back and recorded through
	 * the same path, which de-duplicates on the capture id.
	 *
	 * @param string $order_id
	 * @param int    $expect_invoice_payment_id
	 *
	 * @return array the verification result
	 */
	public static function capture_and_record( $order_id, $expect_invoice_payment_id = 0 ) {
		$order_id = trim( (string) $order_id );
		if ( $order_id === '' || ! preg_match( '#^[A-Za-z0-9_-]{5,64}$#', $order_id ) ) {
			return array( 'ok' => false, 'code' => 'bad_order_id', 'message' => 'Not a PayPal order id.', 'amount' => 0, 'flags' => array() );
		}

		$credentials = self::rest_credentials();
		$capture     = ucm_paypal_orders::capture_order( $credentials, $order_id );
		$body        = $capture['body'];

		if ( ! $capture['ok'] ) {
			// Already captured is not a failure - it is the second delivery of something
			// that worked. Read the order back and carry on.
			$order = ucm_paypal_orders::get_order( $credentials, $order_id );
			if ( ! $order['ok'] ) {
				return array( 'ok' => false, 'code' => 'capture_failed', 'message' => $capture['error'], 'amount' => 0, 'flags' => array() );
			}
			$body = $order['body'];
		}

		return self::record_captured_order( $body, $expect_invoice_payment_id );
	}

	/**
	 * Turn a captured order into a payment record.
	 *
	 * @param array $order the decoded order, from PayPal and nowhere else
	 * @param int   $expect_invoice_payment_id
	 *
	 * @return array
	 */
	public static function record_captured_order( $order, $expect_invoice_payment_id = 0 ) {
		$capture = ucm_paypal_orders::completed_capture( $order );
		if ( ! $capture ) {
			return array( 'ok' => false, 'code' => 'not_captured', 'message' => 'PayPal has no completed capture on this order.', 'amount' => 0, 'flags' => array() );
		}

		$invoice_payment_id = (int) ( $capture['_custom_id'] !== '' ? $capture['_custom_id'] : $capture['_reference_id'] );
		if ( $expect_invoice_payment_id && $invoice_payment_id !== (int) $expect_invoice_payment_id ) {
			return array( 'ok' => false, 'code' => 'wrong_payment', 'message' => 'This PayPal order belongs to a different payment.', 'amount' => 0, 'flags' => array() );
		}

		$currency = isset( $capture['amount']['currency_code'] ) ? (string) $capture['amount']['currency_code'] : '';
		$value    = isset( $capture['amount']['value'] ) ? (float) $capture['amount']['value'] : 0;

		return module_invoice::verify_and_record( $invoice_payment_id, array(
			'amount'         => $value,
			'currency'       => $currency,
			'transaction_id' => isset( $capture['id'] ) ? (string) $capture['id'] : '',
			'paid'           => true,
			'test'           => (bool) self::is_sandbox(),
		), array(
			'method_key' => self::get_payment_method_key(),
			'sandbox'    => (bool) self::is_sandbox(),
		) );
	}

	public function handle_hook( $hook ) {
		switch ( $hook ) {
			case 'get_payment_methods':
				return $this;
				break;
		}
	}

	public function is_method( $method ) {
		return $method == 'online';
	}

	public static function is_enabled() {
		return module_config::c( 'payment_method_paypal_enabled', 1 );
	}


	public function is_allowed_for_invoice( $invoice_id ) {
		if ( ! self::is_enabled() ) {
			return false;
		}
		$old_default = module_config::c( '__inv_paypal_' . $invoice_id );
		if ( $old_default !== false ) {
			$this->set_allowed_for_invoice( $invoice_id, $old_default );
			delete_from_db( 'config', 'key', '__inv_paypal_' . $invoice_id );
			module_cache::clear( 'config' );

			return $old_default;
		}
		// check for manually enabled invoice payment method.
		$invoice_payment_methods = module_invoice::get_invoice_payment_methods( $invoice_id );
		if ( isset( $invoice_payment_methods['paypal'] ) ) {
			return $invoice_payment_methods['paypal']['enabled'];
		}
		// check if this invoice is in the allowed currency.
		$invoice_data = module_invoice::get_invoice( $invoice_id );
		$cur          = trim( strtolower( module_config::c( 'payment_method_paypal_currency', '' ) ) );
		$dollar_limit = module_config::c( 'payment_method_paypal_limit_type', 'above' );
		$dollar_value = module_config::c( 'payment_method_paypal_limit_value', 0 );

		if ( $dollar_limit == 'above' && $invoice_data['total_amount_due'] < $dollar_value ) {
			return false;
		} elseif ( $dollar_limit == 'below' && $invoice_data['total_amount_due'] > $dollar_value ) {
			return false;
		}
		if ( strlen( $cur ) > 1 ) {
			$allowed_currencies = explode( ',', $cur );
			if ( count( $allowed_currencies ) ) {
				$currency = module_config::get_currency( $invoice_data['currency_id'] );
				if ( ! in_array( strtolower( $currency['code'] ), $allowed_currencies ) ) {
					return false;
				}
			}
		}

		return module_config::c( 'payment_method_paypal_enabled_default', 1 );
	}

	public function set_allowed_for_invoice( $invoice_id, $allowed = 1 ) {
		$sql = "REPLACE INTO `" . _DB_PREFIX . "invoice_payment_method` SET `invoice_id` = " . (int) $invoice_id . ", `payment_method` = 'paypal', `enabled` = " . (int) $allowed;
		query( $sql );
	}

	/**
	 * The stable identifier for this payment method, never the admin-editable label.
	 *
	 * @return string
	 */
	public static function get_payment_method_key() {
		return 'paypal';
	}

	/**
	 * @return bool
	 */
	public function is_deprecated() {
		return false;
	}

	public static function get_payment_method_name() {
		return module_config::s( 'payment_method_paypal_label', 'PayPal' );
	}


	public function get_invoice_payment_description( $invoice_id, $method = '' ) {

	}

	/**
	 * Can this install offer a PayPal subscription?
	 *
	 * Only the admin setting gates it, because recurring payments do not go through the
	 * Orders v2 rewrite - they use PayPal's subscription buttons and come back by IPN, so
	 * they work with nothing but the PayPal email address, exactly as they always have.
	 * That inconsistency is deliberate and the settings page says so.
	 *
	 * @return bool
	 */
	public static function subscriptions_available() {
		return (bool) module_config::c( 'payment_method_paypal_subscriptions', 0 );
	}

	/**
	 * The UCM subscription an invoice was generated from, if any.
	 *
	 * @param int $invoice_id
	 *
	 * @return array|false id, name, days, months, years and the PayPal period mapping
	 */
	public static function invoice_subscription( $invoice_id ) {
		if ( ! class_exists( 'module_subscription', false ) ) {
			return false;
		}
		$subscription_history = get_single( 'subscription_history', 'invoice_id', $invoice_id );
		if ( ! $subscription_history || empty( $subscription_history['subscription_id'] ) ) {
			return false;
		}
		$subscription       = module_subscription::get_subscription( $subscription_history['subscription_id'] );
		$subscription_owner = module_subscription::get_subscription_owner( $subscription_history['subscription_owner_id'] );
		if ( ! $subscription || ! $subscription_owner || empty( $subscription_owner['owner_table'] ) || empty( $subscription_owner['owner_id'] ) ) {
			return false;
		}
		// The owner still has to hold this subscription - an invoice can outlive the
		// attachment it was generated from.
		$members_subscriptions = module_subscription::get_subscriptions_by( $subscription_owner['owner_table'], $subscription_owner['owner_id'] );
		if ( ! isset( $members_subscriptions[ $subscription_history['subscription_id'] ] ) ) {
			return false;
		}

		return array(
			'id'       => (int) $subscription_history['subscription_id'],
			'name'     => isset( $subscription['name'] ) ? $subscription['name'] : '',
			'days'     => (int) $subscription['days'],
			'months'   => (int) $subscription['months'],
			'years'    => (int) $subscription['years'],
			'settings' => isset( $subscription['settings'] ) ? $subscription['settings'] : array(),
			'period'   => ucm_paypal_recurring::period( $subscription['days'], $subscription['months'], $subscription['years'] ),
		);
	}

	/**
	 * @param array $subscription as returned by invoice_subscription()
	 *
	 * @return array
	 */
	private static function period_in_words( $subscription ) {
		$bits = array();
		if ( $subscription['days'] > 0 ) {
			$bits[] = _l( '%s days', $subscription['days'] );
		}
		if ( $subscription['months'] > 0 ) {
			$bits[] = _l( '%s months', $subscription['months'] );
		}
		if ( $subscription['years'] > 0 ) {
			$bits[] = _l( '%s years', $subscription['years'] );
		}

		return $bits;
	}

	public static function start_payment( $invoice_id, $payment_amount, $invoice_payment_id, $user_id = false ) {
		if ( $invoice_id && $payment_amount && $invoice_payment_id ) {
			// we are starting a payment via paypal!
			// setup a pending payment and redirect to paypal.
			$invoice_data = module_invoice::get_invoice( $invoice_id );
			if ( ! $user_id ) {
				$user_id = $invoice_data['user_id'];
			}
			if ( ! $user_id ) {
				$user_id = isset( $invoice_data['primary_user_id'] ) ? $invoice_data['primary_user_id'] : 0;
			}
			$invoice_payment_data = module_invoice::get_invoice_payment( $invoice_payment_id );

			// we add the fee details to the invoice payment record so that the new invoice total can be calculated.
			$fee_percent     = module_config::c( 'payment_method_paypal_charge_percent', 0 );
			$fee_amount      = module_config::c( 'payment_method_paypal_charge_amount', 0 );
			$fee_description = module_config::c( 'payment_method_paypal_charge_description', 'PayPal Fee' );
			$fee_total       = 0;
			if ( $fee_percent != 0 || $fee_amount != 0 ) {
				$fee_total = module_invoice::calculate_fee( $invoice_id, $invoice_data, $payment_amount, array(
					'percent'     => $fee_percent,
					'amount'      => $fee_amount,
					'description' => $fee_description,
				) );

				if ( $fee_total != 0 ) {
					// add this percent/amount to the invoice payment
					$payment_amount = $payment_amount + $fee_total;
					update_insert( 'invoice_payment_id', $invoice_payment_id, 'invoice_payment', array(
						'fee_percent'     => $fee_percent,
						'fee_amount'      => $fee_amount,
						'fee_description' => $fee_description,
						'fee_total'       => $fee_total,
						'amount'          => $payment_amount, // todo: confirm this doesn't double up or whatever
					) );
				}
			}

			// we check if this payment is a recurring payment or a standard one off payment.
			if ( self::subscriptions_available() ) {
				$subscription = self::invoice_subscription( $invoice_id );

				if ( $subscription && $subscription['period']['ok'] ) {

					$bits = self::period_in_words( $subscription );

					$invoice_payment_data = module_invoice::get_invoice_payment( $invoice_payment_id );
					if ( isset( $invoice_payment_data['invoice_payment_subscription_id'] ) && (int) $invoice_payment_data['invoice_payment_subscription_id'] > 0 ) {
						// This payment already has a subscription row against it, so the
						// payer has been here before and is coming back to finish. Send
						// them to PayPal rather than asking the question again.
						$_REQUEST['payment_subscription'] = true;
					}

					if ( isset( $_REQUEST['payment_subscription'] ) || module_config::c( 'payment_method_paypal_force_subscription', 0 ) ) {
						// user is setting up a subscription! yes!!

						// we create an entry in our database for this particular subscription
						// or if one exists for this payment already then we just continue with that (ie: the user is going in again to redo it)
						if ( isset( $invoice_payment_data['invoice_payment_subscription_id'] ) && (int) $invoice_payment_data['invoice_payment_subscription_id'] > 0 ) {
							$invoice_payment_subscription_id = (int) $invoice_payment_data['invoice_payment_subscription_id'];
						} else {
							$invoice_payment_subscription_id = update_insert( 'invoice_payment_subscription_id', false, 'invoice_payment_subscription', array(
								'status'        => _INVOICE_SUBSCRIPTION_PENDING,
								'days'          => $subscription['days'],
								'months'        => $subscription['months'],
								'years'         => $subscription['years'],
								'date_start'    => '0000-00-00',
								'date_last_pay' => '0000-00-00',
								'date_next'     => '0000-00-00',
							) );
							update_insert( 'invoice_payment_id', $invoice_payment_id, 'invoice_payment', array(
								'invoice_payment_subscription_id' => $invoice_payment_subscription_id
							) );
						}

						$description = _l( 'Recurring payment for %s every %s', $subscription['name'], implode( ', ', $bits ) );

						$currency = module_config::get_currency( $invoice_payment_data['currency_id'] );

						$url = 'https://www.' . ( self::is_sandbox() ? 'sandbox.' : '' ) . 'paypal.com/cgi-bin/webscr?';

						$fields = array(
							'cmd'           => '_xclick-subscriptions',
							'business'      => module_config::c( 'payment_method_paypal_email', _ERROR_EMAIL ),
							'currency_code' => $currency['code'],
							'item_name'     => $description,
							'no_shipping'   => 1,
							//'amount' => $payment_amount,
							'page_style'    => module_config::c( 'paypal_page_style', '' ),
							'return'        => module_invoice::link_public_payment_complete( $invoice_id ),
							'rm'            => 1,
							'cancel_return' => module_invoice::link_public( $invoice_id ),
							'notify_url'    => full_link( _EXTERNAL_TUNNEL . '?m=paymethod_paypal&h=ipn&method=paypal' ),
							'custom'        => self::paypal_custom( $user_id, $invoice_payment_id, $invoice_id, $invoice_payment_subscription_id ),
							'a3'            => $payment_amount,
							'p3'            => $subscription['period']['count'],
							't3'            => $subscription['period']['unit'],
							'src'           => 1,
							'sra'           => 1,
							'no_note'       => 1,
						);
						// is there a subscription trail period
						if ( isset( $subscription['settings']['trial_period'] ) && $subscription['settings']['trial_period'] > 0 ) {
							// we have to hacck the payment_amount here.
							// $payment_amount will be the discounted amount (eg: $5 instead of $10)
							// so we reverse that discounted amount for the real amount.
							$real_amount    = $payment_amount - $fee_amount - ( isset( $subscription['settings']['trial_price_adjust'] ) ? $subscription['settings']['trial_price_adjust'] : 0 );
							$real_fee_total = module_invoice::calculate_fee( $invoice_id, $invoice_data, $real_amount, array(
								'percent'     => $fee_percent,
								'amount'      => $fee_amount,
								'description' => $fee_description,
							) );
							$real_amount    += $real_fee_total;
							$fields['a3']   = $real_amount;
							$fields['a1']   = $payment_amount; // $real_amount + (isset($subscription['settings']['trial_price_adjust']) ? $subscription['settings']['trial_price_adjust'] : 0);
							$fields['p1']   = $subscription['period']['count'];
							$fields['t1']   = $subscription['period']['unit'];
						}

						foreach ( $fields as $key => $val ) {
							$url .= $key . '=' . urlencode( $val ) . '&';
						}

						module_invoice::add_payment_data( $invoice_payment_id, 'log', 'PayPal subscription button opened for ' . number_format( (float) $payment_amount, 2 ) . ' ' . $currency['code'] . ' every ' . $subscription['period']['count'] . $subscription['period']['unit'] . '.' );

						redirect_browser( $url );

					} elseif ( isset( $_REQUEST['payment_single'] ) ) {
						// use is choosing to continue payment as a once off amount

					} else {
						// give the user an option

						module_template::init_template( 'invoice_payment_subscription', '<h2>Payment for Invoice {INVOICE_NUMBER}</h2>
                        <p>Please choose from the available payment options below:</p>
                        <form action="{PAYMENT_URL}" method="post">
                        <input type="hidden" name="invoice_payment_id" value="{INVOICE_PAYMENT_ID}">
                        <input type="hidden" name="payment_method" value="{PAYMENT_METHOD}">
                        <input type="hidden" name="payment_amount" value="{PAYMENT_AMOUNT}">
                        <p><input type="submit" name="payment_single" value="Pay a Once Off amount of {PRETTY_PAYMENT_AMOUNT}"></p>
                        <p><input type="submit" name="payment_subscription" value="Setup Automatic Payments of {PRETTY_PAYMENT_AMOUNT} every {SUBSCRIPTION_PERIOD}"></p>
                        </form>
                        ', 'Used when a customer tries to pay an invoice that has a subscription option.', 'code' );
						$template = module_template::get_template_by_key( 'invoice_payment_subscription' );

						$template->page_title = htmlspecialchars( $invoice_data['name'] );

						$template->assign_values( $invoice_payment_data );
						$template->assign_values( module_invoice::get_replace_fields( $invoice_data['invoice_id'], $invoice_data ) );
						$template->assign_values( array(
							'invoice_payment_id'    => $invoice_payment_id,
							'payment_url'           => module_invoice::link_public_pay( $invoice_data['invoice_id'] ),
							'payment_method'        => 'paymethod_paypal',
							'payment_amount'        => $payment_amount,
							'pretty_payment_amount' => dollar( $payment_amount, true, $invoice_data['currency_id'] ),
							'subscription_period'   => implode( ', ', $bits ),
							'fee_amount'            => dollar( $fee_amount, true, $invoice_data['currency_id'] ),
							'fee_total'             => dollar( $fee_total, true, $invoice_data['currency_id'] ),
							'fee_percent'           => $fee_percent,
							'fee_description'       => $fee_description,
						) );
						echo $template->render( 'pretty_html' );
						exit;
					}

				} elseif ( $subscription ) {
					// The subscription has a period PayPal cannot repeat exactly. Rather
					// than approximate it - a month counted as thirty days, a year as
					// three hundred and sixty five, which drifts away from UCM's own
					// schedule a little more every cycle - automatic payments are simply
					// not offered. The payer pays this invoice once and the scheduled job
					// generates the next one.
					module_invoice::add_payment_data( $invoice_payment_id, 'log', 'Automatic payments not offered: ' . $subscription['period']['message'] );
				}
			}


			$description = _l( 'Payment for Invoice %s', $invoice_data['name'] );

			if ( self::use_orders_v2() ) {
				return self::start_orders_v2_payment( $invoice_id, $payment_amount, $invoice_payment_id, $invoice_payment_data['currency_id'], $description );
			}

			// Website Payments Standard. PayPal's own docs now say this "is deprecated and
			// should not be used for new integrations", and its archive page is where they
			// moved the documentation. It still works, and it is all an install has until
			// an admin creates a REST app, so it stays until they do.
			self::paypal_redirect( $description, $payment_amount, $user_id, $invoice_payment_id, $invoice_id, $invoice_payment_data['currency_id'] );

			return true;
		}

		return false;
	}

	public function external_hook( $hook ) {
		switch ( $hook ) {
			case 'ipn':
				// Website Payments Standard notifications. Kept indefinitely, not for one
				// release: it is forty lines of working code, and an install that never
				// creates a REST app has nothing else.
				$this->handle_paypal_ipn();
				break;
			case 'capture':
				$this->handle_order_capture();
				break;
			case 'webhook':
				$this->handle_order_webhook();
				break;
		}
	}

	/**
	 * Called by the payment page once the payer approves the order.
	 *
	 * Answers JSON. The order id is not taken from the request - it is read from the
	 * payment's own log, written when the order was created - so there is nothing here
	 * for a payer to substitute.
	 *
	 * @return void
	 */
	private function handle_order_capture() {
		header( 'Content-Type: application/json' );

		$invoice_payment_id = isset( $_REQUEST['i'] ) ? (int) $_REQUEST['i'] : 0;
		$hash               = isset( $_REQUEST['hash'] ) ? (string) $_REQUEST['hash'] : '';

		if ( ! $invoice_payment_id || ! hash_equals( self::link_capture( $invoice_payment_id, true ), $hash ) ) {
			echo json_encode( array( 'ok' => false, 'message' => _l( 'Sorry, this payment link is not valid.' ) ) );
			exit;
		}

		$payment = get_single( 'invoice_payment', 'invoice_payment_id', $invoice_payment_id );
		if ( ! $payment ) {
			echo json_encode( array( 'ok' => false, 'message' => _l( 'Sorry, this payment link is not valid.' ) ) );
			exit;
		}

		$result = self::capture_and_record( self::stored_order_id( $invoice_payment_id ), $invoice_payment_id );

		echo json_encode( array(
			'ok'       => (bool) $result['ok'] || $result['code'] === 'duplicate',
			'redirect' => module_invoice::link_public_payment_complete( $payment['invoice_id'] ),
			'message'  => $result['ok'] ? '' : _l( 'We could not confirm this payment. Please contact us before trying again.' ),
		) );
		exit;
	}

	/**
	 * PAYMENT.CAPTURE.COMPLETED, verified by PayPal itself.
	 *
	 * Not CHECKOUT.ORDER.APPROVED - that fires before the money moves.
	 *
	 * @return void
	 */
	private function handle_order_webhook() {
		$raw_body   = (string) @file_get_contents( 'php://input' );
		$webhook_id = trim( (string) module_config::c( 'payment_method_paypal_webhook_id', '' ) );

		$headers = array();
		foreach ( $_SERVER as $key => $value ) {
			if ( strpos( $key, 'HTTP_' ) === 0 ) {
				$headers[ str_replace( '_', '-', strtolower( substr( $key, 5 ) ) ) ] = $value;
			}
		}

		if ( ! self::use_orders_v2() || ! ucm_paypal_orders::verify_webhook( self::rest_credentials(), $webhook_id, $headers, $raw_body ) ) {
			// PayPal retries a non-2xx, which is what should happen if this was genuine
			// and something here is misconfigured.
			header( 'HTTP/1.1 400 Bad Request' );
			echo 'Could not verify this notification.';
			exit;
		}

		$event = json_decode( $raw_body, true );
		$type  = is_array( $event ) && isset( $event['event_type'] ) ? (string) $event['event_type'] : '';

		if ( $type !== 'PAYMENT.CAPTURE.COMPLETED' ) {
			echo 'OK';
			exit;
		}

		// The event body is verified, but it is still only a notification. Read the order
		// back from PayPal and record from that, the same way the capture path does.
		$capture_id = isset( $event['resource']['id'] ) ? (string) $event['resource']['id'] : '';
		$order_id   = '';
		if ( isset( $event['resource']['supplementary_data']['related_ids']['order_id'] ) ) {
			$order_id = (string) $event['resource']['supplementary_data']['related_ids']['order_id'];
		}

		if ( $order_id !== '' ) {
			$order = ucm_paypal_orders::get_order( self::rest_credentials(), $order_id );
			if ( $order['ok'] ) {
				$result = self::record_captured_order( $order['body'] );
				echo $result['ok'] ? 'Payment recorded.' : 'Nothing to do.';
				exit;
			}
		}

		// No order id in the event - record straight from the verified resource.
		$invoice_payment_id = isset( $event['resource']['custom_id'] ) ? (int) $event['resource']['custom_id'] : 0;
		if ( $invoice_payment_id && $capture_id !== '' ) {
			$result = module_invoice::verify_and_record( $invoice_payment_id, array(
				'amount'         => isset( $event['resource']['amount']['value'] ) ? (float) $event['resource']['amount']['value'] : 0,
				'currency'       => isset( $event['resource']['amount']['currency_code'] ) ? (string) $event['resource']['amount']['currency_code'] : '',
				'transaction_id' => $capture_id,
				'paid'           => true,
				'test'           => (bool) self::is_sandbox(),
			), array(
				'method_key' => self::get_payment_method_key(),
				'sandbox'    => (bool) self::is_sandbox(),
			) );
			echo $result['ok'] ? 'Payment recorded.' : 'Nothing to do.';
			exit;
		}

		echo 'OK';
		exit;
	}

	public static function paypal_redirect( $description, $amount, $user_id, $payment_id, $invoice_id, $currency_id ) {

		$currency = module_config::get_currency( $currency_id );

		$url = 'https://www.' . ( self::is_sandbox() ? 'sandbox.' : '' ) . 'paypal.com/cgi-bin/webscr?';

		$fields = array(
			'cmd'           => '_xclick',
			'business'      => module_config::c( 'payment_method_paypal_email', _ERROR_EMAIL ),
			'currency_code' => $currency['code'],
			'item_name'     => $description,
			'amount'        => $amount,
			'page_style'    => module_config::c( 'paypal_page_style', '' ),
			'return'        => module_invoice::link_public_payment_complete( $invoice_id ),
			'rm'            => 1,
			'notify_url'    => full_link( _EXTERNAL_TUNNEL . '?m=paymethod_paypal&h=ipn&method=paypal' ),
			'custom'        => self::paypal_custom( $user_id, $payment_id, $invoice_id ),
		);

		foreach ( $fields as $key => $val ) {
			$url .= $key . '=' . urlencode( $val ) . '&';
		}

		//echo '<a href="'.$url.'">'.$url.'</a>';exit;

		redirect_browser( $url );

	}

	public static function fsockPost( $url, $data ) {
		$web      = parse_url( $url );
		$postdata = '';
		$info     = array();
		//build post string
		foreach ( $data as $i => $v ) {
			$postdata .= $i . "=" . urlencode( $v ) . "&";
		}
		$postdata .= "cmd=_notify-validate";
		$ssl      = '';
		if ( $web['scheme'] == "https" ) {
			$web['port'] = "443";
			$ssl         = "ssl://";
		} else {
			$web['port'] = "80";
		}

		//Create paypal connection
		// todo - this can generate an "unknown ssl" error.
		$fp = @fsockopen( $ssl . $web['host'], $web['port'], $errnum, $errstr, 30 );

		//Error checking
		if ( ! $fp ) {
			send_error( "There was a problem with PayPal IPN and fsockopen: $errnum: $errstr" );

			return false;
		} else {
			fputs( $fp, "POST $web[path] HTTP/1.1\r\n" );
			fputs( $fp, "Host: $web[host]\r\n" );
			// PayPal requires a User-Agent on the IPN postback and rejects requests
			// without one.
			fputs( $fp, "User-Agent: UCM/" . _UCM_VERSION . "\r\n" );
			fputs( $fp, "Content-type: application/x-www-form-urlencoded\r\n" );
			fputs( $fp, "Content-length: " . strlen( $postdata ) . "\r\n" );
			fputs( $fp, "Connection: close\r\n\r\n" );
			fputs( $fp, $postdata . "\r\n\r\n" );
			//loop through the response from the server
			while ( ! feof( $fp ) ) {
				$info[] = @fgets( $fp, 1024 );
			}
			//close fp - we are done with it
			fclose( $fp );
			//break up results into a string
			$info = implode( ",", $info );
		}

		return $info;
	}


	public static function paypal_custom( $user_id, $payment_id, $invoice_id, $invoice_payment_subscription_id = false ) {
		if ( $invoice_payment_subscription_id ) {
			return ( (int) $user_id ) . '|' . $payment_id . '|' . $invoice_id . '|' . $invoice_payment_subscription_id . '|' . md5( _UCM_SECRET . " user: " . ( (int) $user_id ) . " payment: $payment_id invoice: $invoice_id subscription $invoice_payment_subscription_id" );
		} else {
			return ( (int) $user_id ) . '|' . $payment_id . '|' . $invoice_id . '|' . md5( _UCM_SECRET . " user: " . ( (int) $user_id ) . " payment: $payment_id invoice: $invoice_id " );
		}
	}

	function handle_paypal_ipn() {

		ob_end_clean();

		if ( ! isset( $_REQUEST['custom'] ) ) {
			return;
		}

		$paypal_bits                     = explode( "|", $_REQUEST['custom'] );
		$user_id                         = (int) $paypal_bits[0];
		$payment_id                      = (int) $paypal_bits[1];
		$invoice_id                      = (int) $paypal_bits[2];
		$invoice_payment_subscription_id = false;
		if ( count( $paypal_bits ) == 4 ) {
			// normal IPN, single payment.
		} elseif ( count( $paypal_bits ) == 5 ) {
			// subscription IPN, with subscription id.
			$invoice_payment_subscription_id = (int) $paypal_bits[3];
			$invoice_payment_subscription    = get_single( 'invoice_payment_subscription', 'invoice_payment_subscription_id', $invoice_payment_subscription_id );
		}
		//send_error('bad?');
		if ( $payment_id && $invoice_id ) {
			$hash = $this->paypal_custom( $user_id, $payment_id, $invoice_id, $invoice_payment_subscription_id );
			if ( $hash != $_REQUEST['custom'] ) {
				send_error( "PayPal IPN Error (incorrect hash) it should be " . $hash );
				exit;
			}

			/*$sql = "SELECT * FROM `"._DB_PREFIX."user` WHERE user_id = '$user_id' LIMIT 1";
			$res = qa($sql);
			if($res){

					$user = array_shift($res);
					if($user && $user['user_id'] == $user_id){*/

			// check for payment exists
			$payment = module_invoice::get_invoice_payment( $payment_id );
			$invoice = module_invoice::get_invoice( $invoice_id );
			if ( $payment && $invoice ) {

				/*if(isset($_REQUEST['fakepay'])){
						if($invoice_payment_subscription_id){
								// we have a subscription payment. woo!
								// this gets a bit tricky, we have to work out if the invoice has been generated for this subscription yet.
								// if this invoice hasn't been generated yet then we have to generate it.
								// pass this back to the invoice class so we can reuse this feature in the future.
								$data = module_invoice::create_new_invoice_for_subscription_payment($invoice_id, $payment_id, $invoice_payment_subscription_id);
								if($data && $data['invoice_id'] && $data['invoice_payment_id']){

										$next_time = time();
										$next_time = strtotime('+'.abs((int)$invoice_payment_subscription['days']).' days',$next_time);
										$next_time = strtotime('+'.abs((int)$invoice_payment_subscription['months']).' months',$next_time);
										$next_time = strtotime('+'.abs((int)$invoice_payment_subscription['years']).' years',$next_time);
										update_insert('invoice_payment_subscription_id',$invoice_payment_subscription_id,'invoice_payment_subscription',array(
												'date_last_pay' => date('Y-m-d'),
												'date_next' => date('Y-m-d',$next_time),
										));
										$new_payment_details = array(
													'date_paid' => date('Y-m-d'),
													'amount' => $_REQUEST['mc_gross'],
													'method' => 'PayPal (Subscription)',
													'invoice_payment_subscription_id' => $invoice_payment_subscription_id,
										 );
										foreach(array('fee_percent','fee_amount','fee_description','fee_total') as $fee_field){
												if(isset($payment[$fee_field])) {
														$new_payment_details[ $fee_field ] = $payment[ $fee_field ];
												}
										}
										 update_insert("invoice_payment_id",$data['invoice_payment_id'],"invoice_payment",$new_payment_details);

										module_invoice::save_invoice($data['invoice_id'],array());

										echo "Successful Subscription Payment!";

								}else{
										send_error("PayPal IPN Subscription Error (failed to generate new invoice!) ".var_export($result,true));
								}

						}else{
								// mark a normal payment as paid

								update_insert("invoice_payment_id",$payment_id,"invoice_payment",array(
													'date_paid' => date('Y-m-d'),
													'amount' => $_REQUEST['mc_gross'],
													'method' => 'PayPal (IPN)',
								 ));

								module_invoice::save_invoice($invoice_id,array());

								echo "Successful Payment!";

						}
						echo 'fakepay done';exit;
				}*/

				$invoice_currency      = module_config::get_currency( $invoice['currency_id'] );
				$invoice_currency_code = $invoice_currency['code'];

				// check correct business
				if ( ! $_REQUEST['business'] && $_REQUEST['receiver_email'] ) {
					$_REQUEST['business'] = $_REQUEST['receiver_email'];
				}
				if ( $_REQUEST['business'] != module_config::c( 'payment_method_paypal_email', _ERROR_EMAIL ) ) {
					send_error( 'PayPal error! Paid the wrong business name. ' . $_REQUEST['business'] . ' instead of ' . module_config::c( 'payment_method_paypal_email', _ERROR_EMAIL ) );
					exit;
				}
				// check correct currency
				if ( $invoice_currency_code && $_REQUEST['mc_currency'] != $invoice_currency_code ) {
					send_error( 'PayPal error! Paid the wrong currency code. ' . $_REQUEST['mc_currency'] . ' instead of ' . $invoice_currency_code );
					exit;
				}
				switch ( $_REQUEST['txn_type'] ) {
					// handle subscriptions first.
					// https://www.paypal.com/au/cgi-bin/webscr?cmd=p/acc/ipn-subscriptions-outside
					case "subscr_signup":
						// started! we update the start date of this one.
						if ( $invoice_payment_subscription_id ) {
							update_insert( 'invoice_payment_subscription_id', $invoice_payment_subscription_id, 'invoice_payment_subscription', array(
								'status'     => _INVOICE_SUBSCRIPTION_ACTIVE,
								'date_start' => date( 'Y-m-d' ),
							) );
						}
						break;
					case "subscr_cancel":
					case "subscr_failed":
					case "subscr_eot":
						if ( $invoice_payment_subscription_id ) {
							update_insert( 'invoice_payment_subscription_id', $invoice_payment_subscription_id, 'invoice_payment_subscription', array(
								'status' => _INVOICE_SUBSCRIPTION_FAILED,
							) );
						}
						break;
						break;
					case "subscr_payment":
					case "web_accept":
						if ( $_REQUEST['payment_status'] == "Canceled_Reversal" || $_REQUEST['payment_status'] == "Refunded" ) {
							// funky refund!! oh noes!!
							// TODO: store this in the database as a negative payment... should be easy.
							// populate $_REQUEST vars then do something like $payment_history_id = update_insert("payment_history_id","new","payment_history");
							send_error( "PayPal Error! The payment $payment_id has been refunded or reversed! BAD BAD! You have to follup up customer for money manually now." );

						} elseif ( $_REQUEST['payment_status'] == "Completed" ) {

							// payment is completed! yeye getting closer...

							// running in paypal sandbox or not?
							//$sandbox = (self::is_sandbox())?"sandbox.":'';
							// quick check we're not getting a fake payment request.
							// ipnpb.paypal.com, not www. www is the consumer web front end:
							// rate limited and bot filtered, and PayPal has been telling
							// integrators to move off it for years. When the postback does
							// not come back VERIFIED this handler emails the admin and
							// records nothing - the customer has paid and UCM never finds
							// out - so a postback host that fails intermittently is the
							// worst kind of wrong here.
							$url    = 'https://ipnpb.' . ( self::is_sandbox() ? 'sandbox.' : '' ) . 'paypal.com/cgi-bin/webscr';
							$result = self::fsockPost( $url, $_POST );
							//send_error('paypal sock post: '.$url."\n\n".var_export($result,true));
							if ( stripos( $result, "VERIFIED" ) !== false ) {
								// finally have everything.
								// mark the payment as completed.

								if ( $invoice_payment_subscription_id ) {
									// we have a subscription payment. woo!
									// this gets a bit tricky, we have to work out if the invoice has been generated for this subscription yet.
									// if this invoice hasn't been generated yet then we have to generate it.
									// pass this back to the invoice class so we can reuse this feature in the future.
									$data = module_invoice::create_new_invoice_for_subscription_payment( $invoice_id, $payment_id, $invoice_payment_subscription_id );
									if ( $data && $data['invoice_id'] && $data['invoice_payment_id'] ) {

										$next_time = time();
										$next_time = strtotime( '+' . abs( (int) $invoice_payment_subscription['days'] ) . ' days', $next_time );
										$next_time = strtotime( '+' . abs( (int) $invoice_payment_subscription['months'] ) . ' months', $next_time );
										$next_time = strtotime( '+' . abs( (int) $invoice_payment_subscription['years'] ) . ' years', $next_time );
										update_insert( 'invoice_payment_subscription_id', $invoice_payment_subscription_id, 'invoice_payment_subscription', array(
											'date_last_pay' => date( 'Y-m-d' ),
											'date_next'     => date( 'Y-m-d', $next_time ),
										) );
										$new_payment_details = array(
											'date_paid'                       => date( 'Y-m-d' ),
											'amount'                          => $_REQUEST['mc_gross'],
											'method'                          => 'PayPal (Subscription)',
											'invoice_payment_subscription_id' => $invoice_payment_subscription_id,
										);
										foreach ( array( 'fee_percent', 'fee_amount', 'fee_description', 'fee_total' ) as $fee_field ) {
											if ( isset( $payment[ $fee_field ] ) ) {
												$new_payment_details[ $fee_field ] = $payment[ $fee_field ];
											}
										}
										update_insert( "invoice_payment_id", $data['invoice_payment_id'], "invoice_payment", $new_payment_details );

										module_invoice::save_invoice( $data['invoice_id'], array() );

										echo "Successful Subscription Payment!";

									} else {
										send_error( "PayPal IPN Subscription Error (failed to generate new invoice!) " . var_export( $result, true ) );
									}

								} else {
									// mark a normal payment as paid

									update_insert( "invoice_payment_id", $payment_id, "invoice_payment", array(
										'date_paid' => date( 'Y-m-d' ),
										'amount'    => $_REQUEST['mc_gross'],
										'method'    => 'PayPal (IPN)',
									) );

									module_invoice::save_invoice( $invoice_id, array() );

									echo "Successful Payment!";

								}
								/*// send customer an email thanking them for their payment.
								$sql = "SELECT * FROM "._DB_PREFIX."users WHERE user_id = '"._ADMIN_USER_ID."'";
								$res = qa($sql);
								$admin = array_shift($res);
								$from_email = $admin['email'];
								$from_name = $admin['real_name'];
								$mail_content = "Dear ".$user['real_name'].", \n\n";
								$mail_content .= "Your ".dollar($payment['outstanding'])." payment for '".$payment['description']."' has been processed. \n\n";
								$mail_content .= "We have successfully recorded your ".dollar($_REQUEST['mc_gross'])." payment in our system.\n\n";
								$mail_content .= "You will receive another email shortly from PayPal with details of the transaction.\n\n";
								$mail_content .= "Kind Regards,\n\n";
								$mail_content .= $from_name."\n".$from_email;

								send_error("PayPal SUCCESS!! User has paid you ".$_REQUEST['mc_gross']." we have recorded this against the payment and sent them an email");
								//$this->send_email( $payment_id, $user['email'], $mail_content, "Payment Successful", $from_email, $from_name );
								send_email($user['email'], "Payment Successful", $mail_content, array("FROM"=>$from_email,"FROM_NAME"=>$from_name));
								*/
								// check if it's been paid in full..


							} else {
								send_error( "PayPal IPN Error (paypal rejected the payment!) " . var_export( $result, true ) );
							}
						} else {
							send_error( "PayPal info: This payment is not yet completed, this usually means it's an e-cheque, follow it up in a few days if you dont hear anything. This also means you may have to login to paypal and 'Accept' the payment. So check there first." );
						}
						break;
					default:
						send_error( "PayPal IPN Error (unknown transaction t ype!) " );
						break;
				}

			} else {
				send_error( "PayPal IPN Error (no payment found in database!)" );
			}
			/*}else{
					send_error("PayPal IPN Error (error with user that was found in database..)");
			}
	}else{
			send_error("PayPal IPN Error (no user found in database #1)");
	}*/


		} else {
			send_error( "PayPal IPN Error (no payment or invoice id found)" );
		}


		exit;
	}
}
