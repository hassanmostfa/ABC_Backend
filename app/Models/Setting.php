<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Setting extends Model
{
    use HasFactory;

    /**
     * Keys that use translations (en/ar)
     */
    const TRANSLATABLE_KEYS = ['about', 'terms_and_conditions', 'subscription_terms_and_conditions', 'app_ordering_disabled_message'];

    /**
     * Keys whose value is a JSON array of email addresses
     */
    const EMAIL_LIST_KEYS = ['complaint_action_emails'];

    /**
     * Payment method visibility toggles: '1' = true (shown), '0' = false (hidden).
     * Maps the method name used by clients to its setting key.
     */
    const PAYMENT_METHOD_ENABLED_KEYS = [
        'cash' => 'cash_payment_enabled',
        'wallet' => 'wallet_payment_enabled',
        'credit_card' => 'credit_card_payment_enabled',
        'knet' => 'knet_payment_enabled',
        'apple_pay' => 'apple_pay_payment_enabled',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'key',
        'value',
    ];

    /**
     * Get the translations for the setting.
     */
    public function translations()
    {
        return $this->hasMany(SettingTranslation::class);
    }

    /**
     * Get a setting value by key (for non-translatable settings)
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public static function getValue(string $key, $default = null)
    {
        $setting = self::where('key', $key)->first();
        return $setting ? $setting->value : $default;
    }

    /**
     * Minimum points required to convert or redeem, from min_points_to_convert.
     */
    public static function minPointsToConvert(int $default = 10): int
    {
        return max(0, (int) self::getValue('min_points_to_convert', $default));
    }

    /**
     * Get a translated setting value by key and locale
     *
     * @param string $key
     * @param string $locale (en|ar)
     * @param mixed $default
     * @return mixed
     */
    public static function getTranslatedValue(string $key, string $locale = 'en', $default = null)
    {
        $setting = self::with('translations')->where('key', $key)->first();

        if (!$setting) {
            return $default;
        }

        if (in_array($key, self::TRANSLATABLE_KEYS)) {
            $translation = $setting->translations->firstWhere('locale', $locale);
            return $translation?->value ?? $default;
        }

        return $setting->value ?? $default;
    }

    /**
     * Parse a stored email list (JSON array, or comma/newline separated string)
     * into unique, trimmed, lowercase addresses.
     *
     * @return array<int, string>
     */
    public static function parseEmailList(?string $raw): array
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        $items = is_array($decoded) ? $decoded : preg_split('/[,;\s]+/', $raw);

        $emails = array_map(fn ($email) => is_string($email) ? strtolower(trim($email)) : '', $items);

        return array_values(array_unique(array_filter($emails)));
    }

    /**
     * Get an email list setting; falls back to $default only when the setting row does not exist.
     *
     * @param array<int, string> $default
     * @return array<int, string>
     */
    public static function getEmailList(string $key, array $default = []): array
    {
        $setting = self::where('key', $key)->first();

        return $setting ? self::parseEmailList($setting->value) : $default;
    }

    /**
     * Parse a stored/admin-supplied boolean ('1'/'true'/'yes' = true, '0'/'false'/'no' = false).
     */
    public static function parseBoolean($value, bool $default = false): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value === 1 ? true : ($value === 0 ? false : $default);
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));

            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }

            if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }

        return $default;
    }

    /**
     * Get a setting as a boolean; $default only applies when the row is missing
     * or the stored value cannot be parsed.
     */
    public static function getBoolean(string $key, bool $default = false): bool
    {
        $setting = self::where('key', $key)->first();

        return $setting ? self::parseBoolean($setting->value, $default) : $default;
    }

    /**
     * Whether a payment method is enabled (shown) in settings.
     * Accepts 'cash', 'wallet', 'credit_card'/'credit'/'cc', 'knet' and 'apple_pay'.
     * Unknown methods and missing rows default to true (shown), preserving current behaviour.
     */
    public static function isPaymentMethodEnabled(string $method): bool
    {
        $method = strtolower(trim($method));

        if (in_array($method, ['credit', 'cc'], true)) {
            $method = 'credit_card';
        }

        if (in_array($method, ['applepay', 'apple-pay'], true)) {
            $method = 'apple_pay';
        }

        $key = self::PAYMENT_METHOD_ENABLED_KEYS[$method] ?? null;

        return $key ? self::getBoolean($key, true) : true;
    }

    /**
     * Payment method visibility as booleans, e.g. ['cash' => true, 'wallet' => false, ...].
     *
     * @return array<string, bool>
     */
    public static function paymentMethodEnabledSettings(): array
    {
        $result = [];

        foreach (self::PAYMENT_METHOD_ENABLED_KEYS as $method => $key) {
            $result[$method] = self::getBoolean($key, true);
        }

        return $result;
    }
}
