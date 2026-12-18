<?php
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if (! defined ('VIABILL_TRY_PAYMENT_METHOD_ID')) {
  define('VIABILL_TRY_PAYMENT_METHOD_ID', 'viabill_try');
  define('VIABILL_MONTHLY_PAYMENT_METHOD_ID', 'viabill_official');
}

if ( ! class_exists( 'Viabill_API' ) ) {
  /**
   * Viabill_API class
   *
   * @since 0.1
   */
  class Viabill_API {

    /**
     * API's interface.
     *
     * @var Viabill_Connector
     */
    private $connector;

    /**
     * Name of the ViaBill's approved status.
     *
     * @var string
     */
    private $approved_status;

    /**
     * Name of the ViaBill's captured status.
     *
     * @var string
     */
    private $captured_status;

    /**
     * Contains all the payment gateway settings values.
     *
     * @var array
     */
    private $settings;

    /**
     * Logger.
     *
     * @var Viabill_Logger
     */
    private $logger;

    /**
     * Class constructor.
     */
    public function __construct() {
      if ( ! defined( 'VIABILL_DIR_PATH' ) ) {	
        define( 'VIABILL_DIR_PATH', plugin_dir_path( __FILE__ ) );
      }

      require_once( VIABILL_DIR_PATH . '/includes/core/class-viabill-connector.php' );
      require_once( VIABILL_DIR_PATH . '/includes/utilities/class-viabill-logger.php' );

      $this->connector = new Viabill_Connector();
      $this->settings  = Viabill_Main::get_gateway_settings();
      $this->logger    = new Viabill_Logger( isset( $this->settings['use-logger'] ) && 'yes' === $this->settings['use-logger'] );

      $this->captured_status = (isset($this->settings['order_status_after_captured_payment']))?$this->settings['order_status_after_captured_payment']:'processing';
      $this->approved_status = (isset($this->settings['order_status_after_authorized_payment']))?$this->settings['order_status_after_authorized_payment']:'on-hold';
    }

    /**
     * Initialize all the needed hook methods.
     */
    public function register() {      
      add_action( 'woocommerce_api_' . VIABILL_MONTHLY_PAYMENT_METHOD_ID, array( $this, 'do_checkout_status' ) );
      add_action( 'woocommerce_api_' . VIABILL_MONTHLY_PAYMENT_METHOD_ID . '_checkout_authorize', array( $this, 'do_checkout_authorize' ) );
      add_action( 'woocommerce_api_' . VIABILL_TRY_PAYMENT_METHOD_ID, array( $this, 'do_checkout_status' ) );
      add_action( 'woocommerce_api_' . VIABILL_TRY_PAYMENT_METHOD_ID . '_checkout_authorize', array( $this, 'do_checkout_authorize' ) );
    }

    /**
     * Return full URL of the 'viabill' endpoint.
     *
     * @return string
     */
    public function get_checkout_status_url($payment_method_id = null) {
      if (empty($payment_method_id)) $payment_method_id = VIABILL_MONTHLY_PAYMENT_METHOD_ID;
      $url = WC()->api_request_url( $payment_method_id );
      if ($payment_method_id == VIABILL_TRY_PAYMENT_METHOD_ID) {
         $url = $url; // &trybeforeyoubuy=1';
      }
      return $url;
    }

    /**
     * Die with given message, encoded as JSON, and set HTTP response status.
     *
     * @param  mixed   $message
     * @param  integer $status_code Defaults to 200.
     */
    private function respond( $message, $status_code = 200 ) {
      status_header( $status_code );
      header( 'content-type: application/json; charset=utf-8' );

      $encoded_message = wp_json_encode( $message );
      if ( ! $encoded_message ) {
        $this->logger->log( 'Failed to encode API response message.', 'error' );
        $encoded_message = -1;
      }

      die( $encoded_message );
    }

    /**
     * Return assoc array of parameters from either 'php://input' (POST request
     * body), or $_REQUEST.
     *
     * @return array $params
     */
    private function resolve_params() {
      $params = json_decode( file_get_contents( 'php://input' ), true );
      if ( empty( $params ) ) {
        // NOTE: external request, signature is checked in the calling method to determine validity.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $params = $_REQUEST;
        // phpcs:enable
      }

      return $params;
    }

    /**
     * Check if local signature matches with one from ViaBill ($params).
     *
     * The transaction ID and order number come from the values stored on the
     * order at checkout (see Viabill_Connector::store_checkout_ids()), so a
     * later change of the order number does not break the check. Orders
     * created before those values were stored fall back to the current order
     * number.
     *
     * @param  WC_Order  $order
     * @param  array     $params
     * @param  boolean   $use_deprecated_id Defaults to false.
     * @return boolean
     */
    public function is_signature_match( $order, $params, $use_deprecated_id = false ) {
      $transaction_id = $this->connector->get_unique_transaction_id( $order, $use_deprecated_id );
      $order_number   = $this->connector->get_order_number( $order, $use_deprecated_id );
      $order_amount   = $order->get_total();

      $signature_p1 = $transaction_id . '#' . $order_number . '#' . $this->format_amount($order_amount) . '#' . $order->get_currency();
      $signature_p2 = $params['status'] . '#' . $params['time'] . '#' . get_option( 'viabill_secret', '' );

      $local_signature = hash( 'sha256', $signature_p1 . '#' . $signature_p2 );      
      // Signatures are hex; compare case-insensitively, per the Merchant API docs.
      $remote_signature = is_scalar( $params['signature'] ) ? strtolower( trim( (string) $params['signature'] ) ) : '';
      $is_match         = hash_equals( $local_signature, $remote_signature );

      // Signed string for the log, with the secret replaced by a placeholder.
      $signature_p2_log = $params['status'] . '#' . $params['time'] . '#<secret>';

      if ( ! $is_match && ! $use_deprecated_id ) {
        $signature_mismatch_info = "Mismatch info: Local signature with deprecated disabled is [".$signature_p1. ']#[' . $signature_p2_log.'] remote signature is '.$params['signature'];
        $this->logger->log( $signature_mismatch_info, 'error' );
        return $this->is_signature_match( $order, $params, true );
      }

      if (! $is_match ) {
        $signature_mismatch_info = "Mismatch info: Local signature with deprecated enabled is ".$signature_p1. '#' . $signature_p2_log.' remote signature is '.$params['signature'];
        $this->logger->log( $signature_mismatch_info, 'error' );
      }

      return $is_match;
    }

    /**
     * Should be used as a callback URL for ViaBill API checkout request.
     */
    public function do_checkout_status() {
      // Check if any parametars are received.
      $params = $this->resolve_params();
      // Log parametars if debug loggger is turned on.
      $this->logger->log( wp_json_encode( $params ), 'info' );
      if ( empty( $params ) ) {
        $this->logger->log( 'Missing params for status API endpoint.', 'error' );
        $this->respond(
          array(
            'is_success' => false,
            'message'    => 'Missing parameters.',
          ),
          400
        );
      }

      // The Merchant API documents the field as 'order_number'; older
      // callbacks used 'orderNumber'. Accept either.
      if ( empty( $params['orderNumber'] ) && ! empty( $params['order_number'] ) ) {
        $params['orderNumber'] = $params['order_number'];
      }

      // Check if required params received.
      foreach ( array( 'orderNumber', 'status', 'signature', 'time' ) as $required_param ) {
        if ( ! isset( $params[ $required_param ] ) || empty( $params[ $required_param ] ) ) {
          $this->logger->log( 'Missing ' . $required_param . ' param for status API endpoint.', 'error' );
          $this->respond(
            array(
              'is_success' => false,
              'message'    => 'Missing required parametars.',
            ),
            400
          );
        }
      }

      $order_id = $this->resolve_order_id_from_number( $params['orderNumber'], $params );

      if ( empty( $order_id ) ) {
        $order_number = isset( $params['orderNumber'] )
            ? sanitize_text_field( wp_unslash( $params['orderNumber'] ) )
            : '';

        $this->logger->log(
            'Failed to resolve order ID from order number "' . $order_number . '" for status API endpoint.',
            'error'
        );

        $this->respond(
            array(
                'is_success' => false,
                'message'    => 'Couldn\'t find corresponding order.',
            ),
            400
        );

        return;
      }      

      // Check if received order id matches any orders.
      $order = wc_get_order( $order_id );
      if ( ! $order ) {
        $this->logger->log( 'Failed to find order ' . $order_id . ' for status API endpoint.', 'error' );
        $this->respond(
          array(
            'is_success' => false,
            'message'    => 'Couldn\'t find corresponding order.',
          ),
          400
        );
      }

      // Check if order has been payed with ViaBill.
      $payment_method = $order->get_payment_method();
      if (( VIABILL_MONTHLY_PAYMENT_METHOD_ID !== $payment_method ) && 
        ( VIABILL_TRY_PAYMENT_METHOD_ID !== $payment_method )) {         
        $this->logger->log( 'Order ' . $order_id . ' payment method ['.$payment_method.'] is not ViaBill.', 'error' );
        $this->respond(
          array(
            'is_success' => false,
            'message'    => 'Payment method is not ViaBill',
          ),
          400
        );
      }

      // Check if signature is valid.
      if ( ! $this->is_signature_match( $order, $params ) ) {
        $this->logger->log( 'Signature mismatch for order ' . $order_id . ' for status API endpoint.', 'error' );
        $order->add_order_note( __( 'Signature mismatch! Order\'s data from ViaBill is different than the one in web shop.', 'viabill' ) );
        $this->respond(
          array(
            'is_success' => false,
            'message'    => 'Signature mismatch.',
          ),
          400
        );
      }

      // Check if order status has already been set.
      if ( 'pending' !== $order->get_status() ) {
        $this->logger->log( 'Order ' . $order_id . ' status has already been set.', 'error' );

        $this->respond(
          array(
            'is_success' => false,
            'message'    => 'Order status already set.',
          ),
          400
        );
      }

      $status       = strtolower( htmlentities( $params['status'], ENT_QUOTES, 'UTF-8' ) );
      $auto_capture = 'yes' === Viabill_Main::get_gateway_settings( 'auto-capture' );
      $on_hold_mail = 'yes' === Viabill_Main::get_gateway_settings( 'automatic-capture-mail' );

      if ( $auto_capture && $on_hold_mail ) {
        add_filter( 'woocommerce_email_enabled_customer_on_hold_order', '__return_false', 10, 2 );
      }

      $this->logger->log( 'All checks passed! Order ' . $order_id . ' status returned by ViaBill: ' . $status, 'notice' );

      // Saving data after each edit since auto capture also edits the same data so we prevent overwrites.
      if ( 'approved' === $status ) {
        $order->update_meta_data( 'viabill_status', $status );
        $order->set_status( $this->approved_status, __( 'Order approved by ViaBill.', 'viabill' ) );
        $order->save();

        if ( $auto_capture ) {
          $this->logger->log( 'Executed automatic capture for order ' . $order_id, 'notice' );
          $this->connector->capture( $order );
        }
      } else {
        if ( 'cancelled' === $status ) {
          $order->set_status( 'cancelled' );
        } elseif ( 'rejected' === $status ) {
          $order->set_status( 'failed' );
        }
        $order->add_order_note( __( 'ViaBill\'s new order status', 'viabill' ) . ': ' . ucfirst( $status ) );
        $order->update_meta_data( 'viabill_status', $status );
        $order->save();
      }

      $this->respond(
        array(
          'is_success' => true,
          'message'    => 'OK',
        )
      );
    }    

    public function resolve_order_id_from_number( $order_number, $request_params = array() ) {
      $order_number = is_scalar( $order_number ) ? trim( (string) $order_number ) : '';

      /*
      * 1. Preferred/reliable lookup:
      * Use the internal WooCommerce order ID and verify it with the order key.
      */
      $request_order_id = 0;
      $request_order_key = '';

      if ( isset( $request_params['order_id'] ) ) {
          $request_order_id = absint( $request_params['order_id'] );
      }

      if ( isset( $request_params['order_key'] ) && is_scalar( $request_params['order_key'] ) ) {
          $request_order_key = sanitize_text_field( wp_unslash( $request_params['order_key'] ) );
      }

      if ( $request_order_id && '' !== $request_order_key ) {
          $order = wc_get_order( $request_order_id );

          if ( $order && hash_equals( (string) $order->get_order_key(), (string) $request_order_key ) ) {
              return $request_order_id;
          }
      }

      /*
      * If no usable order number was provided, stop here.
      * This keeps the old behavior for legacy callbacks.
      */
      if ( '' === $order_number ) {
          return 0;
      }

      /*
      * 2. Legacy fallback:
      * If the order number is already a real WooCommerce order ID.
      */
      $maybe_order_id = absint( $order_number );

      if ( $maybe_order_id ) {
          $order = wc_get_order( $maybe_order_id );

          if ( $order ) {
              return $maybe_order_id;
          }
      }

      /*
      * 3. Legacy fallback:
      * If the value is actually an order key.
      */
      $order_id = absint( wc_get_order_id_by_order_key( $order_number ) );

      if ( $order_id && wc_get_order( $order_id ) ) {
          return $order_id;
      }

      /*
      * 4. Legacy fallback:
      * Look for common custom/sequential order number meta keys.
      */
      $orders = wc_get_orders(
          array(
              'limit'      => 1,
              'return'     => 'ids',
              'status'     => 'any',
              'meta_query' => array(
                  'relation' => 'OR',
                  array(
                      'key'     => '_order_number',
                      'value'   => $order_number,
                      'compare' => '=',
                  ),
                  array(
                      'key'     => '_order_number_formatted',
                      'value'   => $order_number,
                      'compare' => '=',
                  ),
              ),
          )
      );

      if ( ! empty( $orders ) ) {
          return absint( $orders[0] );
      }

      /*
      * 5. Legacy fallback:
      * Handle values like "CPH-10418".
      * Only accept the numeric suffix if the loaded order's displayed order number
      * exactly matches the original order number.
      */
      if ( preg_match( '/(\d+)$/', $order_number, $matches ) ) {
          $maybe_order_id = absint( $matches[1] );

          if ( $maybe_order_id ) {
              $order = wc_get_order( $maybe_order_id );

              if ( $order && (string) $order->get_order_number() === $order_number ) {
                  return $maybe_order_id;
              }
          }
      }

      return 0;
  }

    /**
    * Perform the checkout authorize request
    */
    public function do_checkout_authorize() {
          
      $formData = [
        "protocol" => "",
        "apikey" => "",
        "transaction" => "",
        "order_number" => "",
        "amount" => "",
        "currency" => "",
        "success_url" => "",
        "cancel_url" => "",
        "callback_url" => "",
        "test" => "",
        "customParams" => "",
        "cartParams" => "",
        "sha256check" => "",
        "tbyb" => "",
      ];			

      foreach ($formData as $key => &$value) {	
        if (!isset($_POST[$key]))	continue;
        if ($key == 'customParams') {
          $customParams = str_replace('\"', '"', sanitize_text_field($_POST[$key]));
          // double json decode 
          if (!empty($customParams)) {
            $customParams = json_decode($customParams, true);
            foreach ($customParams as $cpk => &$cpv) {
              $dcpv = json_decode('{"'.$cpk.'":"'.$cpv.'"}', true);
              $cpv = $dcpv[$cpk];
            }
            $value = $customParams;
          }          
        } elseif ($key == 'cartParams') {
          $cartParams = str_replace('\"', '"', sanitize_text_field($_POST[$key]));
          if (!empty($cartParams)) {
            $value = $cartParams;
          }	else {
            unset($formData[$key]);
          }          
        } elseif ($key == 'tbyb') {
          $tbybValue = null;
          if (isset($_POST[$key])) {
            $tbybValue = intval(sanitize_text_field($_POST[$key]));
            switch ($tbybValue) {
              case 1:
              case 0:
                $value = $tbybValue;
                break;
            }
          }
          if (isset($tbybValue)) {
            $value = $tbybValue;
          } else {
            unset($formData[$key]);
          }
        } else {
          $value = sanitize_text_field($_POST[$key]);
        }
      }			
        
      $payload = json_encode($formData);
      
      $redirect_url = null;
      $error_msg = null;

      $http_request_timeout = 60; // in seconds

      // Concurrency guard:
      // Serialize checkout-authorize requests per (apikey, transaction).
      // Concurrent duplicate inits for the same merchant/transaction (double
      // click, double-bound handler, page refresh racing an in-flight request)
      // can deadlock the payment backend on checkout_context cleanup. We take
      // an atomic lock via add_option(): the row INSERT either succeeds
      // (lock acquired) or fails because it already exists (duplicate in
      // flight). Transients are NOT atomic and would race here.
      $lock_key      = 'viabill_chkauth_lock_' . md5( $formData['apikey'] . '|' . $formData['transaction'] );
      $lock_ttl      = $http_request_timeout * 2; // seconds; must exceed $http_request_timeout value
      $lock_acquired = $this->acquire_checkout_lock( $lock_key, $lock_ttl );

      if ( ! $lock_acquired ) {
        $this->logger->log(
          'Duplicate checkout-authorize request suppressed for transaction ' .
          $formData['transaction'] . ' (a request is already in flight).',
          'warning'
        );
        // Respond in the shape the front-end expects. No redirect: the
        // original in-flight request will deliver it.
        exit( json_encode( array(
          'redirect' => '',
          'error'    => 'A checkout request for this order is already in progress. Please wait a moment.',
        ) ) );
      }

      $viabill_user_agent = sprintf(
          'ViaBill-WooCommerce/%s WooCommerce/%s WordPress/%s (+%s)',
          VIABILL_PLUGIN_VERSION,
          defined( 'WC_VERSION' ) ? WC_VERSION : 'unknown',
          get_bloginfo( 'version' ),
          home_url()
      );
     
      $url = $this->connector->get_checkout_url();      

      $method = 'POST';

      $headers = [
        //'Accept' => 'application/json',
        'Content-Type' => 'application/json',
        'User-Agent' => $viabill_user_agent,
      ];                   

      $args = array(
        'method' => $method,            
        'headers' => $headers,
        'body' => $payload,
        'redirection' => 0,
        'httpversion' => '1.1',
        'sslverify' => true,
        'timeout' => $http_request_timeout
      );

      try {     
        $data = wp_remote_post($url, $args);
        $redirect_url = '';
        $error_msg = ''; 

        if (is_wp_error($data)) {        
          $error_msg = $data->get_error_message();    
          $this->logger->log( 'Failed to execute do_checkout_authorize(): '.$error_msg, 'critical' );
        }             

        if (is_array($data)) {    
            $data_str = '';
            $response_code =  (int) wp_remote_retrieve_response_code($data);
            if ($response_code == 400) {            
              $response_message = wp_remote_retrieve_response_message($data);            
              if (!empty($response_message)) {
                $error_msg = $response_message;
              }

              $response_body = wp_remote_retrieve_body($data);
              if (!empty($response_body)) {
                $body_data = json_decode($response_body, true);
                if (is_array($body_data)) {
                  if (isset($body_data['errors'][0]['error'])) {
                      $error_msg = (empty($error_msg))?$body_data['errors'][0]['error']:$error_msg.' : '.$body_data['errors'][0]['error'];
                      $this->logger->log('Remote data error detail: ' . $error_msg, 'notice');
                  }
                }
              }

              $data_str = print_r($data, true);
              $data_str = str_replace(array("\r", "\n"), '', $data_str);  // Remove new lines
              $this->logger->log('Remote data received (Code: ' . $response_code . ', Message: ' . $response_message . '): ' . $data_str, 'notice'); 
            } else {
              $redirect_url = wp_remote_retrieve_header( $data, 'Location' );
            }
        } else {
            $data_str = var_export($data, true);
            $data_str = str_replace(array("\r", "\n"), '', $data_str);  // Remove new lines
            $this->logger->log('Remote data received (object): ' . $data_str, 'notice');
        }
      } finally {
          // Release the per-transaction lock now that the backend round-trip is
          // complete, so a legitimate retry (e.g. after an error) is not blocked
          // for the remainder of the TTL.
          $this->release_checkout_lock( $lock_key );        
      }      

      if (isset($redirect_url)) {
        $response = json_encode(array('redirect'=>$redirect_url, 'error'=>$error_msg));
        exit($response);
      } else {
        $error_msg = 'Could not perform this checkout operation. Please try again.';
        wp_die($error_msg);
      }
    }

    /**
     * Atomically acquire a short-lived checkout lock.
     *
     * Relies on add_option() failing when the option row already exists,
     * which is atomic at the database level (unlike transients). Stale locks
     * left behind by a fatal error or timed-out request are expired via the
     * stored timestamp.
     *
     * @param string $lock_key Option name used as the lock.
     * @param int    $ttl      Lock lifetime in seconds.
     * @return bool True if the lock was acquired.
     */
    private function acquire_checkout_lock( $lock_key, $ttl ) {
      // add_option() returns false if the option already exists.
      if ( add_option( $lock_key, (string) time(), '', 'no' ) ) {
        return true;
      }

      // Lock row exists: check whether it is stale and can be taken over.
      $locked_at = (int) get_option( $lock_key, 0 );
      if ( $locked_at > 0 && ( time() - $locked_at ) > $ttl ) {
        delete_option( $lock_key );
        // Retry the atomic insert once; if another request wins the race,
        // treat it as lock-not-acquired.
        return (bool) add_option( $lock_key, (string) time(), '', 'no' );
      }

      return false;
    }

    /**
     * Release a previously acquired checkout lock.
     *
     * @param string $lock_key Option name used as the lock.
     */
    private function release_checkout_lock( $lock_key ) {
      delete_option( $lock_key );
    }
      
    public function headersToArray( $str )
    {
      $headers = array();
      $headersTmpArray = explode( "\r\n" , $str );
      for ( $i = 0 ; $i < count( $headersTmpArray ) ; ++$i )
      {
        // we dont care about the two \r\n lines at the end of the headers
        if ( strlen( $headersTmpArray[$i] ) > 0 )
        {
          // the headers start with HTTP status codes, which do not contain a colon so we can filter them out too
          if ( strpos( $headersTmpArray[$i] , ":" ) )
          {
            $headerName = substr( $headersTmpArray[$i] , 0 , strpos( $headersTmpArray[$i] , ":" ) );
            $headerValue = substr( $headersTmpArray[$i] , strpos( $headersTmpArray[$i] , ":" )+1 );
            $headers[$headerName] = $headerValue;
          }
        }
      }
      return $headers;
    }

    /**
     * Return full URL of the 'viabill' endpoint.
     *
     * @return string
     */
    public function get_checkout_authorize_url($payment_method_id = null) {
      if (empty($payment_method_id)) $payment_method_id = VIABILL_MONTHLY_PAYMENT_METHOD_ID;
      return WC()->api_request_url( $payment_method_id . '_checkout_authorize');
    }

    /**
     * Format amount.
     *
     * @param  float $amount
     * @return string        Formated amount to string with 2 decimal places.
     */
    public function format_amount( $amount ) {
      return wc_format_decimal( $amount, 2 );
    }

  }
}
