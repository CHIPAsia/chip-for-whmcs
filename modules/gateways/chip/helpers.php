<?php

declare(strict_types=1);

use WHMCS\Config\Setting as WHMCSSetting;
use WHMCS\Database\Capsule;

class ChipHelpers
{
    /**
     * Prefix of the per-payment marker written by capture() when it hands WHMCS a successful
     * capture result.
     *
     * WHMCS credits a capture itself: ccProcessing() -> captureCCPayment() calls
     * Invoice::addPayment() with the transid this module returned. The module also asks the
     * gateway to POST purchase.paid to the capture callback, and that callback used to credit
     * the invoice as well - two writes to one charge, which raced whenever the callback landed
     * before WHMCS called addPayment() (exactly what a slow capture request produces: two
     * tblaccounts rows with one transid and a negative invoice balance).
     *
     * The marker is written BEFORE capture() returns to WHMCS, so a callback that arrives later
     * always sees it and can tell "WHMCS owns this credit" apart from "capture() left the charge
     * pending or declined, so this callback is the only credit path".
     */
    private const CAPTURE_ACK_PREFIX = 'CHIP_CAPTURE_ACK_';

    /** Markers are only meaningful until the capture callback has been delivered and retried. */
    private const CAPTURE_ACK_TTL = 1209600; // 14 days

    /**
     * Prefix of the marker that remembers which gateway purchase an invoice is being paid through.
     *
     * capture() creates a NEW purchase for every capture attempt, so an invoice the gateway has
     * already collected money for can be charged a second time whenever the first payment is not
     * yet visible to WHMCS. Observed in production: the purchase.paid callback to the merchant's
     * WHMCS timed out, the invoice still looked unpaid, and an automatic capture charged the same
     * saved card again 60 seconds later. capture() now refuses to charge when this marker points at
     * a purchase the gateway reports as paid.
     */
    private const INVOICE_PURCHASE_PREFIX = 'CHIP_INVOICE_PURCHASE_';

    /** A checkout purchase only matters while its invoice can still be paid. */
    private const INVOICE_PURCHASE_TTL = 604800; // 7 days

    /** Keep only the most recent purchase attempts per invoice. */
    private const INVOICE_PURCHASE_MAX = 5;

    /** Global budget for the "invalid X Signature" activity-log line (one settings row, not one per invoice). */
    private const CALLBACK_REJECT_LOG_NAME = 'CHIP_CALLBACK_REJECT_LOG_BUDGET';

    /** Window length of the budget. */
    private const CALLBACK_REJECT_LOG_TTL = 3600;

    /** At most this many invalid-signature log lines per window, across all invoices. */
    private const CALLBACK_REJECT_LOG_MAX = 10;

    public static function mark_capture_acknowledged(string $payment_id): void
    {
        WHMCSSetting::setValue(self::CAPTURE_ACK_PREFIX . $payment_id, (string) time());

        self::sweep(self::CAPTURE_ACK_PREFIX, self::CAPTURE_ACK_TTL);
    }

    public static function capture_was_acknowledged(string $payment_id): bool
    {
        return WHMCSSetting::getValue(self::CAPTURE_ACK_PREFIX . $payment_id) !== null;
    }

    /**
     * Record which purchase this invoice is paying through. The value is
     * "<epoch>:<payment id>|<payment id>|..." so the epoch stays the leading field the marker
     * sweep compares against, while earlier attempts remain visible to the capture guard.
     */
    public static function remember_invoice_purchase(int $invoice_id, string $payment_id): void
    {
        if ($invoice_id <= 0 || $payment_id === '') {
            return;
        }

        self::with_invoice_marker_lock($invoice_id, function () use ($invoice_id, $payment_id): void {
            $setting_name = self::INVOICE_PURCHASE_PREFIX . $invoice_id;
            $existing = (string) Capsule::table('tblconfiguration')
                ->where('setting', $setting_name)
                ->value('value');

            $ids = self::decode_invoice_purchase_ids($existing);
            $ids = array_values(array_filter($ids, function ($existing_id) use ($payment_id) {
                return $existing_id !== $payment_id;
            }));
            $ids[] = $payment_id;

            if (count($ids) > self::INVOICE_PURCHASE_MAX) {
                $ids = array_slice($ids, -self::INVOICE_PURCHASE_MAX);
            }

            WHMCSSetting::setValue($setting_name, time() . ':' . implode('|', $ids));
        });

        self::sweep(self::INVOICE_PURCHASE_PREFIX, self::INVOICE_PURCHASE_TTL);
    }

    /**
     * Serialise the read-modify-write of one invoice's marker. The marker is a single
     * tblconfiguration row shared by link() and capture(), so a checkout redirect and a capture for
     * the same invoice running at once can drop each other's ids. Uses the same MySQL advisory-lock
     * pattern as the payment lock; a missed lock updates without it rather than losing the id.
     *
     * The lock name carries a hash of the database name: invoice ids repeat across WHMCS installs
     * that share one MySQL server, and the lock namespace is per server, not per database.
     */
    private static function with_invoice_marker_lock(int $invoice_id, callable $callback)
    {
        $lock_name = 'chip_inv_marker_' . md5(self::current_database_name() . '|' . $invoice_id);
        $locked = false;

        try {
            $row = Capsule::select('SELECT GET_LOCK(?, 3) as `lock`', [$lock_name]);
            $locked = isset($row[0]->lock) && (int) $row[0]->lock === 1;

            if (!$locked) {
                \logActivity('CHIP Marker Warning: could not lock invoice #' . $invoice_id . '; updating the marker without the lock.');
            }
        } catch (\Exception $e) {
            \logActivity('CHIP Marker Warning: could not lock invoice #' . $invoice_id . ' (' . $e->getMessage() . '); updating the marker without the lock.');
        }

        try {
            return $callback();
        } finally {
            if ($locked) {
                try {
                    Capsule::select('SELECT RELEASE_LOCK(?)', [$lock_name]);
                } catch (\Exception $e) {
                    // The lock is released when the connection closes.
                }
            }
        }
    }

    /**
     * Claim one slot in the global budget for the "invalid X Signature" activity-log line.
     *
     * The callback endpoint is public, so the rejection itself must never write a log row: an
     * anonymous caller could otherwise add one row per request to tblactivitylog. A per-invoice
     * allowance is not enough either: walking the invoice ids would still add one row per invoice
     * per window and one settings row per invoice. The budget is therefore a single
     * tblconfiguration row holding "window_start:count:suppressed", and at most
     * CALLBACK_REJECT_LOG_MAX lines are written per window across the whole installation. The slot
     * is claimed with a compare-and-set UPDATE, so a burst of simultaneous requests cannot all win.
     *
     * The rollover is itself the claim: the request that replaces the expired value owns the new
     * window, and only that request writes the summary line for the requests suppressed during the
     * old window (at most one line per window, whoever else raced).
     *
     * While over budget, this still writes the suppressed counter to the same row (a small update
     * on one row) so the total is known; skip this if a flood of that shape ever shows up in load.
     */
    public static function claim_callback_reject_log(int $ttl = self::CALLBACK_REJECT_LOG_TTL, int $max = self::CALLBACK_REJECT_LOG_MAX): bool
    {
        $now = time();
        $current = Capsule::table('tblconfiguration')
            ->where('setting', self::CALLBACK_REJECT_LOG_NAME)
            ->value('value');
        $exists = $current !== null;
        $current = (string) $current;

        $window_start = 0;
        $count = 0;
        $suppressed = 0;

        // A malformed stored value is read as "no window yet" - safe, it only opens a fresh window.
        if ($current !== '' && strpos($current, ':') !== false) {
            $parts = explode(':', $current);
            $window_start = (int) $parts[0];
            $count = max(0, (int) ($parts[1] ?? 0));
            $suppressed = max(0, (int) ($parts[2] ?? 0));
        }

        if ($window_start <= 0 || ($now - $window_start) >= $ttl) {
            // The rollover claim: this request becomes the first slot of the new window.
            $new_value = $now . ':1:0';

            if (!self::store_callback_reject_budget($exists, $current, $new_value)) {
                return false;
            }

            if ($suppressed > 0) {
                \logActivity(
                    'CHIP Callback Rejected: ' . $suppressed
                    . ' further invalid X Signature requests since ' . gmdate('Y-m-d H:i:s', $window_start) . ' UTC'
                );
            }

            return true;
        }

        if ($count >= $max) {
            // Over budget: only bump the suppressed counter in the same row, never a log row.
            $new_value = $window_start . ':' . $count . ':' . ($suppressed + 1);
            self::store_callback_reject_budget(true, $current, $new_value);

            return false;
        }

        $new_value = $window_start . ':' . ($count + 1) . ':' . $suppressed;

        return self::store_callback_reject_budget($exists, $current, $new_value);
    }

    /**
     * Write the budget row: insert when it does not exist yet, otherwise a compare-and-set update
     * (only the request that replaces the value it read wins). Returns true when this request
     * wrote the row.
     */
    private static function store_callback_reject_budget(bool $exists, string $expected, string $new_value): bool
    {
        try {
            if (!$exists) {
                Capsule::table('tblconfiguration')->insert([
                    'setting' => self::CALLBACK_REJECT_LOG_NAME,
                    'value' => $new_value,
                ]);

                return true;
            }

            $updated = Capsule::table('tblconfiguration')
                ->where('setting', self::CALLBACK_REJECT_LOG_NAME)
                ->where('value', $expected)
                ->update(['value' => $new_value]);

            return $updated === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @var string|null */
    private static $current_database_name = null;

    private static function current_database_name(): string
    {
        if (self::$current_database_name !== null) {
            return self::$current_database_name;
        }

        $name = 'default';

        try {
            $row = Capsule::select('SELECT DATABASE() as `db`');

            if (isset($row[0]->db) && $row[0]->db !== null && $row[0]->db !== '') {
                $name = (string) $row[0]->db;
            }
        } catch (\Exception $e) {
            // Fall back to the shared name.
        }

        self::$current_database_name = $name;

        return self::$current_database_name;
    }

    /**
     * @return list<string>
     */
    public static function invoice_purchases(int $invoice_id): array
    {
        if ($invoice_id <= 0) {
            return [];
        }

        // Read through the database instead of WHMCSSetting::getValue(): that helper keeps its own
        // per-request cache, and a marker that was swept or forgotten during this request must not
        // still refuse a capture.
        $value = (string) Capsule::table('tblconfiguration')
            ->where('setting', self::INVOICE_PURCHASE_PREFIX . $invoice_id)
            ->value('value');

        return self::decode_invoice_purchase_ids($value);
    }

    public static function invoice_purchase(int $invoice_id): ?string
    {
        $ids = self::invoice_purchases($invoice_id);

        if (empty($ids)) {
            return null;
        }

        return $ids[count($ids) - 1];
    }

    public static function invoice_has_purchase(int $invoice_id, string $payment_id): bool
    {
        return in_array($payment_id, self::invoice_purchases($invoice_id), true);
    }

    public static function forget_invoice_purchase(int $invoice_id): void
    {
        if ($invoice_id <= 0) {
            return;
        }

        self::with_invoice_marker_lock($invoice_id, function () use ($invoice_id): void {
            self::delete_invoice_purchase_marker($invoice_id);
        });
    }

    /** Delete the marker row. Callers hold with_invoice_marker_lock(). */
    private static function delete_invoice_purchase_marker(int $invoice_id): void
    {
        Capsule::table('tblconfiguration')
            ->where('setting', self::INVOICE_PURCHASE_PREFIX . $invoice_id)
            ->delete();
    }

    /**
     * Drop one purchase id from the invoice marker, keeping the others (and the marker epoch, so
     * the remaining ids do not get a fresh TTL).
     */
    public static function forget_invoice_purchase_id(int $invoice_id, string $payment_id): void
    {
        if ($invoice_id <= 0 || $payment_id === '') {
            return;
        }

        self::with_invoice_marker_lock($invoice_id, function () use ($invoice_id, $payment_id): void {
            $setting_name = self::INVOICE_PURCHASE_PREFIX . $invoice_id;
            $value = (string) Capsule::table('tblconfiguration')
                ->where('setting', $setting_name)
                ->value('value');

            $ids = self::decode_invoice_purchase_ids($value);

            if (empty($ids)) {
                return;
            }

            $remaining = [];
            foreach ($ids as $id) {
                if ($id !== $payment_id) {
                    $remaining[] = $id;
                }
            }

            if (count($remaining) === count($ids)) {
                return;
            }

            if (empty($remaining)) {
                self::delete_invoice_purchase_marker($invoice_id);

                return;
            }

            $parts = explode(':', $value, 2);
            WHMCSSetting::setValue($setting_name, $parts[0] . ':' . implode('|', $remaining));
        });
    }

    /**
     * True when the invoice marker was written within the last $seconds. Used to tell an in-flight
     * capture (recent) from a purchase that was abandoned long ago.
     */
    public static function invoice_purchase_seen_within(int $invoice_id, int $seconds): bool
    {
        if ($invoice_id <= 0) {
            return false;
        }

        $value = (string) Capsule::table('tblconfiguration')
            ->where('setting', self::INVOICE_PURCHASE_PREFIX . $invoice_id)
            ->value('value');

        $parts = explode(':', $value, 2);
        $epoch = isset($parts[0]) ? (int) $parts[0] : 0;

        return $epoch > 0 && (time() - $epoch) <= $seconds;
    }

    /**
     * True when WHMCS's own ledger already carries this payment for the invoice. A gateway purchase
     * that is paid AND credited is not a reason to refuse a capture: the invoice was paid, and if it
     * is later reopened the marker must not block it for the rest of the TTL.
     */
    public static function invoice_has_account_for_transid(int $invoice_id, string $payment_id): bool
    {
        if ($invoice_id <= 0 || $payment_id === '') {
            return false;
        }

        return Capsule::table('tblaccounts')
            ->where('invoiceid', $invoice_id)
            ->where('transid', $payment_id)
            ->count() > 0;
    }

    /**
     * @return list<string>
     */
    private static function decode_invoice_purchase_ids(string $value): array
    {
        $parts = explode(':', $value, 2);

        if (count($parts) !== 2 || $parts[1] === '') {
            return [];
        }

        $ids = [];

        foreach (explode('|', $parts[1]) as $id) {
            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Only a capture callback can be a second credit path for a charge WHMCS already recorded.
     * Kept as a named predicate so the rule is testable without a WHMCS install.
     */
    public static function capture_callback_should_credit(bool $is_capture_callback, string $payment_id): bool
    {
        return !($is_capture_callback && self::capture_was_acknowledged($payment_id));
    }

    /**
     * Keep the markers bounded. Epoch values are ten digits until 2286, so the string
     * comparison is also the numeric one - and every marker family keeps its epoch first, which is
     * what lets one sweep serve all of them.
     */
    private static function sweep(string $prefix, int $ttl): void
    {
        $cutoff = time() - $ttl;

        Capsule::table('tblconfiguration')
            ->where('setting', 'like', $prefix . '%')
            ->where('value', '<', (string) $cutoff)
            ->delete();
    }

    /**
     * Single source of truth for admin-tickbox alias groups.
     *
     * Each group renders as one tickbox in the admin UI, but expands to
     * one or more raw CHIP `payment_method` values at emit time. The
     * `expand` key controls resolution:
     *   - 'static':    emit each member that the merchant's brand supports
     *   - 'preferred': see expand_whitelist_aliases() for resolution rules
     *
     * @return array<string, array{label: string, members: list<string>, expand: string}>
     */
    private static function whitelist_alias_groups(): array
    {
        return [
            'card' => [
                'label' => 'Card',
                'members' => ['visa', 'mastercard', 'maestro'],
                'expand' => 'static',
            ],
            'duitnow_qr' => [
                'label' => 'DuitNow QR',
                'members' => ['dnqr', 'duitnow_qr'],
                'expand' => 'preferred',
            ],
            'shopee_pay' => [
                'label' => 'Shopee Pay',
                'members' => ['razer_shopeepay', 'shopee_pay'],
                'expand' => 'preferred',
            ],
        ];
    }

    /**
     * Expand a list of ticked config keys into the raw CHIP payment_method
     * values to send in `payment_method_whitelist`. Unknown keys are
     * passed through unchanged. Result is deduplicated, preserving the
     * order in which values first appear.
     *
     * @param list<string> $ticked Config-key tails (e.g. ['card', 'fpx_b2b1'])
     * @param list<string> $merchantAvailable The merchant's available payment methods
     *                                        (from /payment_methods/), used to
     *                                        resolve 'preferred' groups
     * @param bool $availableKnown True when $merchantAvailable is authoritative (the
     *                             availability lookup succeeded). When false, the
     *                             'preferred' groups fail OPEN — see get_whitelisted_methods().
     * @return list<string>
     */
    public static function expand_whitelist_aliases(array $ticked, array $merchantAvailable, bool $availableKnown = true): array
    {
        $available = array_flip($merchantAvailable);
        $groups = self::whitelist_alias_groups();
        $out = [];

        foreach ($ticked as $key) {
            if (!isset($groups[$key])) {
                $out[] = $key;

                continue;
            }

            $group = $groups[$key];

            if ($group['expand'] === 'static') {
                if (!$availableKnown) {
                    // Availability unknown (the /payment_methods/ lookup failed).
                    // Fail OPEN: emit every member instead of silently dropping the
                    // whole Card group from the whitelist during an outage.
                    foreach ($group['members'] as $member) {
                        $out[] = $member;
                    }

                    continue;
                }

                foreach ($group['members'] as $member) {
                    if (isset($available[$member])) {
                        $out[] = $member;
                    }
                }

                continue;
            }

            // 'preferred' resolution
            if ($key === 'duitnow_qr') {
                if (isset($available['dnqr']) && isset($available['duitnow_qr'])) {
                    $out[] = 'dnqr';
                } elseif (isset($available['dnqr'])) {
                    $out[] = 'dnqr';
                } elseif (isset($available['duitnow_qr'])) {
                    $out[] = 'duitnow_qr';
                } elseif (!$availableKnown) {
                    // Availability unknown (the /payment_methods/ lookup failed).
                    // Fail OPEN: emit the CHIP-preferred member instead of dropping
                    // the method. Dropping it removes DuitNow QR from the merchant's
                    // whitelist entirely for the duration of the outage.
                    $out[] = 'dnqr';
                }

                continue;
            }

            if ($key === 'shopee_pay') {
                if (isset($available['shopee_pay'])) {
                    $out[] = 'shopee_pay';
                } elseif (isset($available['razer_shopeepay'])) {
                    $out[] = 'razer_shopeepay';
                } elseif (!$availableKnown) {
                    $out[] = 'shopee_pay';
                }

                continue;
            }

            // Future 'preferred' groups fall through to a static-membership
            // emit, which preserves the original 'preferred' semantic: emit
            // any member the merchant's brand supports.
            foreach ($group['members'] as $member) {
                if (isset($available[$member])) {
                    $out[] = $member;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Cache key for the availability lookup. Keyed on brand + currency + amount
     * because the answer depends on the amount: a method with a minimum above the
     * amount is absent from the response, so a coarse key would leak an
     * insufficient-amount answer into an order that can afford the method (and
     * vice versa).
     *
     * @param string $secretKey
     * @param string $brandId
     * @param string $currency
     * @param int    $amount    Amount in sen.
     * @return string
     */
    private static function availability_cache_key(string $secretKey, string $brandId, string $currency, int $amount): string
    {
        return 'chip_available_methods_' . md5($secretKey . '|' . $brandId . '|' . $currency . '|' . $amount);
    }

    public static function get_config_params($gateway_name, $friendly_name, $params = [])
    {
        $list_time_zones = \DateTimeZone::listIdentifiers(\DateTimeZone::ALL);
        $formatted_time_zones = [];
        foreach ($list_time_zones as $mtz) {
            $formatted_time_zones[$mtz] = str_replace("_", " ", $mtz);
        }

        $show_whitelist_option = false;
        $show_force_token_option = false;
        $available_payment_method = [];

        if (!empty($params['secretKey']) && !empty($params['brandId'])) {
            try {
                $chip = \ChipAPI::get_instance($params['secretKey'], $params['brandId']);

                $base_currency = Capsule::table('tblcurrencies')->where('default', '1')->first();
                $currency_code = $base_currency ? $base_currency->code : 'MYR';

                $convertto = Capsule::table('tblpaymentgateways')
                    ->where('gateway', $gateway_name)
                    ->where('setting', 'convertto')
                    ->first();

                if ($convertto && $convertto->value) {
                    $convertto_currency = Capsule::table('tblcurrencies')->where('id', $convertto->value)->first();
                    if ($convertto_currency) {
                        $currency_code = $convertto_currency->code;
                    }
                }

                // For specific gateways, we might want to filter or default whitelists
                $result = $chip->payment_methods($currency_code);

                if (is_array($result) && array_key_exists('available_payment_methods', $result) && !empty($result['available_payment_methods'])) {
                    $categories = [
                        'Cards' => ['visa', 'mastercard', 'maestro', 'mpgs_apple_pay', 'mpgs_google_pay'],
                        'FPX' => ['fpx', 'fpx_b2b1'],
                        'E-Wallets & QR' => ['razer_atome', 'razer_grabpay', 'razer_maybankqr', 'razer_shopeepay', 'razer_tng', 'duitnow_qr', 'dnqr'],
                        'Crypto' => ['crypto_coin'],
                    ];

                    $alias_groups = self::whitelist_alias_groups();
                    $alias_member_to_group = [];
                    foreach ($alias_groups as $group_key => $group) {
                        foreach ($group['members'] as $member) {
                            $alias_member_to_group[$member] = $group_key;
                        }
                    }

                    $methods_by_category = [];
                    foreach ($result['available_payment_methods'] as $apm) {
                        if ($apm == 'razer') {
                            continue;
                        }

                        $found_cat = 'Others';
                        foreach ($categories as $cat => $members) {
                            if (in_array($apm, $members)) {
                                $found_cat = $cat;

                                break;
                            }
                        }
                        $methods_by_category[$found_cat][] = $apm;
                    }

                    foreach ($methods_by_category as $category => $apms) {
                        $is_first_in_cat = true;
                        foreach ($apms as $apm) {
                            // Skip apms that are members of an alias group;
                            // the group is rendered once below.
                            if (isset($alias_member_to_group[$apm])) {
                                continue;
                            }

                            $default = 'no';

                            // Logic for specific gateway defaults
                            if ($gateway_name == 'chip_fpx' && $apm == 'fpx') {
                                $default = 'yes';
                            } elseif ($gateway_name == 'chip_fpxb2b1' && $apm == 'fpx_b2b1') {
                                $default = 'yes';
                            } elseif ($gateway_name == 'chip_ewallets' && in_array($apm, ['razer_atome', 'razer_grabpay', 'razer_maybankqr', 'razer_tng'])) {
                                $default = 'yes';
                            } elseif ($gateway_name == 'chip_crypto_coin' && $apm == 'crypto_coin') {
                                $default = 'yes';
                            }

                            $friendly_apm = str_replace('_', ' ', $apm);
                            $friendly_apm = ucwords($friendly_apm);
                            $friendly_apm = str_replace(['Fpx', 'B2b1', 'Qr'], ['FPX', 'B2B1', 'QR'], $friendly_apm);
                            $friendly_apm = str_replace(['Razer ', 'Mpgs '], '', $friendly_apm);

                            $description = 'Tick to enable ' . $friendly_apm;
                            if ($default == 'yes') {
                                $description .= ' (Default)';
                            }

                            $friendly_name_label = 'Whitelist ' . $friendly_apm;
                            if ($is_first_in_cat) {
                                $friendly_name_label = '<b>[' . strtoupper($category) . ']</b><br/>' . $friendly_name_label;
                                $is_first_in_cat = false;
                            }

                            $available_payment_method['payment_method_whitelist__' . $apm] = [
                                'FriendlyName' => $friendly_name_label,
                                'Type' => 'yesno',
                                'Default' => $default,
                                'Description' => $description,
                            ];
                        }
                    }

                    // Render one tickbox per alias group that has at least
                    // one member present in the merchant's available list.
                    // Render groups in the same order the categories appear
                    // by walking the original available list in order.
                    $rendered_groups = [];
                    foreach ($result['available_payment_methods'] as $apm) {
                        if (!isset($alias_member_to_group[$apm])) {
                            continue;
                        }
                        $group_key = $alias_member_to_group[$apm];
                        if (isset($rendered_groups[$group_key])) {
                            continue;
                        }
                        $rendered_groups[$group_key] = true;

                        $group = $alias_groups[$group_key];
                        $default = 'no';

                        if ($gateway_name == 'chip_cards' && $group_key === 'card') {
                            $default = 'yes';
                        } elseif ($gateway_name == 'chip_dnqr' && $group_key === 'duitnow_qr') {
                            $default = 'yes';
                        } elseif ($gateway_name == 'chip_ewallets' && $group_key === 'shopee_pay') {
                            $default = 'yes';
                        }

                        $available_payment_method['payment_method_whitelist__' . $group_key] = [
                            'FriendlyName' => 'Whitelist ' . $group['label'],
                            'Type' => 'yesno',
                            'Default' => $default,
                            'Description' => 'Tick to enable ' . $group['label']
                                . ($default === 'yes' ? ' (Default)' : ''),
                        ];
                    }
                    $show_whitelist_option = true;
                }

                $recurring_result = $chip->payment_recurring_methods($currency_code);
                if (is_array($recurring_result) && array_key_exists('available_payment_methods', $recurring_result) && !empty($recurring_result['available_payment_methods'])) {
                    $show_force_token_option = true;
                }
            } catch (Exception $e) {
                \logActivity('CHIP Config Error: ' . $e->getMessage());
            }
        }

        $config_params = [
            'FriendlyName' => [
                'Type' => 'System',
                'Value' => $friendly_name,
            ],
            'brandId' => [
                'FriendlyName' => 'Brand ID',
                'Type' => 'text',
                'Size' => '25',
                'Default' => '',
                'Description' => 'Enter your Brand ID here',
            ],
            'secretKey' => [
                'FriendlyName' => 'Secret Key',
                'Type' => 'text',
                'Size' => '25',
                'Default' => '',
                'Description' => 'Enter secret key here',
            ],
            'paymentInformation' => [
                'FriendlyName' => 'Payment Information',
                'Type' => 'textarea',
                'Rows' => '5',
                'Description' => 'This information will be displayed on the payment page.',
            ],
            'dueStrict' => [
                'FriendlyName' => 'Due Strict',
                'Type' => 'yesno',
                'Description' => 'Tick to enforce due strict payment timeframe',
                'Default' => 'on',
            ],
            'dueStrictTiming' => [
                'FriendlyName' => 'Due Strict Timing',
                'Type' => 'text',
                'Size' => '3',
                'Default' => '60',
                'Description' => 'Enter due strict timing. Default 60 for 1 hour.',
            ],
            'purchaseTimeZone' => [
                'FriendlyName' => 'Time zone',
                'Type' => 'dropdown',
                'Description' => 'Time zone setting for receipt page.',
                'Default' => 'Asia/Kuala_Lumpur',
                'Options' => $formatted_time_zones,
            ],
            'systemUrlHttps' => [
                'FriendlyName' => 'System URL Mode',
                'Type' => 'dropdown',
                'Description' => 'Choose https if you are facing issue with payment status update due to http to https redirection',
                'Options' => [
                    'default' => 'System Default',
                    'https' => 'Force HTTPS',
                ],
            ],
            'disableRecurring' => [
                'FriendlyName' => 'Disable Recurring Payments',
                'Type' => 'yesno',
                'Default' => '',
                'Description' => 'Tick to prevent saving cards and reject charges using previously saved tokens.',
            ],
        ];

        if ($show_force_token_option) {
            $config_params['forceTokenization'] = [
                'FriendlyName' => 'Force Tokenization',
                'Type' => 'yesno',
                'Description' => 'Tick to force tokenization for card payment.',
            ];
        }

        if ($show_whitelist_option) {
            $config_params['paymentWhitelist'] = [
                'FriendlyName' => 'Payment Method Whitelisting',
                'Type' => 'yesno',
                'Description' => 'Tick to enforce payment method whitelisting.',
            ];
            $config_params += $available_payment_method;
        }

        return $config_params;
    }

    /**
     * Read the merchant's available payment methods from CHIP, used by the
     * emit step to resolve alias groups (Card / DuitNow QR / Shopee Pay)
     * against what the brand actually supports. Returns an empty list on
     * any failure so the expander degrades gracefully.
     *
     * Results are cached via WHMCS\TransientData for 60 seconds. This is
     * the right tool because:
     *  - it persists across PHP-FPM worker recycling (an in-process static
     *    cache would re-fetch after every worker restart);
     *  - it is shared across all PHP workers serving the same WHMCS install;
     *  - the WHMCS class enforces expiry by querying `expires > time()`,
     *    so a stale value can never leak out;
     *  - it lives in `tbltransientdata`, the WHMCS-native place for this
     *    kind of short-lived cross-request state.
     *
     * The cache key namespaced under the gateway so two different
     * chip-for-whmcs installs (or future modules) cannot collide.
     *
     * @param string $secretKey
     * @param string $brandId
     * @param string $currency
     * @param int    $amount    Amount in sen to probe with (see get_whitelisted_methods()).
     * @param bool   $known     Out-param: true when the answer is authoritative
     *                          (lookup succeeded, or a cached answer was used);
     *                          false when the method list is unknown and callers
     *                          must fail OPEN.
     * @return list<string>
     */
    public static function fetch_merchant_available_methods(string $secretKey, string $brandId, string $currency, int $amount = 1000, bool &$known = true): array
    {
        // No credentials: whatever the config holds cannot be validated against
        // the merchant's live method set, so the answer is unknown.
        if ($secretKey === '' || $brandId === '') {
            $known = false;

            return [];
        }

        $transientKey = self::availability_cache_key($secretKey, $brandId, $currency, $amount);

        try {
            $cached = \WHMCS\TransientData::getInstance()->retrieve($transientKey);
        } catch (Exception $e) {
            $cached = null;
        }

        if (is_string($cached) && $cached !== '') {
            $decoded = json_decode($cached, true);
            if (is_array($decoded)) {
                $known = true;

                return array_values(array_filter($decoded, 'is_string'));
            }
        }

        try {
            $chip = \ChipAPI::get_instance($secretKey, $brandId);
            $result = $chip->payment_methods($currency, $amount);
        } catch (Exception $e) {
            \logActivity('CHIP: failed to fetch merchant payment methods: ' . $e->getMessage());
            $known = false;

            return [];
        }

        if (!is_array($result) || !isset($result['available_payment_methods']) || !is_array($result['available_payment_methods'])) {
            $known = false;

            return [];
        }

        // An authoritative answer, even when the list is empty (a brand with no
        // methods enabled) — the empty list is then a real answer, not a failure.
        $known = true;
        $value = array_values($result['available_payment_methods']);

        try {
            \WHMCS\TransientData::getInstance()->store(
                $transientKey,
                json_encode($value),
                60
            );
        } catch (Exception $e) {
            // Cache write failed (e.g. DB unavailable). Not fatal — the value
            // is returned below; the next call will retry the store.
        }

        return $value;
    }

    public static function get_whitelisted_methods($params, ?int $amount = null)
    {
        if ($params['paymentWhitelist'] != 'on') {
            return [];
        }

        $ticked = self::collect_whitelist_keys($params);

        $secretKey = (string) ($params['secretKey'] ?? '');
        $brandId = (string) ($params['brandId'] ?? '');
        $currency = (string) ($params['currency'] ?? 'MYR');

        // Resolve against the ORDER's amount when the caller knows it, so a method
        // whose minimum exceeds the order total is resolved out. Fall back to the
        // safe default (RM 10) when the caller has no amount (the config screen,
        // which is not order-scoped and must show every method the brand has).
        $amount = ($amount !== null && $amount > 0) ? $amount : 1000;

        $availableKnown = false;
        $merchantAvailable = self::fetch_merchant_available_methods($secretKey, $brandId, $currency, $amount, $availableKnown);

        return self::expand_whitelist_aliases($ticked, $merchantAvailable, $availableKnown);
    }

    /**
     * The ticked whitelist keys of a gateway's stored settings.
     *
     * Settings written before the grouped whitelist UI can still hold per-method rows such as
     * `payment_method_whitelist__dnqr=on` or `payment_method_whitelist__visa=on`. Those are members
     * of a group now: reading them again would let a stale row re-enable a method the merchant's
     * group tickboxes exclude. Only the group keys and genuinely ungrouped methods are returned.
     *
     * @param array<string, mixed> $params
     * @return list<string>
     */
    public static function collect_whitelist_keys(array $params): array
    {
        $groups = self::whitelist_alias_groups();
        $group_members = [];

        foreach ($groups as $group) {
            foreach ($group['members'] as $member) {
                $group_members[$member] = true;
            }
        }

        $prefix = 'payment_method_whitelist__';
        $ticked = [];

        foreach ($params as $key => $value) {
            $key = (string) $key;

            if (strpos($key, $prefix) !== 0 || (string) $value !== 'on') {
                continue;
            }

            // (string) cast: on PHP < 8, substr() answers false when the key equals the prefix.
            $tail = (string) substr($key, strlen($prefix));

            // A group key always counts; a legacy per-method key of a grouped method does not.
            if (!isset($groups[$tail]) && isset($group_members[$tail])) {
                continue;
            }

            if ($tail !== '') {
                $ticked[] = $tail;
            }
        }

        return array_values(array_unique($ticked));
    }

    /**
     * Turn a payer-entered cardholder name into a plain label for a WHMCS pay-method description.
     * The value crosses from the payer's checkout into an admin/client screen, so keep only letters,
     * digits and the punctuation real names use, and cap the length.
     */
    public static function sanitize_cardholder_name($raw): string
    {
        $name = (string) $raw;
        $name = preg_replace('/[^\p{L}\p{M}0-9 .\'\-]/u', '', $name);
        $name = trim((string) preg_replace('/\s+/', ' ', (string) $name));

        if (function_exists('mb_substr')) {
            $name = mb_substr($name, 0, 100);
        } else {
            $name = substr($name, 0, 100);
        }

        return $name === '' ? 'Card' : $name;
    }
}
