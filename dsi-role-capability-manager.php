<?php
/**
 * Plugin Name: DSI – Role Capability Manager
 * Description: Administrators can edit capabilities on roles (add/remove caps; add custom caps).
 * Version: 1.0.0
 * Author: Michael Patrick
 */

if (!defined('ABSPATH')) exit;

add_action('admin_menu', function () {
    // Users → Role Capabilities (only for administrators)
    add_users_page(
        'Role Capabilities',
        'Role Capabilities',
        'administrator',
        'dsi-role-capabilities',
        'dsi_render_role_caps_page'
    );
});

// Render page
function dsi_render_role_caps_page() {
    if (!current_user_can('administrator')) {
        wp_die(__('You do not have permission to access this page.'));
    }

    $editable_roles = get_editable_roles();
    $roles = array_keys($editable_roles);

    // Selected role (default first non-admin role, or administrator)
    $selected_role = isset($_GET['role']) ? sanitize_key($_GET['role']) : ( $roles[0] ?? 'administrator' );
    if (!isset($editable_roles[$selected_role]) && $selected_role !== 'administrator') {
        $selected_role = 'administrator';
    }

    // Collect a known list of capability keys:
    // - union of all caps across roles
    // - plus some common useful caps
    $cap_index = [];
    foreach ($editable_roles as $role_key => $info) {
        if (!empty($info['capabilities']) && is_array($info['capabilities'])) {
            foreach ($info['capabilities'] as $cap => $grant) {
                $cap_index[$cap] = true;
            }
        }
    }
    // Common core + Woo caps to help discoverability (add any you use)
    $suggested = [
        // Core posting
        'read','edit_posts','publish_posts','delete_posts','edit_others_posts','delete_others_posts','edit_published_posts','delete_published_posts','upload_files',
        // Pages
        'edit_pages','publish_pages','delete_pages','edit_others_pages','delete_others_pages','edit_published_pages','delete_published_pages',
        // Admin-y
        'list_users','create_users','edit_users','promote_users','delete_users','manage_options','edit_theme_options',
        // Custom/CPT patterns
        'edit_events','publish_events','delete_events','edit_others_events','delete_others_events','read_private_events',
        // WooCommerce examples
        'manage_woocommerce','view_woocommerce_reports',
    ];
    foreach ($suggested as $cap) $cap_index[$cap] = true;

    ksort($cap_index, SORT_NATURAL);
    $role_obj = get_role($selected_role); // may be null for some edge roles

    // Notices
    $notice = '';
    if (!empty($_GET['dsi_caps_updated'])) {
        $notice = '<div class="notice notice-success"><p><strong>Capabilities updated for role: ' . esc_html($selected_role) . '.</strong></p></div>';
    } elseif (!empty($_GET['dsi_caps_error'])) {
        $notice = '<div class="notice notice-error"><p><strong>Error:</strong> ' . esc_html($_GET['dsi_caps_error']) . '</p></div>';
    }

    ?>
    <div class="wrap">
        <h1>Role Capabilities</h1>
        <?php echo $notice; ?>

        <form method="get" action="">
            <input type="hidden" name="page" value="dsi-role-capabilities" />
            <label for="dsi-role-select"><strong>Select role:</strong></label>
            <select id="dsi-role-select" name="role" onchange="this.form.submit()">
                <?php foreach ($editable_roles as $key => $info): ?>
                    <option value="<?php echo esc_attr($key); ?>" <?php selected($key, $selected_role); ?>>
                        <?php echo esc_html(translate_user_role($info['name']) . " ($key)"); ?>
                    </option>
                <?php endforeach; ?>
                <option value="administrator" <?php selected('administrator', $selected_role); ?>>Administrator (administrator)</option>
            </select>
            <noscript><button class="button">Load</button></noscript>
        </form>

        <hr>

        <form method="post" action="<?php echo esc_url(admin_url('users.php?page=dsi-role-capabilities&role='.$selected_role)); ?>">
            <?php wp_nonce_field('dsi_update_caps_'.$selected_role, 'dsi_caps_nonce'); ?>

            <h2 style="margin-top:0;">Edit capabilities for: <code><?php echo esc_html($selected_role); ?></code></h2>

            <p>
                <label for="dsi-cap-filter"><strong>Filter caps:</strong></label>
                <input type="text" id="dsi-cap-filter" placeholder="Type to filter…" style="width:280px; max-width:100%;">
            </p>

            <table class="widefat striped fixed" style="max-width:920px;">
                <thead>
                    <tr>
                        <th style="width:60px;">Has?</th>
                        <th>Capability</th>
                    </tr>
                </thead>
                <tbody id="dsi-cap-table">
                <?php foreach (array_keys($cap_index) as $cap): 
                    $has = ($role_obj && $role_obj->has_cap($cap));
                ?>
                    <tr data-cap="<?php echo esc_attr($cap); ?>">
                        <td>
                            <input type="checkbox" name="dsi_caps[]" value="<?php echo esc_attr($cap); ?>" <?php checked($has); ?>>
                        </td>
                        <td><code><?php echo esc_html($cap); ?></code></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <p class="description">Tip: Capabilities are free-form strings (lowercase, underscore). WordPress grants access when code checks <code>current_user_can('cap_name')</code>.</p>

            <h3>Add custom capability</h3>
            <p>
                <input type="text" name="dsi_new_cap" placeholder="e.g., manage_events" style="width:280px; max-width:100%;">
                <label style="margin-left:8px;">
                    <input type="checkbox" name="dsi_new_cap_assign" value="1" checked> Assign to this role after adding
                </label>
            </p>

            <p>
                <button type="submit" class="button button-primary">Save Capabilities</button>
            </p>
        </form>
    </div>

    <script>
    (function(){
        const input = document.getElementById('dsi-cap-filter');
        const rows  = document.querySelectorAll('#dsi-cap-table tr');
        if (!input) return;
        input.addEventListener('input', function(){
            const q = this.value.toLowerCase().trim();
            rows.forEach(function(tr){
                const cap = tr.getAttribute('data-cap');
                tr.style.display = (!q || (cap && cap.toLowerCase().indexOf(q) !== -1)) ? '' : 'none';
            });
        });
    })();
    </script>
    <?php
}

// Handle save
add_action('admin_init', function () {
    if (!current_user_can('administrator')) return;
    if (!isset($_GET['page']) || $_GET['page'] !== 'dsi-role-capabilities') return;

    $selected_role = isset($_GET['role']) ? sanitize_key($_GET['role']) : '';
    if (empty($selected_role)) return;

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;

    if (empty($_POST['dsi_caps_nonce']) || !wp_verify_nonce($_POST['dsi_caps_nonce'], 'dsi_update_caps_'.$selected_role)) {
        dsi_caps_redirect_err($selected_role, 'Invalid request (nonce).');
    }

    // Ensure role exists (admin role is special but OK)
    $role_obj = get_role($selected_role);
    if (!$role_obj && $selected_role !== 'administrator') {
        dsi_caps_redirect_err($selected_role, 'Unknown role.');
    } elseif ($selected_role === 'administrator' && !get_role('administrator')) {
        dsi_caps_redirect_err($selected_role, 'Administrator role not found.');
    }

    // Incoming checked caps
    $checked_caps = isset($_POST['dsi_caps']) ? (array) $_POST['dsi_caps'] : [];
    $checked_caps = array_values(array_unique(array_map('sanitize_key', $checked_caps)));

    // Optional: new cap
    $new_cap = '';
    if (!empty($_POST['dsi_new_cap'])) {
        $candidate = strtolower(trim($_POST['dsi_new_cap']));
        // allow [a-z0-9_ .-] but normalize to underscores for safety
        if (preg_match('/^[a-z0-9_\.\-]{3,64}$/', $candidate)) {
            $new_cap = str_replace(['.', '-'], '_', $candidate);
            if (!in_array($new_cap, $checked_caps, true) && !empty($_POST['dsi_new_cap_assign'])) {
                $checked_caps[] = $new_cap;
            }
        } else {
            dsi_caps_redirect_err($selected_role, 'Invalid custom capability format.');
        }
    }

    // Build a complete set of known caps to compare against:
    // union of all role caps + the posted set (to cover new cap)
    $known_caps = [];
    foreach (get_editable_roles() as $key => $info) {
        if (!empty($info['capabilities'])) {
            foreach ($info['capabilities'] as $cap => $grant) $known_caps[$cap] = true;
        }
    }
    foreach ($checked_caps as $c) $known_caps[$c] = true;
    if ($new_cap) $known_caps[$new_cap] = true;

    // Ensure we have a mutable role object even for administrator
    $role_to_mutate = ($selected_role === 'administrator') ? get_role('administrator') : $role_obj;
    if (!$role_to_mutate) dsi_caps_redirect_err($selected_role, 'Role object unavailable.');

    // Apply: add/remove caps
    foreach (array_keys($known_caps) as $cap) {
        $should_have = in_array($cap, $checked_caps, true);
        $currently   = $role_to_mutate->has_cap($cap);

        // Avoid accidentally breaking yourself: do not let a non-current admin remove manage_options etc. from admin role
        if ($selected_role === 'administrator' && !$should_have && in_array($cap, ['manage_options','edit_users','promote_users','delete_users','list_users','update_core'], true)) {
            // skip removal of critical caps from admin
            continue;
        }

        if ($should_have && !$currently) {
            $role_to_mutate->add_cap($cap, true);
        } elseif (!$should_have && $currently) {
            $role_to_mutate->remove_cap($cap);
        }
    }

    // Redirect back with success
    $url = add_query_arg(['page'=>'dsi-role-capabilities','role'=>$selected_role,'dsi_caps_updated'=>1], admin_url('users.php'));
    wp_safe_redirect($url);
    exit;
});

function dsi_caps_redirect_err($role, $msg) {
    $url = add_query_arg(['page'=>'dsi-role-capabilities','role'=>$role,'dsi_caps_error'=>$msg], admin_url('users.php'));
    wp_safe_redirect($url);
    exit;
}
