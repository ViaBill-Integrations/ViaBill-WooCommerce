<?php
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
  return;
}

if (! defined ('VIABILL_TRY_PAYMENT_METHOD_ID')) {
  define('VIABILL_TRY_PAYMENT_METHOD_ID', 'viabill_try');
  define('VIABILL_MONTHLY_PAYMENT_METHOD_ID', 'viabill_official'); // same as: VIABILL_PLUGIN_ID
  
  // Hide "try before you buy" payment option in backend settings  
  define('TRY_BEFORE_YOU_BUY_SHOW_SETTING_OPTION', true);
}

function get_gateway_icon( $string, $arg1 = null, $arg2 = null) {
  $logo = 'viabill_logo_primary.png';

  $locale   = get_locale();
  $language = null;

  if ( strpos( $locale, '_' ) !== false ) {
    $locale_parts = explode( '_', $locale );
    $language     = strtolower($locale_parts[0]);
  } elseif ( strlen( $locale ) === 2 ) {
    $language = strtolower($locale);
  }

  $theme = 'light'; // or 'dark'
  // See if theme has been specified in the payment method settings
  $main_settings = get_option('woocommerce_' . VIABILL_MONTHLY_PAYMENT_METHOD_ID . '_settings', array());
  if (!empty($main_settings)) {
    if (!empty($main_settings['theme'])) {
      switch ($main_settings['theme']) {
        case 'light':
        case 'dark':
          $theme = $main_settings['theme'];
          break;
        default:
          $theme = 'light';
      }
    }
  }
  
  switch ($language) {
     case 'da':
     case 'es':
     case 'en':
        $logo = 'ViaBill_Logo_'.$language.'.'.$theme.'.png';
        break;
  }

  $icon = '<img class="viabill_logo" style="height: 1rem; width: auto; margin-left: 7px; float: none;" src="' . esc_url( plugins_url( '/assets/img/' . $logo, dirname( __FILE__ ) . '/../../../'  ) ) . '" alt="' . esc_attr( 'Pay with Viabill' ). '" />';
  return $icon;
}

add_filter( 'viabill_gateway_checkout_icon', 'get_gateway_icon', 10, 3 );

function get_try_gateway_icon( $string, $arg1 = null, $arg2 = null) {
  $logo = 'viabill_try_logo_primary.png';

  $locale   = get_locale();
  $language = null;

  if ( strpos( $locale, '_' ) !== false ) {
    $locale_parts = explode( '_', $locale );
    $language     = strtolower($locale_parts[0]);
  } elseif ( strlen( $locale ) === 2 ) {
    $language = strtolower($locale);
  }
  
  switch ($language) {
     case 'da':        
     case 'es':
     case 'en':
        $logo = 'ViaBill_Try_Logo_'.$language.'.png';
        break;
     default:
        $logo = 'ViaBill_Try_Logo_en.png';
        break;
  }

  $icon = '<img class="viabill_logo" style="height: 1rem; width: auto; margin-left: 7px; float: none;" src="' . esc_url( plugins_url( '/assets/img/' . $logo, dirname( __FILE__ ) . '/../../../'  ) ) . '" alt="' . esc_attr( 'Pay with Viabill - Try before you Buy' ). '" />';
  return $icon;
}

add_filter( 'viabill_try_gateway_checkout_icon', 'get_try_gateway_icon', 10, 3 );

/**
 * Check if TBYB payment method is already enabled
 * In such case, show a warning a keep it enabled.
 * 
 */
function check_if_tbyb_payment_option_is_enabled() {
  // Check if migration has already been done
  if (get_option('viabill_try_payment_migrated', false)) {
      return true;
  }

  // Get WooCommerce payment gateway settings
  $wc_settings = get_option('woocommerce_' . VIABILL_TRY_PAYMENT_METHOD_ID . '_settings', array());
  
  if (!empty($wc_settings)) {
      // Get current main gateway settings
      $main_settings = get_option('woocommerce_' . VIABILL_MONTHLY_PAYMENT_METHOD_ID . '_settings', array());
      
      // If Try payment was enabled, enable the main gateway
      if (isset($wc_settings['enabled']) && $wc_settings['enabled'] === 'yes') {
         if (isset($main_settings['enabled']) && $main_settings['enabled'] === 'no') {
          $main_settings['enabled'] = 'yes';

          // Migrate specific settings if they exist
          $settings_to_migrate = array('title');
          foreach ($settings_to_migrate as $setting) {
              if (isset($wc_settings[$setting]) && !empty($wc_settings[$setting])) {
                  $main_settings[$setting] = $wc_settings[$setting];
              }
          }

          // Update main gateway settings
          update_option('woocommerce_' . VIABILL_MONTHLY_PAYMENT_METHOD_ID . '_settings', $main_settings);

          // Disable TBYB payment
          $wc_settings['enabled'] = 'no';
          update_option('woocommerce_' . VIABILL_TRY_PAYMENT_METHOD_ID . '_settings', $wc_settings);

          // Mark migration as complete
          update_option('viabill_try_payment_migrated', true);

          return true;
         }          
      }            
  }

  return false;
}

/**
 * Register payment gateway's class as a new method of payment.
 *
 * @param array $methods
 * @return array
 */
function viabill_add_gateway( $methods ) {  
  // add the tbyb payment method, only if it's enabled already
  $include_try_payment_method = check_if_tbyb_payment_option_is_enabled();    
  
  $methods[] = 'Viabill_Payment_Gateway';  
  if ($include_try_payment_method) {
    $methods[] = 'Viabill_Try_Payment_Gateway';
  }
  
  return $methods;
}

add_filter( 'woocommerce_payment_gateways', 'viabill_add_gateway' );

// ========================================================================
// Monthly Payments class (default Viabill payment method)
// ========================================================================

if ( ! class_exists( 'Viabill_Payment_Gateway' ) ) {
  /**
   * Viabill_Payment_Gateway class
   */
  class Viabill_Payment_Gateway extends WC_Payment_Gateway {
    /**
     * Logger.
     *
     * @var Viabill_Logger
     */
    private $logger;

    /**
     * API's interface.
     *
     * @var Viabill_Connector
     */
    private $connector;

    /**
     * Merchant's profile, object which holds merchant's data.
     *
     * @var Viabill_Merchant_Profile
     */
    private $merchant;

    /**
     * Notices.
     *
     * @var Viabill_Notices
     */
    private $notices;

    /**
     * Support.
     *
     * @var Viabill_Support
     */
    private $support;

    /**
     * REST API.
     *
     * @var Viabill_API
     */
    private $api;

    /**
     * Availability
     * 
     * @var boolean
     */
    private $checkout_hide;

    /**
     * Prevents do_receipt_page from running more than once
     * per gateway instance within a single request.
     *
     * @var bool
     */
    private $receipt_page_rendered = false;

    private $woocommerce_currency_supported_wp_notice_raised = false;

    /**
     * Class constructor with basic gateway's setup.
     *
     * @param bool $init  Should the class attributes be initialized.
     */
    public function __construct() {
      if ( ! defined( 'VIABILL_DIR_PATH' ) ) {	
        define( 'VIABILL_DIR_PATH', plugin_dir_path( __FILE__ ) );
      }
      
      require_once( VIABILL_DIR_PATH . '/includes/utilities/class-viabill-logger.php' );
      require_once( VIABILL_DIR_PATH . '/includes/utilities/class-viabill-iso-code-converter.php' );

      require_once( VIABILL_DIR_PATH . '/includes/core/class-viabill-merchant-profile.php' );
      require_once( VIABILL_DIR_PATH . '/includes/core/class-viabill-connector.php' );
      require_once( VIABILL_DIR_PATH . '/includes/core/class-viabill-notices.php' );
      require_once( VIABILL_DIR_PATH . '/includes/core/class-viabill-support.php' );
      require_once( VIABILL_DIR_PATH . '/includes/core/class-viabill-api.php' );
      require_once( VIABILL_DIR_PATH . '/includes/core/class-viabill-legal-note.php' );

      $this->connector = new Viabill_Connector();
      $this->api       = new Viabill_API();
      
      $this->id           = VIABILL_MONTHLY_PAYMENT_METHOD_ID;
      $this->method_title = __( 'ViaBill - Easy Monthly Payments', 'viabill' );
      $this->has_fields   = true;      

      $this->init_form_fields();
      $this->init_settings();

      $this->supports = array( 'products', 'refunds' );
      $this->merchant = new Viabill_Merchant_Profile();
      $this->notices  = new Viabill_Notices();
      $this->support  = new Viabill_Support();

      $this->checkout_hide = $this->is_viabill_payment_hidden();
      if ($this->checkout_hide) {
        $this->enabled = false;
      }

      $this->logger = new Viabill_Logger( isset( $this->settings['use-logger'] ) && 'yes' === $this->settings['use-logger'] );

      $this->title = esc_attr( isset( $this->settings['title'] ) ? $this->settings['title'] : '' );
      $this->add_actions();      
    }

    /**
     * Return true if current WooCommerce currency is supported by ViaBill, false
     * otherwise.
     *
     * @return bool
     */
    private function is_woocommerce_currency_supported() {
      $converter = new Viabill_ISO_Code_Converter();

      $this->supported_currencies = array();
      $supported_countries        = $this->connector->get_available_countries();

      foreach ( $supported_countries as $supported_country ) {
        $supported_country_code = $converter->get_currency_by_country( $supported_country['code'] );
        if ( ! empty( $supported_country_code ) ) {
          array_push( $this->supported_currencies, $supported_country_code );
        }
      }

      $current_currency = get_woocommerce_currency();
      return in_array( $current_currency, $this->supported_currencies, true );
    }

    /**
     * Disable payment gateway if current currency is unsupported.
     *
     * @return void
     */
    public function force_disable_if_currency_unsupported() {
      if ( 'yes' !== $this->settings['enabled'] ) {
        return;
      }

      if ( ! $this->is_woocommerce_currency_supported() ) {
        $this->logger->log( 'Payment gateway disabled because of the unsupported WooCommerce currency.', 'warning' );
        $this->settings['enabled'] = 'no';

        update_option( 'woocommerce_' . VIABILL_PLUGIN_ID . '_settings', $this->settings, true );
        add_action( 'admin_notices', array( $this, 'show_currency_unsupported_wp_notice' ) );
        $this->woocommerce_currency_supported_wp_notice_raised = true;
      }
    }

    /**
     * Display WordPress admin notice for unsupported currency.
     *
     * @return void
     */
    public function show_currency_unsupported_wp_notice() {
      if ( defined( 'RAISED_VIABILL_UNSUPPORTED_CURRENCY' ) ) {
        return;
      }

      $class   = 'notice notice-error';
      $message = __( 'Current WooCommerce currency is unsupported and ViaBill is disabled.', 'viabill' );

      $supported_message = '';
      if ( property_exists( $this, 'supported_currencies' ) ) {
        $supported_message  = ' ' . __( 'Please change to one of the next currencies', 'viabill' ) . ':';
        $supported_message .= '<ol>';

        foreach ( $this->supported_currencies as $supported_currency ) {
          $supported_message .= '<li>' . $supported_currency . '</li>';
        }
        $supported_message .= '</ol>';
      }

      if ( ! defined( 'RAISED_VIABILL_UNSUPPORTED_CURRENCY' ) ) {
        define( 'RAISED_VIABILL_UNSUPPORTED_CURRENCY', true );
      }

      printf( '<div class="%1$s"><p><b>%2$s</b>%3$s</p></div>', esc_attr( $class ), esc_html( $message ), $supported_message );
    }

    /**
     * Return true if payment gateway needs further setup. It basically checks if
     * WooCommerce current currency is supported and if not, it returns false.
     *
     * @override
     * @return bool
     */
    public function needs_setup() {
      return ! $this->is_woocommerce_currency_supported();
    }

    /**
     * The gateway is not available on the checkout unless the ViaBill
     * account credentials (API key, secret and PriceTag script) have been
     * saved.
     *
     * @override
     * @return bool
     */
    public function is_available() {
      if ( ! Viabill_Main::is_merchant_registered() ) {
        return false;
      }
      return parent::is_available();
    }

    /**
     * Register different actions.
     */
    private function add_actions() {
      add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
      add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'do_receipt_page' ) );
      add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'do_order_confirmation' ) );
      add_filter( 'pre_update_option_' . $this->get_option_key(), array( $this, 'filter_settings_values' ) );
      add_filter( 'woocommerce_settings_api_form_fields_' . $this->id, array( $this, 'filter_settings_fields' ) );

      // check if currency is changed!
      add_action(
        'woocommerce_settings_saved',
        function() {
          global $current_tab;
          global $current_section;

          if ( 'general' === $current_tab ) {
            $this->force_disable_if_currency_unsupported();
          } elseif ( 'checkout' === $current_tab && VIABILL_PLUGIN_ID === $current_section ) {
            $this->force_disable_if_currency_unsupported();
          }
        },
        10
      );
    }

    /**
     * Process refund via ViaBill API.
     *
     * @override
     * @param  int    $order_id
     * @param  float  $amount   Defaults to null.
     * @param  string $reason   Defaults to empty string.
     * @return bool             True or false based on success, or a WP_Error object.
     */
    public function process_refund( $order_id, $amount = null, $reason = '' ) {
      $order = wc_get_order( $order_id );
      if ( ! $order ) {
        $this->logger->log( 'Failed to find order ' . $order_id . ' while processing refund.', 'warning' );
        return false;
      }

      return $this->connector->refund( $order, $amount, $order->get_currency() );
    }

    /**
     * Trigger 'viabill_gateway_checkout_icon' hook.
     *
     * @override
     */
    public function get_icon() {
      if ( isset( $this->settings['show_title_as_label'] ) && ! empty( $this->settings['show_title_as_label'] ) ) {
        $display_option = $this->settings['show_title_as_label'];
        if ($display_option == 'show_label_only') {
          return '';
        }
      }

      $icon = (string) apply_filters( 'viabill_gateway_checkout_icon', 0 );

      if ( ! empty( $icon ) ) {
        return apply_filters( 'woocommerce_gateway_icon', $icon, $this->id );
      }

      return '';
    }


    /**
    * Override the default payment method title and visually hide it
    *
    * @override
    */
    public function get_title() {
      if (is_admin()) {
        return parent::get_title();
      } else {
        if ( isset( $this->settings['show_title_as_label'] ) && ! empty( $this->settings['show_title_as_label'] ) ) {
          $display_option = $this->settings['show_title_as_label'];
          if (($display_option == 'show_label_icon') || ($display_option == 'show_label_only')) {
            return parent::get_title();
          }
        }

        return '';
      }      
    }

    /**
     * Define gateway's fields visible at WooCommerce's Settings page and
     * Checkout tab.
     *
     * @override
     */
    public function init_form_fields() {
      $this->form_fields = include( VIABILL_DIR_PATH . '/includes/utilities/viabill-settings-fields.php' );
    }

    /**
     * Echoes gateway's options (Checkout tab under WooCommerce's settings).
     *
     * @override
     */
    public function admin_options() {
      $notif_count = $this->notices->get_unseen_count();

      if (isset($_GET['viabill_success_message'])) {
          // Sanitize the message
          $message = sanitize_text_field(urldecode($_GET['viabill_success_message']));

          // Display the message
          echo '<div class="notice notice-success is-dismissible">
                  <p>' . esc_html($message) . '</p>
                </div>';
      }

      ?>

      <h2><?php esc_html_e( 'ViaBill Payment Gateway', 'viabill' ); ?></h2>
      <?php if ( ! Viabill_Main::is_merchant_registered() ) : ?>        
        <div class="notice notice-warning inline">
          <p>
            <b><?php esc_html_e( 'Your ViaBill account credentials are missing.', 'viabill' ); ?></b>
            <?php esc_html_e( 'Please enter your API key, API secret and PriceTag script in the "ViaBill Account Credentials" section below and save the settings.', 'viabill' ); ?>
          </p>
          <p>
            <?php esc_html_e( "Don't have a ViaBill account yet? Create one in a few minutes and start offering ViaBill at checkout.", 'viabill' ); ?>
          </p>
          <p>
            <a href="<?php echo esc_url( $this->get_signup_url() ); ?>" class="button-primary viabill-signup-link" target="_blank" rel="noopener noreferrer">
              <?php esc_html_e( 'Sign up for ViaBill', 'viabill' ); ?>
            </a>
          </p>
        </div>
      <?php endif; ?>
      <table class="form-table">
        <?php if ( Viabill_Main::is_merchant_registered() ) : ?>
          <caption style="text-align:left;">
            <a href="" class="button-secondary viabill-dashboard-link" target="_blank"><?php esc_html_e( 'My ViaBill', 'viabill' ); ?></a>
            <a class="button-secondary" href="<?php echo Viabill_Notices::get_admin_url(); ?>">
              <?php esc_html_e( 'Notifications', 'viabill' ); ?>
              <?php echo $notif_count ? '(' . $notif_count . ')' : null; ?>
            </a>
            <a href="<?php echo admin_url( 'admin.php?page=wc-settings&tab=viabill_pricetag' ); ?>" class="button-secondary viabill-pricetags-link">
              <?php esc_html_e( 'ViaBill PriceTags', 'viabill' ); ?>
            </a>
            <a href="<?php echo Viabill_Support::get_admin_url(); ?>" class="button-secondary viabill-support-link">
              <?php esc_html_e( 'Support', 'viabill' ); ?>
            </a>
          </caption>
        <?php endif; ?>

        <?php $this->generate_settings_html(); ?>
      </table>
      <?php
    }

    /**
     * Returns the ViaBill merchant signup URL with tracking parameters.
     *
     * @return string
     */
    private function get_signup_url() {
      $params = array(
        'utm_source'          => 'woocommerce',
        'utm_medium'          => 'ecommerce_extension',
        'utm_campaign'        => 'merchant_signup',
        'utm_content'         => 'settings_page',
        'shop_url'            => home_url(),
        'integration_version' => VIABILL_PLUGIN_VERSION,
      );

      return 'https://portal.viabill.com/signup?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
    }

    /**
     * Display description of the gateway on the checkout page.
     *
     * @override
     */
    public function payment_fields() {
      if ( isset( $this->settings['description-msg'] ) && ! empty( $this->settings['description-msg'] ) ) {
        echo '<p>' . wptexturize( $this->settings['description-msg'] ) . '</p>';
      }

      if ( 'yes' === $this->settings['in-test-mode'] ) {
        $test_mode_notice = '<p><b>' . __( 'ViaBill is currently in sandbox/test mode, disable it for live web shops.', 'viabill' ) . '</b></p>';
        $test_mode_notice = apply_filters( 'viabill_payment_description_test_mode_notice', $test_mode_notice );

        if ( ! empty( $test_mode_notice ) ) {
          echo $test_mode_notice;
        }
      }

      echo Viabill_Legal_Note::get_html();

      // do_action( 'viabill_pricetag_after_payment_description' );
      do_action( 'viabill_pricetag_after_monthly_payment_description' );
    }

    /**
     * Echo confirmation message on the 'thank you' page.
     */
    public function do_order_confirmation( $order_id ) {
      $order = wc_get_order( $order_id );

      if ( 'pending' === $order->get_meta( 'viabill_status' ) ) {
        $order->update_meta_data( 'viabill_status', 'pending_approval' );
        $order->save();
      }

      if ( isset( $this->settings['confirmation-msg'] ) && ! empty( $this->settings['confirmation-msg'] ) ) {
        echo '<p>' . wptexturize( $this->settings['confirmation-msg'] ) . '</p>';
      }
    }

    /**
     * Echo redirect message on the 'receipt' page.
     */
    private function show_receipt_message() {
      if ( isset( $this->settings['receipt-redirect-msg'] ) && ! empty( $this->settings['receipt-redirect-msg'] ) ) {
        echo '<p>' . wptexturize( $this->settings['receipt-redirect-msg'] ) . '</p>';
      }
    }

    public function appendOrderIDs( $url, $order ) {
      if ( ! $order instanceof WC_Order ) {
          return $url;
      }

      return add_query_arg(
          array(
              'order_id'  => absint( $order->get_id() ),
              'order_key' => $order->get_order_key(),
          ),
          $url
      );
    }

    public function do_receipt_page( $order_id ) {

        // ── Instance-level execution guard ───────────────────────────────────
        if ( ! empty( $this->receipt_page_rendered ) ) {
            return;
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            $this->logger->log(
                'Failed to find order ' . $order_id . ' while trying to show receipt page.',
                'warning'
            );
            return false;
        }

        // ── Guard: ensure this gateway actually owns the order ───────────────
        if ( $order->get_payment_method() !== $this->id ) {
            $this->logger->log(
                'Payment method mismatch for order ' . $order_id .
                '. Expected: ' . $this->id .
                ', got: ' . $order->get_payment_method(),
                'warning'
            );
            return false;
        }

        // ── Order meta ───────────────────────────────────────────────────────
        if ( ! $order->get_meta( 'viabill_status' ) ) {
            $order->add_meta_data( 'viabill_status', 'pending', true );
            $order->save();
        }

        // ── Build payment parameters ─────────────────────────────────────────
        // Fix the transaction ID and order number on first checkout so the
        // callback signature check uses the same values ViaBill received.
        $this->connector->store_checkout_ids( $order );
        $transaction   = $this->connector->get_unique_transaction_id( $order );
        $order_amount  = $this->format_amount($order->get_total());        
        $order_number = $this->connector->get_order_number( $order );

        $success_url  = $order->get_checkout_order_received_url();
        $cancel_url   = $order->get_cancel_order_url_raw();
        $callback_url = $this->api->get_checkout_status_url( $this->id );

        // append order id and order key to the urls
        $success_url  = $this->appendOrderIDs($success_url, $order);
        $cancel_url  = $this->appendOrderIDs($cancel_url, $order);
        $callback_url  = $this->appendOrderIDs($callback_url, $order);

        foreach ( array( &$success_url, &$cancel_url, &$callback_url ) as &$url ) {
            if ( strpos( $url, 'http' ) !== 0 ) {
                $url = site_url( $url );
            }
        }
        unset( $url );

        $is_test_mode = ( 'yes' === $this->settings['in-test-mode'] );

        if ($is_test_mode) {
          $sha256check = hash( 'sha256', 
              $this->merchant->get_key() . '#' .
              $order_amount . '#' .
              $order->get_currency() . '#' .
              $transaction . '#' .
              $order_number . '#' .
              $success_url . '#' .
              $cancel_url . '#' .
              $this->merchant->get_secret() . '#true'
          );
        } else {
          $sha256check = hash( 'sha256', 
              $this->merchant->get_key() . '#' .
              $order_amount . '#' .
              $order->get_currency() . '#' .
              $transaction . '#' .
              $order_number . '#' .
              $success_url . '#' .
              $cancel_url . '#' .
              $this->merchant->get_secret()
          );
        }        
        
        if ( $is_test_mode && 'yes' !== $order->get_meta( 'in_test_mode' ) ) {
            $order->add_order_note( __( 'Order was done in <b>test mode</b>.', 'viabill' ) );
            $order->add_meta_data( 'in_test_mode', 'yes', true );
            $order->save();
        }

        $customer_info      = $this->get_customer_info( $order );
        $customer_info_json = empty( $customer_info ) ? '' : json_encode( $customer_info );

        $cart_info      = $this->get_cart_info( $order );
        $cart_info_json = empty( $cart_info ) ? '' : json_encode( $cart_info );

        $tbyb = $this->get_tbyb_flag( $this->id );

        // ── Debug log ────────────────────────────────────────────────────────
        $this->logger->log( print_r( array(
            'apikey'       => $this->merchant->get_key(),
            'transaction'  => $transaction,
            'order_number' => $order_number,
            'amount'       => $order_amount,
            'currency'     => $order->get_currency(),
            'success_url'  => $success_url,
            'cancel_url'   => $cancel_url,
            'callback_url' => $callback_url,
            'test'         => $is_test_mode ? 'true' : 'false',
            'customParams' => $customer_info_json,
            'cartParams'   => $cart_info_json,
            'sha256check'     => $sha256check,
            'tbyb'         => $tbyb,
        ), true ), 'notice' );

        // ── Mark as rendered ─────────────────────────────────────────────────
        $this->receipt_page_rendered = true;

        // ── Build JS fields payload ───────────────────────────────────────────
        $form_url = $this->api->get_checkout_authorize_url( $this->id );

        $js_fields = json_encode( array(
            'protocol'     => '3.1',
            'apikey'       => $this->merchant->get_key(),
            'transaction'  => $transaction,
            'order_number' => (string) $order_number,
            'amount'       => $order_amount,
            'currency'     => $order->get_currency(),
            'success_url'  => $success_url,
            'cancel_url'   => $cancel_url,
            'callback_url' => $callback_url,
            'test'         => $is_test_mode ? 'true' : 'false',
            'customParams' => $customer_info_json,
            'cartParams'   => $cart_info_json,
            'sha256check'     => $sha256check,
            'tbyb'         => $tbyb ? '1' : '0',
        ) );

        $auto_redirect = ( 'yes' === $this->settings['auto-redirect'] );

        $redirect_msg = '';
        if ( ! $auto_redirect && ! empty( $this->settings['receipt-redirect-msg'] ) ) {
            $redirect_msg = '<p id="viabill-redirect-msg">' .
                wptexturize( $this->settings['receipt-redirect-msg'] ) . '</p>';
        }

        // ── Inline JS ─────────────────────────────────────────────────────────
        $inline_script = "
        (function() {
            var FORM_ID   = 'viabill-payment-form';
            var BUTTON_ID = 'viabill-payment-form-submit';
            var fields    = {$js_fields};

            // Guard against concurrent/duplicate checkout-authorize requests.
            // Multiple simultaneous inits for the same merchant/transaction can
            // cause row-lock contention (deadlocks) on the payment backend.
            var submitInFlight = false;

            function setButtonBusy(busy) {
                var btn = document.getElementById(BUTTON_ID);
                if (!btn) return;
                btn.disabled = !!busy;
                if (busy) {
                    btn.setAttribute('data-viabill-original-value', btn.value);
                    btn.value = 'Processing\u2026';
                } else if (btn.hasAttribute('data-viabill-original-value')) {
                    btn.value = btn.getAttribute('data-viabill-original-value');
                    btn.removeAttribute('data-viabill-original-value');
                }
            }

            function ensureForm() {
                var form = document.getElementById(FORM_ID);
                if (form) return form;

                console.warn('[ViaBill] Form not found in DOM, thus we need to create it programmatically.');

                form = document.createElement('form');
                form.id     = FORM_ID;
                form.action = '" . esc_js( $this->connector->get_checkout_url() ) . "';
                form.method = 'post';
                form.style.display = 'none';

                for (var name in fields) {
                    if (!fields.hasOwnProperty(name)) continue;
                    var input   = document.createElement('input');
                    input.type  = 'hidden';
                    input.name  = name;
                    input.value = fields[name];
                    form.appendChild(input);
                }

                document.body.appendChild(form);
                return form;
            }

            function ensureButton() {
                if (document.getElementById(BUTTON_ID)) return;

                console.warn('[ViaBill] Submit button not found in DOM, thus we need to create it programmatically.');

                var btn     = document.createElement('input');
                btn.type    = 'button';
                btn.id      = BUTTON_ID;
                btn.value   = 'Submit';
                btn.onclick = postViabillPaymentForm;

                var form   = document.getElementById(FORM_ID);
                var ref    = form ? form.nextSibling : null;
                var parent = form ? form.parentNode  : document.body;
                parent.insertBefore(btn, ref);
            }

            function serializeForm(formId) {
                var form = document.getElementById(formId);
                if (!form) {
                    console.error('[ViaBill] Form not found: ' + formId);
                    return '';
                }
                var formData = new FormData(form);
                var params   = [];
                for (var pair of formData.entries()) {
                    params.push(encodeURIComponent(pair[0]) + '=' + encodeURIComponent(pair[1]));
                }
                return params.join('&');
            }

            function ajaxPost(url, data, successCallback, errorCallback) {
                var xhr = new XMLHttpRequest();
                xhr.open('POST', url, true);
                xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
                xhr.onload = function() {
                    if (xhr.status >= 200 && xhr.status < 300) {
                        try {
                            var response = JSON.parse(xhr.responseText);
                            successCallback(response, xhr.statusText);
                        } catch (e) {
                            console.error('[ViaBill] Failed to parse JSON response:', e);
                            errorCallback(xhr);
                        }
                    } else {
                        errorCallback(xhr);
                    }
                };
                xhr.onerror = function() { errorCallback(xhr); };
                xhr.send(data);
            }

            window.postViabillPaymentForm = function() {
                // Re-entrancy guard: ignore any trigger (auto-redirect, click,
                // double-click, duplicate handler) while a request is pending.
                if (submitInFlight) {
                    console.warn('[ViaBill] Checkout request already in progress. Duplicate submission ignored.');
                    return;
                }
                submitInFlight = true;
                setButtonBusy(true);

                ensureForm();
                var formData = serializeForm(FORM_ID);
                ajaxPost(
                    '" . esc_js( $form_url ) . "',
                    formData,
                    function(data) {
                        if (data.redirect) {
                            // Keep the guard engaged: we are navigating away.
                            window.location.href = data.redirect;
                        } else {
                            console.warn('[ViaBill] No redirect URL in response.', data);
                            submitInFlight = false;
                            setButtonBusy(false);
                        }
                    },
                    function(err) {
                        console.error('[ViaBill] Unable to post payment form.', err);
                        submitInFlight = false;
                        setButtonBusy(false);
                    }
                );
            };

            function init() {
                ensureForm();
        ";

        if ( $auto_redirect ) {
            $inline_script .= "
                postViabillPaymentForm();
            ";
        } else {
            $inline_script .= "
                ensureButton();
            ";
        }

        $inline_script .= "
            }

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', init);
            } else {
                init();
            }

        })();
        ";

        // Output strategy (layered fallback)
        //
        // Priority 1: wp_footer hook (standard WP themes / shortcode checkout).
        //
        // Priority 2: wp_add_inline_script attached to an already-enqueued handle;
        //             safe for block-based checkout pages or themes where
        //             ob_start captures echo output inside wp_footer hooks.
        //
        // Priority 3: Direct echo with ob flush as the last resort for environments
        //             where neither wp_footer nor the enqueue system is reliable.
        //
        // The ob_get_level() diagnostic log helps trace buffering issues via
        // the site debug.log without surfacing anything to the visitor.

        $this->logger->log(
            '[ViaBill] do_receipt_page output strategy with ob_get_level: ' . ob_get_level(),
            'debug'
        );

        $script_tag    = '<script type="text/javascript" data-cfasync="false">' . $inline_script . '</script>';
        $full_html_out = ( ! empty( $redirect_msg ) ? $redirect_msg : '' ) . $script_tag;

        if ( did_action( 'wp_footer' ) === 0 ) {
            // wp_footer has NOT yet fired (register normally).
            add_action(
                'wp_footer',
                function() use ( $full_html_out ) {
                    // Flush any open output buffer opened by themes/plugins
                    // (e.g. ob_start in Divi/Avada/page-builder templates)
                    // so our echo actually reaches the response stream.
                    while ( ob_get_level() > 0 && ob_get_length() !== false ) {
                        if ( ! @ob_end_flush() ) {
                            break;
                        }
                    }
                    echo $full_html_out; // phpcs:ignore WordPress.Security.EscapeOutput
                },
                999
            );
        } else {
            // wp_footer has already fired (block checkout, custom template, etc.).
            // Attempt wp_add_inline_script first (cleaner, avoids ob issues).
            $enqueued_handle = '';
            foreach ( array( 'wc-checkout', 'jquery', 'wp-blocks' ) as $handle ) {
                if ( wp_script_is( $handle, 'enqueued' ) || wp_script_is( $handle, 'done' ) ) {
                    $enqueued_handle = $handle;
                    break;
                }
            }

            if ( ! empty( $enqueued_handle ) ) {
                wp_add_inline_script( $enqueued_handle, $inline_script );
                if ( ! empty( $redirect_msg ) ) {
                    // Redirect message must be echoed directly since
                    // wp_add_inline_script cannot inject arbitrary HTML.
                    echo $redirect_msg; // phpcs:ignore WordPress.Security.EscapeOutput
                }
            } else {
                // Last resort: echo directly, flushing any open buffers first.
                while ( ob_get_level() > 0 && ob_get_length() !== false ) {
                    if ( ! @ob_end_flush() ) {
                        break;
                    }
                }
                echo $full_html_out; // phpcs:ignore WordPress.Security.EscapeOutput
            }
        }
    }

    /**
     * Enqueue JavaScript for redirecting to a ViaBill form.
     */
    private function enqueue_redirect_js() {
      // It's safe to use $ with WooCommerce.
      // If there's no redirect after 10 seconds, unblock the UI.      
      wc_enqueue_js( "if ($.fn.block) { $('.woocommerce').block({ message: null, overlayCSS: { background: '#fff', opacity: 0.6}}); setTimeout(function(){ $('.woocommerce').unblock(); }, 10000); }" );      
      //wc_enqueue_js( "$('#viabill-payment-form').submit();" );
      wc_enqueue_js( "postViabillPaymentForm();" );
    }

    /**
     * Redirect to given URL if possible.
     *
     * @param string $url
     */
    public function call_redirect( $url ) {
      if ( ! headers_sent() ) {
        wp_safe_redirect( $url );
        exit;
      }
      $this->logger->log( 'Headers already sent before redirecting to ' . $url . ' URL.', 'warning' );
    }

    /**
     * Process the payment and return the result.
     *
     * @override
     * @param string $order_id
     * @return array
     */
    public function process_payment( $order_id ) {
      $order = wc_get_order( $order_id );
      if ( ! $order ) {
        $this->logger->log( 'Failed to find order ' . $order_id . ' while trying to process payment.', 'critical' );
        return;
      }

      // Remove cart.
      WC()->cart->empty_cart();

      return array(
        'result'   => 'success',
        'redirect' => $order->get_checkout_payment_url( true ),
      );
    }

    /**
     *  Declare compatibility with HPOS   
     */
    public function custom_order_tables() {
      return true;
    }

    /**
     * Filter settings values before they are update in the database.
     *
     * @param  string $value  Option value.
     * @return string         Option value.
     */
    public function filter_settings_values( $value ) {
      // If auto-capture option is enabled than disable capture-order-on-status-switch.
      if ( isset( $value['auto-capture'] ) && 'yes' === $value['auto-capture'] ) {
        $value['capture-order-on-status-switch'] = 'no';
      }

      // Extract the manually entered ViaBill account credentials and store
      // them in the standalone options used throughout the plugin. They are
      // removed from the gateway settings array so that the credentials
      // (especially the API secret) are not duplicated in the database.
      if ( is_array( $value ) ) {
        if ( isset( $value['viabill_api_key'] ) ) {
          if ( '' !== $value['viabill_api_key'] ) {
            update_option( 'viabill_key', $value['viabill_api_key'] );
          }
          unset( $value['viabill_api_key'] );
        }

        if ( isset( $value['viabill_api_secret'] ) ) {
          // An empty value means "keep the current secret".
          if ( '' !== $value['viabill_api_secret'] ) {
            update_option( 'viabill_secret', $value['viabill_api_secret'] );
            delete_transient( 'my_viabill_token_url' );
          }
          unset( $value['viabill_api_secret'] );
        }

        if ( isset( $value['viabill_pricetag_script'] ) ) {
          if ( '' !== $value['viabill_pricetag_script'] ) {
            update_option( 'viabill_pricetag', $value['viabill_pricetag_script'] );
          }
          unset( $value['viabill_pricetag_script'] );
        }
      }

      return $value;
    }

    /**
     * Validate the manually entered ViaBill API key.
     *
     * @param  string $key   Field key.
     * @param  string $value Posted value.
     * @return string
     */
    public function validate_viabill_api_key_field( $key, $value ) {
      return sanitize_text_field( trim( (string) wp_unslash( $value ) ) );
    }

    /**
     * Validate the manually entered ViaBill API secret. An empty value means
     * that the currently stored secret should be kept (the field is rendered
     * masked/empty on purpose so the secret is never printed back to the
     * page).
     *
     * @param  string $key   Field key.
     * @param  string $value Posted value.
     * @return string
     */
    public function validate_viabill_api_secret_field( $key, $value ) {
      return sanitize_text_field( trim( (string) wp_unslash( $value ) ) );
    }

    /**
     * Validate the manually entered PriceTag script. The default textarea
     * validation (wp_kses_post) would strip the <script> tag so a custom
     * validation is used instead. Only users who can manage WooCommerce can
     * reach this form.
     *
     * @param  string $key   Field key.
     * @param  string $value Posted value.
     * @return string
     */
    public function validate_viabill_pricetag_script_field( $key, $value ) {
      require_once( VIABILL_DIR_PATH . '/includes/core/class-viabill-registration.php' );
      return Viabill_Registration::sanitize_pricetag_script( wp_unslash( $value ) );
    }

    /**
     * Filter settings fields.
     *
     * @param  array $fields Fields array.
     * @return array
     */
    public function filter_settings_fields( $fields ) {
      // If auto-capture option is enabled than disable capture-order-on-status-switch field.
      if ( isset( $this->settings['auto-capture'] ) && 'yes' === $this->settings['auto-capture'] ) {
        if ( isset( $fields['capture-order-on-status-switch'] ) ) {
          $fields['capture-order-on-status-switch']['disabled'] = true;
        }
      }

      return $fields;
    }

    /**
     * Generate the read-only field that shows the legal note. It shows the
     * legal note in the selected language, and follows the language select
     * when it is changed. It has no name, so nothing is posted.
     *
     * @param  string $key  Field key.
     * @param  array  $data Field data.
     * @return string
     */
    public function generate_viabill_legal_note_text_html( $key, $data ) {
      $field_key     = $this->get_field_key( $key );
      $language_key  = $this->get_field_key( Viabill_Legal_Note::LANGUAGE_SETTING );
      $language      = $this->get_option( Viabill_Legal_Note::LANGUAGE_SETTING, 'auto' );
      $texts         = Viabill_Legal_Note::get_default_texts();
      $text          = isset( $texts[ $language ] ) ? $texts[ $language ] : Viabill_Legal_Note::get_default_text( 'auto' );
      $data          = wp_parse_args( $data, array( 'title' => '', 'description' => '', 'desc_tip' => false ) );

      ob_start();
      ?>
      <tr valign="top">
        <th scope="row" class="titledesc">
          <label for="<?php echo esc_attr( $field_key ); ?>"><?php echo wp_kses_post( $data['title'] ); ?></label>
        </th>
        <td class="forminp">
          <fieldset>
            <legend class="screen-reader-text"><span><?php echo wp_kses_post( $data['title'] ); ?></span></legend>
            <textarea rows="2" cols="20" class="input-text wide-input" id="<?php echo esc_attr( $field_key ); ?>" readonly="readonly" style="background-color: #f6f7f7;" data-texts="<?php echo esc_attr( wp_json_encode( $texts ) ); ?>"><?php echo esc_textarea( $text ); ?></textarea>
            <?php echo $this->get_description_html( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
          </fieldset>
        </td>
      </tr>
      <?php
      if ( function_exists( 'wc_enqueue_js' ) ) {
        wc_enqueue_js(
          'jQuery( "#' . esc_js( $language_key ) . '" ).on( "change", function() {'
          . ' var $text = jQuery( "#' . esc_js( $field_key ) . '" ), texts = $text.data( "texts" ) || {};'
          . ' if ( Object.prototype.hasOwnProperty.call( texts, this.value ) ) { $text.val( texts[ this.value ] ); }'
          . ' } );'
        );
      }

      return ob_get_clean();
    }

    /**
     * Validate the read-only legal note field: nothing is stored for it.
     *
     * @param  string $key   Field key.
     * @param  mixed  $value Posted value (none, the field has no name).
     * @return string
     */
    public function validate_viabill_legal_note_text_field( $key, $value ) {
      return '';
    }

    /**
     * 
     */
    public function is_viabill_payment_hidden() {
      if ( isset( $this->settings['checkout-hide'] ) && 'yes' === $this->settings['checkout-hide'] ) {
         return true;
      }
      return false;
    }
   
    /**
     * Get information about the customer for the active order
     * 
     * @param WC_Order $order
     * 
     * @return array
     */ 
    public function get_customer_info($order) {      
      
      $info = [
        'email'=>'',
        'phoneNumber'=>'',
        'firstName'=>'',
        'lastName'=>'',
        'fullName'=>'',
        'address'=>'',
        'city'=>'',
        'postalCode'=>'',
        'country'=>''
      ];

      // sanity check
      if (empty($order)) return $info;           
      
      $info['email']  = $order->get_billing_email();
      $info['phoneNumber']  = $this->sanitizePhone($order->get_billing_phone(),
                                                 $order->get_billing_country());
      $info['firstName'] = $order->get_billing_first_name();
      $info['lastName']  = $order->get_billing_last_name();      
      $info['fullName'] = trim($info['firstName'].' '.$info['lastName']);
      $address = $order->get_billing_address_1();
      $address .= ' '.$order->get_billing_address_2();
      $info['address'] = trim($address);
      $info['city']       = $order->get_billing_city();      
      $info['postalCode']   = $order->get_billing_postcode();
      $info['country']    = $order->get_billing_country();

      return $info;
    }

    /**
     * Get information about the cart contents for the active order
     * 
     * @param WC_Order $order
     * 
     * @return array
     */ 
    public function get_cart_info($order) {                           
      // sanity check
      if (empty($order)) return null;

      try {

        $order_data = $order->get_data(); // The Order data
        $order_amount = $this->format_amount($order->get_total());

        $shipping_same_as_billing = 'yes';
        $billing_fields = [
          'address' => trim($order_data['billing']['address_1'].' '.$order_data['billing']['address_2']),
          'city' => trim($order_data['billing']['city']),
          'state' => trim($order_data['billing']['state']),
          'postcode' => trim($order_data['billing']['postcode']),
          'country' => $order_data['billing']['country']        
        ];
        $shipping_fields = [
          'address' => trim($order_data['shipping']['address_1'].' '.$order_data['shipping']['address_2']),
          'city' => trim($order_data['shipping']['city']),
          'state' => trim($order_data['shipping']['state']),
          'postcode' => trim($order_data['shipping']['postcode']),
          'country' => trim($order_data['shipping']['country'])          
        ];
        foreach ($billing_fields as $billing_field => $billing_value ) {
          $shipping_value = $shipping_fields[$billing_field];
          if (!empty($shipping_value) && !empty($billing_value)) {
            if ($shipping_value != $billing_value) {
              $shipping_same_as_billing = 'no';
            }
          }
        }

        $info = [
          'date_created' => $order_data['date_created']->date('Y-m-d H:i:s'),
          'subtotal'=> $order->get_subtotal(),        
          'tax' => $order->get_total_tax(),
          'shipping'=>$order->get_shipping_total(),      
          'discount'=>$order->get_total_discount(),
          'total'=>$order_amount,
          'currency'=>$order->get_currency(),
          'quantity'=> $order->get_item_count(),
          'billing_email' => trim($order_data['billing']['email']),
          'billing_phone' => trim($order_data['billing']['phone']), 
          'shipping_city' => trim($order_data['shipping']['city']),
          'shipping_postcode' => trim($order_data['shipping']['postcode']),
          'shipping_country' => trim($order_data['shipping']['country']),
          'shipping_same_as_billing' => $shipping_same_as_billing
        ];

        if ($order->get_coupon_codes()) {
          $info['coupon'] = 1;
        }

        $info['products'] = [];
        // Get and Loop Over Order Items
        foreach ( $order->get_items() as $item_id => $item ) {        
          $product_id = $item->get_product_id();
          $product = wc_get_product( $product_id );
          $product_quantity = $item->get_quantity();     

          $product_entry = [
            'id' => $product_id,
            'name' => $item->get_name(),
            'quantity' => $product_quantity, 
            'subtotal' => $item->get_subtotal(),
            'tax' => $item->get_subtotal_tax()                   
          ];        

          if (!empty($tax)) {
            $product_entry['tax_class'] = $item->get_tax_class();          
          }

          $product_initial_price = (float) $product->get_regular_price();
          $product_sales_price = (float) $product->get_sale_price();
          $product_discount_price = ($product_initial_price - $product_sales_price);
          if ($product_discount_price > 0.01) {
            $discount_total = $product_discount_price * $product_quantity;
            $product_entry['discount'] = $this->format_amount($discount_total);
          }          
          
          if ( function_exists( 'wc_get_product_category_list' ) ) {
            // Use the new function if it exists
            $categories = wc_get_product_category_list( $product_id );
          } else {
            // Fallback to the deprecated function if the new one doesn't exist
            $categories = $product->get_categories();
          }		  		 
          
          if (!empty($categories)) {
            if (is_array($categories)) {
              $product_entry['categories'] = implode(';', $categories);
            } else {
              $product_entry['categories'] = $categories;
            }
            $product_entry['categories'] = strip_tags($product_entry['categories']);
          }         
          
          $product_entry['product_url'] = get_permalink( $product_entry['id'] );

          $image_ref = get_post_thumbnail_id( $product_id );
          if (!empty( $image_ref )) {
            $image = wp_get_attachment_image_src( $image_ref, 'single-post-thumbnail' );
            if (!empty($image)) {
              $product_entry['image_url'] = $image[0];
            }
          }

          $meta = $item->get_meta_data();
          if (!empty($meta)) {
            if (is_array($meta)) {
              foreach ($meta as $entry) {
                $meta_data = $entry->get_data();
                if (!isset($product_entry['meta'])) $product_entry['meta'] = '';
                $product_entry['meta'] .= $meta_data['key'].':'.$meta_data['value'];
              }
            }
          }

          if ($product->has_weight()) {
            $product_entry['weight'] = $product->get_weight();
          }
          if ($product->get_downloadable()) {
            $product_entry['virtual'] = 1;
          }
          if ($product->get_featured()) {
            $product_entry['featured'] = 1;
          }

          /*
          $description = $product->get_description();
          $short_description = $product->get_short_description();
          if (!empty($short_description)) {
            $product_entry['description'] = $this->truncateDescription($short_description);
          } else if (!empty($description)) {
            $product_entry['description'] = $this->truncateDescription($description);
          }
          */

          $info['products'][] = $product_entry;
        }
      
      } catch ( Exception $e ) {
         return null;
      }

      return $info;
    }

    public function get_tbyb_flag($payment_method_id = null) {      
      if (empty($payment_method_id)) $payment_method_id = VIABILL_MONTHLY_PAYMENT_METHOD_ID;
      if ($payment_method_id == VIABILL_TRY_PAYMENT_METHOD_ID) {
         return 1;
      }
      return 0;
    }

    public function sanitizePhone($phone, $country_code = null) {
      if (empty($phone)) {
          return $phone;
      }
      if (empty($country_code)) {
          return $phone;
      }
      $clean_phone = str_replace(array('+','(',')','-',' '),'',$phone);
      if (strlen($clean_phone)<3) {
          return $phone;
      }
      $country_code = strtoupper($country_code);
      switch ($country_code) {
          case 'US':
          case 'USA': // +1
              $prefix = substr($clean_phone, 0, 1);
              if ($prefix == '1') {
                  $phone_number = substr($clean_phone, 1);
                  if (strlen($phone_number)==10) {
                      $phone = $phone_number;
                  }
              }                
              break;
          case 'DK': 
          case 'DNK': // +45
              $prefix = substr($clean_phone, 0, 2);
              if ($prefix == '45') {
                  $phone_number = substr($clean_phone, 2);
                  if (strlen($phone_number)==8) {
                      $phone = $phone_number;
                  }
              }
              break;
          case 'ES': 
          case 'ESP': // +34
              $prefix = substr($clean_phone, 0, 2);
              if ($prefix == '34') {
                  $phone_number = substr($clean_phone, 2);
                  if (strlen($phone_number)==9) {
                      $phone = $phone_number;
                  }
              }
              break;        
      }

      return $phone;
    }

    public function truncateDescription($text, $maxchar=200, $end='...') {
      if (empty($text)) return '';
      $text = strip_tags(trim($text)); 
      if (strlen($text) > $maxchar || $text == '') {
          $words = preg_split('/\s/', $text);      
          $output = '';
          $i      = 0;
          while (1) {
              $length = strlen($output)+strlen($words[$i]);
              if ($length > $maxchar) {
                  break;
              } 
              else {
                  $output .= " " . $words[$i];
                  ++$i;
              }
          }
          $output .= $end;
      } 
      else {
          $output = $text;
      }
      return $output;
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

// ========================================================================
// Try before you buy class
// ========================================================================

if ( ! class_exists( 'Viabill_Try_Payment_Gateway' ) ) {
  /**
   * Viabill_Try_Payment_Gateway class
   */
  class Viabill_Try_Payment_Gateway extends WC_Payment_Gateway {
    /**
     * Logger.
     *
     * @var Viabill_Logger
     */
    private $logger;

    /**
     * API's interface.
     *
     * @var Viabill_Connector
     */
    private $connector;

    /**
     * Merchant's profile, object which holds merchant's data.
     *
     * @var Viabill_Merchant_Profile
     */
    private $merchant;

    /**
     * Notices.
     *
     * @var Viabill_Notices
     */
    private $notices;

    /**
     * Support.
     *
     * @var Viabill_Support
     */
    private $support;

    /**
     * REST API.
     *
     * @var Viabill_API
     */
    private $api;        

    /**
     * Viabill common settings
     */
    private $common_settings = [];

    /**
     * Class constructor with basic gateway's setup.
     *
     * @param bool $init  Should the class attributes be initialized.
     */
    public function __construct() {
      require_once( VIABILL_DIR_PATH . '/includes/utilities/class-viabill-logger.php' );
      require_once( VIABILL_DIR_PATH . '/includes/utilities/class-viabill-iso-code-converter.php' );

      require_once( VIABILL_DIR_PATH . '/includes/core/class-viabill-merchant-profile.php' );
      require_once( VIABILL_DIR_PATH . '/includes/core/class-viabill-connector.php' );
      require_once( VIABILL_DIR_PATH . '/includes/core/class-viabill-notices.php' );
      require_once( VIABILL_DIR_PATH . '/includes/core/class-viabill-support.php' );
      require_once( VIABILL_DIR_PATH . '/includes/core/class-viabill-api.php' );
      require_once( VIABILL_DIR_PATH . '/includes/core/class-viabill-legal-note.php' );

      $this->connector = new Viabill_Connector();
      $this->api       = new Viabill_API();

      $this->id           = VIABILL_TRY_PAYMENT_METHOD_ID;
      $this->method_title = __( 'ViaBill - Try Before You Buy', 'viabill' );
      $this->has_fields   = true;      
	
      $this->init_form_fields();
	  
	    // load the settings for this payment method
      // and then add more settings that are common
      // with the main Viabill payment method
      $this->init_settings();	    
      $settings = Viabill_Main::get_gateway_settings();
      foreach ($settings as $s_key => $s_value) {
        if (!isset($this->settings[$s_key])) {
          $this->common_settings[$s_key] = $s_value;
          $this->settings[$s_key] = $s_value;
        }		  
      }

      $this->supports = array( 'products', 'refunds' );
      $this->merchant = new Viabill_Merchant_Profile();
      $this->notices  = new Viabill_Notices();
      $this->support  = new Viabill_Support();
      
      $this->logger = new Viabill_Logger( isset( $this->settings['use-logger'] ) && 'yes' === $this->settings['use-logger'] );

      $this->title = esc_attr( isset( $this->settings['title'] ) ? $this->settings['title'] : '' );
      $this->add_actions();
    }       
    

    /**
     * Return true if payment gateway needs further setup. It basically checks if
     * WooCommerce current currency is supported and if not, it returns false.
     *
     * @override
     * @return bool
     */
    public function needs_setup() {
		   return false;
    }

    /**
     * Register different actions.
     */
    private function add_actions() {
      add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
      add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'do_receipt_page' ) );
      add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'do_order_confirmation' ) );
      add_filter( 'pre_update_option_' . $this->get_option_key(), array( $this, 'filter_settings_values' ) );
      add_filter( 'woocommerce_settings_api_form_fields_' . $this->id, array( $this, 'filter_settings_fields' ) );      
    }

    /**
     * Process refund via ViaBill API.
     *
     * @override
     * @param  int    $order_id
     * @param  float  $amount   Defaults to null.
     * @param  string $reason   Defaults to empty string.
     * @return bool             True or false based on success, or a WP_Error object.
     */
    public function process_refund( $order_id, $amount = null, $reason = '' ) {
      $order = wc_get_order( $order_id );
      if ( ! $order ) {
        $this->logger->log( 'Failed to find order ' . $order_id . ' while processing refund.', 'warning' );
        return false;
      }

      return $this->connector->refund( $order, $amount, $order->get_currency() );
    }

    /**
     * Trigger 'viabill_try_gateway_checkout_icon' hook.
     *
     * @override
     */
    public function get_icon() {
      if ( isset( $this->settings['show_title_as_label'] ) && ! empty( $this->settings['show_title_as_label'] ) ) {
        $display_option = $this->settings['show_title_as_label'];
        if ($display_option == 'show_label_only') {
          return '';
        }
      }

      $icon = (string) apply_filters( 'viabill_try_gateway_checkout_icon', 0 );      

      if ( ! empty( $icon ) ) {
        return apply_filters( 'woocommerce_gateway_icon', $icon, $this->id );
      }

      return '';
    }


    /**
    * Override the default payment method title and visually hide it
    *
    * @override
    */
    public function get_title() {
      if (is_admin()) {
        return parent::get_title();
      } else {

        if ( isset( $this->settings['show_title_as_label'] ) && ! empty( $this->settings['show_title_as_label'] ) ) {
          $display_option = $this->settings['show_title_as_label'];
          if (($display_option == 'show_label_icon') || ($display_option == 'show_label_only')) {
            return parent::get_title();
          }
        }

        return '';
      }      
    }

    /**
     * Define gateway's fields visible at WooCommerce's Settings page and
     * Checkout tab.
     *
     * @override
     */
    public function init_form_fields() {
      $this->form_fields = include( VIABILL_DIR_PATH . '/includes/utilities/viabill-try-settings-fields.php' );
    }

    /**
     * Echoes gateway's options (Checkout tab under WooCommerce's settings).
     *
     * @override
     */
    public function admin_options() {
      $notif_count = $this->notices->get_unseen_count();
      ?>

      <h2><?php esc_html_e( 'ViaBill Try Payment Gateway', 'viabill' ); ?></h2>
      <?php if ( Viabill_Main::is_merchant_registered() ) : ?>
        <table class="form-table">
          <caption style="text-align:left;">
            <a href="" class="button-secondary viabill-dashboard-link" target="_blank"><?php esc_html_e( 'My ViaBill', 'viabill' ); ?></a>
            <a class="button-secondary" href="<?php echo Viabill_Notices::get_admin_url(); ?>">
              <?php esc_html_e( 'Notifications', 'viabill' ); ?>
              <?php echo $notif_count ? '(' . $notif_count . ')' : null; ?>
            </a>
            <a href="<?php echo admin_url( 'admin.php?page=wc-settings&tab=viabill_pricetag' ); ?>" class="button-secondary viabill-pricetags-link">
              <?php esc_html_e( 'ViaBill PriceTags', 'viabill' ); ?>
            </a>
            <a href="<?php echo Viabill_Support::get_admin_url(); ?>" class="button-secondary viabill-support-link">
              <?php esc_html_e( 'Support', 'viabill' ); ?>
            </a>
          </caption>

          <?php $this->generate_settings_html(); ?>
        </table>
      <?php else : ?>
        <?php require_once( VIABILL_DIR_PATH . '/includes/core/class-viabill-registration.php' ); ?>
        <b>
          <?php esc_html_e( 'Your ViaBill account credentials are missing.', 'viabill' ); ?>
          <?php esc_html_e( 'Please', 'viabill' ); ?>
          <a href="<?php echo Viabill_Registration::get_admin_url(); ?>"><?php esc_html_e( 'enter your API key, API secret and PriceTag script', 'viabill' ); ?></a>.
        </b>
        <style media="screen">
          p.submit { display: none; }
        </style>
      <?php endif; ?>
      <?php
    }

    /**
     * Display description of the gateway on the checkout page.
     *
     * @override
     */
    public function payment_fields() {
      if ( isset( $this->settings['description-msg'] ) && ! empty( $this->settings['description-msg'] ) ) {
        echo '<p>' . wptexturize( $this->settings['description-msg'] ) . '</p>';
      }	  	  
	  
      if ( 'yes' === $this->settings['in-test-mode'] ) {
        $test_mode_notice = '<p><b>' . __( 'ViaBill is currently in sandbox/test mode, disable it for live web shops.', 'viabill' ) . '</b></p>';
        $test_mode_notice = apply_filters( 'viabill_payment_description_test_mode_notice', $test_mode_notice );

        if ( ! empty( $test_mode_notice ) ) {
          echo $test_mode_notice;
        }
      }	  

      echo Viabill_Legal_Note::get_html();

      // do_action( 'viabill_pricetag_after_payment_description' );
      do_action( 'viabill_pricetag_after_tbyb_payment_description' );
    }

    /**
     * Echo confirmation message on the 'thank you' page.
     */
    public function do_order_confirmation( $order_id ) {
      $order = wc_get_order( $order_id );

      if ( 'pending' === $order->get_meta( 'viabill_status' ) ) {
        $order->update_meta_data( 'viabill_status', 'pending_approval' );
        $order->save();
      }

      if ( isset( $this->settings['confirmation-msg'] ) && ! empty( $this->settings['confirmation-msg'] ) ) {
        echo '<p>' . wptexturize( $this->settings['confirmation-msg'] ) . '</p>';
      }
    }

    /**
     * Echo redirect message on the 'receipt' page.
     */
    private function show_receipt_message() {
      if ( isset( $this->settings['receipt-redirect-msg'] ) && ! empty( $this->settings['receipt-redirect-msg'] ) ) {
        echo '<p>' . wptexturize( $this->settings['receipt-redirect-msg'] ) . '</p>';
      }
    }

    public function appendOrderIDs( $url, $order ) {
      if ( ! $order instanceof WC_Order ) {
          return $url;
      }

      return add_query_arg(
          array(
              'order_id'  => absint( $order->get_id() ),
              'order_key' => $order->get_order_key(),
          ),
          $url
      );
    }

    /**
     * Trigger actions for 'receipt' page.
     *
     * @param int $order_id
     */
    public function do_receipt_page( $order_id ) {
      static $executed = false;

      $order = wc_get_order( $order_id );
      if ( ! $order ) {
        $this->logger->log( 'Failed to find order ' . $order_id . ' while trying to show receipt page.', 'warning' );
        return false;
      }

      if ( ! $order->get_meta( 'viabill_status' ) ) {
        $order->add_meta_data( 'viabill_status', 'pending', true );
        $order->save();
      }

      // Fix the transaction ID and order number on first checkout so the
      // callback signature check uses the same values ViaBill received.
      $this->connector->store_checkout_ids( $order );
      $transaction = $this->connector->get_unique_transaction_id( $order );
      $order_amount = $this->format_amount($order->get_total());
      $order_number = $this->connector->get_order_number( $order );
      
      $success_url = $order->get_checkout_order_received_url();
      $cancel_url = $order->get_cancel_order_url_raw();
      $callback_url = $this->api->get_checkout_status_url($this->id);

      // append order id and order key to the urls
      $success_url  = $this->appendOrderIDs($success_url, $order);
      $cancel_url  = $this->appendOrderIDs($cancel_url, $order);
      $callback_url  = $this->appendOrderIDs($callback_url, $order);

      // sanity check
      if (strpos($success_url, 'http') !== 0) {
          // Prepend the base URL using WordPress function to get site URL
          $success_url = site_url($success_url);
      }
      if (strpos($cancel_url, 'http') !== 0) {
          // Prepend the base URL using WordPress function to get site URL
          $cancel_url = site_url($cancel_url);
      }
      if (strpos($callback_url, 'http') !== 0) {
          // Prepend the base URL using WordPress function to get site URL
          $callback_url = site_url($callback_url);
      }
      
      $sha256check    = hash( 'sha256', $this->merchant->get_key() . '#' . $order_amount . '#' . $order->get_currency() . '#' . $transaction . '#' . $order_number . '#' . $success_url . '#' . $cancel_url . '#' . $this->merchant->get_secret() );

      $is_test_mode = 'yes' === $this->settings['in-test-mode'];
      if ( $is_test_mode && 'yes' !== $order->get_meta( 'in_test_mode' ) ) {
        $order->add_order_note( __( 'Order was done in <b>test mode</b>.', 'viabill' ) );
        $order->add_meta_data( 'in_test_mode', 'yes', true );
        $order->save();
      }

      $customer_info = $this->get_customer_info($order);
      $customer_info_json = (empty($customer_info))?'':json_encode($customer_info);

      $cart_info = $this->get_cart_info($order);
      $cart_info_json = (empty($cart_info))?'':json_encode($cart_info);

      $tbyb = $this->get_tbyb_flag($this->id);
      
      $debug_info = array(
        'apikey' => $this->merchant->get_key(),
        'transaction' => $transaction,
        'order_number' => $order_number,
        'amount' => $order_amount,
        'currency' => $order->get_currency(),
        'success_url' => $success_url,
        'cancel_url' => $cancel_url,
        'callback_url' => $callback_url,
        'test' => $is_test_mode ? 'true' : 'false',
        'customParams' => $customer_info_json,
        'cartParams' => $cart_info_json,
        'sha256check' => $sha256check,
        'tbyb' => $tbyb
      );
      $debug_info_str = print_r($debug_info, true);
      $this->logger->log( $debug_info_str, 'notice');

      if (!$executed) {      
      
        $form_url = $this->api->get_checkout_authorize_url($this->id);        

        ?>
        <form id="viabill-try-payment-form" action="<?php echo esc_url($this->connector->get_checkout_url()); ?>" method="post">
          <input type="hidden" name="protocol" value="3.1">
          <input type="hidden" name="apikey" value="<?php echo esc_attr($this->merchant->get_key()); ?>">
          <input type="hidden" name="transaction" value="<?php echo esc_attr($transaction); ?>">
          <input type="hidden" name="order_number" value="<?php echo esc_attr($order_number); ?>">
          <input type="hidden" name="amount" value="<?php echo esc_attr($order_amount); ?>">
          <input type="hidden" name="currency" value="<?php echo esc_attr($order->get_currency()); ?>">
          <input type="hidden" name="success_url" value="<?php echo esc_url($success_url); ?>">
          <input type="hidden" name="cancel_url" value="<?php echo esc_url($cancel_url); ?>">
          <input type="hidden" name="callback_url" value="<?php echo esc_url($callback_url); ?>">
          <input type="hidden" name="test" value="<?php echo $is_test_mode ? 'true' : 'false'; ?>">
          <input type="hidden" name="customParams" value="<?php echo htmlspecialchars($customer_info_json, ENT_QUOTES, 'UTF-8'); ?>">
          <input type="hidden" name="cartParams" value="<?php echo htmlspecialchars($cart_info_json, ENT_QUOTES, 'UTF-8'); ?>">
          <input type="hidden" name="sha256check" value="<?php echo esc_attr($sha256check); ?>">
          <input type="hidden" name="tbyb" value="<?php echo $tbyb ? '1' : '0'; ?>">
        </form> 

        <?php if ( 'yes' !== $this->settings['auto-redirect'] ) : ?>
          <?php
          // NOTE: the click handler is bound exactly once via jQuery in the
          // enqueued script below. Do NOT add an inline onclick attribute here;
          // a second handler causes two concurrent checkout-authorize requests
          // for the same merchant/transaction, which can deadlock the payment
          // backend (checkout_context row-lock contention).
          ?>
          <input type="button" id="viabill-try-payment-form-submit" value="Submit" />
        <?php endif; ?>
        
        <?php

        $inline_script = "      
        // Guard against concurrent/duplicate checkout-authorize requests.
        // Duplicate simultaneous inits for the same merchant/transaction can
        // cause row-lock contention (deadlocks) on the payment backend.
        window.viabillTrySubmitInFlight = window.viabillTrySubmitInFlight || false;

        function viabillTrySetButtonBusy(busy) {
          var btn = jQuery('#viabill-try-payment-form-submit');
          if (!btn.length) return;
          btn.prop('disabled', !!busy);
          if (busy) {
            btn.data('viabill-original-value', btn.val());
            btn.val('Processing\u2026');
          } else if (typeof btn.data('viabill-original-value') !== 'undefined') {
            btn.val(btn.data('viabill-original-value'));
            btn.removeData('viabill-original-value');
          }
        }

        function postViabillTryPaymentForm() {
          // Re-entrancy guard: ignore any trigger (auto-redirect, click,
          // double-click) while a request is pending.
          if (window.viabillTrySubmitInFlight) {
            console.warn('[ViaBill] Checkout request already in progress \u2014 duplicate submission ignored.');
            return;
          }
          window.viabillTrySubmitInFlight = true;
          viabillTrySetButtonBusy(true);

          var formData = jQuery('#viabill-try-payment-form').serialize();
          jQuery.ajax({
            type: 'POST',          
            url: '{$form_url}',
            data: formData,		
            dataType: 'json',		
            
            success: function(data, textStatus){			
              if (data.redirect) {                            
                // Keep the guard engaged: we are navigating away.
                window.location.href = data.redirect;
              } else {
                console.log('No data redirect after posting ViaBill Try Payment Form');
                console.log(data);
                window.viabillTrySubmitInFlight = false;
                viabillTrySetButtonBusy(false);
              }
            },
            error: function(errMsg) {
              console.log('Unable to post ViaBill Try Payment Form');
              console.log(errMsg);			
              window.viabillTrySubmitInFlight = false;
              viabillTrySetButtonBusy(false);
            }
          }); 
        }

        // Bind exactly once. .off() first so a re-enqueued script (theme quirks,
        // duplicate footer rendering) can never stack a second handler.
        jQuery('#viabill-try-payment-form-submit').off('click.viabill').on('click.viabill', postViabillTryPaymentForm);
        ";

        wc_enqueue_js($inline_script);

        if ($this->settings['auto-redirect'] === 'yes') {
          $this->enqueue_redirect_js();
        } else {
          $this->show_receipt_message();
        }  

        $executed = true;      
      }
      
    }

    /**
     * Enqueue JavaScript for redirecting to a ViaBill form.
     */
    private function enqueue_redirect_js() {
      // It's safe to use $ with WooCommerce.
      // If there's no redirect after 10 seconds, unblock the UI.      
      wc_enqueue_js( "if ($.fn.block) { $('.woocommerce').block({ message: null, overlayCSS: { background: '#fff', opacity: 0.6}}); setTimeout(function(){ $('.woocommerce').unblock(); }, 10000); }" );      
      //wc_enqueue_js( "$('#viabill-payment-form').submit();" );
      wc_enqueue_js( "postViabillTryPaymentForm();" );
    }

    /**
     * Redirect to given URL if possible.
     *
     * @param string $url
     */
    public function call_redirect( $url ) {
      if ( ! headers_sent() ) {
        wp_safe_redirect( $url );
        exit;
      }
      $this->logger->log( 'Headers already sent before redirecting to ' . $url . ' URL.', 'warning' );
    }

    /**
     * Process the payment and return the result.
     *
     * @override
     * @param string $order_id
     * @return array
     */
    public function process_payment( $order_id ) {
      $order = wc_get_order( $order_id );
      if ( ! $order ) {
        $this->logger->log( 'Failed to find order ' . $order_id . ' while trying to process payment.', 'critical' );
        return;
      }

      // Remove cart.
      WC()->cart->empty_cart();

      return array(
        'result'   => 'success',
        'redirect' => $order->get_checkout_payment_url( true ),
      );
    }

    /**
     *  Declare compatibility with HPOS   
     */
    public function custom_order_tables() {
      return true;
    }

    /**
     * Filter settings values before they are update in the database.
     *
     * @param  string $value  Option value.
     * @return string         Option value.
     */
    public function filter_settings_values( $value ) {
      // If auto-capture option is enabled than disable capture-order-on-status-switch.
      if (!empty($this->common_settings)) {
        foreach ($this->common_settings as $ckey => $cval) {
          unset($value[$ckey]);
        }
      }      

      return $value;
    }

    /**
     * Filter settings fields.
     *
     * @param  array $fields Fields array.
     * @return array
     */
    public function filter_settings_fields( $fields ) {      
      return $fields;
    }    
   
    /**
     * Get information about the customer for the active order
     * 
     * @param WC_Order $order
     * 
     * @return array
     */ 
    public function get_customer_info($order) {      
      
      $info = [
        'email'=>'',
        'phoneNumber'=>'',
        'firstName'=>'',
        'lastName'=>'',
        'fullName'=>'',
        'address'=>'',
        'city'=>'',
        'postalCode'=>'',
        'country'=>''
      ];

      // sanity check
      if (empty($order)) return $info;           
      
      $info['email']  = $order->get_billing_email();      
      $info['phoneNumber']  = $this->sanitizePhone($order->get_billing_phone(),
                                                 $order->get_billing_country());   
      $info['firstName'] = $order->get_billing_first_name();
      $info['lastName']  = $order->get_billing_last_name();      
      $info['fullName'] = trim($info['firstName'].' '.$info['lastName']);
      $address = $order->get_billing_address_1();
      $address .= ' '.$order->get_billing_address_2();
      $info['address'] = trim($address);
      $info['city']       = $order->get_billing_city();      
      $info['postalCode']   = $order->get_billing_postcode();
      $info['country']    = $order->get_billing_country();

      return $info;
    }

    /**
     * Get information about the cart contents for the active order
     * 
     * @param WC_Order $order
     * 
     * @return array
     */ 
    public function get_cart_info($order) {                           
      // sanity check
      if (empty($order)) return null;

      try {

        $order_data = $order->get_data(); // The Order data
        $order_amount = $this->format_amount($order->get_total());

        $shipping_same_as_billing = 'yes';
        $billing_fields = [
          'address' => trim($order_data['billing']['address_1'].' '.$order_data['billing']['address_2']),
          'city' => trim($order_data['billing']['city']),
          'state' => trim($order_data['billing']['state']),
          'postcode' => trim($order_data['billing']['postcode']),
          'country' => $order_data['billing']['country']        
        ];
        $shipping_fields = [
          'address' => trim($order_data['shipping']['address_1'].' '.$order_data['shipping']['address_2']),
          'city' => trim($order_data['shipping']['city']),
          'state' => trim($order_data['shipping']['state']),
          'postcode' => trim($order_data['shipping']['postcode']),
          'country' => trim($order_data['shipping']['country'])          
        ];
        foreach ($billing_fields as $billing_field => $billing_value ) {
          $shipping_value = $shipping_fields[$billing_field];
          if (!empty($shipping_value) && !empty($billing_value)) {
            if ($shipping_value != $billing_value) {
              $shipping_same_as_billing = 'no';
            }
          }
        }

        $info = [
          'date_created' => $order_data['date_created']->date('Y-m-d H:i:s'),
          'subtotal'=> $order->get_subtotal(),        
          'tax' => $order->get_total_tax(),
          'shipping'=>$order->get_shipping_total(),      
          'discount'=>$order->get_total_discount(),
          'total'=>$order_amount,
          'currency'=>$order->get_currency(),
          'quantity'=> $order->get_item_count(),
          'billing_email' => trim($order_data['billing']['email']),
          'billing_phone' => trim($order_data['billing']['phone']), 
          'shipping_city' => trim($order_data['shipping']['city']),
          'shipping_postcode' => trim($order_data['shipping']['postcode']),
          'shipping_country' => trim($order_data['shipping']['country']),
          'shipping_same_as_billing' => $shipping_same_as_billing
        ];

        if ($order->get_coupon_codes()) {
          $info['coupon'] = 1;
        }

        $info['products'] = [];
        // Get and Loop Over Order Items
        foreach ( $order->get_items() as $item_id => $item ) {        
          $product_id = $item->get_product_id();
          $product = wc_get_product( $product_id );
          $product_quantity = $item->get_quantity();     

          $product_entry = [
            'id' => $product_id,
            'name' => $item->get_name(),
            'quantity' => $product_quantity, 
            'subtotal' => $item->get_subtotal(),
            'tax' => $item->get_subtotal_tax()                   
          ];        

          if (!empty($tax)) {
            $product_entry['tax_class'] = $item->get_tax_class();          
          }

          $product_initial_price = (float) $product->get_regular_price();
          $product_sales_price = (float) $product->get_sale_price();
          $product_discount_price = ($product_initial_price - $product_sales_price);
          if ($product_discount_price > 0.01) {
            $discount_total = $product_discount_price * $product_quantity;
            $product_entry['discount'] = $this->format_amount($discount_total);
          }

          $categories = $product->get_categories(); 
          if (!empty($categories)) {
            if (is_array($categories)) {
              $product_entry['categories'] = implode(';', $categories);
            } else {
              $product_entry['categories'] = $categories;
            }
            $product_entry['categories'] = strip_tags($product_entry['categories']);
          }         
          
          $product_entry['product_url'] = get_permalink( $product_entry['id'] );

          $image_ref = get_post_thumbnail_id( $product_id );
          if (!empty( $image_ref )) {
            $image = wp_get_attachment_image_src( $image_ref, 'single-post-thumbnail' );
            if (!empty($image)) {
              $product_entry['image_url'] = $image[0];
            }
          }

          $meta = $item->get_meta_data();
          if (!empty($meta)) {
            if (is_array($meta)) {
              foreach ($meta as $entry) {
                $meta_data = $entry->get_data();
                if (!isset($product_entry['meta'])) $product_entry['meta'] = '';
                $product_entry['meta'] .= $meta_data['key'].':'.$meta_data['value'];
              }
            }
          }

          if ($product->has_weight()) {
            $product_entry['weight'] = $product->get_weight();
          }
          if ($product->get_downloadable()) {
            $product_entry['virtual'] = 1;
          }
          if ($product->get_featured()) {
            $product_entry['featured'] = 1;
          }

          /*
          $description = $product->get_description();
          $short_description = $product->get_short_description();
          if (!empty($short_description)) {
            $product_entry['description'] = $this->truncateDescription($short_description);
          } else if (!empty($description)) {
            $product_entry['description'] = $this->truncateDescription($description);
          }
          */

          $info['products'][] = $product_entry;
        }
      
      } catch ( Exception $e ) {
         return null;
      }

      return $info;
    }

    public function get_tbyb_flag($payment_method_id = null) {      
      if (empty($payment_method_id)) $payment_method_id = VIABILL_MONTHLY_PAYMENT_METHOD_ID;
      if ($payment_method_id == VIABILL_TRY_PAYMENT_METHOD_ID) {
         return 1;
      }
      return 0;
    }

    public function sanitizePhone($phone, $country_code = null) {
      if (empty($phone)) {
          return $phone;
      }
      if (empty($country_code)) {
          return $phone;
      }
      $clean_phone = str_replace(array('+','(',')','-',' '),'',$phone);
      if (strlen($clean_phone)<3) {
          return $phone;
      }
      $country_code = strtoupper($country_code);
      switch ($country_code) {
          case 'US':
          case 'USA': // +1
              $prefix = substr($clean_phone, 0, 1);
              if ($prefix == '1') {
                  $phone_number = substr($clean_phone, 1);
                  if (strlen($phone_number)==10) {
                      $phone = $phone_number;
                  }
              }                
              break;
          case 'DK': 
          case 'DNK': // +45
              $prefix = substr($clean_phone, 0, 2);
              if ($prefix == '45') {
                  $phone_number = substr($clean_phone, 2);
                  if (strlen($phone_number)==8) {
                      $phone = $phone_number;
                  }
              }
              break;
          case 'ES': 
          case 'ESP': // +34
              $prefix = substr($clean_phone, 0, 2);
              if ($prefix == '34') {
                  $phone_number = substr($clean_phone, 2);
                  if (strlen($phone_number)==9) {
                      $phone = $phone_number;
                  }
              }
              break;        
      }

      return $phone;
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