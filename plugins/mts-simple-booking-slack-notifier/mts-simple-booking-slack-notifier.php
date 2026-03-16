<?php
/**
 * Plugin Name: MTS Simple Booking Slack Notifier
 * Description: MTS Simple Booking の翌日予約を Slack Incoming Webhook に 1 日 1 回通知します。
 * Version: 0.1.0
 * Author: Codex
 */

if (!defined('ABSPATH')) {
    exit;
}

class MTS_Simple_Booking_Slack_Notifier {
    const OPTION_WEBHOOK_URL = 'mts_sb_slack_webhook_url';
    const OPTION_POST_HOUR = 'mts_sb_slack_post_hour';
    const OPTION_LAST_SENT = 'mts_sb_slack_last_sent_ymd';
    const CRON_HOOK = 'mts_sb_slack_daily_notify_event';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'add_menu']);
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_action(self::CRON_HOOK, [__CLASS__, 'run_daily_notification']);
        add_filter('cron_schedules', [__CLASS__, 'register_cron_schedule']);
    }

    public static function activate() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(self::next_run_timestamp(), 'daily', self::CRON_HOOK);
        }
    }

    public static function deactivate() {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        if ($timestamp) {
            wp_unschedule_event($timestamp, self::CRON_HOOK);
        }
    }

    public static function register_cron_schedule($schedules) {
        if (!isset($schedules['daily'])) {
            $schedules['daily'] = [
                'interval' => DAY_IN_SECONDS,
                'display'  => __('Once Daily'),
            ];
        }
        return $schedules;
    }

    public static function next_run_timestamp() {
        $hour = (int) get_option(self::OPTION_POST_HOUR, 18);
        $tz = wp_timezone();
        $now = new DateTimeImmutable('now', $tz);
        $target = $now->setTime($hour, 0, 0);
        if ($target <= $now) {
            $target = $target->modify('+1 day');
        }
        return $target->getTimestamp();
    }

    public static function add_menu() {
        add_options_page(
            'MTS Slack Notifier',
            'MTS Slack Notifier',
            'manage_options',
            'mts-slack-notifier',
            [__CLASS__, 'render_settings_page']
        );
    }

    public static function register_settings() {
        register_setting('mts_slack_notifier', self::OPTION_WEBHOOK_URL);
        register_setting('mts_slack_notifier', self::OPTION_POST_HOUR, [
            'type' => 'integer',
            'sanitize_callback' => function ($value) {
                $hour = (int) $value;
                return max(0, min(23, $hour));
            },
            'default' => 18,
        ]);
    }

    public static function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (isset($_POST['mts_sb_manual_test']) && check_admin_referer('mts_sb_manual_test_action', 'mts_sb_manual_test_nonce')) {
            $result = self::run_daily_notification(true);
            if (is_wp_error($result)) {
                echo '<div class="notice notice-error"><p>手動テスト送信失敗: ' . esc_html($result->get_error_message()) . '</p></div>';
            } else {
                echo '<div class="notice notice-success"><p>手動テスト送信完了</p></div>';
            }
        }

        ?>
        <div class="wrap">
            <h1>MTS Simple Booking Slack Notifier</h1>
            <form method="post" action="options.php">
                <?php settings_fields('mts_slack_notifier'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="webhook">Slack Webhook URL</label></th>
                        <td>
                            <input id="webhook" type="url" class="regular-text" name="<?php echo esc_attr(self::OPTION_WEBHOOK_URL); ?>" value="<?php echo esc_attr(get_option(self::OPTION_WEBHOOK_URL, '')); ?>" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="post_hour">送信時刻（時）</label></th>
                        <td>
                            <input id="post_hour" type="number" min="0" max="23" name="<?php echo esc_attr(self::OPTION_POST_HOUR); ?>" value="<?php echo esc_attr((string)get_option(self::OPTION_POST_HOUR, 18)); ?>" />
                        </td>
                    </tr>
                </table>
                <?php submit_button('設定保存'); ?>
            </form>

            <hr />
            <form method="post">
                <?php wp_nonce_field('mts_sb_manual_test_action', 'mts_sb_manual_test_nonce'); ?>
                <p>翌日予約の Slack 通知を手動実行します（同日二重送信チェックは手動実行時は無効）。</p>
                <p><button type="submit" name="mts_sb_manual_test" class="button button-primary">手動テスト送信</button></p>
            </form>
        </div>
        <?php
    }

    public static function run_daily_notification($force = false) {
        $target = wp_date('Y-m-d', strtotime('+1 day'));

        if (!$force && self::already_sent($target)) {
            return true;
        }

        $bookings = self::fetch_bookings_for_date($target);
        if (is_wp_error($bookings)) {
            return $bookings;
        }

        $text = self::build_message($target, $bookings);
        $sent = self::send_slack_message($text);
        if (is_wp_error($sent)) {
            return $sent;
        }

        if (!$force) {
            update_option(self::OPTION_LAST_SENT, $target, false);
        }

        return true;
    }

    public static function already_sent($target_date_ymd) {
        $last = get_option(self::OPTION_LAST_SENT, '');
        return $last === $target_date_ymd;
    }

    public static function fetch_bookings_for_date($date_ymd) {
        global $wpdb;

        $table = self::detect_booking_table();
        if (is_wp_error($table)) {
            return $table;
        }

        $columns = self::detect_relevant_columns($table);
        if (is_wp_error($columns)) {
            return $columns;
        }

        $select_cols = array_unique(array_filter([
            $columns['date_col'],
            $columns['start_col'],
            $columns['end_col'],
            $columns['name_col'],
            $columns['room_col'],
            $columns['status_col'],
        ]));

        $select_sql = implode(', ', array_map(function($col) {
            return "`{$col}`";
        }, $select_cols));

        $sql = $wpdb->prepare(
            "SELECT {$select_sql} FROM `{$table}` WHERE `{$columns['date_col']}` = %s ORDER BY `{$columns['start_col']}` ASC",
            $date_ymd
        );

        return $wpdb->get_results($sql, ARRAY_A);
    }

    public static function detect_booking_table() {
        global $wpdb;

        $override = apply_filters('mts_sb_slack_booking_table', '');
        if (!empty($override)) {
            return $override;
        }

        $candidates = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'mts%booking%') . '%'));
        if (empty($candidates)) {
            $candidates = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'simple%booking%') . '%'));
        }

        if (empty($candidates)) {
            return new WP_Error('table_not_found', 'MTS予約テーブル候補が見つかりません。README の調査手順で確認してください。');
        }

        return $candidates[0];
    }

    public static function detect_relevant_columns($table) {
        global $wpdb;

        $columns = $wpdb->get_col("SHOW COLUMNS FROM `{$table}`", 0);
        if (empty($columns)) {
            return new WP_Error('columns_not_found', '予約テーブルのカラム情報を取得できません。');
        }

        $map = [
            'date_col' => self::first_match($columns, ['date', 'booking_date', 'yoyaku_date', 'reserve_date']),
            'start_col' => self::first_match($columns, ['start', 'start_time', 'time_from', 'from_time']),
            'end_col' => self::first_match($columns, ['end', 'end_time', 'time_to', 'to_time']),
            'name_col' => self::first_match($columns, ['name', 'customer_name', 'user_name']),
            'room_col' => self::first_match($columns, ['room', 'room_name', 'space']),
            'status_col' => self::first_match($columns, ['status', 'state']),
        ];

        if (empty($map['date_col'])) {
            return new WP_Error('date_col_not_found', '日付カラムを特定できません。フィルターで列名を固定指定してください。');
        }

        if (empty($map['start_col'])) {
            $map['start_col'] = $map['date_col'];
        }

        return $map;
    }

    public static function first_match($columns, $keywords) {
        foreach ($columns as $col) {
            foreach ($keywords as $kw) {
                if (stripos($col, $kw) !== false) {
                    return $col;
                }
            }
        }
        return '';
    }

    public static function build_message($target_date, $bookings) {
        $lines = [];
        $lines[] = sprintf('【貸し会議室予約】%s の予約一覧', $target_date);

        if (empty($bookings)) {
            $lines[] = '予約なし';
            return implode("\n", $lines);
        }

        foreach ($bookings as $i => $row) {
            $start = self::pick_value($row, ['start', 'start_time', 'time_from', 'from_time']);
            $end = self::pick_value($row, ['end', 'end_time', 'time_to', 'to_time']);
            $name = self::pick_value($row, ['name', 'customer_name', 'user_name']);
            $room = self::pick_value($row, ['room', 'room_name', 'space']);
            $status = self::pick_value($row, ['status', 'state']);

            $time = trim($start . (empty($end) ? '' : ' - ' . $end));
            $parts = array_filter([
                $time,
                $room,
                $name,
                $status ? 'status=' . $status : '',
            ]);
            $lines[] = sprintf('%d. %s', $i + 1, implode(' / ', $parts));
        }

        return implode("\n", $lines);
    }

    public static function pick_value($row, $keywords) {
        foreach ($row as $key => $value) {
            foreach ($keywords as $kw) {
                if (stripos($key, $kw) !== false) {
                    return (string) $value;
                }
            }
        }
        return '';
    }

    public static function send_slack_message($text) {
        $webhook = trim((string) get_option(self::OPTION_WEBHOOK_URL, ''));
        if (empty($webhook)) {
            return new WP_Error('no_webhook', 'Slack Webhook URL が未設定です。');
        }

        $response = wp_remote_post($webhook, [
            'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
            'body' => wp_json_encode([
                'text' => $text,
            ], JSON_UNESCAPED_UNICODE),
            'timeout' => 20,
        ]);

        if (is_wp_error($response)) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            return new WP_Error('slack_error', 'Slack送信エラー HTTP ' . $code . ': ' . wp_remote_retrieve_body($response));
        }

        return true;
    }
}

MTS_Simple_Booking_Slack_Notifier::init();
register_activation_hook(__FILE__, ['MTS_Simple_Booking_Slack_Notifier', 'activate']);
register_deactivation_hook(__FILE__, ['MTS_Simple_Booking_Slack_Notifier', 'deactivate']);
