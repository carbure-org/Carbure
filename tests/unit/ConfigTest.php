<?php

use Carbure\Lib\Config;
use Carbure\Resources\Settings;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    public function testGetReturnsLoadedSetting()
    {
        $this->assertSame('carbure_test', Config::get('db_name'));
    }

    public function testGetThrowsOnMissingSetting()
    {
        $this->expectException(Exception::class);
        Config::get('this_setting_does_not_exist');
    }

    public function testHas()
    {
        $this->assertTrue(Config::has('db_name'));
        $this->assertFalse(Config::has('this_setting_does_not_exist'));
    }

    public function testInstallDirIsProjectRoot()
    {
        $this->assertSame(realpath(__DIR__ . '/../..'), realpath(Config::get('install_dir')));
    }

    public function testLoadMissingEnvironment()
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Config file not found');
        Config::load('does-not-exist');
    }

    /**
     * Settings of the configuration, to take a setting out of it for a test
     */
    private function settings(): ReflectionProperty
    {
        return new ReflectionProperty(Config::class, 'SETTINGS');
    }

    public function testValueOfTheFile()
    {
        $this->assertSame('carbure_test', Config::value('db_name'));
        // Set in testing.ini: its default (15) does not apply
        $this->assertSame('0', Config::value('woob_2fa_wait'));
    }

    public function testValueDefaultWhenNotSet()
    {
        $property = $this->settings();
        $saved = $property->getValue();
        try {
            $settings = $saved;
            unset($settings['woob_2fa_wait'], $settings['woob_2fa_retries'], $settings['update_check']);
            $property->setValue(null, $settings);
            $this->assertSame(15, Config::value('woob_2fa_wait'));
            $this->assertSame(1, Config::value('woob_2fa_retries'));
            $this->assertTrue(Config::value('update_check'));
        } finally {
            $property->setValue(null, $saved);
        }
    }

    public function testValueSetEmptyStaysEmpty()
    {
        $property = $this->settings();
        $saved = $property->getValue();
        try {
            // update_check=false is read as "" by parse_ini_file: off, not its default (on)
            Config::set('update_check', '');
            $this->assertSame('', Config::value('update_check'));
        } finally {
            $property->setValue(null, $saved);
        }
    }

    public function testValueWithoutDefault()
    {
        $this->assertNull(Config::value('this_setting_does_not_exist'));
    }

    /**
     * Every default is a setting of Administration > Settings, valid for its rule
     */
    public function testEveryDefaultIsAValidEditableSetting()
    {
        $check = new ReflectionMethod(Settings::class, 'check');
        foreach (Config::DEFAULTS as $key => $default) {
            $this->assertArrayHasKey($key, Settings::EDITABLE, $key);
            $value = is_bool($default) ? ($default ? 'true' : 'false') : (string)$default;
            $this->assertSame($value, $check->invoke(null, $key, $value), $key);
        }
    }
}
