<?php

namespace Codexonics;

if (!defined('ABSPATH')) {
    exit;
}

use Exception;
use ReflectionFunction;
use Throwable;

/**
 * Prime Mover File system IO and global level static methods.
 */
final class PrimeMoverBridgeIO
{
    /**
     * Cache container for instantiated ReflectionFunction instances.
     *
     * @var array
     */
    private static $registry = [];

    /**
     * Prevent direct instantiation of this utility class.
     */
    private function __construct()
    {
    }

    /**
     * Executes native filesystem functions across PHP 5.6 - PHP 8.5+ safely.
     *
     * @param string $function_name Target function string.
     * @return mixed Output or false on exception/error.
     */
    public static function call($function_name)
    {
        if (!isset(self::$registry[$function_name])) {
            self::$registry[$function_name] = new ReflectionFunction($function_name);
        }

        $raw_arguments = func_get_args();
        array_shift($raw_arguments);

        $referenced_args = [];
        foreach ($raw_arguments as $key => &$value) {
            $referenced_args[$key] = &$value;
        }
        unset($value);

        if (defined('PHP_VERSION_ID') && PHP_VERSION_ID >= 70000 && method_exists(__CLASS__, 'invokeWithThrowable')) {
            return self::invokeWithThrowable($function_name, $referenced_args);
        }

        try {
            return self::$registry[$function_name]->invokeArgs($referenced_args);
        } catch (Exception $e) {
            self::logDebugFailure($function_name, $e);
            return false;
        }
    }

    /**
     * Invokes the registered function catching both Exception and Throwable on PHP 7.0+.
     *
     * @param string $function_name Target function string.
     * @param array $referenced_args Arguments to pass via invokeArgs.
     * @return mixed Output or false on exception/error.
     */
    protected static function invokeWithThrowable($function_name, array $referenced_args)
    {
        try {
            return self::$registry[$function_name]->invokeArgs($referenced_args);
        } catch (Exception $e) {
            self::logDebugFailure($function_name, $e);
            return false;
        } catch (Throwable $t) {
            self::logDebugFailure($function_name, $t);
            return false;
        }
    }

    /**
     * Resolves the WordPress debug log path when WP_DEBUG and WP_DEBUG_LOG are enabled.
     *
     * @return string Target log file path, or empty string if unavailable.
     */
    private static function resolveDebugLogPath()
    {
        if (!defined('WP_DEBUG') || !WP_DEBUG || !defined('WP_DEBUG_LOG') || !WP_DEBUG_LOG) {
            return '';
        }

        if (is_string(WP_DEBUG_LOG)) {
            $trimmed_path = trim(WP_DEBUG_LOG);
            if ('' !== $trimmed_path && '1' !== $trimmed_path && 'true' !== strtolower($trimmed_path)) {
                return $trimmed_path;
            }
        }

        if (defined('WP_CONTENT_DIR') && is_string(WP_CONTENT_DIR) && '' !== WP_CONTENT_DIR) {
            return rtrim(WP_CONTENT_DIR, '/\\') . '/debug.log';
        }

        return '';
    }

    /**
     * Logs caught call failures to the resolved WordPress debug log path with fallback.
     *
     * @param string $function_name Target function string.
     * @param Exception|object $error Caught exception or error instance.
     * @return void
     */
    private static function logDebugFailure($function_name, $error)
    {
        if (
            !defined('WP_DEBUG') || !WP_DEBUG ||
            !defined('WP_DEBUG_LOG') || !WP_DEBUG_LOG ||
            !function_exists('error_log') ||
            !is_object($error)
        ) {
            return;
        }

        $message = sprintf(
            'PrimeMoverBridgeIO::call(%s) failed [%s]: %s in %s:%d',
            $function_name,
            get_class($error),
            $error->getMessage(),
            $error->getFile(),
            $error->getLine()
        );

        $log_path = self::resolveDebugLogPath();
        if ('' !== $log_path) {
            $log_dir = dirname($log_path);
            
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Intentional raw is_writable() check in error logging to avoid WordPress helper dependencies during failure paths.
            $can_write_file = file_exists($log_path) ? is_writable($log_path) : is_writable($log_dir);

            if ($can_write_file) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Writes caught exception/error diagnostics directly to resolved WordPress debug.log when enabled.
                error_log($message . PHP_EOL, 3, $log_path);
                return;
            }
        }

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Fallback to PHP/WordPress error_log destination when direct file path is not writable.
        error_log($message);
    }
    
    /**
     * Safely unserialize
     * If $return_if_not_serialized is TRUE, it will behave like maybe_unserialize()
     * @param mixed $serialized_string
     * @param boolean $return_if_not_serialized
     * @return boolean|mixed|mixed|boolean
     */
    public static function unserialize($serialized_string, $return_if_not_serialized = false)
    {
        if (!is_serialized($serialized_string)) {
            return $return_if_not_serialized ? $serialized_string : false;
        }
        
        $serialized_string = trim($serialized_string);
        if (PHP_VERSION_ID >= 70000) {            
            return @unserialize($serialized_string, [
                'allowed_classes' => [
                    'stdClass', 
                ]
            ]);
        }

        if (preg_match('/(^|;|{)(O|C):\d+:"/', $serialized_string)) {
            return false;
        }

        return @unserialize($serialized_string);
    }
}