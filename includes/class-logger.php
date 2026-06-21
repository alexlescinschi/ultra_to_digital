<?php
defined('ABSPATH') || exit;

class UESync_Logger {

    const LEVEL_DEBUG   = 0;
    const LEVEL_INFO    = 1;
    const LEVEL_WARNING = 2;
    const LEVEL_ERROR   = 3;

    private static $level_names = [0 => 'DEBUG', 1 => 'INFO', 2 => 'WARNING', 3 => 'ERROR'];

    public static function get_level() {
        $settings = uesync_get_settings();
        $map = [
            'debug'   => self::LEVEL_DEBUG,
            'info'    => self::LEVEL_INFO,
            'warning' => self::LEVEL_WARNING,
            'error'   => self::LEVEL_ERROR,
        ];
        return $map[$settings['log_level']] ?? self::LEVEL_INFO;
    }

    public static function log($level, $message, $context = []) {
        $threshold = self::get_level();
        if ($level < $threshold) {
            return;
        }

        $level_name = self::$level_names[$level] ?? 'UNKNOWN';
        $ts = date('Y-m-d H:i:s');
        $line = "[{$ts}] {$level_name}: {$message}";

        if ($context) {
            $line .= ' ' . json_encode($context, JSON_UNESCAPED_UNICODE);
        }

        $is_cli = defined('WP_CLI') || php_sapi_name() === 'cli' || defined('UESYNC_DEBUG_LOG');
        if ($is_cli && defined('STDERR')) {
            fwrite(STDERR, $line . "\n");
        }
        if (defined('UESYNC_DEBUG_LOG') && UESYNC_DEBUG_LOG) {
            error_log('[UltraSync] ' . $line);
        }
    }

    public static function debug($message, $context = []) {
        self::log(self::LEVEL_DEBUG, $message, $context);
    }

    public static function info($message, $context = []) {
        self::log(self::LEVEL_INFO, $message, $context);
    }

    public static function warning($message, $context = []) {
        self::log(self::LEVEL_WARNING, $message, $context);
    }

    public static function error($message, $context = []) {
        self::log(self::LEVEL_ERROR, $message, $context);
    }
}
