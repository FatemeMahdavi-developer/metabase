<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AnalyticsExportPasswordSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_password_is_encrypted_at_rest_and_hidden_from_serialization(): void
    {
        $password = 'Workbook-password-123!';
        Setting::setExportPassword($password);
        $setting = Setting::findOrFail(Setting::EXPORT_PASSWORD);

        $this->assertStringStartsWith('encrypted:v1:', $setting->value);
        $this->assertStringNotContainsString($password, $setting->value);
        $this->assertSame($password, Setting::exportPassword());
        $this->assertArrayNotHasKey('value', $setting->toArray());

        Setting::setExportPassword($password);
        $this->assertNotSame($setting->value, $setting->fresh()->value);
        $this->assertSame($password, Setting::exportPassword());
    }

    public function test_old_hashes_plaintext_and_malformed_payloads_are_never_used_as_export_passwords(): void
    {
        $this->assertNull(Setting::exportPassword());
        $values = [
            Hash::make('Legacy-password!'),
            'plaintext-password!',
            'encrypted:v1:not-a-valid-payload',
            'encrypted:v2:unknown-version',
            null,
        ];
        foreach ($values as $value) {
            Setting::query()->updateOrCreate(['key' => Setting::EXPORT_PASSWORD], ['value' => $value]);
            $this->assertNull(Setting::exportPassword());
            $this->assertSame($value, Setting::findOrFail(Setting::EXPORT_PASSWORD)->value);
        }

        Setting::setExportPassword('Saved-again-password!');
        $this->assertSame('Saved-again-password!', Setting::exportPassword());
    }

    public function test_changed_encryption_key_does_not_expose_or_replace_the_stored_password(): void
    {
        Setting::setExportPassword('Original-password!');
        $stored = Setting::findOrFail(Setting::EXPORT_PASSWORD)->value;
        $originalEncrypter = Crypt::getFacadeRoot();
        Crypt::swap(new Encrypter(random_bytes(32), 'AES-256-CBC'));
        try {
            $this->assertNull(Setting::exportPassword());
            $this->assertSame($stored, Setting::findOrFail(Setting::EXPORT_PASSWORD)->value);
        } finally {
            Crypt::swap($originalEncrypter);
        }
        $this->assertSame('Original-password!', Setting::exportPassword());
    }

    public function test_only_the_export_key_is_changed_and_empty_password_is_unavailable(): void
    {
        Setting::create(['key' => 'host-setting', 'value' => 'keep plain host value']);
        Setting::setExportPassword('');
        $this->assertNull(Setting::exportPassword());
        Setting::setExportPassword('New-password!');
        $this->assertSame('New-password!', Setting::exportPassword());
        $this->assertDatabaseHas('settings', ['key' => 'host-setting', 'value' => 'keep plain host value']);
        $this->assertSame(2, Setting::count());
    }
}
