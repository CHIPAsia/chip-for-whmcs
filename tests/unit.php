<?php

declare(strict_types=1);

/**
 * Dependency-free unit checks for the module's pure / near-pure logic.
 *
 * Run: php tests/unit.php
 *
 * WHMCS has no composer autoload here and the module reads its settings through
 * WHMCS\Config\Setting and WHMCS\Database\Capsule, so both are stubbed with an in-memory table
 * store below. Nothing in this file talks to a database or the gateway.
 */

namespace WHMCS\Config {
    class Setting
    {
        public static function getValue(string $name)
        {
            $rows = \WHMCS\Database\Capsule::$tables['tblconfiguration'] ?? [];

            foreach ($rows as $row) {
                if ($row['setting'] === $name) {
                    return $row['value'];
                }
            }

            return null;
        }

        public static function setValue(string $name, $value): void
        {
            $rows = \WHMCS\Database\Capsule::$tables['tblconfiguration'] ?? [];

            foreach ($rows as $index => $row) {
                if ($row['setting'] === $name) {
                    $rows[$index]['value'] = (string) $value;

                    \WHMCS\Database\Capsule::$tables['tblconfiguration'] = $rows;

                    return;
                }
            }

            $rows[] = ['setting' => $name, 'value' => (string) $value];
            \WHMCS\Database\Capsule::$tables['tblconfiguration'] = $rows;
        }
    }
}

namespace WHMCS\Database {
    class FakeQuery
    {
        private $table;
        private $wheres = [];

        public function __construct(string $table)
        {
            $this->table = $table;
        }

        public function where(string $column, $operator, $value = null): self
        {
            if (func_num_args() === 2) {
                $value = $operator;
                $operator = '=';
            }

            $this->wheres[] = [$column, (string) $operator, $value];

            return $this;
        }

        public function value(string $column)
        {
            $row = $this->first();

            return $row === null ? null : ($row->{$column} ?? null);
        }

        /** @return object|null */
        public function first()
        {
            $matches = $this->matches();

            return empty($matches) ? null : (object) $matches[0];
        }

        public function count(): int
        {
            return count($this->matches());
        }

        public function delete(): int
        {
            $rows = Capsule::$tables[$this->table] ?? [];
            $keep = [];
            $deleted = 0;

            foreach ($rows as $row) {
                if ($this->matchesRow($row)) {
                    $deleted++;
                } else {
                    $keep[] = $row;
                }
            }

            Capsule::$tables[$this->table] = $keep;

            return $deleted;
        }

        public function insert(array $values): bool
        {
            if (Capsule::$fail_next_insert) {
                Capsule::$fail_next_insert = false;

                throw new \RuntimeException('duplicate key');
            }

            Capsule::$tables[$this->table][] = $values;

            return true;
        }

        public function update(array $values): int
        {
            if (!empty(Capsule::$next_update_result)) {
                return (int) array_shift(Capsule::$next_update_result);
            }

            $rows = Capsule::$tables[$this->table] ?? [];
            $updated = 0;

            foreach ($rows as $index => $row) {
                if ($this->matchesRow($row)) {
                    $rows[$index] = array_merge($row, $values);
                    $updated++;
                }
            }

            Capsule::$tables[$this->table] = $rows;

            return $updated;
        }

        /** @return list<array> */
        private function matches(): array
        {
            $rows = Capsule::$tables[$this->table] ?? [];

            return array_values(array_filter($rows, function ($row) {
                return $this->matchesRow($row);
            }));
        }

        private function matchesRow(array $row): bool
        {
            foreach ($this->wheres as [$column, $operator, $value]) {
                $actual = (string) ($row[$column] ?? '');

                if ($operator === 'like') {
                    $pattern = '/^' . str_replace('%', '.*', preg_quote((string) $value, '/')) . '$/';

                    if (!preg_match($pattern, $actual)) {
                        return false;
                    }
                } elseif ($operator === '<') {
                    if (!($actual < (string) $value)) {
                        return false;
                    }
                } elseif ($actual !== (string) $value) {
                    return false;
                }
            }

            return true;
        }
    }

    class Capsule
    {
        /** @var array<string, list<array<string, string>>> */
        public static $tables = [];

        /** @var list<array{sql: string, bindings: array}> */
        public static $statements = [];

        /** @var string 'grant' (default), 'deny' or 'throw' — drives the GET_LOCK stub. */
        public static $lock_mode = 'grant';

        /** @var list<int> Results that the next update() calls answer instead of applying the change. */
        public static $next_update_result = [];

        /** @var bool Make the next insert() throw, as a duplicate-key insert of another request would. */
        public static $fail_next_insert = false;

        public static function table(string $name): FakeQuery
        {
            return new FakeQuery($name);
        }

        /** @return list<object> */
        public static function select(string $sql, array $bindings = []): array
        {
            self::$statements[] = ['sql' => $sql, 'bindings' => $bindings];

            if (stripos($sql, 'GET_LOCK') !== false) {
                if (self::$lock_mode === 'throw') {
                    throw new \RuntimeException('lock query failed');
                }

                return [(object) ['lock' => self::$lock_mode === 'deny' ? 0 : 1]];
            }

            if (stripos($sql, 'DATABASE()') !== false) {
                return [(object) ['db' => 'whmcs_test']];
            }

            return [(object) ['lock' => 1]];
        }
    }
}

namespace GuzzleHttp {
    class FakeBody
    {
        private $contents;

        public function __construct(string $contents)
        {
            $this->contents = $contents;
        }

        public function getContents(): string
        {
            return $this->contents;
        }
    }

    class FakeResponse
    {
        public $status;

        private $body;

        public function __construct(string $body, int $status = 200)
        {
            $this->body = new FakeBody($body);
            $this->status = $status;
        }

        public function getBody(): FakeBody
        {
            return $this->body;
        }

        public function getStatusCode(): int
        {
            return $this->status;
        }
    }

    class Client
    {
        public $config;

        /** @var callable|null (string, string, array): FakeResponse */
        public static $responder = null;

        public function __construct(array $config = [])
        {
            $this->config = $config;
        }

        public function request(string $method, string $uri, array $options = [])
        {
            if (self::$responder !== null) {
                return (self::$responder)($method, $uri, $options);
            }

            throw new \RuntimeException('guzzle stub: no responder configured');
        }
    }
}

namespace WHMCS {
    class Session
    {
        public static $data = [];

        public static function get($key)
        {
            return self::$data[$key] ?? null;
        }

        public static function set($key, $value): void
        {
            self::$data[$key] = $value;
        }
    }
}

namespace {
    $GLOBALS['chip_log'] = [];

    function logActivity($message, $user = ''): void
    {
        $GLOBALS['chip_log'][] = (string) $message;
    }

    require_once __DIR__ . '/../modules/gateways/chip/api.php';
    require_once __DIR__ . '/../modules/gateways/chip/helpers.php';
    require_once __DIR__ . '/../modules/gateways/chip/action.php';
    require_once __DIR__ . '/../modules/gateways/chip/gateway.php';

    use WHMCS\Database\Capsule;

    $total = 0;
    $failed = 0;

    function check(string $label, bool $ok, string $detail = ''): void
    {
        global $total, $failed;

        $total++;

        if (!$ok) {
            $failed++;
        }

        echo ($ok ? 'PASS' : 'FAIL') . '  ' . $label . ($detail !== '' ? '  (' . $detail . ')' : '') . "\n";
    }

    // ------------------------------------------------------------------ whitelist

    $card_only = ChipHelpers::expand_whitelist_aliases(['card'], [], false);
    check('card group fails open when availability is unknown', $card_only === ['visa', 'mastercard', 'maestro'], implode(',', $card_only));

    $filtered = ChipHelpers::expand_whitelist_aliases(['card'], ['visa', 'fpx'], true);
    check('card group is filtered when availability is known', $filtered === ['visa'], implode(',', $filtered));

    // Legacy per-method rows of a grouped method must not be read back: the group tickboxes own them.
    $stored_params = [
        'paymentWhitelist' => 'on',
        'payment_method_whitelist__card' => 'on',
        'payment_method_whitelist__fpx_b2b1' => 'on',
        'payment_method_whitelist__dnqr' => 'on',
        'payment_method_whitelist__visa' => 'on',
        'payment_method_whitelist__duitnow_qr' => '',
        'payment_method_whitelist__shopee_pay' => 'on',
        'payment_method_whitelist__razer_shopeepay' => 'on',
    ];
    $ticked = ChipHelpers::collect_whitelist_keys($stored_params);
    check('legacy per-method whitelist rows are ignored; group and ungrouped keys are kept', $ticked === ['card', 'fpx_b2b1', 'shopee_pay'], implode(',', $ticked));

    // Payer-entered cardholder name is reduced to a plain label before it is stored as a description.
    check(
        'cardholder name markup and control characters are stripped',
        ChipHelpers::sanitize_cardholder_name("<script>alert(1)</script>\n Aisyah binti Abu-Bakar") === 'scriptalert1script Aisyah binti Abu-Bakar',
        ChipHelpers::sanitize_cardholder_name("<script>alert(1)</script>\n Aisyah binti Abu-Bakar")
    );
    check('an empty cardholder name falls back to a label', ChipHelpers::sanitize_cardholder_name('<>&') === 'Card');
    check('a long cardholder name is capped at 100 characters', strlen(ChipHelpers::sanitize_cardholder_name(str_repeat('a', 250))) === 100);

    // ------------------------------------------------------------------ callback binding

    $params = ['invoiceid' => 3175921, 'brandId' => 'brand-abc'];

    check('payload with matching reference and brand is accepted', ChipAction::payment_matches_invoice($params, [
        'id' => 'pay_1', 'reference' => '3175921', 'brand_id' => 'brand-abc',
    ]) === true);

    check('payload with a foreign reference is rejected', ChipAction::payment_matches_invoice($params, [
        'id' => 'pay_2', 'reference' => '3175866', 'brand_id' => 'brand-abc',
    ]) === false);

    check('payload with a foreign brand is rejected', ChipAction::payment_matches_invoice($params, [
        'id' => 'pay_3', 'reference' => '3175921', 'brand_id' => 'brand-other',
    ]) === false);

    check('payload without an id is rejected', ChipAction::payment_matches_invoice($params, [
        'reference' => '3175921',
    ]) === false);

    check('legacy payload without reference is rejected when the invoice has no marker', ChipAction::payment_matches_invoice($params, [
        'id' => 'pay_4',
    ]) === false);

    ChipHelpers::remember_invoice_purchase(3175921, 'pay_5');

    check('legacy payload without reference is accepted when the invoice recorded that id', ChipAction::payment_matches_invoice($params, [
        'id' => 'pay_5',
    ]) === true);

    // ------------------------------------------------------------------ invoice marker

    Capsule::$tables = [];

    for ($i = 1; $i <= 6; $i++) {
        ChipHelpers::remember_invoice_purchase(42, 'pay_' . $i);
    }

    $ids = ChipHelpers::invoice_purchases(42);
    check('marker keeps the five most recent purchases', $ids === ['pay_2', 'pay_3', 'pay_4', 'pay_5', 'pay_6'], implode(',', $ids));
    check('marker still exposes the most recent purchase', ChipHelpers::invoice_purchase(42) === 'pay_6');

    $stored = (string) Capsule::table('tblconfiguration')->where('setting', 'CHIP_INVOICE_PURCHASE_42')->value('value');
    $epoch = explode(':', $stored, 2)[0];
    check('marker value keeps the epoch first', ctype_digit($epoch) && strlen($epoch) === 10, $stored);

    ChipHelpers::forget_invoice_purchase_id(42, 'pay_4');
    $ids = ChipHelpers::invoice_purchases(42);
    check('dropping one id keeps the others and the epoch', $ids === ['pay_2', 'pay_3', 'pay_5', 'pay_6'] && strpos((string) Capsule::table('tblconfiguration')->where('setting', 'CHIP_INVOICE_PURCHASE_42')->value('value'), $epoch . ':') === 0, implode(',', $ids));

    Capsule::$tables['tblconfiguration'][] = ['setting' => 'CHIP_INVOICE_PURCHASE_7', 'value' => time() . ':pay_legacy'];
    check('legacy single-id marker value is still readable', ChipHelpers::invoice_purchases(7) === ['pay_legacy']);

    check('marker seen within the window is reported', ChipHelpers::invoice_purchase_seen_within(42, 60) === true);

    Capsule::table('tblconfiguration')->where('setting', 'CHIP_INVOICE_PURCHASE_42')->update(['value' => (time() - 7200) . ':pay_2|pay_3']);
    check('an old marker is outside the window', ChipHelpers::invoice_purchase_seen_within(42, 1800) === false);

    ChipHelpers::forget_invoice_purchase(42);
    check('forget removes the whole marker', ChipHelpers::invoice_purchase(42) === null);

    $lock_calls = array_values(array_filter(Capsule::$statements, function ($s) {
        return stripos($s['sql'], 'GET_LOCK') !== false;
    }));
    $release_calls = array_values(array_filter(Capsule::$statements, function ($s) {
        return stripos($s['sql'], 'RELEASE_LOCK') !== false;
    }));
    $pairs_match = count($lock_calls) === count($release_calls) && count($lock_calls) > 0;

    foreach ($lock_calls as $i => $call) {
        if (!isset($release_calls[$i]) || $release_calls[$i]['bindings'] !== $call['bindings']) {
            $pairs_match = false;
        }
    }

    check(
        'every marker write takes the per-invoice lock and releases the same lock name',
        $pairs_match && preg_match('/^chip_inv_marker_[0-9a-f]{32}$/', (string) ($lock_calls[0]['bindings'][0] ?? '')) === 1,
        count($lock_calls) . ' lock / ' . count($release_calls) . ' release, name=' . (string) ($lock_calls[0]['bindings'][0] ?? '')
    );

    check(
        'forget_invoice_purchase() also runs under the marker lock',
        count($lock_calls) === count($release_calls) && count($lock_calls) >= 9,
        count($lock_calls) . ' locks for 6 remembers + 1 forget-id + 1 forget + the payment-marker remember'
    );

    // Re-remembering an id moves it to the end rather than duplicating it.
    Capsule::$tables['tblconfiguration'] = [];
    ChipHelpers::remember_invoice_purchase(50, 'pay_a');
    ChipHelpers::remember_invoice_purchase(50, 'pay_b');
    ChipHelpers::remember_invoice_purchase(50, 'pay_a');
    check('re-remembering an id moves it to the end', ChipHelpers::invoice_purchases(50) === ['pay_b', 'pay_a'], implode(',', ChipHelpers::invoice_purchases(50)));

    ChipHelpers::forget_invoice_purchase_id(50, 'pay_a');
    check('forgetting one id of two keeps the other', ChipHelpers::invoice_purchases(50) === ['pay_b']);
    ChipHelpers::forget_invoice_purchase_id(50, 'pay_b');
    check('forgetting the last id removes the whole marker', ChipHelpers::invoice_purchase(50) === null);

    // A lock that cannot be granted still writes the marker (fail-open) and logs no release.
    Capsule::$statements = [];
    Capsule::$lock_mode = 'deny';
    ChipHelpers::remember_invoice_purchase(51, 'pay_unlocked');
    $denied_locks = array_filter(Capsule::$statements, function ($s) {
        return stripos($s['sql'], 'GET_LOCK') !== false;
    });
    $denied_releases = array_filter(Capsule::$statements, function ($s) {
        return stripos($s['sql'], 'RELEASE_LOCK') !== false;
    });
    check('a refused lock still records the purchase and skips RELEASE_LOCK', ChipHelpers::invoice_purchases(51) === ['pay_unlocked'] && count($denied_locks) === 1 && count($denied_releases) === 0, count($denied_locks) . ' lock / ' . count($denied_releases) . ' release');

    // A GET_LOCK that throws is treated like a refused lock instead of failing the request.
    Capsule::$statements = [];
    Capsule::$lock_mode = 'throw';
    ChipHelpers::remember_invoice_purchase(52, 'pay_lock_error');
    check('a failing lock query still records the purchase', ChipHelpers::invoice_purchases(52) === ['pay_lock_error']);
    Capsule::$lock_mode = 'grant';

    // ------------------------------------------------------------------ credited-payment lookup

    Capsule::$tables['tblaccounts'] = [
        ['invoiceid' => '9', 'transid' => 'pay_credited', 'amountin' => '19.49'],
    ];
    check('credited transid is found in tblaccounts', ChipHelpers::invoice_has_account_for_transid(9, 'pay_credited') === true);
    check('uncredited transid is not found in tblaccounts', ChipHelpers::invoice_has_account_for_transid(9, 'pay_other') === false);

    // ------------------------------------------------------------------ capture acknowledgement

    ChipHelpers::mark_capture_acknowledged('pay_ack');
    check('capture callback defers to WHMCS when capture() acknowledged the payment', ChipHelpers::capture_callback_should_credit(true, 'pay_ack') === false);
    check('a payer checkout is never deferred by the capture marker', ChipHelpers::capture_callback_should_credit(false, 'pay_ack') === true);
    check('capture callback credits when no acknowledgement exists', ChipHelpers::capture_callback_should_credit(true, 'pay_unacknowledged') === true);

    // ------------------------------------------------------------------ API client cache

    $a = ChipAPI::get_instance('secret-one', 'brand-one');
    $b = ChipAPI::get_instance('secret-one', 'brand-one');
    $c = ChipAPI::get_instance('secret-two', 'brand-one');
    $d = ChipAPI::get_instance('secret-one', 'brand-two');

    check('same credentials return the same client', $a === $b);
    check('different secret or brand returns a different client', $a !== $c && $a !== $d);

    // ------------------------------------------------------------------ redirect token

    $token = ChipGateway::redirect_token(77);
    check('redirect_token() returns a 32-hex session token and reuses it for the same invoice', preg_match('/^[0-9a-f]{32}$/', $token) === 1 && ChipGateway::redirect_token(77) === $token, $token);
    check('another invoice gets a different redirect token', ChipGateway::redirect_token(78) !== $token);
    check('the redirect token is kept in the session under the invoice key', ChipGateway::redirect_token(77) === (\WHMCS\Session::$data['chip_redirect_token_77'] ?? null));

    check('redirect_token_matches() accepts the invoice\'s own token', ChipGateway::redirect_token_matches(77, $token) === true);
    check('redirect_token_matches() refuses an empty or missing token', ChipGateway::redirect_token_matches(77, '') === false && ChipGateway::redirect_token_matches(77, 'deadbeef') === false);
    check('redirect_token_matches() refuses another invoice\'s token', ChipGateway::redirect_token_matches(78, $token) === false && ChipGateway::redirect_token_matches(99, $token) === false);
    check('redirect_token_matches() refuses a non-string token', ChipGateway::redirect_token_matches(77, [$token]) === false && ChipGateway::redirect_token_matches(77, null) === false);

    // ------------------------------------------------------------------ callback signature

    $rsa = \openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $rsa_details = \openssl_pkey_get_details($rsa);
    $public_pem = $rsa_details['key'];

    $payload = '{"id":"pay_sig","status":"paid"}';
    \openssl_sign($payload, $raw_signature, $rsa, OPENSSL_ALGO_SHA256);
    $signature = base64_encode($raw_signature);

    check('signature_is_valid() accepts a signature made with the matching private key', ChipGateway::signature_is_valid($payload, $signature, $public_pem) === true);
    check('signature_is_valid() refuses a tampered payload', ChipGateway::signature_is_valid($payload . ' ', $signature, $public_pem) === false);
    check('signature_is_valid() refuses an empty or null public key', ChipGateway::signature_is_valid($payload, $signature, '') === false && ChipGateway::signature_is_valid($payload, $signature, null) === false);
    check('signature_is_valid() refuses a non-base64 signature', ChipGateway::signature_is_valid($payload, '!!!not-base64!!!', $public_pem) === false && ChipGateway::signature_is_valid($payload, '', $public_pem) === false);
    check('signature_is_valid() refuses a garbage signature', ChipGateway::signature_is_valid($payload, base64_encode('nonsense'), $public_pem) === false);

    $rsa_other = \openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $other_public_pem = \openssl_pkey_get_details($rsa_other)['key'];
    check('signature_is_valid() refuses a signature made by another key', ChipGateway::signature_is_valid($payload, $signature, $other_public_pem) === false);
    check('signature_is_valid() refuses an unparseable public key', ChipGateway::signature_is_valid($payload, $signature, 'not-a-pem') === false);

    // The gateway stub answers an API error: the lookup must fail closed.
    \GuzzleHttp\Client::$responder = function ($method, $uri, $options) {
        throw new \ChipAPIException('stub lookup failed');
    };
    check('callback_public_key() answers an empty key when the lookup fails', ChipGateway::callback_public_key(['secretKey' => 'sigtestkey0000001', 'brandId' => 'brand-sig']) === '');

    // The gateway stub answers the key: the lookup returns it.
    \GuzzleHttp\Client::$responder = function ($method, $uri, $options) use ($public_pem) {
        return new \GuzzleHttp\FakeResponse($public_pem, 200);
    };
    check('callback_public_key() returns the key the lookup answers', ChipGateway::callback_public_key(['secretKey' => 'sigtestkey0000002', 'brandId' => 'brand-sig']) === trim($public_pem));
    \GuzzleHttp\Client::$responder = null;

    // ------------------------------------------------------------------ callback rejection log budget

    Capsule::$tables['tblconfiguration'] = [];
    $granted = 0;

    for ($i = 0; $i < 12; $i++) {
        if (ChipHelpers::claim_callback_reject_log()) {
            $granted++;
        }
    }

    check('claim_callback_reject_log() grants a fixed global budget per window', $granted === 10, "granted={$granted}");
    check('claim_callback_reject_log() keeps one settings row, not one per request', count(Capsule::$tables['tblconfiguration']) === 1, 'rows=' . count(Capsule::$tables['tblconfiguration']));

    $budget = (string) Capsule::table('tblconfiguration')->where('setting', 'CHIP_CALLBACK_REJECT_LOG_BUDGET')->value('value');
    check('claim_callback_reject_log() counts requests over the budget as suppressed', substr($budget, -2) === ':2', $budget);

    $GLOBALS['chip_log'] = [];
    Capsule::table('tblconfiguration')->where('setting', 'CHIP_CALLBACK_REJECT_LOG_BUDGET')->update(['value' => (time() - 4000) . ':10:2']);
    check('claim_callback_reject_log() opens a fresh window after the hour', ChipHelpers::claim_callback_reject_log() === true);
    $summary = implode("\n", $GLOBALS['chip_log']);
    check('claim_callback_reject_log() logs the suppressed count with the window start in UTC', substr_count($summary, '2 further invalid X Signature requests since') === 1 && strpos($summary, ' UTC') !== false, $summary);

    // Another request creating the budget row first: the insert fails and this request claims nothing.
    Capsule::$tables['tblconfiguration'] = [];
    $GLOBALS['chip_log'] = [];
    Capsule::$fail_next_insert = true;
    check('claim_callback_reject_log() answers false when another request inserted the row first', ChipHelpers::claim_callback_reject_log() === false && $GLOBALS['chip_log'] === []);

    // The rollover is the claim: a request that loses the compare-and-set logs nothing.
    Capsule::$tables['tblconfiguration'] = [];
    Capsule::table('tblconfiguration')->insert(['setting' => 'CHIP_CALLBACK_REJECT_LOG_BUDGET', 'value' => (time() - 4000) . ':10:2']);
    $GLOBALS['chip_log'] = [];
    Capsule::$next_update_result = [0];
    check('claim_callback_reject_log() loses the rollover race silently', ChipHelpers::claim_callback_reject_log() === false && $GLOBALS['chip_log'] === [], implode(' | ', $GLOBALS['chip_log']));
    check('claim_callback_reject_log() grants the rollover to the winner', ChipHelpers::claim_callback_reject_log() === true);
    $summary = implode("\n", $GLOBALS['chip_log']);
    check('claim_callback_reject_log() writes the rollover summary exactly once', substr_count($summary, 'further invalid X Signature requests since') === 1, $summary);

    // A second claim on an existing row goes through the compare-and-set update (the real row is an object).
    Capsule::$tables['tblconfiguration'] = [];
    ChipHelpers::claim_callback_reject_log();
    check('claim_callback_reject_log() claims again on the existing row', ChipHelpers::claim_callback_reject_log() === true);

    // ------------------------------------------------------------------ redirect access decision

    check('redirect_caller_kind() refuses an anonymous caller', ChipGateway::redirect_caller_kind(false, false) === 'anonymous');
    check('redirect_caller_kind() lets an admin and a client proceed', ChipGateway::redirect_caller_kind(true, false) === 'admin' && ChipGateway::redirect_caller_kind(false, true) === 'client');
    check('redirect_client_matches() accepts the invoice owner', ChipGateway::redirect_client_matches(5, '5') === true);
    check('redirect_client_matches() refuses another client', ChipGateway::redirect_client_matches(5, 6) === false && ChipGateway::redirect_client_matches(5, null) === false);

    echo 'RESULT: ' . $total . ' checks, ' . ($total - $failed) . ' passed, ' . $failed . " failed\n";

    exit($failed === 0 ? 0 : 1);
}
