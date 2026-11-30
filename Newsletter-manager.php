<?php
/*
Plugin Name: Newsletter Manager
Description: Upload school newsletter PDFs, or link to digital newsletters, and display them by week, term, and year.
Version: 2.4
Author: Bevan matsacos
*/

// Prevent direct access to this file
if (!defined('ABSPATH')) {
    exit;
}

// Add menu and submenu to admin panel
function newsletter_manager_menu() {
    // Add main menu page
    add_menu_page(
        'Newsletter Manager', // Page title
        'Newsletter Manager', // Menu title
        'upload_files', // Authors and above can manage newsletters
        'newsletter-manager', // Menu slug
        'newsletter_manager_dashboard', // Function to display the page
        'dashicons-admin-generic', // Icon
        100 // Position in menu
    );

    // Add Newsletters submenu (will be the main list and add form)
    add_submenu_page(
        'newsletter-manager', // Parent slug
        'Newsletters', // Page title
        'Newsletters', // Menu title
        'upload_files', // Authors and above can manage newsletters
        'newsletter-manager', // Menu slug (same as parent to make it the default)
        'newsletter_manager_dashboard' // Function to display the page
    );

    // Add Settings submenu
    add_submenu_page(
        'newsletter-manager', // Parent slug
        'Newsletter Manager Settings', // Page title
        'Settings', // Menu title
        'manage_options', // Capability required
        'newsletter-manager-settings', // Menu slug
        'newsletter_manager_settings_page' // Function to display the page
    );

    // Add Archive submenu
    add_submenu_page(
        'newsletter-manager', // Parent slug
        'Newsletter Archive', // Page title
        'Archive', // Menu title
        'upload_files', // Authors and above can manage the archive
        'newsletter-manager-archive', // Menu slug
        'newsletter_manager_archive_page' // Function to display the page
    );
}
add_action('admin_menu', 'newsletter_manager_menu');

// Create or update tables. Also runs from the admin, so an existing site
// picks up new columns without a deactivate/activate cycle.
function newsletter_manager_create_table() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'newsletter_manager_entries';
    $archive_table_name = $wpdb->prefix . 'newsletter_manager_entries_archive';

    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE $table_name (
        id mediumint(9) NOT NULL AUTO_INCREMENT,
        display_name varchar(255) NOT NULL,
        file_name varchar(255) NOT NULL,
        link_url varchar(2048) NOT NULL DEFAULT '',
        week smallint(5) NOT NULL,
        term tinyint(3) NOT NULL,
        year smallint(5) NOT NULL DEFAULT 0,
        created_at datetime DEFAULT NULL,
        PRIMARY KEY  (id)
    ) $charset_collate;";

    $archive_sql = "CREATE TABLE $archive_table_name (
        id mediumint(9) NOT NULL AUTO_INCREMENT,
        display_name varchar(255) NOT NULL,
        file_name varchar(255) NOT NULL,
        link_url varchar(2048) NOT NULL DEFAULT '',
        week smallint(5) NOT NULL,
        term tinyint(3) NOT NULL,
        year smallint(5) NOT NULL DEFAULT 0,
        created_at datetime DEFAULT NULL,
        archived_at datetime DEFAULT NULL,
        PRIMARY KEY  (id)
    ) $charset_collate;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
    dbDelta($archive_sql);

    newsletter_manager_ensure_column($table_name, 'year', 'smallint(5) NOT NULL DEFAULT 0');
    newsletter_manager_ensure_column($archive_table_name, 'year', 'smallint(5) NOT NULL DEFAULT 0');
    newsletter_manager_ensure_column($archive_table_name, 'archived_at', 'datetime DEFAULT NULL');
    newsletter_manager_ensure_column($table_name, 'link_url', "varchar(2048) NOT NULL DEFAULT ''");
    newsletter_manager_ensure_column($archive_table_name, 'link_url', "varchar(2048) NOT NULL DEFAULT ''");
    newsletter_manager_widen_name_column($table_name, 'display_name');
    newsletter_manager_widen_name_column($table_name, 'file_name');
    newsletter_manager_widen_name_column($archive_table_name, 'display_name');
    newsletter_manager_widen_name_column($archive_table_name, 'file_name');
}

function newsletter_manager_widen_name_column($table_name, $column_name) {
    global $wpdb;

    $info = $wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM `$table_name` LIKE %s", $column_name));
    if (!$info || !preg_match('/varchar\((\d+)\)/i', $info->Type, $matches)) {
        return;
    }

    if (intval($matches[1]) >= 255) {
        return;
    }

    $wpdb->query("ALTER TABLE `$table_name` MODIFY `$column_name` varchar(255) NOT NULL");
}

function newsletter_manager_ensure_column($table_name, $column_name, $definition) {
    global $wpdb;

    $column = $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `$table_name` LIKE %s", $column_name));
    if ($column === $column_name) {
        return;
    }

    $wpdb->query("ALTER TABLE `$table_name` ADD `$column_name` $definition");
}

function newsletter_manager_maybe_upgrade() {
    if (get_option('newsletter_manager_db_version') === '4') {
        return;
    }

    newsletter_manager_create_table();

    global $wpdb;
    $table_name = $wpdb->prefix . 'newsletter_manager_entries';
    $archive_table_name = $wpdb->prefix . 'newsletter_manager_entries_archive';
    $info = $wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM `$table_name` LIKE %s", 'display_name'));
    $widened = $info && preg_match('/varchar\((\d+)\)/i', $info->Type, $matches) && intval($matches[1]) >= 255;
    $has_links = $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `$table_name` LIKE %s", 'link_url')) === 'link_url'
        && $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `$archive_table_name` LIKE %s", 'link_url')) === 'link_url';
    if ($widened && $has_links) {
        update_option('newsletter_manager_db_version', '4');
    }
}
add_action('admin_init', 'newsletter_manager_maybe_upgrade');

// Create the upload directory on activation
register_activation_hook(__FILE__, 'newsletter_manager_create_directory');

function newsletter_manager_create_directory() {
    newsletter_manager_create_table();
    newsletter_manager_get_upload_dir();
}

function newsletter_manager_ensure_upload_dir($path) {
    if (!file_exists($path)) {
        wp_mkdir_p($path);
    }

    $index = trailingslashit($path) . 'index.php';
    if (!file_exists($index)) {
        file_put_contents($index, "<?php\n// Silence is golden.\n");
    }

    $htaccess = trailingslashit($path) . '.htaccess';
    if (!file_exists($htaccess)) {
        $rules = "Options -Indexes\n<FilesMatch \"\\.(php|phtml|php3|php4|php5|phar)$\">\nRequire all denied\n</FilesMatch>\n";
        file_put_contents($htaccess, $rules);
    }
}

function newsletter_manager_migrate_legacy_uploads($destination) {
    if (get_option('newsletter_manager_uploads_migrated')) {
        return;
    }

    $legacy = plugin_dir_path(__FILE__) . 'uploads';
    $moved_all = true;

    if (is_dir($legacy)) {
        $entries = scandir($legacy);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '.htaccess' || $entry === 'index.php') {
                continue;
            }

            $from = $legacy . '/' . $entry;
            $to = trailingslashit($destination) . basename($entry);
            if (!is_file($from)) {
                continue;
            }
            if (file_exists($to)) {
                unlink($from);
                continue;
            }

            if (!copy($from, $to) || !unlink($from)) {
                $moved_all = false;
            }
        }
    }

    if ($moved_all) {
        update_option('newsletter_manager_uploads_migrated', '1');
    }
}

function newsletter_manager_get_upload_dir() {
    $upload = wp_upload_dir();
    $path = trailingslashit($upload['basedir']) . 'newsletter-manager';
    $url = trailingslashit($upload['baseurl']) . 'newsletter-manager';

    newsletter_manager_ensure_upload_dir($path);
    newsletter_manager_migrate_legacy_uploads($path);

    return array(
        'path' => $path,
        'url' => $url
    );
}

function newsletter_manager_pdf_filename($file) {
    if (empty($file['tmp_name']) || !isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        return new WP_Error('upload', 'File upload error.');
    }

    require_once ABSPATH . 'wp-admin/includes/file.php';
    $checked = wp_check_filetype_and_ext($file['tmp_name'], $file['name'], array('pdf' => 'application/pdf'));
    if (empty($checked['ext']) || $checked['ext'] !== 'pdf' || $checked['type'] !== 'application/pdf') {
        return new WP_Error('type', 'Only PDF files can be uploaded.');
    }

    $original = !empty($checked['proper_filename']) ? $checked['proper_filename'] : $file['name'];
    $filename = sanitize_file_name($original);
    if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'pdf') {
        return new WP_Error('type', 'Only PDF files can be uploaded.');
    }

    if (strlen($filename) > 255) {
        $filename = substr(pathinfo($filename, PATHINFO_FILENAME), 0, 251) . '.pdf';
    }

    return $filename;
}

function newsletter_manager_store_pdf($file, $current_filename = '') {
    $filename = newsletter_manager_pdf_filename($file);
    if (is_wp_error($filename)) {
        return $filename;
    }

    $upload_dir = newsletter_manager_get_upload_dir();
    $destination = trailingslashit($upload_dir['path']) . $filename;
    $current_filename = $current_filename ? basename($current_filename) : '';

    if (file_exists($destination) && $filename !== $current_filename) {
        return new WP_Error('exists', 'A file with this name already exists. Please rename the file and try again.');
    }

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        return new WP_Error('move', 'Error uploading file.');
    }

    return $filename;
}

function newsletter_manager_rename_pdf($current_filename, $new_base) {
    $current_filename = basename($current_filename);
    $new_base = sanitize_file_name(wp_unslash($new_base));
    $new_base = preg_replace('/\.pdf$/i', '', $new_base);

    if ($new_base === '') {
        return new WP_Error('name', 'Please enter a file name.');
    }

    $new_filename = $new_base . '.pdf';
    if ($new_filename === $current_filename) {
        return $current_filename;
    }

    $upload_dir = newsletter_manager_get_upload_dir();
    $old_path = trailingslashit($upload_dir['path']) . $current_filename;
    $new_path = trailingslashit($upload_dir['path']) . $new_filename;

    if (file_exists($new_path)) {
        return new WP_Error('exists', 'A file with this name already exists. Please choose a different name.');
    }

    if (!rename($old_path, $new_path)) {
        return new WP_Error('rename', 'Error renaming file.');
    }

    return $new_filename;
}

function newsletter_manager_replace_or_rename($current_filename) {
    $current_filename = basename($current_filename);

    if (!empty($_FILES['newsletter_file']['name'])) {
        $stored = newsletter_manager_store_pdf($_FILES['newsletter_file'], $current_filename);
        if (is_wp_error($stored)) {
            return $stored;
        }

        if ($stored !== $current_filename) {
            $old_path = trailingslashit(newsletter_manager_get_upload_dir()['path']) . $current_filename;
            if (is_file($old_path)) {
                unlink($old_path);
            }
        }

        return $stored;
    }

    if (!empty($_POST['new_filename'])) {
        return newsletter_manager_rename_pdf($current_filename, $_POST['new_filename']);
    }

    return $current_filename;
}

function newsletter_manager_insert_entry($display_name, $file_name, $week, $term, $year, $link_url = '') {
    global $wpdb;

    $year = intval($year);
    $current_year = intval(date('Y'));
    $is_archive = $year < $current_year;
    $table_name = $wpdb->prefix . ($is_archive ? 'newsletter_manager_entries_archive' : 'newsletter_manager_entries');

    $display_name = sanitize_text_field($display_name);
    if (mb_strlen($display_name) > 255) {
        $display_name = mb_substr($display_name, 0, 255);
    }

    $row = array(
        'display_name' => $display_name,
        'file_name' => $file_name,
        'link_url' => $link_url,
        'week' => intval($week),
        'term' => intval($term),
        'year' => $year,
        'created_at' => current_time('mysql')
    );
    $format = array('%s', '%s', '%s', '%d', '%d', '%d', '%s');

    if ($is_archive) {
        $row['archived_at'] = current_time('mysql');
        $format[] = '%s';
    }

    newsletter_manager_maybe_upgrade();

    $result = $wpdb->insert($table_name, $row, $format);
    if ($result === false) {
        $detail = $wpdb->last_error ? ' ' . $wpdb->last_error : '';
        return new WP_Error('db', 'Error saving newsletter to database.' . $detail);
    }

    return $is_archive ? 'archived' : 'current';
}

function newsletter_manager_delete_stored_file($file_name) {
    if ((string) $file_name === '') {
        return; // Digital newsletters have no stored file
    }
    $path = trailingslashit(newsletter_manager_get_upload_dir()['path']) . basename($file_name);
    if (is_file($path)) {
        unlink($path);
    }
}

// Returns a clean http(s) URL, or '' if the value is not one.
function newsletter_manager_clean_url($raw) {
    $url = esc_url_raw(trim((string) $raw), array('http', 'https'));
    if ($url === '' || !wp_http_validate_url($url)) {
        return '';
    }
    return $url;
}

// A digital newsletter links out; a PDF links to the stored file.
function newsletter_manager_entry_url($entry, $upload_dir = null) {
    if (!empty($entry->link_url)) {
        return $entry->link_url;
    }
    if ($upload_dir === null) {
        $upload_dir = newsletter_manager_get_upload_dir();
    }
    return trailingslashit($upload_dir['url']) . basename($entry->file_name);
}

function newsletter_manager_link_exists($url, $exclude_table = '', $exclude_id = 0) {
    global $wpdb;
    foreach (array('newsletter_manager_entries', 'newsletter_manager_entries_archive') as $suffix) {
        $table = $wpdb->prefix . $suffix;
        $id = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE link_url = %s LIMIT 1", $url));
        if ($id && !($table === $exclude_table && intval($id) === intval($exclude_id))) {
            return true;
        }
    }
    return false;
}

// Reads the title and publish date from a digital newsletter page (Naavi/iNewsletter,
// or any page with og:title / <title>) so the add form can be pre-filled.
// Some hosts only send a generic page shell; then the issue name in the link is used.
function newsletter_manager_parse_link_meta($html, $url = '') {
    $html = substr((string) $html, 0, 2000000);
    $full_title = '';

    if (preg_match('/<meta[^>]+property=["\']og:title["\'][^>]*content=["\']([^"\']*)["\']/i', $html, $m)
        || preg_match('/<meta[^>]+content=["\']([^"\']*)["\'][^>]*property=["\']og:title["\']/i', $html, $m)
        || preg_match('/<title[^>]*>([^<]*)<\/title>/i', $html, $m)) {
        $full_title = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    // "Strathfieldsaye Primary School - Issue 14" -> "Issue 14"
    $title = $full_title;
    $pos = strrpos($full_title, ' - ');
    if ($pos !== false) {
        $title = trim(substr($full_title, $pos + 3));
    }

    // Generic title (e.g. just "Naavi"): use the issue name from a Naavi-style link,
    // .../i/<id>/issue-14/page/cover -> "Issue 14"
    if ($pos === false && $url !== '' && preg_match('#/i/[^/]+/([a-z0-9-]+)#i', (string) wp_parse_url($url, PHP_URL_PATH), $m)) {
        $title = ucwords(str_replace('-', ' ', $m[1]));
        $full_title = $title;
    }

    $date = '';
    $year = '';
    if (preg_match('/"published_at"\s*:\s*"([^"]+)"/', $html, $m)
        || preg_match('/<meta[^>]+property=["\']article:published_time["\'][^>]*content=["\']([^"\']+)["\']/i', $html, $m)) {
        $timestamp = strtotime($m[1]);
        if ($timestamp) {
            // Site timezone: a Naavi issue published 16 Nov UTC is 17 Nov in Victoria.
            $date = wp_date('j M Y', $timestamp);
            $year = wp_date('Y', $timestamp);
        }
    }

    return array(
        'title' => sanitize_text_field($title),
        'full_title' => sanitize_text_field($full_title),
        'date' => $date,
        'year' => $year,
    );
}

function newsletter_manager_fetch_link_meta() {
    if (!current_user_can('upload_files')) {
        wp_send_json_error('You do not have permission to do this.', 403);
    }
    if (!check_ajax_referer('newsletter_manager_fetch_link', 'nonce', false)) {
        wp_send_json_error('Security check failed. Reload the page and try again.', 403);
    }

    $url = newsletter_manager_clean_url(isset($_POST['url']) ? wp_unslash($_POST['url']) : '');
    if ($url === '') {
        wp_send_json_error('Enter a full web address starting with https://');
    }

    $response = wp_safe_remote_get($url, array(
        'timeout' => 10,
        'redirection' => 3,
        'user-agent' => 'NewsletterManager/2.4 (WordPress plugin; reads newsletter title and date)',
    ));
    if (is_wp_error($response)) {
        wp_send_json_error('Could not open that page: ' . $response->get_error_message());
    }
    $code = wp_remote_retrieve_response_code($response);
    if ($code !== 200) {
        wp_send_json_error('That page returned an error (HTTP ' . intval($code) . ').');
    }

    wp_send_json_success(newsletter_manager_parse_link_meta(wp_remote_retrieve_body($response), $url));
}
add_action('wp_ajax_newsletter_manager_fetch_link_meta', 'newsletter_manager_fetch_link_meta');

// Create the dashboard/main newsletters page
function newsletter_manager_dashboard() {
    if (!current_user_can('upload_files')) {
        wp_die('You do not have sufficient permissions to access this page.');
    }

    global $wpdb;
    $table_name = $wpdb->prefix . 'newsletter_manager_entries';

    // Handle delete action
    if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['id'])) {
        $id = intval($_GET['id']);
        if (isset($_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'delete_newsletter_' . $id)) {
            // Get file name before deleting the entry
            $entry = $wpdb->get_row($wpdb->prepare("SELECT file_name FROM $table_name WHERE id = %d", $id));
            
            if ($entry) {
                newsletter_manager_delete_stored_file($entry->file_name);

                // Delete the database entry
                $wpdb->delete(
                    $table_name,
                    array('id' => $id),
                    array('%d')
                );
                
                echo '<div class="notice notice-success is-dismissible"><p>Newsletter deleted successfully!</p></div>';
            }
        } else {
            echo '<div class="notice notice-error is-dismissible"><p>Security check failed.</p></div>';
        }
    }

    // Handle update newsletter submission
    if (isset($_POST['update_newsletter'])) {
        if (!isset($_POST['update_newsletter_nonce']) || 
            !wp_verify_nonce($_POST['update_newsletter_nonce'], 'update_newsletter_action')) {
            wp_die('Security check failed');
        }

        $id = intval($_POST['entry_id']);
        $display_name = sanitize_text_field(wp_unslash($_POST['display_name']));
        $week = intval($_POST['week']);
        $term = intval($_POST['term']);
        $year = intval($_POST['year']);

        $update_data = array(
            'display_name' => $display_name,
            'week' => $week,
            'term' => $term,
            'year' => $year
        );
        $update_format = array('%s', '%d', '%d', '%d');

        $current_entry = $wpdb->get_row($wpdb->prepare("SELECT file_name, link_url FROM $table_name WHERE id = %d", $id));
        if (!$current_entry) {
            echo '<div class="notice notice-error is-dismissible"><p>Newsletter not found.</p></div>';
            return;
        }

        if (!empty($current_entry->link_url)) {
            // Digital newsletter: the link can be changed, there is no file
            $new_link = newsletter_manager_clean_url(isset($_POST['link_url']) ? wp_unslash($_POST['link_url']) : '');
            if ($new_link === '') {
                echo '<div class="notice notice-error is-dismissible"><p>Enter a full web address starting with https://</p></div>';
                return;
            }
            if ($new_link !== $current_entry->link_url && newsletter_manager_link_exists($new_link, $table_name, $id)) {
                echo '<div class="notice notice-error is-dismissible"><p>That newsletter link has already been added.</p></div>';
                return;
            }
            $update_data['link_url'] = $new_link;
            $update_format[] = '%s';
        } else {
            $new_filename = newsletter_manager_replace_or_rename($current_entry->file_name);
            if (is_wp_error($new_filename)) {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($new_filename->get_error_message()) . '</p></div>';
                return;
            }

            if ($new_filename !== basename($current_entry->file_name)) {
                $update_data['file_name'] = $new_filename;
                $update_format[] = '%s';
            }
        }

        // Update database
        $result = $wpdb->update(
            $table_name,
            $update_data,
            array('id' => $id),
            $update_format,
            array('%d')
        );

        if ($result !== false) {
            echo '<div class="notice notice-success is-dismissible"><p>Newsletter updated successfully!</p></div>';
        } else {
            echo '<div class="notice notice-error is-dismissible"><p>Error updating newsletter.</p></div>';
        }
    }

    // Handle form submission
    if (isset($_POST['add_newsletter'])) {
        if (!isset($_POST['add_newsletter_nonce']) || !wp_verify_nonce($_POST['add_newsletter_nonce'], 'add_newsletter_action')) {
            wp_die('Security check failed');
        }

        if (empty($_FILES['newsletter_file']['name'])) {
            echo '<div class="notice notice-error is-dismissible"><p>Please select a file to upload.</p></div>';
        } else {
            $new_filename = newsletter_manager_store_pdf($_FILES['newsletter_file']);
            if (is_wp_error($new_filename)) {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($new_filename->get_error_message()) . '</p></div>';
            } else {
                $saved = newsletter_manager_insert_entry(
                    sanitize_text_field(wp_unslash($_POST['display_name'])),
                    $new_filename,
                    $_POST['week'],
                    $_POST['term'],
                    $_POST['year']
                );

                if (is_wp_error($saved)) {
                    newsletter_manager_delete_stored_file($new_filename);
                    echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($saved->get_error_message()) . '</p></div>';
                } else {
                    $message = ($saved === 'archived')
                        ? 'Newsletter added and archived successfully!'
                        : 'Newsletter added successfully!';
                    echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($message) . '</p></div>';
                }
            }
        }
    }

    // Handle adding a digital (online) newsletter
    if (isset($_POST['add_digital_newsletter'])) {
        if (!isset($_POST['add_digital_nonce']) || !wp_verify_nonce($_POST['add_digital_nonce'], 'add_digital_action')) {
            wp_die('Security check failed');
        }

        $link_url = newsletter_manager_clean_url(isset($_POST['link_url']) ? wp_unslash($_POST['link_url']) : '');
        $display_name = isset($_POST['display_name']) ? sanitize_text_field(wp_unslash($_POST['display_name'])) : '';

        if ($link_url === '') {
            echo '<div class="notice notice-error is-dismissible"><p>Enter a full web address starting with https://</p></div>';
        } elseif ($display_name === '') {
            echo '<div class="notice notice-error is-dismissible"><p>Please enter a display name.</p></div>';
        } elseif (newsletter_manager_link_exists($link_url)) {
            echo '<div class="notice notice-error is-dismissible"><p>That newsletter link has already been added.</p></div>';
        } else {
            $saved = newsletter_manager_insert_entry($display_name, '', $_POST['week'], $_POST['term'], $_POST['year'], $link_url);
            if (is_wp_error($saved)) {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($saved->get_error_message()) . '</p></div>';
            } else {
                $message = ($saved === 'archived')
                    ? 'Digital newsletter added and archived successfully!'
                    : 'Digital newsletter added successfully!';
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($message) . '</p></div>';
            }
        }
    }

    // Handle bulk upload
    if (isset($_POST['bulk_upload'])) {
        if (!isset($_POST['bulk_upload_nonce']) || !wp_verify_nonce($_POST['bulk_upload_nonce'], 'bulk_upload_action')) {
            wp_die('Security check failed');
        }

        if (empty($_FILES['newsletter_files']['name'][0])) {
            echo '<div class="notice notice-error is-dismissible"><p>Please select at least one PDF to upload.</p></div>';
            $files = array('name' => array());
        } else {
            $files = $_FILES['newsletter_files'];
        }
        $success_count = 0;
        $archived_count = 0;
        $error_count = 0;

        // Loop through each uploaded file
        for ($i = 0; $i < count($files['name']); $i++) {
            if ($files['error'][$i] === UPLOAD_ERR_OK) {
                $file_name = $files['name'][$i];
                $uploaded_file = array(
                    'name' => $files['name'][$i],
                    'type' => $files['type'][$i],
                    'tmp_name' => $files['tmp_name'][$i],
                    'error' => $files['error'][$i],
                    'size' => $files['size'][$i]
                );

                $checked_name = newsletter_manager_pdf_filename($uploaded_file);
                if (is_wp_error($checked_name)) {
                    $error_count++;
                    echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($file_name) . ': ' . esc_html($checked_name->get_error_message()) . '</p></div>';
                    continue;
                }

                // Extract information from filename
                $name_without_ext = pathinfo($checked_name, PATHINFO_FILENAME);
                
                // Try to extract term, week, and year from filename
                $term = '';
                $week = '';
                $year = '';
                
                // Try new format first (Tm1Wk9...)
                if (preg_match('/Tm(\d+)Wk(\d+).*?(\d{2})$/', $name_without_ext, $matches)) {
                    $term = $matches[1];
                    $week = $matches[2];
                    $year = '20' . $matches[3];
                } 
                // Try alternative formats
                else {
                    // Try to find term
                    if (preg_match('/Term\s*(\d+)|T(\d+)/i', $name_without_ext, $matches)) {
                        $term = $matches[1] ?? $matches[2];
                    }
                    
                    // Try to find week
                    if (preg_match('/Week\s*(\d+)|W(\d+)/i', $name_without_ext, $matches)) {
                        $week = $matches[1] ?? $matches[2];
                    }
                    
                    // Try to find year (2-digit or 4-digit)
                    if (preg_match('/(?:20)?(\d{2})$/', $name_without_ext, $matches)) {
                        $year = '20' . $matches[1];
                    }
                }
                
                // Validate extracted information
                if (empty($term) || empty($week) || empty($year)) {
                    $error_count++;
                    echo '<div class="notice notice-error is-dismissible"><p>Error processing file ' . esc_html($file_name) . ': Could not extract term, week, or year from filename.</p></div>';
                    continue;
                }
                
                $new_filename = newsletter_manager_store_pdf($uploaded_file);
                if (is_wp_error($new_filename)) {
                    $error_count++;
                    echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($new_filename->get_error_message()) . '</p></div>';
                    continue;
                }

                $display_name_format = get_option('newsletter_manager_display_name_format', 'Week [Wk], Term [Tm] [Yr] - [Name]');
                $display_name = str_replace(
                    ['[Wk]', '[Tm]', '[Yr]', '[Name]'],
                    [$week, $term, $year, $name_without_ext],
                    $display_name_format
                );

                $saved = newsletter_manager_insert_entry($display_name, $new_filename, $week, $term, $year);
                if (is_wp_error($saved)) {
                    newsletter_manager_delete_stored_file($new_filename);
                    $error_count++;
                    echo '<div class="notice notice-error is-dismissible"><p>Database error for file ' . esc_html($file_name) . '</p></div>';
                } else {
                    $success_count++;
                    if ($saved === 'archived') {
                        $archived_count++;
                    }
                }
            } else {
                $error_count++;
                echo '<div class="notice notice-error is-dismissible"><p>Upload error for file ' . esc_html($files['name'][$i]) . '</p></div>';
            }
        }
        
        // Show summary
        if ($success_count > 0) {
            $summary = 'Successfully uploaded ' . $success_count . ' file(s).';
            if ($archived_count > 0) {
                $summary .= ' ' . $archived_count . ' from previous years went to the archive.';
            }
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($summary) . '</p></div>';
        }
        if ($error_count > 0) {
            echo '<div class="notice notice-error is-dismissible"><p>Failed to upload ' . esc_html($error_count) . ' file(s).</p></div>';
        }
    }

    ?>
    <div class="wrap">
        <h1 class="wp-heading-inline"><?php echo esc_html(get_admin_page_title()); ?></h1>
        
        <!-- Add action buttons -->
        <a href="#" class="page-title-action" onclick="showAddNewForm()">Add New</a>
        <a href="#" class="page-title-action" onclick="showBulkUploadForm()">Bulk Upload</a>
        <a href="#" class="page-title-action" onclick="showDigitalForm(); return false;">Add Digital Newsletter</a>
        <hr class="wp-header-end">

        <!-- Add New Newsletter Form (hidden by default) -->
        <div id="add-new-form" style="display: none; margin-top: 20px; padding: 20px; background: #f8f9fa; border: 1px solid #ddd;">
            <h3>Add New Newsletter</h3>
            <form method="post" enctype="multipart/form-data">
                <?php wp_nonce_field('add_newsletter_action', 'add_newsletter_nonce'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">File</th>
                        <td>
                            <input type="file" 
                                   name="newsletter_file" 
                                   id="newsletter_file" 
                                   accept=".pdf" 
                                   required 
                                   onchange="parseFileName(this)">
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Week</th>
                        <td>
                            <select name="week" id="week" required>
                                <?php for ($i = 1; $i <= 11; $i++) : ?>
                                    <option value="<?php echo $i; ?>">Week <?php echo $i; ?></option>
                                <?php endfor; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Term</th>
                        <td>
                            <select name="term" id="term" required>
                                <?php for ($i = 1; $i <= 4; $i++) : ?>
                                    <option value="<?php echo $i; ?>">Term <?php echo $i; ?></option>
                                <?php endfor; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Year</th>
                        <td>
                            <select name="year" id="year" required>
                                <?php 
                                $current_year = date('Y');
                                for ($i = $current_year; $i >= $current_year - 5; $i--) : 
                                ?>
                                    <option value="<?php echo $i; ?>"><?php echo $i; ?></option>
                                <?php endfor; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Display Name</th>
                        <td>
                            <input type="text" 
                                   name="display_name" 
                                   id="display_name" 
                                   class="regular-text" 
                                   required>
                        </td>
                    </tr>
                </table>
                <p class="submit">
                    <input type="submit" 
                           name="add_newsletter" 
                           class="button button-primary" 
                           value="Add Newsletter">
                    <button type="button" class="button" onclick="hideAddNewForm()">Cancel</button>
                </p>
            </form>
        </div>

        <!-- Add Digital Newsletter Form (hidden by default) -->
        <div id="digital-form" style="display: none; margin-top: 20px; padding: 20px; background: #f8f9fa; border: 1px solid #ddd;">
            <h3>Add Digital Newsletter</h3>
            <p class="description">For newsletters published online, such as on Naavi / iNewsletter. The website links to the newsletter and it opens in a new tab.</p>
            <form method="post">
                <?php wp_nonce_field('add_digital_action', 'add_digital_nonce'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">Newsletter Link</th>
                        <td>
                            <input type="url"
                                   name="link_url"
                                   id="digital_link_url"
                                   class="regular-text"
                                   placeholder="https://newsletters.naavi.com/i/..."
                                   required>
                            <button type="button" class="button" id="digital_fetch_button" onclick="fetchDigitalDetails()">Get Details</button>
                            <p class="description" id="digital_fetch_info">Paste the link, then click Get Details to fill in the name and year.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Week</th>
                        <td>
                            <select name="week" id="digital_week" required onchange="updateDigitalDisplayName()">
                                <?php for ($i = 1; $i <= 11; $i++) : ?>
                                    <option value="<?php echo $i; ?>">Week <?php echo $i; ?></option>
                                <?php endfor; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Term</th>
                        <td>
                            <select name="term" id="digital_term" required onchange="updateDigitalDisplayName()">
                                <?php for ($i = 1; $i <= 4; $i++) : ?>
                                    <option value="<?php echo $i; ?>">Term <?php echo $i; ?></option>
                                <?php endfor; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Year</th>
                        <td>
                            <select name="year" id="digital_year" required onchange="updateDigitalDisplayName()">
                                <?php
                                $current_year = date('Y');
                                for ($i = $current_year; $i >= $current_year - 5; $i--) :
                                ?>
                                    <option value="<?php echo $i; ?>"><?php echo $i; ?></option>
                                <?php endfor; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Display Name</th>
                        <td>
                            <input type="text"
                                   name="display_name"
                                   id="digital_display_name"
                                   class="regular-text"
                                   required>
                        </td>
                    </tr>
                </table>
                <p class="submit">
                    <input type="submit"
                           name="add_digital_newsletter"
                           class="button button-primary"
                           value="Add Digital Newsletter">
                    <button type="button" class="button" onclick="hideDigitalForm()">Cancel</button>
                </p>
            </form>
        </div>

        <!-- Bulk Upload Form (hidden by default) -->
        <div id="bulk-upload-form" style="display: none; margin-top: 20px; padding: 20px; background: #f8f9fa; border: 1px solid #ddd;">
            <h3>Bulk Upload Newsletters</h3>
            <form method="post" enctype="multipart/form-data">
                <?php wp_nonce_field('bulk_upload_action', 'bulk_upload_nonce'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">Files</th>
                        <td>
                            <input type="file" 
                                   name="newsletter_files[]" 
                                   multiple 
                                   accept=".pdf">
                            <p class="description">Select multiple PDF files to upload. The term, year, and week are read from the filenames. Files from previous years go straight to the archive.</p>
                        </td>
                    </tr>
                </table>
                <p class="submit">
                    <input type="submit" 
                           name="bulk_upload" 
                           class="button button-primary" 
                           value="Upload Files">
                    <button type="button" class="button" onclick="hideBulkUploadForm()">Cancel</button>
                </p>
            </form>
        </div>

        <!-- Add JavaScript for form toggling -->
        <script>
            // Add this at the beginning of your script to get the format template
            var displayNameFormat = '<?php echo esc_js(get_option('newsletter_manager_display_name_format', 'Week [Wk], Term [Tm] [Yr] - [Name]')); ?>';

            function showAddNewForm() {
                document.getElementById('add-new-form').style.display = 'block';
                document.getElementById('bulk-upload-form').style.display = 'none';
                document.getElementById('digital-form').style.display = 'none';
            }

            function hideAddNewForm() {
                document.getElementById('add-new-form').style.display = 'none';
            }

            function showBulkUploadForm() {
                document.getElementById('bulk-upload-form').style.display = 'block';
                document.getElementById('add-new-form').style.display = 'none';
                document.getElementById('digital-form').style.display = 'none';
            }

            function hideBulkUploadForm() {
                document.getElementById('bulk-upload-form').style.display = 'none';
            }

            // Digital (online) newsletters
            var digitalFetchNonce = '<?php echo esc_js(wp_create_nonce('newsletter_manager_fetch_link')); ?>';
            var digitalTitle = '';

            function showDigitalForm() {
                document.getElementById('digital-form').style.display = 'block';
                document.getElementById('add-new-form').style.display = 'none';
                document.getElementById('bulk-upload-form').style.display = 'none';
            }

            function hideDigitalForm() {
                document.getElementById('digital-form').style.display = 'none';
            }

            // Rebuild the display name from the fetched title when week, term or year change
            function updateDigitalDisplayName() {
                if (!digitalTitle) {
                    return;
                }
                document.getElementById('digital_display_name').value = formatDisplayName(
                    digitalTitle,
                    document.getElementById('digital_week').value,
                    document.getElementById('digital_term').value,
                    document.getElementById('digital_year').value
                );
            }

            function fetchDigitalDetails() {
                var url = document.getElementById('digital_link_url').value.trim();
                var info = document.getElementById('digital_fetch_info');
                var button = document.getElementById('digital_fetch_button');

                if (!url) {
                    info.textContent = 'Paste the newsletter link first.';
                    return;
                }

                button.disabled = true;
                info.textContent = 'Reading newsletter...';

                var body = new URLSearchParams();
                body.append('action', 'newsletter_manager_fetch_link_meta');
                body.append('nonce', digitalFetchNonce);
                body.append('url', url);

                fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
                    .then(function(response) { return response.json().catch(function() { return null; }); })
                    .then(function(result) {
                        if (!result || !result.success) {
                            info.textContent = (result && typeof result.data === 'string') ? result.data : 'Could not read that page.';
                            return;
                        }
                        var meta = result.data;
                        var yearSelect = document.getElementById('digital_year');
                        if (meta.year && yearSelect.querySelector('option[value="' + meta.year + '"]')) {
                            yearSelect.value = meta.year;
                        }
                        digitalTitle = meta.title || '';
                        updateDigitalDisplayName();

                        var found = [];
                        if (meta.full_title) { found.push(meta.full_title); }
                        if (meta.date) { found.push('published ' + meta.date); }
                        info.textContent = found.length
                            ? 'Found: ' + found.join(', ') + '. Check the week and term.'
                            : 'No details found. Fill in the display name yourself.';
                    })
                    .catch(function() {
                        info.textContent = 'Could not read that page.';
                    })
                    .then(function() {
                        button.disabled = false;
                    });
            }
            
            // Toggle inline edit form visibility
            function toggleEditForm(id) {
                var editRow = document.getElementById('edit-row-' + id);
                if (editRow.style.display === 'none' || editRow.style.display === '') {
                    // Hide any other open edit forms first
                    var allEditRows = document.getElementsByClassName('edit-form-row');
                    for (var i = 0; i < allEditRows.length; i++) {
                        allEditRows[i].style.display = 'none';
                    }
                    // Show this edit form
                    editRow.style.display = 'table-row';
                    
                    // Optional: highlight the row being edited
                    document.getElementById('row-' + id).style.backgroundColor = '#f0f7ff';
                } else {
                    // Hide this edit form
                    editRow.style.display = 'none';
                    
                    // Remove highlight
                    document.getElementById('row-' + id).style.backgroundColor = '';
                }
            }

            function formatDisplayName(fileName, week, term, year) {
                var format = displayNameFormat;
                
                // Replace the placeholders with actual values
                format = format.replace('[Wk]', week || '');
                format = format.replace('[Tm]', term || '');
                format = format.replace('[Yr]', year || '');
                format = format.replace('[Name]', fileName || '');
                
                return format;
            }

            function parseFileName(input) {
                if (input.files && input.files[0]) {
                    var fileName = input.files[0].name;

                    // Remove file extension
                    fileName = fileName.replace(/\.[^/.]+$/, "");

                    var weekNum = '';
                    var termNum = '';
                    var year = '';

                    // 1. Try the "New Format" (e.g., Tm1Wk9...25)
                    var newFormatMatch = fileName.match(/Tm(\d+)Wk(\d+)/i);

                    if (newFormatMatch) {
                        termNum = newFormatMatch[1];
                        weekNum = newFormatMatch[2];
                        document.getElementById('term').value = termNum;
                        document.getElementById('week').value = weekNum;

                        // Try to find year in format "25" or "2025" at the end
                        var yearMatch = fileName.match(/(\d{2})$/);
                        if (yearMatch) {
                            year = '20' + yearMatch[1];
                            document.getElementById('year').value = year;
                        }
                    } 
                    else {
                        // 2. Try the 6-digit format (WWTTYY) - e.g., 010226.pdf
                        // This looks for exactly 6 digits at the start of the filename
                        var sixDigitMatch = fileName.match(/^(\d{2})(\d{2})(\d{2})/);

                        if (sixDigitMatch) {
                            weekNum = parseInt(sixDigitMatch[1], 10); // Week (e.g., 01 -> 1)
                            termNum = parseInt(sixDigitMatch[2], 10); // Term (e.g., 02 -> 2)
                            year = '20' + sixDigitMatch[3];           // Year (e.g., 26 -> 2026)

                            document.getElementById('week').value = weekNum;
                            document.getElementById('term').value = termNum;
                            document.getElementById('year').value = year;
                        } 
                        else {
                            // 3. Fallback to loose formats (Week 5, W5, Term 2, T2)
                            
                            // Week number
                            var weekMatch = fileName.match(/Week\s*(\d+)|W(\d+)/i);
                            if (weekMatch) {
                                weekNum = weekMatch[1] ?? weekMatch[2];
                                document.getElementById('week').value = weekNum;
                            }

                            // Term number
                            var termMatch = fileName.match(/Term\s*(\d+)|T(\d+)/i);
                            if (termMatch) {
                                termNum = termMatch[1] || termMatch[2];
                                document.getElementById('term').value = termNum;
                            }

                            // Year (4-digit format, e.g., 2026)
                            var yearMatch = fileName.match(/(20\d{2})/);
                            if (yearMatch) {
                                year = yearMatch[1];
                                document.getElementById('year').value = year;
                            }
                        }
                    }

                    // Format the display name according to the template
                    var displayName = formatDisplayName(fileName, weekNum, termNum, year);
                    document.getElementById('display_name').value = displayName;
                }
            }
        </script>

        <!-- Current Newsletters Table -->
        <div style="margin-top: 20px;">
            <h3>Current Newsletters</h3>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th scope="col">Display Name</th>
                        <th scope="col">File / Link</th>
                        <th scope="col">Week</th>
                        <th scope="col">Term</th>
                        <th scope="col">Year</th>
                        <th scope="col">Created Date</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $entries = $wpdb->get_results("SELECT * FROM $table_name ORDER BY year DESC, term ASC, week ASC");
                    foreach ($entries as $entry) :
                        $delete_nonce = wp_create_nonce('delete_newsletter_' . $entry->id);
                        $edit_nonce = wp_create_nonce('edit_newsletter_' . $entry->id);
                    ?>
                        <tr id="row-<?php echo $entry->id; ?>">
                            <td><?php echo esc_html($entry->display_name); ?></td>
                            <td style="word-break: break-all;"><?php if (!empty($entry->link_url)) : ?>Digital: <a href="<?php echo esc_url($entry->link_url); ?>" target="_blank" rel="noopener"><?php echo esc_html($entry->link_url); ?></a><?php else : ?><?php echo esc_html($entry->file_name); ?><?php endif; ?></td>
                            <td>Week <?php echo esc_html($entry->week); ?></td>
                            <td>Term <?php echo esc_html($entry->term); ?></td>
                            <td><?php echo esc_html($entry->year); ?></td>
                            <td><?php echo esc_html(date('Y-m-d', strtotime($entry->created_at))); ?></td>
                            <td>
                                <a href="#" class="button button-small" onclick="toggleEditForm(<?php echo $entry->id; ?>); return false;">Edit</a>
                                <a href="?page=newsletter-manager&action=delete&id=<?php echo $entry->id; ?>&_wpnonce=<?php echo $delete_nonce; ?>" 
                                   class="button button-small button-link-delete" 
                                   onclick="return confirm('Are you sure you want to delete this newsletter?');">Delete</a>
                            </td>
                        </tr>
                        <!-- Add edit form row (hidden by default) -->
                        <tr id="edit-row-<?php echo $entry->id; ?>" class="edit-form-row" style="display: none;">
                            <td colspan="7" style="padding: 15px; background-color: #f9f9f9; border-bottom: 1px solid #ddd;">
                                <form method="post" enctype="multipart/form-data">
                                    <?php wp_nonce_field('update_newsletter_action', 'update_newsletter_nonce'); ?>
                                    <input type="hidden" name="entry_id" value="<?php echo $entry->id; ?>">
                                    <table class="form-table">
                                        <?php if (!empty($entry->link_url)) : ?>
                                        <tr>
                                            <th scope="row">Newsletter Link</th>
                                            <td>
                                                <input type="url" name="link_url" class="regular-text" required value="<?php echo esc_attr($entry->link_url); ?>">
                                                <p class="description">Digital newsletter. The website links to this address.</p>
                                            </td>
                                        </tr>
                                        <?php else : ?>
                                        <tr>
                                            <th scope="row">Current File</th>
                                            <td>
                                                <?php echo esc_html($entry->file_name); ?>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row">Rename File</th>
                                            <td>
                                                <input type="text" 
                                                       name="new_filename" 
                                                       class="regular-text" 
                                                       placeholder="New filename (without extension)">
                                                <p class="description">Leave blank to keep the current filename. Enter only the name without .pdf extension.</p>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row">Or Replace File</th>
                                            <td>
                                                <input type="file" name="newsletter_file" accept=".pdf">
                                                <p class="description">Upload a new file to replace the current one. This will override the rename option above.</p>
                                            </td>
                                        </tr>
                                        <?php endif; ?>
                                        <tr>
                                            <th scope="row">Week</th>
                                            <td>
                                                <select name="week" required>
                                                    <?php for ($i = 1; $i <= 11; $i++) : ?>
                                                        <option value="<?php echo $i; ?>" <?php selected($entry->week, $i); ?>>Week <?php echo $i; ?></option>
                                                    <?php endfor; ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row">Term</th>
                                            <td>
                                                <select name="term" required>
                                                    <?php for ($i = 1; $i <= 4; $i++) : ?>
                                                        <option value="<?php echo $i; ?>" <?php selected($entry->term, $i); ?>>Term <?php echo $i; ?></option>
                                                    <?php endfor; ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row">Year</th>
                                            <td>
                                                <select name="year" required>
                                                    <?php 
                                                    $current_year = date('Y');
                                                    for ($i = $current_year; $i >= $current_year - 5; $i--) : 
                                                    ?>
                                                        <option value="<?php echo $i; ?>" <?php selected($entry->year, $i); ?>><?php echo $i; ?></option>
                                                    <?php endfor; ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row">Display Name</th>
                                            <td>
                                                <input type="text" name="display_name" class="regular-text" required value="<?php echo esc_attr($entry->display_name); ?>">
                                            </td>
                                        </tr>
                                    </table>
                                    <p class="submit">
                                        <input type="submit" name="update_newsletter" class="button button-primary" value="Update Newsletter">
                                        <button type="button" class="button" onclick="toggleEditForm(<?php echo $entry->id; ?>)">Cancel</button>
                                    </p>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($entries)) : ?>
                        <tr>
                            <td colspan="7">No newsletters found.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
}

function newsletter_manager_format_year_counts($counts) {
    if (empty($counts)) {
        return 'none';
    }

    $parts = array();
    foreach ($counts as $count) {
        $parts[] = intval($count->year) . ': ' . intval($count->total);
    }

    return implode(', ', $parts);
}

// Create the settings page content
function newsletter_manager_settings_page() {
    if (!current_user_can('manage_options')) {
        wp_die('You do not have sufficient permissions to access this page.');
    }
    
    global $wpdb;
    $table_name = $wpdb->prefix . 'newsletter_manager_entries';
    $archive_table_name = $wpdb->prefix . 'newsletter_manager_entries_archive';
    
    $settings_notice = '';
    $diagnostics_html = '';

    if (isset($_POST['save_admin_settings'])) {
        if (!isset($_POST['admin_settings_nonce']) || !wp_verify_nonce($_POST['admin_settings_nonce'], 'admin_settings_action')) {
            wp_die('Security check failed');
        }

        if (isset($_POST['display_name_format'])) {
            update_option('newsletter_manager_display_name_format', sanitize_text_field(wp_unslash($_POST['display_name_format'])));
        }

        $auto_archive = isset($_POST['auto_archive_enabled']) ? '1' : '0';
        update_option('newsletter_manager_auto_archive', $auto_archive);
        $settings_notice = '<div class="notice notice-success is-dismissible"><p>Settings saved successfully!</p></div>';
    }

    if (isset($_POST['clear_database'])) {
        if (!isset($_POST['clear_database_nonce']) || !wp_verify_nonce($_POST['clear_database_nonce'], 'clear_database_action')) {
            wp_die('Security check failed');
        }

        foreach (array($table_name, $archive_table_name) as $clear_table) {
            $file_names = $wpdb->get_col("SELECT file_name FROM $clear_table");
            if ($file_names) {
                foreach ($file_names as $file_name) {
                    newsletter_manager_delete_stored_file($file_name);
                }
            }
            $wpdb->query("DELETE FROM $clear_table");
        }

        $settings_notice = '<div class="notice notice-success is-dismissible"><p>All current and archived newsletters have been deleted.</p></div>';
    }

    if (isset($_POST['archive_old_entries'])) {
        if (!isset($_POST['archive_nonce']) || !wp_verify_nonce($_POST['archive_nonce'], 'archive_entries_action')) {
            wp_die('Security check failed');
        }

        $archived_count = newsletter_manager_process_archiving();
        if ($archived_count > 0) {
            $settings_notice = '<div class="notice notice-success is-dismissible"><p>' . esc_html($archived_count) . ' newsletters have been moved to the archive.</p></div>';
        } else {
            $settings_notice = '<div class="notice notice-info is-dismissible"><p>No newsletters from previous years found to archive.</p></div>';
        }
    }

    if (isset($_POST['archive_specific_year'])) {
        if (!isset($_POST['archive_specific_year_nonce']) || !wp_verify_nonce($_POST['archive_specific_year_nonce'], 'archive_specific_year_action')) {
            wp_die('Security check failed');
        }

        $year_to_archive = isset($_POST['year_to_archive']) ? intval($_POST['year_to_archive']) : 0;
        if ($year_to_archive > 0) {
            $archived_count = newsletter_manager_archive_specific_year($year_to_archive);
            if ($archived_count > 0) {
                $settings_notice = '<div class="notice notice-success is-dismissible"><p>' . esc_html($archived_count) . ' newsletters from ' . esc_html($year_to_archive) . ' have been moved to the archive.</p></div>';
            } else {
                $settings_notice = '<div class="notice notice-info is-dismissible"><p>No newsletters found from ' . esc_html($year_to_archive) . ' to archive.</p></div>';
            }
        }
    }

    if (isset($_POST['debug_archive'])) {
        if (!isset($_POST['debug_archive_nonce']) || !wp_verify_nonce($_POST['debug_archive_nonce'], 'debug_archive_action')) {
            wp_die('Security check failed');
        }

        $upload_dir = newsletter_manager_get_upload_dir();
        $next_archive = wp_next_scheduled('newsletter_manager_daily_archive_check');
        $active_counts = $wpdb->get_results("SELECT year, COUNT(*) AS total FROM $table_name GROUP BY year ORDER BY year DESC");
        $archive_counts = $wpdb->get_results("SELECT year, COUNT(*) AS total FROM $archive_table_name GROUP BY year ORDER BY year DESC");

        $diagnostics_html = '<div class="notice notice-info"><p><strong>Archive diagnostics.</strong> This report does not move or delete newsletters.</p>';
        $diagnostics_html .= '<p>Auto archive: ' . esc_html(get_option('newsletter_manager_auto_archive', '0') === '1' ? 'on' : 'off') . '</p>';
        $diagnostics_html .= '<p>Next automatic check: ' . esc_html($next_archive ? date_i18n('Y-m-d H:i', $next_archive) : 'not scheduled') . '</p>';
        $diagnostics_html .= '<p>Upload folder writable: ' . esc_html(is_writable($upload_dir['path']) ? 'yes' : 'no') . '</p>';
        $diagnostics_html .= '<p>Current newsletters: ' . esc_html(newsletter_manager_format_year_counts($active_counts)) . '</p>';
        $diagnostics_html .= '<p>Archived newsletters: ' . esc_html(newsletter_manager_format_year_counts($archive_counts)) . '</p>';
        $diagnostics_html .= '</div>';
    }
    
    ?>
    <div class="wrap">
        <h1><?php echo esc_html(get_admin_page_title()); ?></h1>
        <?php echo $settings_notice; ?>
        <?php echo $diagnostics_html; ?>
        
        <!-- Admin Settings -->
        <div style="margin-top: 20px; padding: 20px; background: #f8f9fa; border: 1px solid #ddd;">
            <h3>Settings</h3>
            <form method="post" action="">
                <?php wp_nonce_field('admin_settings_action', 'admin_settings_nonce'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row" colspan="2">
                            <h4>Display Name Format</h4>
                            <p class="description">
                                Use these keys in your format:<br>
                                [Tm] = Term number<br>
                                [Wk] = Week number<br>
                                [Yr] = Year (20XX)<br>
                                [Name] = Original filename (without extension)
                            </p>
                        </th>
                    </tr>
                    <tr>
                        <th scope="row">Format Template</th>
                        <td>
                            <input type="text" 
                                   name="display_name_format" 
                                   class="regular-text"
                                   value="<?php echo esc_attr(get_option('newsletter_manager_display_name_format', 'Week [Wk], Term [Tm] [Yr] - [Name]')); ?>"
                                   placeholder="Week [Wk], Term [Tm] [Yr] - [Name]">
                            <p class="description">Example output: "Week 8, Term 1 2025 - WHNews20thMar"</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Auto Archive</th>
                        <td>
                            <label>
                                <input type="checkbox" 
                                       name="auto_archive_enabled" 
                                       value="1" 
                                       <?php checked(get_option('newsletter_manager_auto_archive', '0'), '1'); ?>>
                                Automatically archive newsletters from previous years
                            </label>
                            <p class="description">When enabled, newsletters from previous years will be automatically moved to the archive.</p>
                        </td>
                    </tr>
                </table>
                <p class="submit">
                    <input type="submit" name="save_admin_settings" class="button button-primary" value="Save Settings">
                </p>
            </form>

    

            

            <!-- Shortcodes Section -->
            <div style="margin-top: 30px;">
                <h3>Available Shortcodes</h3>
                <table class="widefat" style="margin-top: 10px;">
                    <thead>
                        <tr>
                            <th>Shortcode</th>
                            <th>Description</th>
                            <th>Example Usage</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><code>[newsletter_list]</code></td>
                            <td>Displays a list of all entries</td>
                            <td><code>[newsletter_list order="ASC"]</code></td>
                        </tr>
                        <tr>
                            <td><code>[newsletter_term]</code></td>
                            <td>Shows entries for a specific term</td>
                            <td><code>[newsletter_term term="1" order="DESC"]</code></td>
                        </tr>
                        <tr>
                            <td><code>[newsletter_week]</code></td>
                            <td>Shows entries for a specific week</td>
                            <td><code>[newsletter_week week="1" order="DESC"]</code></td>
                        </tr>
                        <tr>
                            <td><code>[newsletter_latest]</code></td>
                            <td>Shows the most recent entries</td>
                            <td><code>[newsletter_latest limit="5" order="DESC"]</code></td>
                        </tr>
                        <tr>
                            <td><code>[newsletter_archive]</code></td>
                            <td>Shows archived entries</td>
                            <td><code>[newsletter_archive year="2023" order="DESC"]</code></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Clear Database Section -->
            <div style="margin-top: 30px;">
                <h3>Database Management</h3>
                <form method="post" action="" onsubmit="return confirm('WARNING: This will delete every current and archived newsletter, including the PDF files. Are you sure you want to proceed?');">
                    <?php wp_nonce_field('clear_database_action', 'clear_database_nonce'); ?>
                    <p class="description">This deletes every current and archived newsletter and the PDF files stored for them. It cannot be undone.</p>
                    <p class="submit">
                        <input type="submit" name="clear_database" class="button button-link-delete" value="Clear Database">
                    </p>
                </form>
            </div>

            <!-- Database Overview Section -->
            <div style="margin-top: 30px; padding: 20px; background: #f8f9fa; border: 1px solid #ddd;">
                <h3>Debug Information (Admin Only)</h3>
                
                <!-- Active Newsletters Database -->
                <h4>Table Name: <?php echo $wpdb->prefix; ?>newsletter_manager_entries</h4>
                <pre style="background: #f0f0f0; padding: 15px; overflow: auto;">
<?php
$table_name = $wpdb->prefix . 'newsletter_manager_entries';
$active_entries = $wpdb->get_results("SELECT * FROM $table_name ORDER BY id ASC", ARRAY_A);
print_r($active_entries);
?>
                </pre>

                <!-- Archived Newsletters Database -->
                <h4>Table Name: <?php echo $wpdb->prefix; ?>newsletter_manager_entries_archive</h4>
                <pre style="background: #f0f0f0; padding: 15px; overflow: auto;">
<?php
$archive_table_name = $wpdb->prefix . 'newsletter_manager_entries_archive';
$archived_entries = $wpdb->get_results("SELECT * FROM $archive_table_name ORDER BY id ASC", ARRAY_A);
print_r($archived_entries);
?>
                </pre>
            </div>

            <!-- Debug Archive Function -->
            <div style="margin-top: 30px; padding: 15px; background-color: #f9f9f9; border: 1px solid #ddd;">
                <h3>Archive Troubleshooting</h3>
                <form method="post" action="">
                    <?php wp_nonce_field('debug_archive_action', 'debug_archive_nonce'); ?>
                    <p class="description">
                        Shows whether auto archive is on, when the next check runs, and how many newsletters are stored for each year. It does not move or delete anything.
                    </p>
                    <p class="submit">
                        <input type="submit" 
                               name="debug_archive" 
                               class="button" 
                               value="Run Archive Diagnostics">
                    </p>
                </form>
            </div>
        </div>
    </div>
    <?php
}

// Initialize plugin
function newsletter_manager_init() {
    // Add initialization code here
}
add_action('init', 'newsletter_manager_init');

// Add shortcode functions
add_shortcode('newsletter_list', 'newsletter_manager_list_shortcode');
add_shortcode('newsletter_term', 'newsletter_manager_term_shortcode');
add_shortcode('newsletter_week', 'newsletter_manager_week_shortcode');
add_shortcode('newsletter_latest', 'newsletter_manager_latest_shortcode');
add_shortcode('newsletter_archive', 'newsletter_manager_archive_shortcode');

// Display all entries
function newsletter_manager_list_shortcode($atts) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'newsletter_manager_entries';
    
    // Parse attributes
    $args = shortcode_atts(array(
        'term' => '',
        'week' => '',
        'order' => 'ASC'     // Default ascending order
    ), $atts);
    
    // Build query
    $query = "SELECT * FROM $table_name WHERE 1=1";
    if (!empty($args['term'])) {
        $query .= $wpdb->prepare(" AND term = %d", intval($args['term']));
    }
    if (!empty($args['week'])) {
        $query .= $wpdb->prepare(" AND week = %d", intval($args['week']));
    }

    // Handle ordering
    $order = strtoupper($args['order']) === 'DESC' ? 'DESC' : 'ASC';
    $query .= " ORDER BY term $order, week $order";
    
    $entries = $wpdb->get_results($query);
    $upload_dir = newsletter_manager_get_upload_dir();
    
    $output = '<div class="newsletter_manager-entries">';
    
    if (!empty($entries)) {
        $output .= '<ul style="list-style: none; padding-left: 0;">';
        foreach ($entries as $entry) {
            $file_url = newsletter_manager_entry_url($entry, $upload_dir);
            $output .= sprintf(
                '<li style="margin-bottom: 10px;"><a href="%s" target="_blank">%s</a></li>',
                esc_url($file_url),
                esc_html($entry->display_name)
            );
        }
        $output .= '</ul>';
    } else {
        $output .= '<p>No entries found.</p>';
    }
    
    $output .= '</div>';
    return $output;
}

// Display entries for specific term
function newsletter_manager_term_shortcode($atts) {
    $args = shortcode_atts(array(
        'term' => '1',
        'order' => 'ASC'
    ), $atts);
    
    return newsletter_manager_list_shortcode(array(
        'term' => $args['term'],
        'order' => $args['order']
    ));
}

// Display entries for specific week
function newsletter_manager_week_shortcode($atts) {
    $args = shortcode_atts(array(
        'week' => '1',
        'order' => 'ASC'
    ), $atts);
    
    return newsletter_manager_list_shortcode(array(
        'week' => $args['week'],
        'order' => $args['order']
    ));
}

// Display latest entries
function newsletter_manager_latest_shortcode($atts) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'newsletter_manager_entries';
    
    $args = shortcode_atts(array(
        'limit' => '5',
        'order' => 'DESC'
    ), $atts);
    
    $limit = intval($args['limit']);
    $order = strtoupper($args['order']) === 'DESC' ? 'DESC' : 'ASC';
    
    $entries = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $table_name ORDER BY term $order, week $order LIMIT %d",
        $limit
    ));
    
    $upload_dir = newsletter_manager_get_upload_dir();
    
    $output = '<div class="newsletter_manager-entries">';
    
    if (!empty($entries)) {
        $output .= '<ul style="list-style: none; padding-left: 0;">';
        foreach ($entries as $entry) {
            $file_url = newsletter_manager_entry_url($entry, $upload_dir);
            $output .= sprintf(
                '<li style="margin-bottom: 10px;"><a href="%s" target="_blank">%s</a></li>',
                esc_url($file_url),
                esc_html($entry->display_name)
            );
        }
        $output .= '</ul>';
    } else {
        $output .= '<p>No entries found.</p>';
    }
    
    $output .= '</div>';
    return $output;
}

// Display archived entries with hierarchical structure and dropdowns
function newsletter_manager_archive_shortcode($atts) {
    global $wpdb;
    $archive_table_name = $wpdb->prefix . 'newsletter_manager_entries_archive';
    
    $args = shortcode_atts(array(
        'year' => '',
        'order' => 'DESC'
    ), $atts);
    
    $query = "SELECT * FROM $archive_table_name WHERE 1=1";
    if (!empty($args['year'])) {
        $query .= $wpdb->prepare(" AND year = %d", intval($args['year']));
    }
    
    $order = strtoupper($args['order']) === 'DESC' ? 'DESC' : 'ASC';
    $query .= " ORDER BY year $order, term $order, week $order";
    
    $entries = $wpdb->get_results($query);
    $upload_dir = newsletter_manager_get_upload_dir();
    
    // Add the required CSS for dropdowns
    $output = '
    <style>
        .archive-dropdown {
            margin-bottom: 10px;
        }
        .archive-dropdown summary {
            cursor: pointer;
            padding: 10px;
            background-color: #f0f0f0;
            border: 1px solid #ddd;
            border-radius: 4px;
        }
        .archive-dropdown summary:hover {
            background-color: #e0e0e0;
        }
        .year-dropdown {
            margin-left: 20px;
            margin-bottom: 10px;
        }
        .term-section {
            margin-left: 40px;
            margin-bottom: 10px;
        }
        .archive-entries {
            list-style: none;
            padding-left: 20px;
        }
    </style>';
    
    $output .= '<div class="newsletter_manager-archive-entries">';
    
    if (!empty($entries)) {
        // Main Archive dropdown
        $output .= '<details class="archive-dropdown">';
        $output .= '<summary><strong>Archive</strong></summary>';
        
        // Group entries by year and term
        $grouped_entries = array();
        foreach ($entries as $entry) {
            $grouped_entries[$entry->year][$entry->term][] = $entry;
        }
        
        // Sort years in descending order
        krsort($grouped_entries);
        
        foreach ($grouped_entries as $year => $terms) {
            // Year dropdown
            $output .= '<details class="year-dropdown">';
            $output .= sprintf('<summary><strong>%d</strong></summary>', $year);
            
            // Sort terms
            ksort($terms);
            
            foreach ($terms as $term => $term_entries) {
                $output .= '<div class="term-section">';
                $output .= sprintf('<h4>Term %d</h4>', $term);
                $output .= '<ul class="archive-entries">';
                
                // Sort entries by week
                usort($term_entries, function($a, $b) {
                    return $a->week - $b->week;
                });
                
                foreach ($term_entries as $entry) {
                    $file_url = newsletter_manager_entry_url($entry, $upload_dir);
                    $output .= sprintf(
                        '<li><a href="%s" target="_blank">%s</a></li>',
                        esc_url($file_url),
                        esc_html($entry->display_name)
                    );
                }
                $output .= '</ul>';
                $output .= '</div>';
            }
            $output .= '</details>'; // Close year dropdown
        }
        $output .= '</details>'; // Close main archive dropdown
    } else {
        $output .= '<p>No archived entries found.</p>';
    }
    
    $output .= '</div>';
    return $output;
}

// Create the archive page content
function newsletter_manager_archive_page() {
    if (!current_user_can('upload_files')) {
        wp_die('You do not have sufficient permissions to access this page.');
    }

    global $wpdb;
    $archive_table_name = $wpdb->prefix . 'newsletter_manager_entries_archive';

    // Handle delete action
    if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['id'])) {
        $id = intval($_GET['id']);
        if (isset($_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'delete_archive_entry_' . $id)) {
            // Get file name before deleting the entry
            $entry = $wpdb->get_row($wpdb->prepare("SELECT file_name FROM $archive_table_name WHERE id = %d", $id));
            
            if ($entry) {
                newsletter_manager_delete_stored_file($entry->file_name);

                // Delete the database entry
                $wpdb->delete(
                    $archive_table_name,
                    array('id' => $id),
                    array('%d')
                );
                
                echo '<div class="notice notice-success is-dismissible"><p>Archived newsletter deleted successfully!</p></div>';
            }
        } else {
            echo '<div class="notice notice-error is-dismissible"><p>Security check failed.</p></div>';
        }
    }

    // Handle update submission
    if (isset($_POST['update_archive_entry'])) {
        if (!isset($_POST['update_archive_nonce']) || 
            !wp_verify_nonce($_POST['update_archive_nonce'], 'update_archive_action')) {
            wp_die('Security check failed');
        }

        $id = intval($_POST['entry_id']);
        $display_name = sanitize_text_field(wp_unslash($_POST['display_name']));
        $week = intval($_POST['week']);
        $term = intval($_POST['term']);
        $year = intval($_POST['year']);

        $update_data = array(
            'display_name' => $display_name,
            'week' => $week,
            'term' => $term,
            'year' => $year
        );
        $update_format = array('%s', '%d', '%d', '%d');

        $current_entry = $wpdb->get_row($wpdb->prepare("SELECT file_name, link_url FROM $archive_table_name WHERE id = %d", $id));
        if (!$current_entry) {
            echo '<div class="notice notice-error is-dismissible"><p>Archived newsletter not found.</p></div>';
            return;
        }

        if (!empty($current_entry->link_url)) {
            // Digital newsletter: the link can be changed, there is no file
            $new_link = newsletter_manager_clean_url(isset($_POST['link_url']) ? wp_unslash($_POST['link_url']) : '');
            if ($new_link === '') {
                echo '<div class="notice notice-error is-dismissible"><p>Enter a full web address starting with https://</p></div>';
                return;
            }
            if ($new_link !== $current_entry->link_url && newsletter_manager_link_exists($new_link, $archive_table_name, $id)) {
                echo '<div class="notice notice-error is-dismissible"><p>That newsletter link has already been added.</p></div>';
                return;
            }
            $update_data['link_url'] = $new_link;
            $update_format[] = '%s';
        } else {
            $new_filename = newsletter_manager_replace_or_rename($current_entry->file_name);
            if (is_wp_error($new_filename)) {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($new_filename->get_error_message()) . '</p></div>';
                return;
            }

            if ($new_filename !== basename($current_entry->file_name)) {
                $update_data['file_name'] = $new_filename;
                $update_format[] = '%s';
            }
        }

        // Update database
        $result = $wpdb->update(
            $archive_table_name,
            $update_data,
            array('id' => $id),
            $update_format,
            array('%d')
        );

        if ($result !== false) {
            echo '<div class="notice notice-success is-dismissible"><p>Archived newsletter updated successfully!</p></div>';
        } else {
            echo '<div class="notice notice-error is-dismissible"><p>Error updating archived newsletter.</p></div>';
        }
    }
    
    // Handle restore action (move from archive back to main table)
    if (isset($_GET['action']) && $_GET['action'] === 'restore' && isset($_GET['id'])) {
        $id = intval($_GET['id']);
        if (isset($_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'restore_archive_entry_' . $id)) {
            $table_name = $wpdb->prefix . 'newsletter_manager_entries';
            
            // Get the archive entry
            $entry = $wpdb->get_row($wpdb->prepare("SELECT * FROM $archive_table_name WHERE id = %d", $id));
            
            if ($entry) {
                // Insert into main table
                $result = $wpdb->insert(
                    $table_name,
                    array(
                        'display_name' => $entry->display_name,
                        'file_name' => $entry->file_name,
                        'link_url' => $entry->link_url,
                        'week' => $entry->week,
                        'term' => $entry->term,
                        'year' => $entry->year,
                        'created_at' => $entry->created_at
                    ),
                    array('%s', '%s', '%s', '%d', '%d', '%d', '%s')
                );
                
                if ($result) {
                    // Delete from archive table
                    $wpdb->delete(
                        $archive_table_name,
                        array('id' => $id),
                        array('%d')
                    );
                    
                    echo '<div class="notice notice-success is-dismissible"><p>Newsletter restored from archive successfully!</p></div>';
                } else {
                    echo '<div class="notice notice-error is-dismissible"><p>Error restoring newsletter from archive.</p></div>';
                }
            }
        } else {
            echo '<div class="notice notice-error is-dismissible"><p>Security check failed.</p></div>';
        }
    }
    
    ?>
    <div class="wrap">
        <h1><?php echo esc_html(get_admin_page_title()); ?></h1>

        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th scope="col">Display Name</th>
                    <th scope="col">File / Link</th>
                    <th scope="col">Week</th>
                    <th scope="col">Term</th>
                    <th scope="col">Year</th>
                    <th scope="col">Archived Date</th>
                    <th scope="col">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $entries = $wpdb->get_results("SELECT * FROM $archive_table_name ORDER BY year DESC, term ASC, week ASC");
                foreach ($entries as $entry) :
                    $delete_nonce = wp_create_nonce('delete_archive_entry_' . $entry->id);
                    $restore_nonce = wp_create_nonce('restore_archive_entry_' . $entry->id);
                    $edit_nonce = wp_create_nonce('edit_archive_entry_' . $entry->id);
                    ?>
                    <tr id="archive-row-<?php echo $entry->id; ?>">
                        <td><?php echo esc_html($entry->display_name); ?></td>
                        <td style="word-break: break-all;"><?php if (!empty($entry->link_url)) : ?>Digital: <a href="<?php echo esc_url($entry->link_url); ?>" target="_blank" rel="noopener"><?php echo esc_html($entry->link_url); ?></a><?php else : ?><?php echo esc_html($entry->file_name); ?><?php endif; ?></td>
                        <td>Week <?php echo esc_html($entry->week); ?></td>
                        <td>Term <?php echo esc_html($entry->term); ?></td>
                        <td><?php echo esc_html($entry->year); ?></td>
                        <td><?php echo esc_html(date('Y-m-d', strtotime($entry->archived_at))); ?></td>
                        <td>
                            <a href="#" class="button button-small" onclick="toggleArchiveEditForm(<?php echo $entry->id; ?>); return false;">Edit</a>
                            <a href="?page=newsletter-manager-archive&action=restore&id=<?php echo $entry->id; ?>&_wpnonce=<?php echo $restore_nonce; ?>" 
                               class="button button-small">Restore</a>
                            <a href="?page=newsletter-manager-archive&action=delete&id=<?php echo $entry->id; ?>&_wpnonce=<?php echo $delete_nonce; ?>" 
                               class="button button-small button-link-delete" 
                               onclick="return confirm('Are you sure you want to delete this archived entry?');">Delete</a>
                        </td>
                    </tr>
                    <!-- Add inline edit form row (hidden by default) -->
                    <tr id="archive-edit-row-<?php echo $entry->id; ?>" class="archive-edit-form-row" style="display: none;">
                        <td colspan="7" style="padding: 15px; background-color: #f9f9f9; border-bottom: 1px solid #ddd;">
                            <form method="post" enctype="multipart/form-data">
                                <?php wp_nonce_field('update_archive_action', 'update_archive_nonce'); ?>
                                <input type="hidden" name="entry_id" value="<?php echo $entry->id; ?>">
                                <table class="form-table">
                                    <?php if (!empty($entry->link_url)) : ?>
                                    <tr>
                                        <th scope="row">Newsletter Link</th>
                                        <td>
                                            <input type="url" name="link_url" class="regular-text" required value="<?php echo esc_attr($entry->link_url); ?>">
                                            <p class="description">Digital newsletter. The website links to this address.</p>
                                        </td>
                                    </tr>
                                    <?php else : ?>
                                    <tr>
                                        <th scope="row">Current File</th>
                                        <td>
                                            <?php echo esc_html($entry->file_name); ?>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Rename File</th>
                                        <td>
                                            <input type="text" 
                                                   name="new_filename" 
                                                   class="regular-text" 
                                                   placeholder="New filename (without extension)">
                                            <p class="description">Leave blank to keep the current filename. Enter only the name without .pdf extension.</p>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Or Replace File</th>
                                        <td>
                                            <input type="file" name="newsletter_file" accept=".pdf">
                                            <p class="description">Upload a new file to replace the current one. This will override the rename option above.</p>
                                        </td>
                                    </tr>
                                    <?php endif; ?>
                                    <tr>
                                        <th scope="row">Week</th>
                                        <td>
                                            <select name="week" required>
                                                <?php for ($i = 1; $i <= 11; $i++) : ?>
                                                    <option value="<?php echo $i; ?>" <?php selected($entry->week, $i); ?>>Week <?php echo $i; ?></option>
                                                <?php endfor; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Term</th>
                                        <td>
                                            <select name="term" required>
                                                <?php for ($i = 1; $i <= 4; $i++) : ?>
                                                    <option value="<?php echo $i; ?>" <?php selected($entry->term, $i); ?>>Term <?php echo $i; ?></option>
                                                <?php endfor; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Year</th>
                                        <td>
                                            <select name="year" required>
                                                <?php 
                                                $current_year = date('Y');
                                                for ($i = $current_year; $i >= $current_year - 5; $i--) : 
                                                ?>
                                                    <option value="<?php echo $i; ?>" <?php selected($entry->year, $i); ?>><?php echo $i; ?></option>
                                                <?php endfor; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Display Name</th>
                                        <td>
                                            <input type="text" name="display_name" class="regular-text" required value="<?php echo esc_attr($entry->display_name); ?>">
                                        </td>
                                    </tr>
                                </table>
                                <p class="submit">
                                    <input type="submit" name="update_archive_entry" class="button button-primary" value="Update Newsletter">
                                    <button type="button" class="button" onclick="toggleArchiveEditForm(<?php echo $entry->id; ?>)">Cancel</button>
                                </p>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (empty($entries)) : ?>
                    <tr>
                        <td colspan="7">No archived entries found.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
        
        <!-- Add JavaScript for toggling archive edit forms -->
        <script>
            function toggleArchiveEditForm(id) {
                var editRow = document.getElementById('archive-edit-row-' + id);
                if (editRow.style.display === 'none' || editRow.style.display === '') {
                    // Hide any other open edit forms first
                    var allEditRows = document.getElementsByClassName('archive-edit-form-row');
                    for (var i = 0; i < allEditRows.length; i++) {
                        allEditRows[i].style.display = 'none';
                    }
                    // Show this edit form
                    editRow.style.display = 'table-row';
                    
                    // Optional: highlight the row being edited
                    document.getElementById('archive-row-' + id).style.backgroundColor = '#f0f7ff';
                } else {
                    // Hide this edit form
                    editRow.style.display = 'none';
                    
                    // Remove highlight
                    document.getElementById('archive-row-' + id).style.backgroundColor = '';
                }
            }
        </script>
    </div>
    <?php
}

// Update the existing auto-archive function
function newsletter_manager_auto_archive() {
    if (get_option('newsletter_manager_auto_archive', '0') !== '1') {
        return;
    }

    // Use the shared archiving function
    newsletter_manager_process_archiving();
}

// Add the auto-archive check to run daily
if (!wp_next_scheduled('newsletter_manager_daily_archive_check')) {
    wp_schedule_event(time(), 'daily', 'newsletter_manager_daily_archive_check');
}
add_action('newsletter_manager_daily_archive_check', 'newsletter_manager_auto_archive');

// Function to process archiving (for both manual and auto archiving)
function newsletter_manager_process_archiving() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'newsletter_manager_entries';
    $archive_table_name = $wpdb->prefix . 'newsletter_manager_entries_archive';
    $current_year = intval(date('Y'));
    $archived_count = 0;

    // Get all entries where the year field is less than current year
    // This ignores created_at date completely
    $old_entries = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT * FROM $table_name WHERE year < %d",
            $current_year
        )
    );

    foreach ($old_entries as $entry) {
        // Insert into archive table
        $result = $wpdb->insert(
            $archive_table_name,
            array(
                'display_name' => $entry->display_name,
                'file_name' => $entry->file_name,
                'link_url' => $entry->link_url,
                'week' => $entry->week,
                'term' => $entry->term,
                'year' => $entry->year,
                'created_at' => $entry->created_at,
                'archived_at' => current_time('mysql')
            ),
            array('%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s')
        );

        if ($result) {
            // Delete from main table
            $wpdb->delete(
                $table_name,
                array('id' => $entry->id),
                array('%d')
            );
            $archived_count++;
        }
    }
    
    return $archived_count;
}

// Function to directly archive entries from a specific year
function newsletter_manager_archive_specific_year($year_to_archive) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'newsletter_manager_entries';
    $archive_table_name = $wpdb->prefix . 'newsletter_manager_entries_archive';
    $archived_count = 0;
    
    // Cast to integer to ensure proper comparison
    $year_to_archive = intval($year_to_archive);
    
    // Get all entries with the exact year specified
    $query = $wpdb->prepare("SELECT * FROM $table_name WHERE year = %d", $year_to_archive);
    $entries_to_archive = $wpdb->get_results($query);
    
    if (empty($entries_to_archive)) {
        return 0; // No entries found with this year
    }
    
    foreach ($entries_to_archive as $entry) {
        // Insert into archive table
        $result = $wpdb->insert(
            $archive_table_name,
            array(
                'display_name' => $entry->display_name,
                'file_name' => $entry->file_name,
                'link_url' => $entry->link_url,
                'week' => intval($entry->week),  // Ensure integer
                'term' => intval($entry->term),  // Ensure integer
                'year' => intval($entry->year),  // Ensure integer
                'created_at' => $entry->created_at,
                'archived_at' => current_time('mysql')
            ),
            array('%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s')
        );
        
        if ($result) {
            // Delete from main table
            $wpdb->delete(
                $table_name,
                array('id' => $entry->id),
                array('%d')
            );
            $archived_count++;
        }
    }
    
    return $archived_count;
}
