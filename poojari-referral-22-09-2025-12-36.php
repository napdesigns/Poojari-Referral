<?php
/*
Plugin Name: Poojari Referral Commission
Description: WooCommerce Poojari referral tracking with commissions, transactions, and dashboard.
Version: 1.9.12
Author: NAP Designs
Author URI: https://napdesigns.com
License: GPL2
Text Domain: poojari-referral
*/
if ( ! defined( 'ABSPATH' ) ) exit;

/* --- Activation guard: require WooCommerce --- */
register_activation_hook( __FILE__, function() {
    if ( ! class_exists( 'WooCommerce' ) ) {
        deactivate_plugins( plugin_basename( __FILE__ ) );
        wp_die( esc_html__( 'WooCommerce must be installed and active for the Poojari Referral Commission plugin to work.', 'poojari-referral' ) );
    }
    if ( class_exists( 'Poojari_Referral_Commission_V198_FULL' ) ) {
        Poojari_Referral_Commission_V198_FULL::on_activate();
    }
});

/* --- Admin notice if WooCommerce becomes inactive --- */
add_action( 'admin_notices', function() {
    if ( ! class_exists( 'WooCommerce' ) ) {
        echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Poojari Referral Commission', 'poojari-referral' ) . '</strong> — ' . esc_html__( 'WooCommerce is inactive. Features are disabled until WooCommerce is enabled.', 'poojari-referral' ) . '</p></div>';
    }
});

/* --- Load plugin only when WooCommerce is active --- */
add_action( 'plugins_loaded', function() {
    if ( class_exists( 'WooCommerce' ) ) {
        new Poojari_Referral_Commission_V198_FULL();
    }
});

class Poojari_Referral_Commission_V198_FULL {
    private $table_commissions;
    private $table_tx;

    public function __construct() {
        global $wpdb;
        $this->table_commissions = $wpdb->prefix . 'poojari_commissions';
        $this->table_tx = $wpdb->prefix . 'poojari_transactions';

        // Setup DB & role on activation handled during plugin activation.
        // Admin UI & assets
        add_action('admin_menu', array($this, 'admin_menu'));
        add_action('admin_enqueue_scripts', array($this, 'admin_assets'));
        // Load frontend CSS for Poojari Dashboard
        add_action('wp_enqueue_scripts', array($this, 'frontend_assets'));


        // User profile fields
        add_action('show_user_profile', array($this, 'user_profile_fields'));
        add_action('edit_user_profile', array($this, 'user_profile_fields'));
        add_action('personal_options_update', array($this, 'save_user_profile_fields'));
        add_action('edit_user_profile_update', array($this, 'save_user_profile_fields'));

        // Auto-setup when user becomes Poojari
        add_action('user_register', array($this, 'auto_setup_poojari'));
        add_action('set_user_role', array($this, 'auto_setup_poojari_on_role'), 10, 3);

        // Checkout referral capture
        add_action('woocommerce_after_order_notes', array($this, 'add_referral_checkout_field'));
        add_action('woocommerce_checkout_create_order', array($this, 'save_referral_checkout_field'), 20, 2);

        // Commission calculation on completed orders
        add_action('woocommerce_order_status_completed', array($this, 'calculate_commission'));
       
        // Commission calculation on completed orders
        add_action('woocommerce_order_status_completed', array($this, 'calculate_commission'));


       // Update commission if order details change
       add_action('woocommerce_update_order', array($this, 'update_commission_on_order_change'), 10, 1);

      // Delete commission if order is deleted
      add_action('before_delete_post', array($this, 'delete_commission_on_order_delete'), 10, 1);
 

        // Admin actions
        add_action('admin_post_prc_mark_paid', array($this, 'handle_mark_paid'));
        add_action('admin_post_prc_export_csv', array($this, 'handle_export_csv'));
        add_action('admin_post_prc_export_csv_single', array($this, 'handle_export_csv_single'));

        // Transactions admin
        add_action('admin_post_prc_add_tx', array($this, 'handle_add_transaction'));

        // Shortcode frontend dashboard for Poojaris
        add_shortcode('poojari_dashboard', array($this, 'shortcode_dashboard'));
        
        // Recalculate all commissions (admin bulk tool)
        add_action('admin_post_prc_recalc_all_commissions', array($this, 'handle_recalc_all_commissions'));
        add_action('admin_notices', array($this, 'show_recalc_notice'));


        //handling bank request
        add_action('admin_post_prc_request_bank_update', array($this, 'handle_bank_update_request'));
        add_action('admin_post_nopriv_prc_request_bank_update', array($this, 'handle_bank_update_request'));
        
        // Keep commissions synced with order lifecycle
        add_action('woocommerce_order_status_changed', array($this, 'update_commission_on_order_change'));
        add_action('woocommerce_order_refunded', array($this, 'update_commission_on_order_change'));
        add_action('woocommerce_order_status_cancelled', array($this, 'update_commission_on_order_change'));

}

 /* ================= Frontend Assets ================= */
public function frontend_assets() {
    wp_enqueue_style(
        'prc-front',
        plugins_url('assets-front.css', __FILE__),
        array(),
        '1.0'
    );

        
    }

    /* ================= Activation ================= */
    public static function on_activate() {
        global $wpdb;
        $table_commissions = $wpdb->prefix . 'poojari_commissions';
        $table_tx = $wpdb->prefix . 'poojari_transactions';
        $charset = $wpdb->get_charset_collate();
        $sql1 = "CREATE TABLE {$table_commissions} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            poojari_id BIGINT(20) UNSIGNED NOT NULL,
            order_id BIGINT(20) UNSIGNED NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'unpaid',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY poojari_id (poojari_id),
            KEY order_id (order_id)
        ) $charset;";
        $sql2 = "CREATE TABLE {$table_tx} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            poojari_id BIGINT(20) UNSIGNED NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'paid',
            reference VARCHAR(255) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY poojari_id (poojari_id)
        ) $charset;";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql1);
        dbDelta($sql2);

        // Ensure Poojari role inherits WooCommerce Customer capabilities
        if ( get_role('poojari') ) {
            remove_role('poojari');
        }
        $customer = get_role('customer');
        $caps = array('read' => true);
        if ($customer && is_array($customer->capabilities)) {
            $caps = array_merge($caps, $customer->capabilities);
        }
        add_role('poojari', 'Poojari', $caps);

        // Auto-create a Dashboard page if missing
        $page = get_page_by_path('poojari-dashboard');
        if ( ! $page ) {
            wp_insert_post(array(
                'post_title' => 'Poojari Dashboard',
                'post_name'  => 'poojari-dashboard',
                'post_content' => '[poojari_dashboard]',
                'post_status' => 'publish',
                'post_type' => 'page'
            ));
        }
        add_rewrite_endpoint('poojari-dashboard', EP_ROOT | EP_PAGES);
        flush_rewrite_rules();
    }

    /* ================= Admin Menu & Assets ================= */
    public function admin_menu() {
        add_menu_page(
            __('Poojari Commissions','poojari-referral'),
            __('Poojari Commissions','poojari-referral'),
            'manage_woocommerce',
            'poojari-commissions',
            array($this, 'admin_summary_page'),
            'dashicons-groups',
            56
        );
        add_submenu_page(
            'poojari-commissions',
            __('Email Settings','poojari-referral'),
            __('Email Settings','poojari-referral'),
            'manage_woocommerce',
            'poojari-email-settings',
            array($this, 'email_settings_page')
        );
        add_submenu_page(
            'poojari-commissions',
            __('Transactions','poojari-referral'),
            __('Transactions','poojari-referral'),
            'manage_woocommerce',
            'poojari-transactions',
            array($this, 'admin_transactions_page')
        );
        // Hidden details page
        add_submenu_page(
            null,
            __('Poojari Details','poojari-referral'),
            __('Poojari Details','poojari-referral'),
            'manage_woocommerce',
            'poojari-commissions-detail',
            array($this, 'admin_commission_details_page')
        );
    }

    public function admin_assets($hook) {
        if ( strpos($hook, 'poojari') === false ) return;
        wp_enqueue_style('prc-admin', plugins_url('assets-admin.css', __FILE__), array(), '1.7');
        wp_enqueue_script('prc-admin', plugins_url('assets-admin.js', __FILE__), array('jquery'), '1.7', true);
    }

    /* ================= User Profile Fields (incl. Bank) ================= */
    public function user_profile_fields($user) {
        $is_admin = current_user_can('manage_options');
        $roles = is_array($user->roles) ? $user->roles : array();
        $is_poojari = in_array('poojari', $roles, true);
        if ( ! $is_admin && ! $is_poojari ) return;

        $ref = get_user_meta($user->ID, 'poojari_referral_code', true);
        $pct = get_user_meta($user->ID, 'poojari_commission_percentage', true);
        if ($pct === '') $pct = 10;

        $bank = array(
            'acc_name' => get_user_meta($user->ID, 'poojari_bank_acc_name', true),
            'bank_name'=> get_user_meta($user->ID, 'poojari_bank_name', true),
            'acc_no'   => get_user_meta($user->ID, 'poojari_bank_acc_no', true),
            'ifsc'     => get_user_meta($user->ID, 'poojari_bank_ifsc', true),
            'upi'      => get_user_meta($user->ID, 'poojari_bank_upi', true),
        )
        ?>
        <h3><?php esc_html_e('Poojari Settings','poojari-referral'); ?></h3>
        <table class="form-table">
            <tr>
                <th><label for="poojari_referral_code"><?php esc_html_e('Referral Code','poojari-referral'); ?></label></th>
                <td>
                    <input type="text" name="poojari_referral_code" id="poojari_referral_code" value="<?php echo esc_attr($ref); ?>" class="regular-text" />
                    <p class="description"><?php esc_html_e('Sequential code like POJ001. Leave empty to auto-generate.','poojari-referral'); ?></p>
                </td>
            </tr>
            <tr>
                <th><label for="poojari_commission_percentage"><?php esc_html_e('Commission Percentage','poojari-referral'); ?></label></th>
                <td>
                    <input type="number" min="1" max="100" name="poojari_commission_percentage" id="poojari_commission_percentage" value="<?php echo esc_attr($pct); ?>" /> %
                    <p class="description"><?php esc_html_e('This Poojari\'s individual commission rate. Default is 10%.','poojari-referral'); ?></p>
                </td>
            </tr>
        </table>

        <h3><?php esc_html_e('Poojari Bank Details','poojari-referral'); ?></h3>
        <table class="form-table">
            <tr><th><label><?php esc_html_e('Account Holder Name','poojari-referral'); ?></label></th><td><input type="text" name="poojari_bank_acc_name" value="<?php echo esc_attr($bank['acc_name']); ?>" class="regular-text" /></td></tr>
            <tr><th><label><?php esc_html_e('Bank Name','poojari-referral'); ?></label></th><td><input type="text" name="poojari_bank_name" value="<?php echo esc_attr($bank['bank_name']); ?>" class="regular-text" /></td></tr>
            <tr><th><label><?php esc_html_e('Account Number','poojari-referral'); ?></label></th><td><input type="text" name="poojari_bank_acc_no" value="<?php echo esc_attr($bank['acc_no']); ?>" class="regular-text" /></td></tr>
            <tr><th><label><?php esc_html_e('IFSC / SWIFT','poojari-referral'); ?></label></th><td><input type="text" name="poojari_bank_ifsc" value="<?php echo esc_attr($bank['ifsc']); ?>" class="regular-text" /></td></tr>
            <tr><th><label><?php esc_html_e('UPI ID (optional)','poojari-referral'); ?></label></th><td><input type="text" name="poojari_bank_upi" value="<?php echo esc_attr($bank['upi']); ?>" class="regular-text" /></td></tr>
            <tr>
            <th><label for="poojari_bank_unlock"><?php esc_html_e('Unlock Bank Editing','poojari-referral'); ?></label></th>
            <td>
            <input type="checkbox" name="poojari_bank_unlock" value="1" <?php checked(get_user_meta($user->ID, 'poojari_bank_unlock', true), '1'); ?> />
            <p class="description"><?php esc_html_e('Allow this Poojari to edit bank details again on the dashboard. Once they save, it will lock automatically.','poojari-referral'); ?></p>
            </td>
            </tr>

        </table>
        <?php
    }
    public function save_user_profile_fields($user_id) {
        if ( ! current_user_can('edit_user', $user_id) ) return;
        if ( isset($_POST['poojari_referral_code']) ) {
            $code = sanitize_text_field($_POST['poojari_referral_code']);
            if ($code === '') $code = $this->generate_next_referral_code();
            update_user_meta($user_id, 'poojari_referral_code', $code);
        }
        if ( isset($_POST['poojari_commission_percentage']) ) {
            $pct = floatval($_POST['poojari_commission_percentage']);
            if ($pct <= 0 || $pct > 100) $pct = 10;
            update_user_meta($user_id, 'poojari_commission_percentage', $pct);
        }
        $fields = array('poojari_bank_acc_name','poojari_bank_name','poojari_bank_acc_no','poojari_bank_ifsc','poojari_bank_upi');
        foreach ($fields as $f) {
            if ( isset($_POST[$f]) ) update_user_meta($user_id, $f, sanitize_text_field($_POST[$f]));
        }
        // Save unlock flag
        if ( isset($_POST['poojari_bank_unlock']) && $_POST['poojari_bank_unlock'] === '1' ) {
            update_user_meta($user_id, 'poojari_bank_unlock', '1');
        } else {
            update_user_meta($user_id, 'poojari_bank_unlock', '0');
}

    }

    public function auto_setup_poojari($user_id) {
        $user = get_user_by('ID', $user_id);
        if ( ! $user ) return;
        if ( in_array('poojari', (array)$user->roles, true) ) {
            if ( ! get_user_meta($user_id, 'poojari_referral_code', true) ) {
                update_user_meta($user_id, 'poojari_referral_code', $this->generate_next_referral_code());
            }
            if ( get_user_meta($user_id, 'poojari_commission_percentage', true) === '' ) {
                update_user_meta($user_id, 'poojari_commission_percentage', 10);
            }
            $this->send_welcome_email($user);
        }
    }
    public function auto_setup_poojari_on_role($user_id, $role, $old_roles) {
        if ($role === 'poojari') $this->auto_setup_poojari($user_id);
    }
    private function generate_next_referral_code() {
        $users = get_users(array('meta_key'=>'poojari_referral_code','number'=>-1,'fields'=>array('ID')));
        $max = 0;
        foreach ($users as $u) {
            $c = get_user_meta($u->ID, 'poojari_referral_code', true);
            if ($c && preg_match('/^POJ(\d{3})$/', $c, $m)) {
                $n = intval($m[1]);
                if ($n > $max) $max = $n;
            }
        }
        $next = $max + 1;
        if ($next > 999) $next = 1;
        return 'POJ' . str_pad($next, 3, '0', STR_PAD_LEFT);
    }

    /* ================= Checkout Referral ================= */
    public function add_referral_checkout_field($checkout) {
        woocommerce_form_field('poojari_referral', array(
            'type'=>'text','class'=>array('form-row-wide'),
            'label'=>__('Poojari Referral Code (optional)','poojari-referral'),
            'placeholder'=>__('Enter referral code','poojari-referral'),
        ), $checkout->get_value('poojari_referral'));
    }
    public function save_referral_checkout_field($order, $data) {
        if ( isset($_POST['poojari_referral']) && ! empty($_POST['poojari_referral']) ) {
            $order->update_meta_data('_poojari_referral', sanitize_text_field($_POST['poojari_referral']));
        }
    }

    /* ================= Commission Handling ================= */

// Insert commission when order is completed
public function calculate_commission($order_id) {
    global $wpdb;
    $order = wc_get_order($order_id);
    if ( ! $order ) return;

    $ref = $order->get_meta('_poojari_referral');
    if ( empty($ref) ) return;

    $users = get_users(array(
        'meta_key'   => 'poojari_referral_code',
        'meta_value' => $ref,
        'number'     => 1
    ));
    if ( empty($users) ) return;

    $poojari = $users[0];
    $poojari_id = $poojari->ID;

    // Prevent duplicates
    $existing = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$this->table_commissions} WHERE order_id=%d AND poojari_id=%d LIMIT 1",
        $order_id, $poojari_id
    ));
    if ( $existing ) return;

    $pct = get_user_meta($poojari_id, 'poojari_commission_percentage', true);
    if ($pct === '' || $pct <= 0) $pct = 10;

    $total = (float) $order->get_total();
    if ($total <= 0) return;

    $commission = round($total * ($pct/100), 2);

    $wpdb->insert($this->table_commissions, array(
        'poojari_id' => $poojari_id,
        'order_id'   => $order_id,
        'amount'     => $commission,
        'status'     => 'unpaid',
        'created_at' => current_time('mysql', 1)
    ), array('%d','%d','%f','%s','%s'));

    $unpaid_total = $wpdb->get_var($wpdb->prepare(
        "SELECT IFNULL(SUM(amount),0) FROM {$this->table_commissions} WHERE poojari_id=%d AND status='unpaid'",
        $poojari_id
    ));

    $this->send_commission_earned_email($poojari, $order_id, $commission, $unpaid_total);
}

// Update commission if order total or details change
public function update_commission_on_order_change($order_id) {
    global $wpdb;

    $order = wc_get_order($order_id);
    if ( ! $order ) return;

    // Get referral code
    $ref = $order->get_meta('_poojari_referral');
    if ( empty($ref) ) return;

    // Get Poojari
    $users = get_users(array(
        'meta_key'   => 'poojari_referral_code',
        'meta_value' => $ref,
        'number'     => 1
    ));
    if ( empty($users) ) return;

    $poojari = $users[0];
    $poojari_id = $poojari->ID;

    // Commission percentage
    $pct = get_user_meta($poojari_id, 'poojari_commission_percentage', true);
    if ($pct === '' || $pct <= 0) $pct = 10;

    $total = (float) $order->get_total();
    $commission = round($total * ($pct/100), 2);

    // Determine commission status
    $status = 'unpaid';
    if ( $order->has_status('refunded') || $order->has_status('cancelled') ) {
        $status = 'refunded';
    } elseif ( $order->has_status('completed') || $order->has_status('processing') ) {
        $status = 'unpaid'; // stays unpaid until admin marks it as paid
    }

    // Check if commission exists
    $existing_id = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$this->table_commissions} WHERE order_id=%d AND poojari_id=%d",
        $order_id, $poojari_id
    ));

    if ($existing_id) {
        $wpdb->update(
            $this->table_commissions,
            array('amount'=>$commission, 'status'=>$status),
            array('id'=>$existing_id),
            array('%f','%s'),
            array('%d')
        );
    } else {
        $wpdb->insert(
            $this->table_commissions,
            array(
                'poojari_id'=>$poojari_id,
                'order_id'=>$order_id,
                'amount'=>$commission,
                'status'=>$status,
                'created_at'=>current_time('mysql',1)
            ),
            array('%d','%d','%f','%s','%s')
        );
    }
}



// Delete commission if order is deleted
public function delete_commission_on_order_delete($post_id) {
    global $wpdb;
    $post_type = get_post_type($post_id);
    if ($post_type !== 'shop_order') return;

    $wpdb->delete(
        $this->table_commissions,
        array('order_id'=>$post_id),
        array('%d')
    );
}


    /* ================= Summary Helpers ================= */
private function gather_rows($search='', $status='all') {
    global $wpdb;
    $args = array('role'=>'poojari');
    if ($search) {
        $args['search'] = '*'.esc_attr($search).'*';
        $args['search_columns'] = array('user_login','user_nicename','display_name');
    }
    $poojaris = get_users($args);
    $rows = array();
    $currency = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : 'Rs';

    foreach ($poojaris as $p) {
        $code = get_user_meta($p->ID, 'poojari_referral_code', true);
        $pct  = get_user_meta($p->ID, 'poojari_commission_percentage', true);
        if ($pct === '') $pct = 10;

        // Get all commissions for this poojari
        $all_commissions = $wpdb->get_results($wpdb->prepare(
            "SELECT id, order_id, amount, status FROM {$this->table_commissions} WHERE poojari_id=%d",
            $p->ID
        ));

        $earned_total    = 0;
        $paid_total      = 0;
        $unpaid_total    = 0;
        $refunded_total  = 0;
        $orders_count    = 0;
        $refunded_orders = 0;

        foreach ($all_commissions as $c) {
            $order = wc_get_order($c->order_id);

            // 🧹 Clean orphan commissions (order deleted)
            if (!$order) {
                $wpdb->delete($this->table_commissions, array('id' => $c->id), array('%d'));
                continue;
            }

            $earned_total += (float)$c->amount;

            if ($c->status === 'paid') {
                $paid_total += (float)$c->amount;
            } elseif ($c->status === 'unpaid') {
                $unpaid_total += (float)$c->amount;
            }

            $orders_count++;

            if ($order->get_status() === 'refunded' || $order->get_status() === 'cancelled') {
                $refunded_total  += (float)$c->amount;
                $refunded_orders++;
            }
        }

        $rows[] = array(
            'id'              => $p->ID,
            'name'            => $p->display_name,
            'code'            => $code,
            'pct'             => floatval($pct),
            'earned'          => $earned_total,
            'paid'            => $paid_total,
            'unpaid'          => $unpaid_total,
            'refunded'        => $refunded_total,
            'orders'          => $orders_count,
            'refunded_orders' => $refunded_orders,
            'currency'        => $currency
        );
    }

    return $rows;
}



    /* ================= Summary Page ================= */
    public function admin_summary_page() {
        if ( ! current_user_can('manage_woocommerce') ) wp_die('Insufficient permissions');
        $search = isset($_GET['s']) ? sanitize_text_field($_GET['s']) : '';
        $status = isset($_GET['status']) ? sanitize_key($_GET['status']) : 'all';
        if (!in_array($status, array('all','unpaid','paid'), true)) $status = 'all';

        $orderby = isset($_GET['orderby']) ? sanitize_key($_GET['orderby']) : 'name';
        $order   = isset($_GET['order']) ? strtolower(sanitize_key($_GET['order'])) : 'asc';
        if (!in_array($order, array('asc','desc'), true)) $order = 'asc';

        $rows = $this->gather_rows($search, $status);

        $keymap = array('name'=>'name','code'=>'code','pct'=>'pct','unpaid'=>'unpaid','paid'=>'paid','orders'=>'orders');
        $k = isset($keymap[$orderby]) ? $keymap[$orderby] : 'name';
        usort($rows, function($a,$b) use($k,$order){
            $va = $a[$k]; $vb = $b[$k];
            if ($va == $vb) return 0;
            $cmp = ($va < $vb) ? -1 : 1;
            return ($order === 'asc') ? $cmp : -$cmp;
        });

        $base_url = admin_url('admin.php?page=poojari-commissions');
        $qs = array('s'=>$search,'status'=>$status);
        $sort_link = function($col) use ($base_url,$qs,$orderby,$order){
            $new_order = ($orderby === $col && $order === 'asc') ? 'desc' : 'asc';
            $params = array_merge($qs, array('orderby'=>$col,'order'=>$new_order));
            return esc_url(add_query_arg($params, $base_url));
        };
        $export_url = wp_nonce_url(add_query_arg(array('action'=>'prc_export_csv','s'=>$search,'status'=>$status), admin_url('admin-post.php')), 'prc_export_csv');
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Poojari Commission Summary','poojari-referral'); ?></h1>
            
            <?php if ( isset($_GET['recalc_done']) ): ?>
    <div class="updated notice"><p>
        <?php echo esc_html($_GET['recalc_done']); ?> commissions recalculated successfully.
    </p></div>
<?php endif; ?>

<p>
    <a class="button button-secondary" href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=prc_recalc_all_commissions'), 'prc_recalc_all_commissions' ) ); ?>">
        <?php esc_html_e('Recalculate All Commissions','poojari-referral'); ?>
    </a>
</p>


            <form method="get" class="prc-filter-bar">
                <input type="hidden" name="page" value="poojari-commissions" />
                <input type="search" name="s" value="<?php echo esc_attr($search); ?>" class="prc-search-input" placeholder="<?php esc_attr_e('Search by name, username, or referral code...','poojari-referral'); ?>" />
                <select name="status">
                    <option value="all" <?php selected($status,'all'); ?>><?php esc_html_e('All','poojari-referral'); ?></option>
                    <option value="unpaid" <?php selected($status,'unpaid'); ?>><?php esc_html_e('Unpaid only','poojari-referral'); ?></option>
                    <option value="paid" <?php selected($status,'paid'); ?>><?php esc_html_e('Paid only','poojari-referral'); ?></option>
                </select>
                <?php submit_button(__('Filter','poojari-referral'), 'secondary', '', false); ?>
                <a class="button" href="<?php echo esc_url( admin_url('admin.php?page=poojari-commissions') ); ?>"><?php esc_html_e('Reset','poojari-referral'); ?></a>
                <a class="button button-primary" href="<?php echo esc_url($export_url); ?>"><?php esc_html_e('Export CSV (All)','poojari-referral'); ?></a>
            </form>

            <table class="widefat fixed striped" id="prc-results">
                <thead>
                    <tr>
                        <th><a href="<?php echo $sort_link('name'); ?>"><?php esc_html_e('Poojari','poojari-referral'); ?></a></th>
                        <th><a href="<?php echo $sort_link('code'); ?>"><?php esc_html_e('Referral Code','poojari-referral'); ?></a></th>
                        <th class="prc-col-pct"><a href="<?php echo $sort_link('pct'); ?>"><?php esc_html_e('Commission %','poojari-referral'); ?></a></th>
                        <th><a href="<?php echo $sort_link('unpaid'); ?>"><?php esc_html_e('Unpaid','poojari-referral'); ?></a></th>
                        <th><a href="<?php echo $sort_link('paid'); ?>"><?php esc_html_e('Paid','poojari-referral'); ?></a></th>
                        <th><a href="<?php echo $sort_link('orders'); ?>"><?php esc_html_e('Orders','poojari-referral'); ?></a></th>
                        <th><?php esc_html_e('Details','poojari-referral'); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($rows)): ?>
                    <tr><td colspan="8"><?php esc_html_e('No Poojaris found.','poojari-referral'); ?></td></tr>
                <?php else: foreach ($rows as $r): 
                    $detail_url = wp_nonce_url( admin_url('admin.php?page=poojari-commissions-detail&poojari_id='.$r['id']), 'prc_view_detail_'.$r['id'] );
                    $export_single = wp_nonce_url( admin_url('admin-post.php?action=prc_export_csv_single&poojari_id='.$r['id']), 'prc_export_csv_single_'.$r['id'] );
                    ?>
                    <tr>
                        <td><a href="<?php echo esc_url( admin_url('user-edit.php?user_id='.$r['id']) ); ?>"><?php echo esc_html($r['name']); ?></a></td>
                        <td><?php echo esc_html($r['code']); ?></td>
                        <td class="prc-col-pct"><?php echo esc_html( number_format( $r['pct'], 2 ) ).'%'; ?></td>
                        <td><?php echo esc_html($r['currency'].' '.number_format($r['unpaid'],2)); ?></td>
                        <td><?php echo esc_html($r['currency'].' '.number_format($r['paid'],2)); ?></td>
                        <td><?php echo esc_html($r['orders']); ?></td>
                        <td>
                            <a class="button" href="<?php echo esc_url($detail_url); ?>"><?php esc_html_e('View Details','poojari-referral'); ?></a>
                            <a class="button" href="<?php echo esc_url($export_single); ?>"><?php esc_html_e('Export CSV','poojari-referral'); ?></a>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
            <p class="description" style="margin-top:8px;opacity:.6"><?php esc_html_e('Plugin version:','poojari-referral'); ?> 1.9.12</p>
        </div>
        <?php
    }

  /* ================= Admin: Commission Details Per Poojari ================= */
public function admin_commission_details_page() {
    if ( ! current_user_can('manage_woocommerce') ) wp_die('Insufficient permissions');
    $poojari_id = isset($_GET['poojari_id']) ? intval($_GET['poojari_id']) : 0;
    if ( ! $poojari_id || ! wp_verify_nonce($_GET['_wpnonce'] ?? '', 'prc_view_detail_'.$poojari_id) ) wp_die('Invalid request');
    $poo = get_user_by('ID', $poojari_id);
    if ( ! $poo ) wp_die('Poojari not found');

    global $wpdb;
    $rows = $wpdb->get_results( $wpdb->prepare("SELECT * FROM {$this->table_commissions} WHERE poojari_id=%d ORDER BY created_at DESC", $poojari_id));
    $currency = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : 'Rs';
    $export_single = wp_nonce_url( admin_url('admin-post.php?action=prc_export_csv_single&poojari_id='.$poojari_id), 'prc_export_csv_single_'.$poojari_id );
    ?>
    <div class="wrap">
        <h1><?php echo esc_html( sprintf(__('Commissions for %s','poojari-referral'), $poo->display_name) ); ?></h1>
    <?php
    // === Summary after user name ===
    $summary = $this->gather_rows($poo->user_login);
    foreach ($summary as $row) {
        if ($row['id'] == $poojari_id) {
            echo '<div style="margin:15px 0;">';
            echo '<h2>'.esc_html__('Summary','poojari-referral').'</h2>';
            echo '<table class="widefat striped" style="max-width:600px">';
            echo '<tr><th>Total Commissions Earned</th><td>'.$row['currency'].' '.number_format($row['earned'],2).'</td></tr>';
            echo '<tr><th>Total Orders with Commissions</th><td>'.$row['orders'].'</td></tr>';
            echo '<tr><th>Total Refunded Orders with Commissions</th><td>'.$row['refunded_orders'].'</td></tr>';
            echo '<tr><th>Total Commissions Paid</th><td>'.$row['currency'].' '.number_format($row['paid'],2).'</td></tr>';
            echo '<tr><th>Refunded Commissions</th><td>'.$row['currency'].' '.number_format($row['refunded'],2).'</td></tr>';
            echo '<tr><th>Total Commissions To Be Paid</th><td>'.$row['currency'].' '.number_format($row['unpaid'] - $row['refunded'],2).'</td></tr>';
            echo '</table>';
            echo '</div>';
        }
    }
    ?>

        <p><a class="button" href="<?php echo esc_url( admin_url('admin.php?page=poojari-commissions') ); ?>">&larr; <?php esc_html_e('Back to Summary','poojari-referral'); ?></a>
           <a class="button button-primary" href="<?php echo esc_url($export_single); ?>"><?php esc_html_e('Export CSV (This Poojari)','poojari-referral'); ?></a></p>

        <table class="widefat fixed striped">
            <thead><tr>
                <th><?php esc_html_e('Date','poojari-referral'); ?></th>
                <th><?php esc_html_e('Order ID','poojari-referral'); ?></th>
                <th><?php esc_html_e('Customer','poojari-referral'); ?></th>
                <th><?php esc_html_e('Commission','poojari-referral'); ?></th>
                <th><?php esc_html_e('Status','poojari-referral'); ?></th>
                <th><?php esc_html_e('Actions','poojari-referral'); ?></th>
            </tr></thead>
            <tbody>
            <?php if (empty($rows)): ?>
                <tr><td colspan="6"><?php esc_html_e('No commissions found.','poojari-referral'); ?></td></tr>
            <?php else: foreach ($rows as $r):
                $order = wc_get_order($r->order_id);
                $cust = $order ? trim($order->get_billing_first_name().' '.$order->get_billing_last_name()) : '';
                $email= $order ? $order->get_billing_email() : '';
                $order_url = $order ? admin_url('post.php?post='.$r->order_id.'&action=edit') : '#';
            ?>
                <tr>
                    <td><?php echo esc_html($r->created_at); ?></td>
                    <td><a href="<?php echo esc_url($order_url); ?>">#<?php echo esc_html($r->order_id); ?></a></td>
                    <td><?php echo esc_html($cust . ($email ? ' ('.$email.')' : '')); ?></td>
                    <td><?php echo esc_html($currency.' '.number_format((float)$r->amount,2)); ?></td>
                    <td><?php echo esc_html(ucfirst($r->status)); ?></td>
                    <td>
                        <?php if ($r->status === 'unpaid'): ?>
                            <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>" class="prc-inline-form">
                                <?php wp_nonce_field('prc_mark_paid_'.$poojari_id); ?>
                                <input type="hidden" name="action" value="prc_mark_paid" />
                                <input type="hidden" name="poojari_id" value="<?php echo esc_attr($poojari_id); ?>" />
                                <?php submit_button(__('Mark Paid','poojari-referral'), 'primary small', '', false); ?>
                            </form>

                        <?php elseif ($r->status === 'refunded'): ?>
                            <span style="color:#a00;font-weight:bold;"><?php esc_html_e('Refunded','poojari-referral'); ?></span>
                            <?php if ($r->amount > 0): ?>
                                <span style="color:#666;"><?php esc_html_e('Will be deducted','poojari-referral'); ?></span>
                            <?php endif; ?>

                        <?php elseif ($r->status === 'paid'): ?>
                            <span style="color:green;font-weight:bold;"><?php esc_html_e('Paid','poojari-referral'); ?></span>

                        <?php else: ?>
                            <span class="dashicons dashicons-yes" title="<?php esc_attr_e('Processed','poojari-referral'); ?>"></span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <?php
}



    /* ================= Actions: Mark Paid ================= */
public function handle_mark_paid() {
    if ( ! current_user_can('manage_woocommerce') ) wp_die('Insufficient permissions');

    $poojari_id = isset($_POST['poojari_id']) ? intval($_POST['poojari_id']) : 0;
    if ( ! $poojari_id ) wp_die('Missing Poojari ID');
    if ( ! wp_verify_nonce($_POST['_wpnonce'] ?? '', 'prc_mark_paid_'.$poojari_id) ) wp_die('Invalid nonce');

    global $wpdb;

    // Get unpaid commissions
    $unpaid = (float) $wpdb->get_var($wpdb->prepare("
        SELECT IFNULL(SUM(amount),0) 
        FROM {$this->table_commissions} 
        WHERE poojari_id=%d AND status='unpaid'
    ", $poojari_id));

    // Get refunded commissions that were already paid (so we deduct them)
    $refunded = (float) $wpdb->get_var($wpdb->prepare("
        SELECT IFNULL(SUM(amount),0) 
        FROM {$this->table_commissions} 
        WHERE poojari_id=%d AND status='refunded'
    ", $poojari_id));

    // Final payout = unpaid - refunded
    $payout = max(0, $unpaid - $refunded);

    if ($payout > 0) {
        // Mark unpaid as paid
        $wpdb->update(
            $this->table_commissions,
            array('status' => 'paid'),
            array('poojari_id' => $poojari_id, 'status' => 'unpaid'),
            array('%s'),
            array('%d','%s')
        );

        // Record transaction
        $wpdb->insert($this->table_tx, array(
            'poojari_id' => $poojari_id,
            'amount'     => $payout,
            'status'     => 'paid',
            'reference'  => 'Bulk payout (Mark Paid)',
            'created_at' => current_time('mysql', 1)
        ), array('%d','%f','%s','%s','%s'));

        // Send email
        $poojari = get_user_by('ID', $poojari_id);
        if ($poojari) {
            $this->send_commission_paid_email($poojari, $payout);
        }
    }

    wp_redirect( admin_url('admin.php?page=poojari-commissions&paid_done=1') );
    exit;
}


    /* ================= CSV Export (All & Single) ================= */
    public function handle_export_csv() {
        if ( ! current_user_can('manage_woocommerce') ) wp_die('Permission denied');
        if ( ! wp_verify_nonce($_GET['_wpnonce'] ?? '', 'prc_export_csv') ) wp_die('Invalid request');
        $search = isset($_GET['s']) ? sanitize_text_field($_GET['s']) : '';
        $status = isset($_GET['status']) ? sanitize_key($_GET['status']) : 'all';
        if (!in_array($status, array('all','unpaid','paid'), true)) $status = 'all';

        $rows = $this->gather_rows($search, $status);
        $currency = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : 'Rs';

        $filename = 'poojari-commissions-'.date('Y-m-d').'.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename='.$filename);
        $out = fopen('php://output', 'w');

        fputcsv($out, array('=== Poojari Summary (Filtered) ==='));
        fputcsv($out, array('Poojari','Referral Code','Commission %','Unpaid Total','Paid Total','Orders'));
        foreach ($rows as $r) {
            fputcsv($out, array(
                $r['name'], $r['code'], $r['pct'],
                $currency.' '.number_format($r['unpaid'],2),
                $currency.' '.number_format($r['paid'],2),
                $r['orders']
            ));
        }

        global $wpdb;
        fputcsv($out, array(''));
        fputcsv($out, array('=== Raw Commissions (All) ==='));
        fputcsv($out, array('Poojari','Referral Code','Commission %','Order ID','Order Total','Commission Amount','Status','Customer Name','Customer Email','Created At'));
        $all = $wpdb->get_results("SELECT id, poojari_id, order_id, amount, status, created_at FROM {$this->table_commissions} ORDER BY id DESC");
        foreach ($all as $r) {
            $poo = get_user_by('ID', $r->poojari_id);
            if ( ! $poo ) continue;
            $code = get_user_meta($r->poojari_id, 'poojari_referral_code', true);
            $pct  = get_user_meta($r->poojari_id, 'poojari_commission_percentage', true); if ($pct==='') $pct=10;
            $order = wc_get_order($r->order_id);
            $order_total = $order ? (float)$order->get_total() : 0;
            $customer_name = $order ? trim($order->get_billing_first_name().' '.$order->get_billing_last_name()) : '';
            $customer_email= $order ? $order->get_billing_email() : '';
            fputcsv($out, array(
                $poo->display_name, $code, $pct, $r->order_id,
                $currency.' '.number_format($order_total,2),
                $currency.' '.number_format((float)$r->amount,2),
                $r->status, $customer_name, $customer_email, $r->created_at
            ));
        }
        fclose($out);
        exit;
    }
    public function handle_export_csv_single() {
        if ( ! current_user_can('manage_woocommerce') ) wp_die('Permission denied');
        $poojari_id = isset($_GET['poojari_id']) ? intval($_GET['poojari_id']) : 0;
        if ( ! $poojari_id || ! wp_verify_nonce($_GET['_wpnonce'] ?? '', 'prc_export_csv_single_'.$poojari_id) ) wp_die('Invalid request');

        $poo = get_user_by('ID', $poojari_id);
        if ( ! $poo ) wp_die('Poojari not found');
        $currency = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : 'Rs';

        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT order_id, amount, status, created_at FROM {$this->table_commissions} WHERE poojari_id=%d ORDER BY id DESC", $poojari_id));

        $filename = 'poojari-'.$poojari_id.'-commissions-'.date('Y-m-d').'.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename='.$filename);
        $out = fopen('php://output', 'w');

        fputcsv($out, array('Poojari', $poo->display_name));
        fputcsv($out, array('Order ID','Customer','Customer Email','Order Total','Commission Amount','Status','Date'));
        foreach ($rows as $r) {
            $order = wc_get_order($r->order_id);
            $order_total = $order ? (float)$order->get_total() : 0;
            $customer_name = $order ? trim($order->get_billing_first_name().' '.$order->get_billing_last_name()) : '';
            $customer_email= $order ? $order->get_billing_email() : '';
            fputcsv($out, array(
                $r->order_id,
                $customer_name,
                $customer_email,
                $currency.' '.number_format($order_total,2),
                $currency.' '.number_format((float)$r->amount,2),
                $r->status,
                $r->created_at
            ));
        }
        fclose($out);
        exit;
    }

// Handle the "Recalculate All Commissions" button
public function handle_recalc_all_commissions() {
    // Check permissions
    if ( ! current_user_can('manage_woocommerce') ) {
        wp_die(__('You are not allowed to access this page.'));
    }

    // Verify nonce
    check_admin_referer('prc_recalc_all_commissions');

    global $wpdb;

    // Clear existing commissions
    $wpdb->query("TRUNCATE TABLE {$this->table_commissions}");

    // Get all orders
    $orders = wc_get_orders(array(
        'limit' => -1,
        'status' => array('completed','processing','refunded','cancelled')
    ));

    foreach ( $orders as $order ) {
        $this->update_commission_on_order_change($order->get_id());
    }

    // Redirect back with success flag
    wp_safe_redirect(admin_url('admin.php?page=poojari-commissions&recalc_done=1'));
    exit;
}

// Admin Notice for recalc commissions
public function show_recalc_notice() {
    if ( isset($_GET['recalc_done']) && $_GET['recalc_done'] == 1 ) {
        echo '<div class="notice notice-success is-dismissible"><p>' . __('All commissions have been recalculated successfully.', 'poojari-referral') . '</p></div>';
    }
}


    /* ================= Transactions Admin ================= */
    public function handle_add_transaction() {
        if ( ! current_user_can('manage_woocommerce') ) wp_die('Insufficient permissions');
        check_admin_referer('prc_add_tx');
        $poojari_id = intval($_POST['poojari_id'] ?? 0);
        $amount = floatval($_POST['amount'] ?? 0);
        $status = sanitize_text_field($_POST['status'] ?? 'paid');
        $reference = sanitize_text_field($_POST['reference'] ?? '');
        if ($poojari_id && $amount > 0) {
            global $wpdb;
            $wpdb->insert($this->table_tx, array(
                'poojari_id'=>$poojari_id,'amount'=>$amount,'status'=>$status,'reference'=>$reference,'created_at'=>current_time('mysql',1)
            ), array('%d','%f','%s','%s','%s'));
        }
        wp_redirect( admin_url('admin.php?page=poojari-transactions') );
        exit;
    }
    public function admin_transactions_page() {
        if ( ! current_user_can('manage_woocommerce') ) wp_die('Insufficient permissions');
        global $wpdb;
        $rows = $wpdb->get_results("SELECT id, poojari_id, amount, status, reference, created_at FROM {$this->table_tx} ORDER BY id DESC LIMIT 200");
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Poojari Transactions','poojari-referral'); ?></h1>
            <form method="post" style="margin:12px 0;display:flex;gap:8px;align-items:flex-end;">
                <?php wp_nonce_field('prc_add_tx'); ?>
                <p>
                    <label><?php esc_html_e('Poojari','poojari-referral'); ?><br/>
                    <select name="poojari_id">
                        <?php foreach ( get_users(array('role'=>'poojari','fields'=>array('ID','display_name'))) as $u ): ?>
                            <option value="<?php echo esc_attr($u->ID); ?>"><?php echo esc_html($u->display_name.' (#'.$u->ID.')'); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                </p>
                <p><label><?php esc_html_e('Amount','poojari-referral'); ?><br/><input type="number" step="0.01" min="0" name="amount" required></label></p>
                <p><label><?php esc_html_e('Status','poojari-referral'); ?><br/>
                    <select name="status">
                        <option value="paid">Paid</option>
                        <option value="pending">Pending</option>
                        <option value="failed">Failed</option>
                    </select></label>
                </p>
                <p style="flex:1"><label><?php esc_html_e('Reference / Notes','poojari-referral'); ?><br/><input type="text" name="reference" class="regular-text" style="width:100%"></label></p>
                <p><button class="button button-primary" formaction="<?php echo esc_url( admin_url('admin-post.php?action=prc_add_tx') ); ?>"><?php esc_html_e('Add Transaction','poojari-referral'); ?></button></p>
            </form>

            <table class="widefat fixed striped">
                <thead><tr>
                    <th><?php esc_html_e('ID','poojari-referral'); ?></th>
                    <th><?php esc_html_e('Poojari','poojari-referral'); ?></th>
                    <th><?php esc_html_e('Amount','poojari-referral'); ?></th>
                    <th><?php esc_html_e('Status','poojari-referral'); ?></th>
                    <th><?php esc_html_e('Reference','poojari-referral'); ?></th>
                    <th><?php esc_html_e('Date','poojari-referral'); ?></th>
                </tr></thead>
                <tbody>
                <?php if (empty($rows)): ?>
                    <tr><td colspan="6"><?php esc_html_e('No transactions yet.','poojari-referral'); ?></td></tr>
                <?php else: foreach ($rows as $r):
                    $poo = get_user_by('ID', $r->poojari_id);
                ?>
                    <tr>
                        <td><?php echo esc_html($r->id); ?></td>
                        <td><a href="<?php echo esc_url( admin_url('user-edit.php?user_id='.$r->poojari_id) ); ?>"><?php echo esc_html($poo ? $poo->display_name : ('#'.$r->poojari_id)); ?></a></td>
                        <td><?php echo esc_html( (function_exists('get_woocommerce_currency_symbol')?get_woocommerce_currency_symbol():'Rs').' '.number_format((float)$r->amount,2) ); ?></td>
                        <td><?php echo esc_html(ucfirst($r->status)); ?></td>
                        <td><?php echo esc_html($r->reference); ?></td>
                        <td><?php echo esc_html($r->created_at); ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    /* ================= Emails ================= */
    private function send_commission_earned_email($poojari, $order_id, $commission, $unpaid_total) {
        $subject = get_option('prc_email_earned_subject', 'You earned a commission on Order #{order_id}');
        $body    = get_option('prc_email_earned_body',   "Hi {poojari_name},\n\nYou earned a commission of {commission_amount} for Order #{order_id}.\nYour current unpaid total is {unpaid_total}.\n\nThanks,\n{site_name}");
        $currency = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : 'Rs';
        $repl = array(
            '{poojari_name}'      => $poojari->display_name,
            '{order_id}'          => $order_id,
            '{commission_amount}' => $currency.' '.number_format((float)$commission,2),
            '{unpaid_total}'      => $currency.' '.number_format((float)$unpaid_total,2),
            '{paid_amount}'       => '',
            '{referral_code}'     => get_user_meta($poojari->ID, 'poojari_referral_code', true),
            '{commission_percentage}' => get_user_meta($poojari->ID, 'poojari_commission_percentage', true) ?: 10,
            '{site_name}'         => get_bloginfo('name')
        );
        wp_mail($poojari->user_email, strtr($subject,$repl), strtr($body,$repl), array('Content-Type: text/plain; charset=UTF-8'));
    }
    private function send_commission_paid_email($poojari, $paid_amount) {
        $subject = get_option('prc_email_paid_subject', 'Your commission has been paid');
        $body    = get_option('prc_email_paid_body',    "Hi {poojari_name},\n\nYour unpaid commission has been marked as PAID.\nAmount Paid: {paid_amount}\n\nThanks,\n{site_name}");
        $currency = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : 'Rs';
        $repl = array(
            '{poojari_name}'      => $poojari->display_name,
            '{paid_amount}'       => $currency.' '.number_format((float)$paid_amount,2),
            '{order_id}'          => '',
            '{commission_amount}' => '',
            '{unpaid_total}'      => '',
            '{referral_code}'     => get_user_meta($poojari->ID, 'poojari_referral_code', true),
            '{commission_percentage}' => get_user_meta($poojari->ID, 'poojari_commission_percentage', true) ?: 10,
            '{site_name}'         => get_bloginfo('name')
        );
        wp_mail($poojari->user_email, strtr($subject,$repl), strtr($body,$repl), array('Content-Type: text/plain; charset=UTF-8'));
    }
    private function send_welcome_email($poojari) {
        $subject = get_option('prc_email_welcome_subject','Welcome to {site_name}, {poojari_name}!');
        $body    = get_option('prc_email_welcome_body',   "Hi {poojari_name},\n\nWelcome to {site_name}!\nYour referral code is {referral_code}.\nYou will earn {commission_percentage}% commission on every successful referral.\n\nThanks,\n{site_name}");
        $repl = array(
            '{poojari_name}'      => $poojari->display_name,
            '{order_id}'          => '',
            '{commission_amount}' => '',
            '{unpaid_total}'      => '',
            '{paid_amount}'       => '',
            '{referral_code}'     => get_user_meta($poojari->ID, 'poojari_referral_code', true),
            '{commission_percentage}' => get_user_meta($poojari->ID, 'poojari_commission_percentage', true) ?: 10,
            '{site_name}'         => get_bloginfo('name')
        );
        wp_mail($poojari->user_email, strtr($subject,$repl), strtr($body,$repl), array('Content-Type: text/plain; charset=UTF-8'));
    }

    /* ================= Email Settings Page ================= */
    public function email_settings_page() {
        if ( ! current_user_can('manage_woocommerce') ) wp_die('Insufficient permissions');
        $tabs = array('earned'=>'Unpaid Commission (Earned)','paid'=>'Paid Commission','welcome'=>'Welcome Email');
        $active = isset($_GET['tab']) && isset($tabs[$_GET['tab']]) ? sanitize_key($_GET['tab']) : 'earned';
        $opts = array(
            'earned_subject'  => get_option('prc_email_earned_subject','You earned a commission on Order #{order_id}'),
            'earned_body'     => get_option('prc_email_earned_body',  "Hi {poojari_name},\n\nYou earned a commission of {commission_amount} for Order #{order_id}.\nYour current unpaid total is {unpaid_total}.\n\nThanks,\n{site_name}"),
            'paid_subject'    => get_option('prc_email_paid_subject',  'Your commission has been paid'),
            'paid_body'       => get_option('prc_email_paid_body',     "Hi {poojari_name},\n\nYour unpaid commission has been marked as PAID.\nAmount Paid: {paid_amount}\n\nThanks,\n{site_name}"),
            'welcome_subject' => get_option('prc_email_welcome_subject','Welcome to {site_name}, {poojari_name}!'),
            'welcome_body'    => get_option('prc_email_welcome_body',  "Hi {poojari_name},\n\nWelcome to {site_name}!\nYour referral code is {referral_code}.\nYou will earn {commission_percentage}% commission on every successful referral.\n\nThanks,\n{site_name}")
        );
        $shortcodes = array('{poojari_name}','{order_id}','{commission_amount}','{unpaid_total}','{paid_amount}','{referral_code}','{commission_percentage}','{site_name}');
        ?>
        <div class="wrap prc-email-settings">
            <h1><?php esc_html_e('Email Settings','poojari-referral'); ?></h1>
            <h2 class="nav-tab-wrapper">
                <?php foreach ($tabs as $k=>$label): ?>
                    <a class="nav-tab <?php echo $active===$k?'nav-tab-active':''; ?>" href="<?php echo esc_url( admin_url('admin.php?page=poojari-email-settings&tab='.$k) ); ?>"><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </h2>
            <div class="prc-email-grid">
                <div class="prc-email-form">
                    <form method="post">
                        <?php wp_nonce_field('prc_save_email_'.$active); ?>
                        <?php if ($active==='earned'): ?>
                            <table class="form-table">
                                <tr><th><?php esc_html_e('Subject','poojari-referral'); ?></th><td><input type="text" class="regular-text" name="subject" value="<?php echo esc_attr($opts['earned_subject']); ?>"></td></tr>
                                <tr><th><?php esc_html_e('Body','poojari-referral'); ?></th><td><textarea name="body" rows="10" cols="60"><?php echo esc_textarea($opts['earned_body']); ?></textarea></td></tr>
                            </table>
                        <?php elseif ($active==='paid'): ?>
                            <table class="form-table">
                                <tr><th><?php esc_html_e('Subject','poojari-referral'); ?></th><td><input type="text" class="regular-text" name="subject" value="<?php echo esc_attr($opts['paid_subject']); ?>"></td></tr>
                                <tr><th><?php esc_html_e('Body','poojari-referral'); ?></th><td><textarea name="body" rows="10" cols="60"><?php echo esc_textarea($opts['paid_body']); ?></textarea></td></tr>
                            </table>
                        <?php else: ?>
                            <table class="form-table">
                                <tr><th><?php esc_html_e('Subject','poojari-referral'); ?></th><td><input type="text" class="regular-text" name="subject" value="<?php echo esc_attr($opts['welcome_subject']); ?>"></td></tr>
                                <tr><th><?php esc_html_e('Body','poojari-referral'); ?></th><td><textarea name="body" rows="10" cols="60"><?php echo esc_textarea($opts['welcome_body']); ?></textarea></td></tr>
                            </table>
                        <?php endif; ?>
                        <p>
                            <button class="button button-primary" name="save_template" value="1"><?php esc_html_e('Save Changes','poojari-referral'); ?></button>
                            <button class="button" name="send_test" value="1"><?php esc_html_e('Send Test Email','poojari-referral'); ?></button>
                        </p>
                    </form>
                    <?php
                    if ( isset($_POST['save_template']) && isset($_POST['_wpnonce']) && wp_verify_nonce($_POST['_wpnonce'], 'prc_save_email_'.$active) ) {
                        $sub = sanitize_text_field($_POST['subject'] ?? '');
                        $body= wp_kses_post($_POST['body'] ?? '');
                        if ($active==='earned'){ update_option('prc_email_earned_subject',$sub); update_option('prc_email_earned_body',$body); }
                        elseif ($active==='paid'){ update_option('prc_email_paid_subject',$sub); update_option('prc_email_paid_body',$body); }
                        else { update_option('prc_email_welcome_subject',$sub); update_option('prc_email_welcome_body',$body); }
                        echo '<div class="updated notice"><p>'.esc_html__('Template saved.','poojari-referral').'</p></div>';
                    }
                    if ( isset($_POST['send_test']) && isset($_POST['_wpnonce']) && wp_verify_nonce($_POST['_wpnonce'], 'prc_save_email_'.$active) ) {
                        $admin_email = get_option('admin_email');
                        $fake = (object)['display_name'=>'Test Poojari','user_email'=>$admin_email,'ID'=>0];
                        if ($active==='earned'){
                            $this->send_commission_earned_email($fake, 1234, 120.50, 350.75);
                        } elseif ($active==='paid'){
                            $this->send_commission_paid_email($fake, 500.00);
                        } else {
                            $this->send_welcome_email($fake);
                        }
                        echo '<div class="updated notice"><p>'.sprintf(esc_html__('Test email sent to %s.','poojari-referral'), esc_html($admin_email)).'</p></div>';
                    }
                    ?>
                </div>
                <div class="prc-shortcodes">
                    <h3><?php esc_html_e('Shortcodes','poojari-referral'); ?></h3>
                    <ul>
                        <?php foreach ($shortcodes as $sc): ?>
                            <li><code><?php echo esc_html($sc); ?></code> <button class="button prc-copy" data-copy="<?php echo esc_attr($sc); ?>"><?php esc_html_e('Copy','poojari-referral'); ?></button></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>
        <?php
    }

    /* ================= Frontend: Poojari Dashboard Shortcode ================= */
    public function shortcode_dashboard($atts, $content='') {
        if ( ! is_user_logged_in() ) return '<p>'.esc_html__('Please log in to view this page.','poojari-referral').'</p>';
        $u = wp_get_current_user();
        if ( ! in_array('poojari', (array)$u->roles, true) ) return '<p>'.esc_html__('This page is only for Poojari users.','poojari-referral').'</p>';

        $tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'commissions';
        $tabs = array(
            'commissions' => __('My Commissions','poojari-referral'),
            'transactions'=> __('My Transactions','poojari-referral'),
            'bank'        => __('My Bank Details','poojari-referral'),
        );

        ob_start(); ?>
        <div class="poojari-dashboard">
            <h2><?php esc_html_e('Poojari Dashboard','poojari-referral'); ?></h2>
            <nav class="nav-tab-wrapper">
                <?php foreach ($tabs as $k=>$label): ?>
                    <a class="nav-tab <?php echo $tab===$k?'nav-tab-active':''; ?>" href="<?php echo esc_url( add_query_arg('tab',$k,get_permalink()) ); ?>"><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>

            <div class="poojari-tab-content">
                <?php if ($tab==='commissions'): $this->render_commissions_table_front($u->ID); ?>
                <?php elseif ($tab==='transactions'): $this->render_transactions_table_front($u->ID); ?>
                <?php else: $this->render_bank_form_front($u->ID); endif; ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }
    private function render_commissions_table_front($poojari_id){
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT order_id, amount, status, created_at FROM {$this->table_commissions} WHERE poojari_id=%d ORDER BY id DESC LIMIT 200", $poojari_id));
        $currency = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : 'Rs';
        echo '<table class="shop_table shop_table_responsive"><thead><tr><th>Date</th><th>Order</th><th>Customer</th><th>Commission</th><th>Status</th></tr></thead><tbody>';
        if (empty($rows)) {
            echo '<tr><td colspan="5">'.esc_html__('No commissions yet.','poojari-referral').'</td></tr>';
        } else {
            foreach ($rows as $r) {
                $order = wc_get_order($r->order_id);
                $cust = $order ? trim($order->get_billing_first_name().' '.$order->get_billing_last_name()) : '';
                $email= $order ? $order->get_billing_email() : '';
                $url = $order ? wc_get_endpoint_url( 'view-order', $r->order_id, wc_get_page_permalink( 'myaccount' ) ) : '#';
                echo '<tr>';
                echo '<td>'.esc_html($r->created_at).'</td>';
                echo '<td><a href="'.esc_url($url).'">#'.esc_html($r->order_id).'</a></td>';
                echo '<td>'.esc_html($cust.($email?' ('.$email.')':'' ) ).'</td>';
                echo '<td>'.esc_html($currency.' '.number_format((float)$r->amount,2)).'</td>';
                echo '<td>'.esc_html(ucfirst($r->status)).'</td>';
                echo '</tr>';
            }
        }
        echo '</tbody></table>';
    }
    private function render_transactions_table_front($poojari_id){
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, amount, status, reference, created_at FROM {$this->table_tx} WHERE poojari_id=%d ORDER BY id DESC LIMIT 200", $poojari_id));
        $currency = function_exists('get_woocommerce_currency_symbol') ? get_woocommerce_currency_symbol() : 'Rs';
        echo '<table class="shop_table shop_table_responsive"><thead><tr><th>ID</th><th>Amount</th><th>Status</th><th>Reference</th><th>Date</th></tr></thead><tbody>';
        if (empty($rows)) {
            echo '<tr><td colspan="5">'.esc_html__('No transactions yet.','poojari-referral').'</td></tr>';
        } else {
            foreach ($rows as $r) {
                echo '<tr>';
                echo '<td>'.esc_html($r->id).'</td>';
                echo '<td>'.esc_html($currency.' '.number_format((float)$r->amount,2)).'</td>';
                echo '<td>'.esc_html(ucfirst($r->status)).'</td>';
                echo '<td>'.esc_html($r->reference).'</td>';
                echo '<td>'.esc_html($r->created_at).'</td>';
                echo '</tr>';
            }
        }
        echo '</tbody></table>';
    }
  /* ================= Frontend: Bank Details ================= */
private function render_bank_form_front($poojari_id){
    $fields = array(
        'poojari_bank_acc_name',
        'poojari_bank_name',
        'poojari_bank_acc_no',
        'poojari_bank_ifsc',
        'poojari_bank_upi'
    );

    // Load bank details
    $bank = array();
    $has_details = false;
    foreach ($fields as $f) {
        $val = get_user_meta($poojari_id, $f, true);
        $bank[$f] = $val;
        if (!empty($val)) {
            $has_details = true;
        }
    }

    // Check if admin unlocked editing
    $unlock = get_user_meta($poojari_id, 'poojari_bank_unlock', true) === '1';

    // If form submitted
    if (isset($_POST['prc_bank_save']) && wp_verify_nonce($_POST['_wpnonce'] ?? '', 'prc_bank_save_'.$poojari_id)) {
        foreach ($fields as $f) {
            if (isset($_POST[$f])) {
                update_user_meta($poojari_id, $f, sanitize_text_field($_POST[$f]));
            }
        }
        echo '<div class="woocommerce-message">'.esc_html__('Bank details saved successfully.','poojari-referral').'</div>';
        // Reload values
        foreach ($fields as $f) {
            $bank[$f] = get_user_meta($poojari_id, $f, true);
        }
        $has_details = true;

        // Lock again after save
        update_user_meta($poojari_id, 'poojari_bank_unlock', '0');
        $unlock = false;
    }


    // ================= Output =================
    if ($has_details && !$unlock) {
        // Read-only view
        echo '<h3>'.esc_html__('My Bank Details','poojari-referral').'</h3>';
        echo '<table class="shop_table shop_table_responsive">';
        echo '<tr><th>'.esc_html__('Account Holder Name','poojari-referral').'</th><td>'.esc_html($bank['poojari_bank_acc_name']).'</td></tr>';
        echo '<tr><th>'.esc_html__('Bank Name','poojari-referral').'</th><td>'.esc_html($bank['poojari_bank_name']).'</td></tr>';
        echo '<tr><th>'.esc_html__('Account Number','poojari-referral').'</th><td>'.esc_html($bank['poojari_bank_acc_no']).'</td></tr>';
        echo '<tr><th>'.esc_html__('IFSC / SWIFT','poojari-referral').'</th><td>'.esc_html($bank['poojari_bank_ifsc']).'</td></tr>';
        echo '<tr><th>'.esc_html__('UPI ID','poojari-referral').'</th><td>'.esc_html($bank['poojari_bank_upi']).'</td></tr>';
        echo '</table>';

        // Request update option
        if ( isset($_GET['bank_request']) && $_GET['bank_request'] === 'sent' ) {
            echo '<p style="margin-top:10px;color:green;">'.esc_html__('Your request has been sent to admin. You will be notified once it is unlocked.','poojari-referral').'</p>';
        } else {
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
            wp_nonce_field('prc_request_bank_'.$poojari_id);
            echo '<input type="hidden" name="action" value="prc_request_bank_update">';
            echo '<p><button type="submit" class="button button-secondary">'.esc_html__('Request Update','poojari-referral').'</button></p>';
            echo '</form>';
        }

    } else {
        // Editable form (first time or unlocked by admin)
        echo '<form method="post" class="woocommerce-EditAccountForm edit-account">';
        wp_nonce_field('prc_bank_save_'.$poojari_id);
        echo '<p class="form-row form-row-first"><label>'.esc_html__('Account Holder Name','poojari-referral').'</label><input type="text" name="poojari_bank_acc_name" value="'.esc_attr($bank['poojari_bank_acc_name']).'" required/></p>';
        echo '<p class="form-row form-row-last"><label>'.esc_html__('Bank Name','poojari-referral').'</label><input type="text" name="poojari_bank_name" value="'.esc_attr($bank['poojari_bank_name']).'" required/></p>';
        echo '<p class="form-row form-row-first"><label>'.esc_html__('Account Number','poojari-referral').'</label><input type="text" name="poojari_bank_acc_no" value="'.esc_attr($bank['poojari_bank_acc_no']).'" required/></p>';
        echo '<p class="form-row form-row-last"><label>'.esc_html__('IFSC / SWIFT','poojari-referral').'</label><input type="text" name="poojari_bank_ifsc" value="'.esc_attr($bank['poojari_bank_ifsc']).'" required/></p>';
        echo '<p class="form-row form-row-wide"><label>'.esc_html__('UPI ID (optional)','poojari-referral').'</label><input type="text" name="poojari_bank_upi" value="'.esc_attr($bank['poojari_bank_upi']).'"/></p>';
        echo '<p><button class="button button-primary" name="prc_bank_save" value="1">'.esc_html__('Save Bank Details','poojari-referral').'</button></p>';
        echo '</form>';
    }
}

/* ================= Handle Bank Update Request ================= */
public function handle_bank_update_request() {
    if ( ! is_user_logged_in() ) {
        wp_die('Not allowed');
    }

    $user = wp_get_current_user();
    $poojari_id = $user->ID;

    if ( ! in_array('poojari', (array)$user->roles, true) ) {
        wp_die('Not allowed');
    }

    if ( ! wp_verify_nonce($_POST['_wpnonce'] ?? '', 'prc_request_bank_'.$poojari_id) ) {
        wp_die('Invalid request');
    }

    $admin_email = get_option('admin_email');
    $subject = 'Bank Update Request from Poojari: ' . $user->display_name;
    $body = "Hello Admin,\n\n"
          . "The following Poojari has requested to update their bank details:\n\n"
          . "Poojari Name: {$user->display_name}\n"
          . "Email: {$user->user_email}\n"
          . "User ID: {$user->ID}\n\n"
          . "You can allow editing by going to Users > Edit User and checking 'Unlock Bank Editing'.\n\n"
          . "Thanks,\nYour Website";

    // Send email to admin
    wp_mail($admin_email, $subject, $body, array('Content-Type: text/plain; charset=UTF-8'));

    // Send copy to Poojari
    wp_mail($user->user_email, "Copy of Your Bank Update Request", $body, array('Content-Type: text/plain; charset=UTF-8'));

    // Redirect back with success
    wp_redirect( add_query_arg('bank_request', 'sent', wp_get_referer() ) );
    exit;
}


}



/* === Poojari Dashboard: standalone page + WooCommerce login redirect === */

// Add a direct menu link in My Account (only for Poojari role)
add_filter('woocommerce_account_menu_items', function($items){
    $user = wp_get_current_user();
    if ($user && in_array('poojari', (array)$user->roles, true)) {
        $dashboard_page = get_page_by_path('poojari-dashboard');
        if ($dashboard_page) {
            // Insert the dashboard link at the end of the menu
            $items['poojari-dashboard-link'] = __('Poojari Dashboard','poojari-referral');
            // Store the actual URL in a separate array
            add_filter('woocommerce_get_endpoint_url', function($url, $endpoint, $value, $permalink){
                if ($endpoint === 'poojari-dashboard-link') {
                    $page = get_page_by_path('poojari-dashboard');
                    if ($page) {
                        return get_permalink($page->ID);
                    }
                }
                return $url;
            }, 10, 4);
        }
    }
    return $items;
});

// Redirect Poojari users to Dashboard after WooCommerce login
add_filter('woocommerce_login_redirect', function($redirect, $user) {
    if (in_array('poojari', (array)$user->roles, true)) {
        $page = get_page_by_path('poojari-dashboard');
        if ($page) {
            return get_permalink($page->ID);
        }
    }
    return $redirect;
}, 10, 2);
