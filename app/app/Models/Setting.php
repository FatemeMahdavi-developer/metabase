<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class Setting extends Model
{
    public const EXPORT_PASSWORD = 'export_password';

    private const EXPORT_PASSWORD_PREFIX = 'encrypted:v1:';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['key', 'value'];

    protected $hidden = ['value'];

    public static function setExportPassword(string $password): void
    {
        static::query()->updateOrCreate(['key' => self::EXPORT_PASSWORD], [
            'value' => self::EXPORT_PASSWORD_PREFIX.Crypt::encryptString($password),
        ]);
    }

    public static function exportPassword(): ?string
    {
        $value = static::query()->where('key', self::EXPORT_PASSWORD)->value('value');
        if (! is_string($value) || ! str_starts_with($value, self::EXPORT_PASSWORD_PREFIX)) {
            // Legacy hashes cannot be recovered. The administrator must save
            // the password again before it can encrypt exported archives.
            return null;
        }

        try {
            $password = Crypt::decryptString(substr($value, strlen(self::EXPORT_PASSWORD_PREFIX)));
        } catch (DecryptException) {
            return null;
        }

        return $password !== '' ? $password : null;
    }
}
