# MTS Simple Booking Slack Notifier

WordPress `MTS Simple Booking` の翌日予約を、毎日1回 Slack Incoming Webhook へ自動投稿するための独立プラグインです。

## できること
- 翌日分の予約一覧を1日1回送信
- 予約0件時は `予約なし` を投稿
- 同日同対象日の二重送信防止
- 管理画面で手動テスト送信可能
- MTS本体・テーマ`functions.php`を改造不要

## インストール
1. `wp-content/plugins/mts-simple-booking-slack-notifier/` を作成
2. 本リポジトリの `mts-simple-booking-slack-notifier.php` を配置
3. WordPress 管理画面でプラグインを有効化
4. `設定 > MTS Slack Notifier` で以下を設定
   - Slack Webhook URL
   - 送信時刻（時）

## 実行方式
- デフォルトは WP-Cron (`mts_sb_slack_daily_notify_event`) で日次実行
- サーバー cron を使う場合は `wp cron event run mts_sb_slack_daily_notify_event` を1日1回実行

例:
```bash
/usr/bin/wp --path=/var/www/html cron event run mts_sb_slack_daily_notify_event
```

## 手動テスト
`設定 > MTS Slack Notifier` の「手動テスト送信」ボタンを押すと、翌日分をその場で投稿します。

## テーブル名・カラム名の調査方法
MTSの保存先が環境で異なる場合、以下で実テーブル・列を確認してください。

### 1) WP-CLI で候補テーブルを確認
```bash
wp db query "SHOW TABLES LIKE 'wp_%booking%';"
wp db query "SHOW TABLES LIKE 'wp_%mts%';"
```
※ `wp_` は実際のプレフィックスに読み替え。

### 2) 候補テーブルのカラムを確認
```bash
wp db query "SHOW COLUMNS FROM wp_mts_simple_booking;"
```

### 3) 翌日データが入る列を特定
```bash
wp db query "SELECT * FROM wp_mts_simple_booking WHERE booking_date = DATE_FORMAT(DATE_ADD(NOW(), INTERVAL 1 DAY), '%Y-%m-%d') LIMIT 5;"
```

## テーブル自動検出が合わない場合
プラグインは `mts%booking%` / `simple%booking%` を優先探索します。
環境差分がある場合は以下フィルターで固定指定してください。

```php
add_filter('mts_sb_slack_booking_table', function() {
    global $wpdb;
    return $wpdb->prefix . 'mts_simple_booking';
});
```

## 安全な導入手順（推奨）
1. **ステージング環境**で有効化し、Webhook をテスト用チャンネルへ設定
2. 手動テスト送信で表示フォーマットを確認
3. 送信ログ（Slack 受信・WP エラーログ）を確認
4. 本番に反映後、初日は手動テストのみ実行
5. 翌日から日次自動送信を有効化

## 補足
- 二重送信防止は `mts_sb_slack_last_sent_ymd` オプションで管理
- 手動テストは二重送信チェックをバイパス（検証優先）
