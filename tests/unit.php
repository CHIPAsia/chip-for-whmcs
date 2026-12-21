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

            return $row === null ? null : ($row[$column] ?? null);
        }

        public function first(): ?array
        {
            $matches = $this->matches();

            return empty($matches) ? null : $matches[0];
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
            Capsule::$tables[$this->table][] = $values;

            return true;
        }

        public function update(array $values): int
        {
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

        /** @var list<string> */
        public static $statements = [];

        public static function table(string $name): FakeQuery
        {
            return new FakeQuery($name);
        }

        /** @return list<object> */
        public static function select(string $sql, array $bindings = []): array
        {
            self::$statements[] = $sql;

            if (stripos($sql, 'GET_LOCK') !== false) {
                return [(object) ['lock' => 1]];
            }

            return [(object) ['lock' => 1]];
        }
    }
}

namespace GuzzleHttp {
    class Client
    {
        public $config;

        public function __construct(array $config = [])
        {
            $this->config = $config;
        }
    }
}

namespace {
    function logActivity($message, $user = ''): void
    {
        // no-op for the tests
    }

    require_once __DIR__ . '/../modules/gateways/chip/api.php';
    require_once __DIR__ . '/../modules/gateways/chip/helpers.php';
    require_once __DIR__ . '/../modules/gateways/chip/action.php';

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

    $lock_statements = array_filter(Capsule::$statements, function ($sql) {
        return stripos($sql, 'GET_LOCK') !== false;
    });
    $release_statements = array_filter(Capsule::$statements, function ($sql) {
        return stripos($sql, 'RELEASE_LOCK') !== false;
    });
    check('marker updates take the per-invoice lock and release it', count($lock_statements) > 0 && count($lock_statements) === count($release_statements), count($lock_statements) . ' lock / ' . count($release_statements) . ' release');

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

    echo 'RESULT: ' . $total . ' checks, ' . ($total - $failed) . ' passed, ' . $failed . " failed\n";

    exit($failed === 0 ? 0 : 1);
}
