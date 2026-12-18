<?php

namespace Certificates\Includes;

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('CISON_CERT_TABLE')) {
    define('CISON_CERT_TABLE', 'wprx_cison_certificates');
}

class CertManager_Admin_UI
{

    private string $registry_table;

    public function __construct()
    {
        global $wpdb;
        $this->registry_table = $wpdb->prefix . 'cert_registry';

        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('wp_ajax_cison_sync_membership_status', [$this, 'handle_migration']);
        add_action('wp_ajax_cison_reverse_migration', [$this, 'handle_reverse_migration']);
        add_action('wp_ajax_cison_delete_registry', [$this, 'handle_delete_registry']);
        add_action('wp_ajax_cison_delete_entry', [$this, 'handle_delete_entry']);
        add_action('wp_ajax_cison_update_entry', [$this, 'handle_update_entry']);
        add_action('wp_ajax_cison_bulk_delete_entries', [$this, 'handle_bulk_delete_entries']);
        add_action('wp_ajax_cison_rename_cert_group', [$this, 'handle_rename_cert_group']);
        add_action('wp_ajax_cison_delete_duplicate_entries', [$this, 'handle_delete_duplicate_entries']);
    }

    /* -------------------------------------------------------
     * Admin menu
     * ----------------------------------------------------- */

    public function add_admin_menu(): void
    {
        add_submenu_page(
            'tools.php',
            __('Certificate Registry', 'acmqr'),
            __('Certificate Registry', 'acmqr'),
            'manage_options',
            'acmqr-issue-cert',
            [$this, 'render_admin_page']
        );
    }

    /* -------------------------------------------------------
     * Admin page render
     * ----------------------------------------------------- */

    public function render_admin_page(): void
    {
        global $wpdb;

        $per_page_options = [20, 50, 100, 200, 500, 1000, 2000, 5000];
        $per_page = intval($_GET['per_page'] ?? 20);
        if (!in_array($per_page, $per_page_options, true)) {
            $per_page = 20;
        }
        $current_page = max(1, intval($_GET['paged'] ?? 1));
        $offset = ($current_page - 1) * $per_page;

        $search = sanitize_text_field($_GET['s'] ?? '');
        $cert_filter = sanitize_text_field($_GET['cert_name_filter'] ?? '');

        $where = ['1=1'];
        $prepare_args = [];

        if ($search !== '') {
            $where[] = '(cert_name LIKE %s OR user_email LIKE %s OR user_name LIKE %s OR file_url LIKE %s)';
            $search_like = '%' . $wpdb->esc_like($search) . '%';
            $prepare_args[] = $search_like;
            $prepare_args[] = $search_like;
            $prepare_args[] = $search_like;
            $prepare_args[] = $search_like;
        }

        if ($cert_filter !== '') {
            $where[] = 'cert_name = %s';
            $prepare_args[] = $cert_filter;
        }

        $where_sql = implode(' AND ', $where);

        $count_query = "SELECT COUNT(*) FROM {$this->registry_table} WHERE {$where_sql}";
        if (!empty($prepare_args)) {
            $count_query = $wpdb->prepare($count_query, $prepare_args);
        }
        $total_items = (int) $wpdb->get_var($count_query);
        $total_pages = (int) ceil($total_items / $per_page);

        $query = "SELECT id, user_id, cert_name, user_email, date_issued, date_expiry, file_url, is_main
             FROM {$this->registry_table}
             WHERE {$where_sql}
             ORDER BY date_issued DESC
             LIMIT %d OFFSET %d";

        $query_args = array_merge($prepare_args, [$per_page, $offset]);
        $entries = $wpdb->get_results($wpdb->prepare($query, $query_args));

        $cert_names = $wpdb->get_col("SELECT DISTINCT cert_name FROM {$this->registry_table} ORDER BY cert_name ASC");

        $source_table = CISON_CERT_TABLE;
        $pending_count = (int) $wpdb->get_var(
            "SELECT COUNT(*)
             FROM {$source_table} a
             WHERE a.user_id IS NOT NULL
               AND a.user_id > 0
               AND NOT EXISTS (
                   SELECT 1 FROM {$this->registry_table} b
                   WHERE b.user_id = a.user_id
               )"
        );

        $migrated_count = (int) $wpdb->get_var(
            "SELECT COUNT(*)
             FROM {$this->registry_table} b
             WHERE EXISTS (
                 SELECT 1 FROM {$source_table} a
                 WHERE a.cert_id = b.cert_key
             )"
        );

        $migrate_nonce      = wp_create_nonce('cison_sync_nonce');
        $reverse_nonce      = wp_create_nonce('cison_reverse_nonce');
        $delete_nonce       = wp_create_nonce('cison_delete_nonce');
        $delete_entry_nonce = wp_create_nonce('cison_delete_entry_nonce');
        $update_entry_nonce = wp_create_nonce('cison_update_entry_nonce');
        $bulk_delete_nonce  = wp_create_nonce('cison_bulk_delete_nonce');
        $rename_group_nonce = wp_create_nonce('cison_rename_group_nonce');
        $dedupe_nonce       = wp_create_nonce('cison_delete_duplicates_nonce');

        $pagination_args = [
            'base'      => add_query_arg(array_merge([
                'paged' => '%#%',
                's' => $search,
                'cert_name_filter' => $cert_filter,
                'per_page' => $per_page,
            ]), ''),
            'format'    => '',
            'prev_text' => __('&laquo; Previous'),
            'next_text' => __('Next &raquo;'),
            'total'     => $total_pages,
            'current'   => $current_page,
            'add_args'  => false,
        ];

        ?>
        <div class="wrap">
            <h1><?php esc_html_e('CISON Certificate Migration', 'acmqr'); ?></h1>

            <p>
                <?php
                printf(
                    esc_html(_n(
                        '%d user in the certificate table has not been copied to the registry yet.',
                        '%d users in the certificate table have not been copied to the registry yet.',
                        $pending_count,
                        'acmqr'
                    )),
                    number_format_i18n($pending_count)
                );
                ?>
            </p>

            <!-- Action buttons -->
            <div style="display:flex;gap:10px;flex-wrap:wrap;margin:20px 0;">

                <button id="btn-migrate" class="button button-primary" <?php disabled($pending_count, 0); ?>>
                    <?php esc_html_e('Copy to Registry', 'acmqr'); ?>
                </button>

                <button id="btn-reverse" class="button" style="border-color:#d63638;color:#d63638;" <?php disabled($migrated_count, 0); ?>>
                    <?php esc_html_e('Reverse Migration', 'acmqr'); ?>
                </button>

                <button id="btn-delete" class="button" style="border-color:#d63638;color:#d63638;background:#fff0f0;" <?php disabled($total_items, 0); ?>>
                    <?php esc_html_e('Delete All Registry Entries', 'acmqr'); ?>
                </button>

                <button id="btn-rename-group" class="button" <?php disabled(empty($cert_names)); ?>>
                    <?php esc_html_e('Rename Certificate Group', 'acmqr'); ?>
                </button>

                <button id="btn-delete-duplicates" class="button" style="border-color:#d63638;color:#d63638;">
                    <?php esc_html_e('Delete Duplicates', 'acmqr'); ?>
                </button>

            </div>

            <div id="sync-status-message"
                style="margin-bottom:16px;font-weight:bold;padding:10px;display:none;border-left:4px solid transparent;"></div>

            <h2><?php esc_html_e('Certificate Registry Entries', 'acmqr'); ?></h2>

            <form method="get" action="">
                <input type="hidden" name="page" value="acmqr-issue-cert" />
                <div class="tablenav top">
                    <div class="alignleft actions">
                        <select name="cert_name_filter">
                            <option value=""><?php esc_html_e('All Certificate Names', 'acmqr'); ?></option>
                            <?php foreach ($cert_names as $cname): ?>
                                <option value="<?php echo esc_attr($cname); ?>" <?php selected($cert_filter, $cname); ?>><?php echo esc_html($cname); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select name="per_page">
                            <?php foreach ($per_page_options as $option): ?>
                                <option value="<?php echo esc_attr($option); ?>" <?php selected($per_page, $option); ?>><?php echo esc_html($option); ?> <?php esc_html_e('per page', 'acmqr'); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="search" name="s" id="cert-registry-search" value="<?php echo esc_attr($search); ?>" placeholder="<?php esc_attr_e('Search certificates, emails...', 'acmqr'); ?>" />
                        <?php submit_button(__('Filter', 'acmqr'), 'secondary', 'filter_action', false, ['id' => 'post-query-submit']); ?>
                    </div>
                    <div class="tablenav-pages">
                        <span class="displaying-num">
                            <?php printf(esc_html(_n('%s item', '%s items', $total_items, 'acmqr')), number_format_i18n($total_items)); ?>
                        </span>
                        <?php echo paginate_links($pagination_args); ?>
                    </div>
                    <br class="clear">
                </div>
            </form>

            <div class="tablenav top" style="margin-top:10px;">
                <div class="alignleft actions bulkactions">
                    <label for="bulk-action-selector-top" class="screen-reader-text"><?php esc_html_e('Select bulk action', 'acmqr'); ?></label>
                    <select name="action" id="bulk-action-selector-top">
                        <option value="-1"><?php esc_html_e('Bulk Actions', 'acmqr'); ?></option>
                        <option value="delete"><?php esc_html_e('Delete', 'acmqr'); ?></option>
                    </select>
                    <input type="button" id="doaction" class="button action" value="<?php esc_attr_e('Apply', 'acmqr'); ?>">
                </div>
                <br class="clear">
            </div>

            <table class="wp-list-table widefat fixed striped posts">
                <thead>
                    <tr>
                        <td id="cb" class="manage-column column-cb check-column"><input id="cb-select-all-1" type="checkbox"></td>
                        <th style="width:60px;"><?php esc_html_e('ID', 'acmqr'); ?></th>
                        <th><?php esc_html_e('User ID', 'acmqr'); ?></th>
                        <th><?php esc_html_e('Certificate Name', 'acmqr'); ?></th>
                        <th><?php esc_html_e('User Email', 'acmqr'); ?></th>
                        <th><?php esc_html_e('Date Issued', 'acmqr'); ?></th>
                        <th><?php esc_html_e('Cert Path', 'acmqr'); ?></th>
                        <th style="width:120px;"><?php esc_html_e('Actions', 'acmqr'); ?></th>
                    </tr>
                </thead>
                <tbody id="cert-registry-tbody">
                    <?php if (!empty($entries)): ?>
                        <?php foreach ($entries as $entry): ?>
                            <tr id="cert-row-<?php echo esc_attr($entry->id); ?>">
                                <th scope="row" class="check-column"><input type="checkbox" class="cert-bulk-checkbox" name="cert_ids[]" value="<?php echo esc_attr($entry->id); ?>"></th>
                                <td><strong>#<?php echo esc_html($entry->id); ?></strong></td>
                                <td><?php echo esc_html($entry->user_id ?: 'N/A'); ?></td>
                                <td><?php echo esc_html($entry->cert_name); ?></td>
                                <td><?php echo esc_html($entry->user_email); ?></td>
                                <td><?php echo esc_html($entry->date_issued); ?></td>
                                <td style="max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"
                                    title="<?php echo esc_attr($entry->file_url); ?>">
                                    <?php echo esc_html($entry->file_url); ?>
                                </td>
                                <td>
                                    <button
                                        class="button button-small btn-edit-entry"
                                        style="margin-right:4px;"
                                        data-id="<?php echo esc_attr($entry->id); ?>"
                                        data-cert-name="<?php echo esc_attr($entry->cert_name); ?>"
                                        data-user-email="<?php echo esc_attr($entry->user_email); ?>"
                                        data-date-expiry="<?php echo esc_attr($entry->date_expiry ?? ''); ?>"
                                        data-is-main="<?php echo esc_attr($entry->is_main ?? 0); ?>"
                                        data-file-url="<?php echo esc_attr($entry->file_url); ?>"
                                    >
                                        <?php esc_html_e('Edit', 'acmqr'); ?>
                                    </button>
                                    <button
                                        class="button button-small btn-delete-entry"
                                        style="border-color:#d63638;color:#d63638;"
                                        data-id="<?php echo esc_attr($entry->id); ?>"
                                    >
                                        <?php esc_html_e('Delete', 'acmqr'); ?>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr id="no-entries-row">
                            <td colspan="8"><?php esc_html_e('No registry records found.', 'acmqr'); ?></td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <div class="tablenav bottom">
                <div class="tablenav-pages">
                    <?php echo paginate_links($pagination_args); ?>
                </div>
                <br class="clear">
            </div>
        </div>

        <!-- ============================================================
             Edit Entry Modal
             ============================================================ -->
        <div id="cison-edit-modal" style="
            display:none;
            position:fixed;
            inset:0;
            z-index:100000;
            background:rgba(0,0,0,.55);
            align-items:center;
            justify-content:center;
        ">
            <div style="
                background:#fff;
                border-radius:6px;
                box-shadow:0 8px 32px rgba(0,0,0,.25);
                padding:28px 32px;
                width:480px;
                max-width:94vw;
                position:relative;
            ">
                <button id="cison-modal-close" style="
                    position:absolute;top:12px;right:14px;
                    background:none;border:none;font-size:22px;
                    cursor:pointer;color:#666;line-height:1;
                " aria-label="<?php esc_attr_e('Close', 'acmqr'); ?>">&times;</button>

                <h2 style="margin-top:0;margin-bottom:20px;font-size:17px;">
                    <?php esc_html_e('Edit Certificate Entry', 'acmqr'); ?>
                    <span id="modal-entry-id" style="color:#888;font-weight:400;"></span>
                </h2>

                <input type="hidden" id="modal-id">

                <table class="form-table" style="margin:0;">
                    <tr>
                        <th style="padding:8px 10px 8px 0;width:130px;">
                            <label for="modal-cert-name"><?php esc_html_e('Certificate Name', 'acmqr'); ?></label>
                        </th>
                        <td style="padding:6px 0;">
                            <input type="text" id="modal-cert-name" class="regular-text" style="width:100%;">
                        </td>
                    </tr>
                    <tr>
                        <th style="padding:8px 10px 8px 0;">
                            <label for="modal-user-email"><?php esc_html_e('User Email', 'acmqr'); ?></label>
                        </th>
                        <td style="padding:6px 0;">
                            <input type="email" id="modal-user-email" class="regular-text" style="width:100%;">
                        </td>
                    </tr>
                    <tr>
                        <th style="padding:8px 10px 8px 0;">
                            <label for="modal-date-expiry"><?php esc_html_e('Expiry Date', 'acmqr'); ?></label>
                        </th>
                        <td style="padding:6px 0;">
                            <input type="date" id="modal-date-expiry" class="regular-text" style="width:100%;">
                        </td>
                    </tr>
                    <tr>
                        <th style="padding:8px 10px 8px 0;">
                            <label for="modal-is-main"><?php esc_html_e('Main Certificate', 'acmqr'); ?></label>
                        </th>
                        <td style="padding:6px 0;">
                            <select id="modal-is-main" style="width:100%;">
                                <option value="1"><?php esc_html_e('Yes', 'acmqr'); ?></option>
                                <option value="0"><?php esc_html_e('No', 'acmqr'); ?></option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th style="padding:8px 10px 8px 0;">
                            <label for="modal-file-url"><?php esc_html_e('File Path / URL', 'acmqr'); ?></label>
                        </th>
                        <td style="padding:6px 0;">
                            <input type="text" id="modal-file-url" class="regular-text" style="width:100%;">
                        </td>
                    </tr>
                </table>

                <div id="modal-status" style="
                    display:none;
                    margin-top:14px;
                    padding:8px 12px;
                    border-left:4px solid transparent;
                    font-size:13px;
                "></div>

                <div style="margin-top:20px;display:flex;gap:10px;justify-content:flex-end;">
                    <button id="cison-modal-cancel" class="button">
                        <?php esc_html_e('Cancel', 'acmqr'); ?>
                    </button>
                    <button id="cison-modal-save" class="button button-primary">
                        <?php esc_html_e('Save Changes', 'acmqr'); ?>
                    </button>
                </div>
            </div>
        </div>
        <!-- /Edit Modal -->

        <!-- ============================================================
             Rename Certificate Group Modal
             ============================================================ -->
        <div id="cison-rename-modal" style="
            display:none;
            position:fixed;
            inset:0;
            z-index:100000;
            background:rgba(0,0,0,.55);
            align-items:center;
            justify-content:center;
        ">
            <div style="
                background:#fff;
                border-radius:6px;
                box-shadow:0 8px 32px rgba(0,0,0,.25);
                padding:28px 32px;
                width:480px;
                max-width:94vw;
                position:relative;
            ">
                <button id="cison-rename-modal-close" style="
                    position:absolute;top:12px;right:14px;
                    background:none;border:none;font-size:22px;
                    cursor:pointer;color:#666;line-height:1;
                " aria-label="<?php esc_attr_e('Close', 'acmqr'); ?>">&times;</button>

                <h2 style="margin-top:0;margin-bottom:20px;font-size:17px;">
                    <?php esc_html_e('Rename Certificate Group', 'acmqr'); ?>
                </h2>

                <p style="margin-top:0;color:#666;font-size:13px;">
                    <?php esc_html_e('This renames the group for every certificate entry that currently uses it.', 'acmqr'); ?>
                </p>

                <table class="form-table" style="margin:0;">
                    <tr>
                        <th style="padding:8px 10px 8px 0;width:130px;">
                            <label for="rename-old-name"><?php esc_html_e('Current Group', 'acmqr'); ?></label>
                        </th>
                        <td style="padding:6px 0;">
                            <select id="rename-old-name" style="width:100%;">
                                <?php foreach ($cert_names as $cname): ?>
                                    <option value="<?php echo esc_attr($cname); ?>"><?php echo esc_html($cname); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th style="padding:8px 10px 8px 0;">
                            <label for="rename-new-name"><?php esc_html_e('New Name', 'acmqr'); ?></label>
                        </th>
                        <td style="padding:6px 0;">
                            <input type="text" id="rename-new-name" class="regular-text" style="width:100%;">
                        </td>
                    </tr>
                </table>

                <div id="rename-status" style="
                    display:none;
                    margin-top:14px;
                    padding:8px 12px;
                    border-left:4px solid transparent;
                    font-size:13px;
                "></div>

                <div style="margin-top:20px;display:flex;gap:10px;justify-content:flex-end;">
                    <button id="cison-rename-modal-cancel" class="button">
                        <?php esc_html_e('Cancel', 'acmqr'); ?>
                    </button>
                    <button id="cison-rename-modal-save" class="button button-primary">
                        <?php esc_html_e('Rename Group', 'acmqr'); ?>
                    </button>
                </div>
            </div>
        </div>
        <!-- /Rename Group Modal -->

        <script>
        jQuery(function ($) {

            /* ------ shared helpers ------ */

            const statusDiv = $('#sync-status-message');

            const STATES = {
                pending: { color: '#333',   background: '#fff',     borderColor: '#ffb900' },
                success: { color: 'green',  background: '#ecf7ed',  borderColor: '#46b450' },
                error:   { color: 'red',    background: '#fbeae5',  borderColor: '#dc3232' },
            };

            function setState(state, message) {
                statusDiv.show().css(STATES[state]).text(message);
            }

            function displayLogs(response) {
                console.group('=== CISON MIGRATION LOGS ===');
                const logs = response?.data?.logs;
                if (Array.isArray(logs) && logs.length) {
                    logs.forEach(line => console.log(line));
                } else {
                    console.log('No logs returned from server.', response);
                }
                console.groupEnd();
            }

            function ajaxAction({ btn, action, nonce, pendingText, originalText, confirmMsg = null }) {
                btn.on('click', function (e) {
                    e.preventDefault();
                    if (confirmMsg && !window.confirm(confirmMsg)) return;

                    btn.prop('disabled', true).text(pendingText);
                    setState('pending', '<?php echo esc_js(__('Processing. This may take a moment...', 'acmqr')); ?>');

                    $.post(ajaxurl, { action, nonce })
                        .done(function (response) {
                            displayLogs(response);
                            if (response.success) {
                                setState('success', response.data.message);
                            } else {
                                setState('error', response.data.message ?? '<?php echo esc_js(__('An unknown error occurred.', 'acmqr')); ?>');
                            }
                        })
                        .fail(function (response) {
                            displayLogs(response);
                            setState('error', '<?php echo esc_js(__('Request failed. Please try again.', 'acmqr')); ?>');
                        })
                        .always(function () {
                            btn.prop('disabled', false).text(originalText);
                        });
                });
            }

            /* ------ bulk action buttons ------ */

            ajaxAction({
                btn: $('#btn-migrate'),
                action: 'cison_sync_membership_status',
                nonce: '<?php echo esc_js($migrate_nonce); ?>',
                pendingText: '<?php echo esc_js(__('Copying...', 'acmqr')); ?>',
                originalText: '<?php echo esc_js(__('Copy to Registry', 'acmqr')); ?>',
            });

            ajaxAction({
                btn: $('#btn-reverse'),
                action: 'cison_reverse_migration',
                nonce: '<?php echo esc_js($reverse_nonce); ?>',
                pendingText: '<?php echo esc_js(__('Reversing...', 'acmqr')); ?>',
                originalText: '<?php echo esc_js(__('Reverse Migration', 'acmqr')); ?>',
                confirmMsg: '<?php echo esc_js(__('This will remove all registry entries that were copied from the certificate table. Hand-created entries will not be affected. Continue?', 'acmqr')); ?>',
            });

            ajaxAction({
                btn: $('#btn-delete'),
                action: 'cison_delete_registry',
                nonce: '<?php echo esc_js($delete_nonce); ?>',
                pendingText: '<?php echo esc_js(__('Deleting...', 'acmqr')); ?>',
                originalText: '<?php echo esc_js(__('Delete All Registry Entries', 'acmqr')); ?>',
                confirmMsg: '<?php echo esc_js(__('This will permanently delete EVERY entry in the registry, including hand-created ones. This cannot be undone. Are you sure?', 'acmqr')); ?>',
            });

            $('#btn-delete-duplicates').on('click', function (e) {
                e.preventDefault();
                const btn = $(this);
                const certName = $('select[name="cert_name_filter"]').val();
                const confirmMsg = certName
                    ? '<?php echo esc_js(__('Delete duplicate certificates for the selected type? Duplicates are matched by certificate name + email. The newest entry in each duplicate group is kept.', 'acmqr')); ?>'
                    : '<?php echo esc_js(__('Delete duplicate certificates across ALL certificate types? Duplicates are matched by certificate name + email. The newest entry in each duplicate group is kept.', 'acmqr')); ?>';
                if (!window.confirm(confirmMsg)) return;

                btn.prop('disabled', true).text('<?php echo esc_js(__('Deleting duplicates...', 'acmqr')); ?>');
                setState('pending', '<?php echo esc_js(__('Scanning and removing duplicates...', 'acmqr')); ?>');

                $.post(ajaxurl, {
                    action: 'cison_delete_duplicate_entries',
                    nonce: '<?php echo esc_js($dedupe_nonce); ?>',
                    cert_name: certName
                })
                .done(function (response) {
                    if (response.success) {
                        setState('success', response.data.message);
                        if (response.data.deleted > 0) {
                            window.setTimeout(function () { window.location.reload(); }, 800);
                        }
                    } else {
                        setState('error', (response.data && response.data.message) ? response.data.message : '<?php echo esc_js(__('Duplicate cleanup failed.', 'acmqr')); ?>');
                    }
                })
                .fail(function () {
                    setState('error', '<?php echo esc_js(__('Request failed. Please try again.', 'acmqr')); ?>');
                })
                .always(function () {
                    btn.prop('disabled', false).text('<?php echo esc_js(__('Delete Duplicates', 'acmqr')); ?>');
                });
            });

            /* ============================================================
             * Per-row: DELETE
             * ============================================================ */

            $(document).on('click', '.btn-delete-entry', function () {
                const btn = $(this);
                const id  = btn.data('id');

                if (!window.confirm(
                    '<?php echo esc_js(__('Delete certificate entry #', 'acmqr')); ?>' + id +
                    '<?php echo esc_js(__('? This cannot be undone.', 'acmqr')); ?>'
                )) return;

                btn.prop('disabled', true).text('<?php echo esc_js(__('Deleting…', 'acmqr')); ?>');
                setState('pending', '<?php echo esc_js(__('Deleting entry…', 'acmqr')); ?>');

                $.post(ajaxurl, {
                    action: 'cison_delete_entry',
                    nonce:  '<?php echo esc_js($delete_entry_nonce); ?>',
                    id:     id,
                })
                .done(function (response) {
                    if (response.success) {
                        $('#cert-row-' + id).fadeOut(300, function () {
                            $(this).remove();
                            if ($('#cert-registry-tbody tr:visible').length === 0) {
                                $('#cert-registry-tbody').append(
                                    '<tr id="no-entries-row"><td colspan="8"><?php echo esc_js(__('No registry records found.', 'acmqr')); ?></td></tr>'
                                );
                            }
                        });
                        setState('success', response.data.message);
                    } else {
                        setState('error', response.data.message ?? '<?php echo esc_js(__('Delete failed.', 'acmqr')); ?>');
                        btn.prop('disabled', false).text('<?php echo esc_js(__('Delete', 'acmqr')); ?>');
                    }
                })
                .fail(function () {
                    setState('error', '<?php echo esc_js(__('Request failed. Please try again.', 'acmqr')); ?>');
                    btn.prop('disabled', false).text('<?php echo esc_js(__('Delete', 'acmqr')); ?>');
                });
            });

            /* ============================================================
             * Per-row: EDIT — open modal
             * ============================================================ */

            const modal       = $('#cison-edit-modal');
            const modalStatus = $('#modal-status');

            function openModal(data) {
                $('#modal-id').val(data.id);
                $('#modal-entry-id').text(' — #' + data.id);
                $('#modal-cert-name').val(data.certName);
                $('#modal-user-email').val(data.userEmail);
                $('#modal-date-expiry').val(data.dateExpiry);
                $('#modal-is-main').val(data.isMain);
                $('#modal-file-url').val(data.fileUrl);
                modalStatus.hide().text('');
                modal.css('display', 'flex');
            }

            function closeModal() {
                modal.hide();
            }

            $(document).on('click', '.btn-edit-entry', function () {
                const btn = $(this);
                openModal({
                    id:         btn.data('id'),
                    certName:   btn.data('cert-name'),
                    userEmail:  btn.data('user-email'),
                    dateExpiry: btn.data('date-expiry'),
                    isMain:     btn.data('is-main'),
                    fileUrl:    btn.data('file-url'),
                });
            });

            $('#cison-modal-close, #cison-modal-cancel').on('click', closeModal);

            // Close on backdrop click
            modal.on('click', function (e) {
                if ($(e.target).is(modal)) closeModal();
            });

            /* ============================================================
             * Modal: SAVE (update entry)
             * ============================================================ */

            $('#cison-modal-save').on('click', function () {
                const saveBtn = $(this);
                const id      = $('#modal-id').val();

                saveBtn.prop('disabled', true).text('<?php echo esc_js(__('Saving…', 'acmqr')); ?>');
                modalStatus.hide();

                $.post(ajaxurl, {
                    action:      'cison_update_entry',
                    nonce:       '<?php echo esc_js($update_entry_nonce); ?>',
                    id:          id,
                    cert_name:   $('#modal-cert-name').val(),
                    user_email:  $('#modal-user-email').val(),
                    date_expiry: $('#modal-date-expiry').val(),
                    is_main:     $('#modal-is-main').val(),
                    file_url:    $('#modal-file-url').val(),
                })
                .done(function (response) {
                    if (response.success) {
                        // Reflect updated values in the table row
                        const row = $('#cert-row-' + id);
                        row.find('td:nth-child(3)').text($('#modal-cert-name').val());
                        row.find('td:nth-child(4)').text($('#modal-user-email').val());

                        // Sync data-attributes so re-opening the modal shows current values
                        row.find('.btn-edit-entry')
                            .data('cert-name',   $('#modal-cert-name').val())
                            .data('user-email',  $('#modal-user-email').val())
                            .data('date-expiry', $('#modal-date-expiry').val())
                            .data('is-main',     $('#modal-is-main').val())
                            .data('file-url',    $('#modal-file-url').val());

                        setState('success', response.data.message);
                        closeModal();
                    } else {
                        modalStatus
                            .css({ color: 'red', background: '#fbeae5', borderColor: '#dc3232', display: 'block' })
                            .text(response.data.message ?? '<?php echo esc_js(__('Update failed.', 'acmqr')); ?>');
                    }
                })
                .fail(function () {
                    modalStatus
                        .css({ color: 'red', background: '#fbeae5', borderColor: '#dc3232', display: 'block' })
                        .text('<?php echo esc_js(__('Request failed. Please try again.', 'acmqr')); ?>');
                })
                .always(function () {
                    saveBtn.prop('disabled', false).text('<?php echo esc_js(__('Save Changes', 'acmqr')); ?>');
                });
            });

            /* ============================================================
             * Rename certificate group
             * ============================================================ */

            const renameModal  = $('#cison-rename-modal');
            const renameStatus = $('#rename-status');

            function closeRenameModal() {
                renameModal.hide();
            }

            $('#btn-rename-group').on('click', function () {
                const current = '<?php echo esc_js($cert_filter); ?>';
                if (current) {
                    $('#rename-old-name').val(current);
                }
                $('#rename-new-name').val('');
                renameStatus.hide().text('');
                renameModal.css('display', 'flex');
            });

            $('#cison-rename-modal-close, #cison-rename-modal-cancel').on('click', closeRenameModal);

            renameModal.on('click', function (e) {
                if ($(e.target).is(renameModal)) closeRenameModal();
            });

            $('#cison-rename-modal-save').on('click', function () {
                const saveBtn = $(this);
                const oldName = $('#rename-old-name').val();
                const newName = $('#rename-new-name').val().trim();

                if (!newName) {
                    renameStatus
                        .css({ color: 'red', background: '#fbeae5', borderColor: '#dc3232', display: 'block' })
                        .text('<?php echo esc_js(__('Please enter a new group name.', 'acmqr')); ?>');
                    return;
                }

                saveBtn.prop('disabled', true).text('<?php echo esc_js(__('Renaming…', 'acmqr')); ?>');
                renameStatus.hide().text('');

                $.post(ajaxurl, {
                    action:   'cison_rename_cert_group',
                    nonce:    '<?php echo esc_js($rename_group_nonce); ?>',
                    old_name: oldName,
                    new_name: newName,
                })
                .done(function (response) {
                    if (response.success) {
                        renameStatus
                            .css({ color: 'green', background: '#ecf7ed', borderColor: '#46b450', display: 'block' })
                            .text(response.data.message);
                        window.setTimeout(function () {
                            window.location.reload();
                        }, 800);
                    } else {
                        renameStatus
                            .css({ color: 'red', background: '#fbeae5', borderColor: '#dc3232', display: 'block' })
                            .text(response.data.message ?? '<?php echo esc_js(__('Rename failed.', 'acmqr')); ?>');
                    }
                })
                .fail(function () {
                    renameStatus
                        .css({ color: 'red', background: '#fbeae5', borderColor: '#dc3232', display: 'block' })
                        .text('<?php echo esc_js(__('Request failed. Please try again.', 'acmqr')); ?>');
                })
                .always(function () {
                    saveBtn.prop('disabled', false).text('<?php echo esc_js(__('Rename Group', 'acmqr')); ?>');
                });
            });

            /* ============================================================
             * Bulk actions
             * ============================================================ */

            $('#cb-select-all-1').on('change', function () {
                $('.cert-bulk-checkbox').prop('checked', $(this).prop('checked'));
            });

            $('#doaction').on('click', function (e) {
                e.preventDefault();
                const action = $('#bulk-action-selector-top').val();
                if (action === '-1') {
                    return;
                }
                if (action === 'delete') {
                    const selected = $('.cert-bulk-checkbox:checked').map(function () {
                        return $(this).val();
                    }).get();
                    if (selected.length === 0) {
                        alert('<?php echo esc_js(__('Please select at least one entry to delete.', 'acmqr')); ?>');
                        return;
                    }
                    if (!window.confirm('<?php echo esc_js(__('Are you sure you want to delete', 'acmqr')); ?> ' + selected.length + ' <?php echo esc_js(__('selected entries? This cannot be undone.', 'acmqr')); ?>')) {
                        return;
                    }
                    $(this).prop('disabled', true);
                    setState('pending', '<?php echo esc_js(__('Deleting selected entries...', 'acmqr')); ?>');
                    $.post(ajaxurl, {
                        action: 'cison_bulk_delete_entries',
                        nonce: '<?php echo esc_js($bulk_delete_nonce); ?>',
                        ids: selected
                    }).done(function (response) {
                        if (response.success) {
                            $.each(selected, function (i, id) {
                                $('#cert-row-' + id).fadeOut(300, function () { $(this).remove(); });
                            });
                            setState('success', response.data.message);
                            $('#cb-select-all-1').prop('checked', false);
                            if ($('#cert-registry-tbody tr:visible').length === 0) {
                                $('#cert-registry-tbody').append('<tr id="no-entries-row"><td colspan="8"><?php echo esc_js(__('No registry records found.', 'acmqr')); ?></td></tr>');
                            }
                        } else {
                            setState('error', response.data.message ?? '<?php echo esc_js(__('Bulk delete failed.', 'acmqr')); ?>');
                        }
                    }).fail(function () {
                        setState('error', '<?php echo esc_js(__('Request failed. Please try again.', 'acmqr')); ?>');
                    }).always(function () {
                        $('#doaction').prop('disabled', false);
                    });
                }
            });

        });
        </script>
        <?php
    }

    /* -------------------------------------------------------
     * Shared: security gate for all AJAX handlers
     * ----------------------------------------------------- */

    private function verify_ajax(string $nonce_action, string $nonce_key): void
    {
        check_ajax_referer($nonce_action, $nonce_key);

        if (!current_user_can('manage_options')) {
            wp_send_json_error([
                'message' => __('Unauthorized access.', 'acmqr'),
                'logs'    => ['Security block: insufficient permissions.'],
            ]);
        }
    }

    /* -------------------------------------------------------
     * AJAX: delete duplicate entries (by cert name + email)
     * ----------------------------------------------------- */

    public function handle_delete_duplicate_entries(): void
    {
        $this->verify_ajax('cison_delete_duplicates_nonce', 'nonce');

        global $wpdb;

        $cert_name = sanitize_text_field(wp_unslash($_POST['cert_name'] ?? ''));

        $where = "WHERE 1=1";
        $args = [];
        if ($cert_name !== '') {
            $where .= " AND cert_name = %s";
            $args[] = $cert_name;
        }

        // Keep the newest record per certificate name + email.
        $sql = "DELETE d FROM {$this->registry_table} d
                INNER JOIN (
                    SELECT LOWER(TRIM(user_email)) AS dup_email, cert_name AS dup_cert_name, MAX(id) AS keep_id
                    FROM {$this->registry_table}
                    {$where}
                    GROUP BY LOWER(TRIM(user_email)), cert_name
                    HAVING COUNT(*) > 1
                ) keep ON LOWER(TRIM(d.user_email)) = keep.dup_email AND d.cert_name = keep.dup_cert_name
                WHERE d.id <> keep.keep_id";
        if ($cert_name !== '') {
            $sql .= " AND d.cert_name = %s";
            $args[] = $cert_name;
        }

        $prepared = !empty($args) ? $wpdb->prepare($sql, $args) : $sql;
        $deleted = $wpdb->query($prepared);

        if ($deleted === false) {
            wp_send_json_error([
                'message' => __('Duplicate cleanup failed: ', 'acmqr') . $wpdb->last_error,
            ]);
        }

        $scope = $cert_name !== ''
            ? sprintf(__('certificate type "%s"', 'acmqr'), $cert_name)
            : __('all certificate types', 'acmqr');

        wp_send_json_success([
            'message' => sprintf(
                __('Removed %1$d duplicate entr%2$s for %3$s (matched by certificate name + email; newest kept).', 'acmqr'),
                (int) $deleted,
                ((int) $deleted === 1 ? 'y' : 'ies'),
                $scope
            ),
            'deleted' => (int) $deleted,
        ]);
    }

    /* -------------------------------------------------------
     * AJAX: bulk delete entries by IDs
     * ----------------------------------------------------- */

    public function handle_bulk_delete_entries(): void
    {
        $this->verify_ajax('cison_bulk_delete_nonce', 'nonce');

        global $wpdb;

        $ids = $_POST['ids'] ?? [];
        if (empty($ids) || !is_array($ids)) {
            wp_send_json_error(['message' => __('No entries selected.', 'acmqr')]);
        }

        $ids = array_map('intval', $ids);
        $ids = array_filter($ids, function ($id) {
            return $id > 0;
        });

        if (empty($ids)) {
            wp_send_json_error(['message' => __('Invalid entry IDs.', 'acmqr')]);
        }

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $query = "DELETE FROM {$this->registry_table} WHERE id IN ($placeholders)";
        $deleted = $wpdb->query($wpdb->prepare($query, $ids));

        if ($deleted === false) {
            wp_send_json_error([
                'message' => __('Bulk delete failed.', 'acmqr'),
            ]);
        }

        wp_send_json_success([
            'message' => sprintf(
                __('%d entr%s deleted successfully.', 'acmqr'),
                $deleted,
                $deleted === 1 ? 'y' : 'ies'
            ),
        ]);
    }

    /* -------------------------------------------------------
     * AJAX: delete a single entry by ID
     * ----------------------------------------------------- */

    public function handle_delete_entry(): void
    {
        $this->verify_ajax('cison_delete_entry_nonce', 'nonce');

        global $wpdb;

        $id = intval($_POST['id'] ?? 0);

        if ($id <= 0) {
            wp_send_json_error(['message' => __('Invalid entry ID.', 'acmqr')]);
        }

        $deleted = $wpdb->delete(
            $this->registry_table,
            ['id' => $id],
            ['%d']
        );

        if ($deleted === false || $deleted === 0) {
            wp_send_json_error([
                'message' => __('Entry not found or already deleted.', 'acmqr'),
            ]);
        }

        wp_send_json_success([
            'message' => sprintf(__('Entry #%d has been deleted.', 'acmqr'), $id),
        ]);
    }

    /* -------------------------------------------------------
     * AJAX: update a single entry by ID
     * ----------------------------------------------------- */

    public function handle_update_entry(): void
    {
        $this->verify_ajax('cison_update_entry_nonce', 'nonce');

        global $wpdb;

        $id = intval($_POST['id'] ?? 0);

        if ($id <= 0) {
            wp_send_json_error(['message' => __('Invalid entry ID.', 'acmqr')]);
        }

        $exists = $wpdb->get_var(
            $wpdb->prepare("SELECT id FROM {$this->registry_table} WHERE id = %d", $id)
        );

        if (!$exists) {
            wp_send_json_error(['message' => __('Entry not found.', 'acmqr')]);
        }

        $update_data   = [];
        $update_format = [];

        if (isset($_POST['cert_name'])) {
            $update_data['cert_name'] = sanitize_text_field($_POST['cert_name']);
            $update_format[]          = '%s';
        }

        if (isset($_POST['user_email'])) {
            $update_data['user_email'] = sanitize_email($_POST['user_email']);
            $update_format[]           = '%s';
        }

        if (isset($_POST['date_expiry'])) {
            $raw = sanitize_text_field($_POST['date_expiry']);
            $update_data['date_expiry'] = $raw !== '' ? $raw : null;
            $update_format[]            = '%s';
        }

        if (isset($_POST['is_main'])) {
            $update_data['is_main'] = intval($_POST['is_main']);
            $update_format[]        = '%d';
        }

        if (isset($_POST['file_url'])) {
            $file_url = sanitize_text_field(wp_unslash($_POST['file_url']));
            $update_data['file_url'] = $file_url !== '' ? $file_url : null;
            $update_format[]         = '%s';
        }

        if (empty($update_data)) {
            wp_send_json_error(['message' => __('No data provided to update.', 'acmqr')]);
        }

        $result = $wpdb->update(
            $this->registry_table,
            $update_data,
            ['id' => $id],
            $update_format,
            ['%d']
        );

        if ($result === false) {
            wp_send_json_error([
                'message' => __('Update failed: ', 'acmqr') . $wpdb->last_error,
            ]);
        }

        wp_send_json_success([
            'message' => sprintf(__('Entry #%d updated successfully.', 'acmqr'), $id),
        ]);
    }

    /* -------------------------------------------------------
     * AJAX: rename a certificate group (cert_name) across all entries
     * ----------------------------------------------------- */

    public function handle_rename_cert_group(): void
    {
        $this->verify_ajax('cison_rename_group_nonce', 'nonce');

        global $wpdb;

        $old_name = sanitize_text_field(wp_unslash($_POST['old_name'] ?? ''));
        $new_name = sanitize_text_field(wp_unslash($_POST['new_name'] ?? ''));

        if ($old_name === '' || $new_name === '') {
            wp_send_json_error(['message' => __('Both the current and new group names are required.', 'acmqr')]);
        }

        if ($old_name === $new_name) {
            wp_send_json_error(['message' => __('The new name must be different from the current name.', 'acmqr')]);
        }

        $group_count = (int) $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM {$this->registry_table} WHERE cert_name = %s", $old_name)
        );

        if ($group_count === 0) {
            wp_send_json_error(['message' => __('Certificate group not found.', 'acmqr')]);
        }

        $conflict_count = (int) $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM {$this->registry_table} WHERE cert_name = %s", $new_name)
        );

        if ($conflict_count > 0) {
            wp_send_json_error([
                'message' => __('A certificate group with that name already exists. Choose a different name.', 'acmqr'),
            ]);
        }

        $updated = $wpdb->update(
            $this->registry_table,
            ['cert_name' => $new_name],
            ['cert_name' => $old_name],
            ['%s'],
            ['%s']
        );

        if ($updated === false) {
            wp_send_json_error([
                'message' => __('Rename failed: ', 'acmqr') . $wpdb->last_error,
            ]);
        }

        wp_send_json_success([
            'message' => sprintf(
                __('Certificate group "%1$s" renamed to "%2$s" (%3$d entr%s updated).', 'acmqr'),
                $old_name,
                $new_name,
                $updated,
                $updated === 1 ? 'y' : 'ies'
            ),
        ]);
    }

    /* -------------------------------------------------------
     * AJAX: copy source cert table → registry
     * ----------------------------------------------------- */

    public function handle_migration(): void
    {
        $this->verify_ajax('cison_sync_nonce', 'nonce');

        global $wpdb;

        $logs         = [];
        $source_table = CISON_CERT_TABLE;
        $target_table = $this->registry_table;

        $logs[] = 'Starting migration...';
        $logs[] = "Source: {$source_table} → Target: {$target_table}";

        $candidates = $wpdb->get_results(
            "SELECT
                a.user_id,
                a.member_id,
                a.cert_id,
                a.certificate_path,
                a.date_issued,
                a.secret_token,
                a.firstname,
                a.middlename,
                a.surname,
                a.email,
                a.member_type
             FROM {$source_table} a
             WHERE
                a.user_id IS NOT NULL
                AND a.user_id > 0
                AND NOT EXISTS (
                    SELECT 1 FROM {$target_table} b
                    WHERE b.user_id = a.user_id
                )"
        );

        if ($wpdb->last_error) {
            $logs[] = 'SQL error during candidate fetch: ' . $wpdb->last_error;
            wp_send_json_error([
                'message' => __('Database query failed. See logs for details.', 'acmqr'),
                'logs'    => $logs,
            ]);
        }

        $total = count($candidates);

        if ($total === 0) {
            $logs[] = 'All source users are already present in the registry. Nothing to copy.';
            wp_send_json_success([
                'message' => __('All users are already in the registry.', 'acmqr'),
                'logs'    => $logs,
            ]);
        }

        $logs[] = "Found {$total} user(s) not yet in registry. Inserting...";

        $inserted = 0;
        $failed   = 0;

        foreach ($candidates as $row) {
            $user_id   = (int) $row->user_id;
            $full_name = trim(implode(' ', array_filter([
                $row->firstname,
                $row->middlename,
                $row->surname,
            ])));

            $custom_date        = date('Y-m-d H:i:s', (int) $row->date_issued);
            $year               = date('Y', strtotime($custom_date));
            $date_expired_mysql = date('Y-m-d H:i:s', strtotime('+2 years', (int) $row->date_issued));

            $result = $wpdb->insert(
                $target_table,
                [
                    'cert_name'   => "Membership $year",
                    'user_id'     => $user_id,
                    'user_name'   => $full_name ?: __('CISON Member', 'acmqr'),
                    'user_email'  => $row->email,
                    'template_id' => $row->member_type ?: 'standard',
                    'cert_key'    => $row->cert_id,
                    'cert_hmac'   => $row->secret_token,
                    'is_main'     => 1,
                    'date_issued' => date('Y-m-d H:i:s', (int) $row->date_issued),
                    'date_expiry' => $date_expired_mysql,
                    'file_url'    => $row->certificate_path,
                ],
                ['%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s']
            );

            if ($result) {
                $inserted++;
                $logs[] = "Copied user_id={$user_id} (member_id={$row->member_id}).";
            } else {
                $failed++;
                $logs[] = "Failed user_id={$user_id} (member_id={$row->member_id}): " . $wpdb->last_error;
            }
        }

        $logs[] = "Done. Copied: {$inserted}, Failed: {$failed}.";

        wp_send_json_success([
            'message' => sprintf(
                __('Migration complete. Copied %1$d user(s), %2$d failed. Check logs for details.', 'acmqr'),
                $inserted,
                $failed
            ),
            'logs' => $logs,
        ]);
    }

    /* -------------------------------------------------------
     * AJAX: reverse — remove only rows that were copied from source
     * ----------------------------------------------------- */

    public function handle_reverse_migration(): void
    {
        $this->verify_ajax('cison_reverse_nonce', 'nonce');

        global $wpdb;

        $logs         = [];
        $source_table = CISON_CERT_TABLE;
        $target_table = $this->registry_table;

        $logs[] = 'Starting reverse migration...';

        $deleted = $wpdb->query(
            "DELETE b FROM {$target_table} b
             INNER JOIN {$source_table} a ON a.cert_id = b.cert_key"
        );

        if ($wpdb->last_error) {
            $logs[] = 'SQL error during reverse: ' . $wpdb->last_error;
            wp_send_json_error([
                'message' => __('Reverse migration failed. See logs for details.', 'acmqr'),
                'logs'    => $logs,
            ]);
        }

        $logs[] = "Removed {$deleted} migrated row(s) from registry. Hand-created entries were left untouched.";

        wp_send_json_success([
            'message' => sprintf(
                __('Reverse complete. Removed %d migrated entr%s from the registry.', 'acmqr'),
                $deleted,
                $deleted === 1 ? 'y' : 'ies'
            ),
            'logs' => $logs,
        ]);
    }

    /* -------------------------------------------------------
     * AJAX: delete — truncate the entire registry
     * ----------------------------------------------------- */

    public function handle_delete_registry(): void
    {
        $this->verify_ajax('cison_delete_nonce', 'nonce');

        global $wpdb;

        $logs         = [];
        $logs[]       = 'Truncating registry table...';
        $count_before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$this->registry_table}");

        $result = $wpdb->query("TRUNCATE TABLE {$this->registry_table}");

        if ($result === false) {
            $logs[] = 'TRUNCATE failed: ' . $wpdb->last_error;
            wp_send_json_error([
                'message' => __('Delete failed. See logs for details.', 'acmqr'),
                'logs'    => $logs,
            ]);
        }

        $logs[] = "Truncated registry. {$count_before} row(s) deleted.";

        wp_send_json_success([
            'message' => sprintf(
                __('Registry cleared. %d entr%s permanently deleted.', 'acmqr'),
                $count_before,
                $count_before === 1 ? 'y' : 'ies'
            ),
            'logs' => $logs,
        ]);
    }
}