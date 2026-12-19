<?php

/**
 * Config.php
 *
 * A simple config loader.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

use Exception;

final class Config {

    /**
     * Static settings
     * @var array<string, mixed>
     */
    private static array $SETTINGS = [];

    /**
     * Value of each setting when the configuration file does not have it: the single
     * list of the defaults, read by the code (value()) and shown in Administration >
     * Settings. A setting missing from it has no default (empty: the feature is off).
     * smtp_port depends on smtp_encryption: Mailer::defaultPort().
     */
    const DEFAULTS = [
        'log_level' => 'info',
        'log_retention_days' => 0,
        'savings_category' => 'Epargne',
        'currency' => 'EUR',
        'next_month_day' => 25,
        'update_check' => true,
        'mfa_required' => false,
        'woob_transactions' => 100,
        'woob_logging' => 'warning',
        'woob_debug' => false,
        'woob_auto_update' => true,
        'woob_relabel' => false,
        'woob_2fa_wait' => 15,
        'woob_2fa_retries' => 1,
        'smtp_encryption' => 'none',
        'smtp_auth' => 'none',
    ];

    /**
     * Get the config file path based on the environment.
     *
     * @param string $path The base path of the project
     * @param string $env  The environment (prod, dev, test)
     * @return string The config file path
     * @throws Exception If the config file is not found
     */
    private static function getConfigFile(string $path, string $env): string {

        // The configuration of the instance is in data/conf; conf/ only holds the
        // versioned templates (prod.sample.ini) and the configuration of the tests
        foreach (["$path/data/conf/$env.ini", "$path/conf/$env.ini"] as $file) {
            if (file_exists($file)) {
                return $file;
            }
        }
        throw new Exception("Config file not found: $path/data/conf/$env.ini");
    }

    /**
     * Load the configuration file.
     *
     * @param string $env The environment (prod, dev, test)
     * @return void
     * @throws Exception If the config file is not found or invalid
     */ 
    public static function load(string $env = "prod"): void {
        
        // Install directory is the root of the project
        $INSTALL_DIR = dirname(dirname(__DIR__));

        // Load the settings
        $configFile = self::getConfigFile($INSTALL_DIR,$env);
        $settings = parse_ini_file($configFile);
        if ($settings === false) {
            throw new Exception("Invalid config file: $configFile");
        }
        self::$SETTINGS = $settings;

        // Debug mode
        if (self::value('log_level') === 'debug') {
            ini_set('display_errors', '1');
            ini_set('display_startup_errors', '1');
            error_reporting(E_ALL);
        }

        self::set('install_dir', $INSTALL_DIR);
        // Data of the instance: configuration, logs, cache, woob (banks)
        self::set('data_dir', $INSTALL_DIR . '/data');
        self::set('config_file', $configFile);
    }

    /**
     * Get a setting from the configuration.
     *
     * @param string $key The setting key
     * @return mixed The setting value
     * @throws Exception If the setting is not found
     */
    public static function get(string $key): mixed {
       if (array_key_exists($key, self::$SETTINGS)) {
           return self::$SETTINGS[$key];
       } else {
           throw new Exception("Setting not found: $key");
       }
    }

    /**
     * Value of a setting: the one of the configuration file, else its default
     * (DEFAULTS), else null. A setting set empty in the file stays empty ("false" is
     * read as "" by parse_ini_file).
     *
     * @param string $key The setting key
     * @return mixed The setting value
     */
    public static function value(string $key): mixed {
        return array_key_exists($key, self::$SETTINGS) ? self::$SETTINGS[$key] : (self::DEFAULTS[$key] ?? null);
    }

    /**
     * Check if a setting exists and is not empty.
     *
     * @param string $key The setting key
     * @return bool True if the setting is defined
     */
    public static function has(string $key): bool {
        return !empty(self::$SETTINGS[$key]);
    }

    /**
     * Set a setting in the configuration.
     *
     * @param string $key   The setting key
     * @param mixed  $value The setting value
     * @return void
     */
    public static function set(string $key, mixed $value): void {
        self::$SETTINGS[$key] = $value;
    }
}
