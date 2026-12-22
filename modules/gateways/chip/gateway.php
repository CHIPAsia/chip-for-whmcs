<?php

declare(strict_types=1);

use WHMCS\Billing\Payment\Transaction\Information;
use WHMCS\Carbon;
use WHMCS\Database\Capsule;
use WHMCS\Module\Gateway\Balance;
use WHMCS\Module\Gateway\BalanceCollection;
use WHMCS\Session;

class ChipGateway
{
    /** Reject oversized callback bodies before reading/verifying them. */
    private const MAX_CALLBACK_BODY_BYTES = 1048576; // 1 MB

    /**
     * How long an in-flight gateway purchase (pending_charge / pending_execute) still blocks a
     * new capture. Covers the timeout case the marker was added for - a charge_payment() that timed
     * out after the gateway took the money leaves the purchase pending - without letting an
     * abandoned purchase lock the invoice out indefinitely.
     */
    private const PENDING_CAPTURE_GUARD_WINDOW = 1800; // 30 minutes

    /**
     * Build the nested `client` block that CHIP's /purchases/ endpoint
     * accepts to create or match a customer inline with a purchase.
     *
     * Centralising this keeps phone-number normalisation and field
     * truncation in one place so redirect() and capture() stay in sync.
     *
     * @param array $params WHMCS gateway params (must include clientdetails)
     * @return array the `client` block, ready to be spread into a purchase body
     */
    private static function buildChipClient(array $params): array
    {
        $details = $params['clientdetails'];
        $phone = implode(' ', explode('.', $details['phonenumberformatted']));

        return [
            'email' => $details['email'],
            'phone' => $phone,
            'full_name' => substr($details['fullname'], 0, 30),
            'street_address' => substr($details['address1'] . ' ' . $details['address2'], 0, 128),
            'country' => $details['countrycode'],
            'city' => $details['city'],
            'zip_code' => $details['postcode'],
        ];
    }

    public static function link($params, $gateway_name, $image_file, $image_title)
    {
        if (empty($params['secretKey']) or empty($params['brandId'])) {
            return '<p>Secret Key and Brand ID not set</p>';
        }

        if ($gateway_name == 'chip') {
            $chip = \ChipAPI::get_instance($params['secretKey'], $params['brandId']);
            $payment_methods = $chip->payment_methods($params['currency']);

            $payment_method_configuration_error = false;

            if ($params['paymentWhitelist'] == 'on') {
                $payment_method_configuration_error = true;
                $configured_payment_methods = \ChipHelpers::get_whitelisted_methods($params);

                foreach ($configured_payment_methods as $cpm) {
                    if (in_array($cpm, $payment_methods['available_payment_methods'])) {
                        $payment_method_configuration_error = false;

                        break;
                    }
                }
            }

            if ($payment_method_configuration_error) {
                return '<p>Payment method whitelisting error. Please disable payment method whitelisting</p>';
            }
        }

        // disableRecurring and forceTokenization are mutually exclusive.
        // Runs for ALL chip_* gateways (the per-method wrappers and the
        // generic chip gateway), not just for the 'chip' one above, because
        // the disableRecurring / forceTokenization admin toggles exist on
        // every chip_* per-method configuration. forceTokenization asks
        // CHIP to save a card, but disableRecurring asks WHMCS to drop the
        // saved card on the webhook. The card ends up on file at CHIP but
        // unreachable from WHMCS — a silent dead state. Refuse loudly so
        // the merchant knows to pick one.
        if (($params['disableRecurring'] ?? '') === 'on' && ($params['forceTokenization'] ?? '') === 'on') {
            return '<p>Configuration error: "Disable Recurring Payments" and "Force Tokenization" cannot both be enabled. The card would be saved at CHIP but rejected by WHMCS, leaving the merchant unable to charge the customer again. Please disable one of them.</p>';
        }

        if (isset($_GET['success']) && !empty(Session::get($gateway_name . '_' . $params['invoiceid']))) {
            $payment_id = Session::getAndDelete($gateway_name . '_' . $params['invoiceid']);

            if (\ChipAction::complete_payment($params, $payment_id)) {
                // Browser return path: the response is still to be produced, so send now.
                \ChipAction::send_pending_emails();

                return '<script>window.location.reload();</script>';
            }
        }

        $redirect_url = $params['systemurl'] . 'modules/gateways/chip/redirect.php?invoiceid=' . (int) $params['invoiceid']
          . '&gateway=' . rawurlencode((string) $gateway_name)
          . '&token=' . rawurlencode(self::redirect_token((int) $params['invoiceid']));
        $image_url = $params['systemurl'] . 'modules/gateways/' . $gateway_name . '/' . $image_file;

        $html = '<p>'
          . nl2br($params['paymentInformation'])
          . '<br />'
          . '<a href="' . htmlspecialchars($redirect_url, ENT_QUOTES, 'UTF-8') . '">'
          . '<img height="44px" src="' . htmlspecialchars($image_url, ENT_QUOTES, 'UTF-8') . '" title="' . htmlspecialchars((string) \Lang::trans($image_title), ENT_QUOTES, 'UTF-8') . '">'
          . '</a>'
          . '<br />'
          . \Lang::trans('invoicerefnum')
          . ': '
          . $params['invoicenum']
          . '</p>';

        return $html;
    }

    /**
     * Session-bound token for the redirect.php link of an invoice. redirect() refuses a request
     * without it, so a third-party page cannot make a logged-in client's browser create a gateway
     * purchase (or rewrite the invoice purchase marker) on a plain GET.
     */
    public static function redirect_token(int $invoice_id): string
    {
        $session_key = 'chip_redirect_token_' . $invoice_id;
        $token = Session::get($session_key);

        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(16));
            Session::set($session_key, $token);
        }

        return $token;
    }

    /**
     * Does $given match the redirect token stored in this session for the invoice? Only a
     * non-empty string can match; an array in $_GET['token'] or another invoice's token does not.
     */
    public static function redirect_token_matches(int $invoice_id, $given): bool
    {
        if (!is_string($given) || $given === '') {
            return false;
        }

        $expected = Session::get('chip_redirect_token_' . $invoice_id);

        return is_string($expected) && $expected !== '' && hash_equals($expected, $given);
    }

    /** Printable, bounded rendering of a request value for the activity log. */
    private static function sanitize_log_value($value, int $max = 60): string
    {
        $clean = preg_replace('/[^\x20-\x7E]/', '?', (string) $value);

        return substr((string) $clean, 0, $max);
    }

    public static function refund($params)
    {
        $refund_amount = $params['amount'];
        $currency_code = $params['currency'];

        if (isset($params['convertto'])) {
            $convertto_currency = Capsule::table('tblcurrencies')->where('id', $params['convertto'])->first();
            if ($convertto_currency) {
                $from_currency = Capsule::table('tblcurrencies')->where('code', $params['currency'])->first();
                if ($from_currency) {
                    $refund_amount = convertCurrency((float)$refund_amount, (int)$from_currency->id, (int)$params['convertto']);
                    $currency_code = $convertto_currency->code;
                }
            }
        }

        try {
            $chip = \ChipAPI::get_instance($params['secretKey'], $params['brandId']);
            $result = $chip->refund_payment($params['transid'], ['amount' => round($refund_amount * 100)]);

            if (!is_array($result) || !array_key_exists('id', $result) or $result['status'] != 'success') {
                return [
                    'status' => 'error',
                    'rawdata' => json_encode($result),
                    'transid' => $params['transid'],
                ];
            }

            $fees = $result['payment']['fee_amount'] / 100;
            if (isset($params['convertto'])) {
                $from_currency = Capsule::table('tblcurrencies')->where('code', $currency_code)->first();
                $to_currency = Capsule::table('tblcurrencies')->where('code', $params['currency'])->first();

                if ($from_currency && $to_currency) {
                    $fees = convertCurrency((float)$fees, (int)$from_currency->id, (int)$to_currency->id);
                }
            }

            return [
                'status' => 'success',
                'rawdata' => json_encode($result),
                'transid' => $result['id'],
                'fees' => $fees,
            ];
        } catch (Exception $e) {
            return [
                'status' => 'error',
                'rawdata' => $e->getMessage(),
                'transid' => $params['transid'],
            ];
        }
    }

    public static function account_balance($params)
    {
        $balanceInfo = [];

        try {
            $chip = \ChipAPI::get_instance($params['secretKey'], $params['brandId']);
            $balanceData = $chip->account_balance();

            if (is_array($balanceData)) {
                foreach ($balanceData as $currency => $value) {
                    $balanceInfo[] = Balance::factory(
                        ($value['balance'] / 100),
                        $currency
                    );
                }
            }
        } catch (Exception $e) {
            \logActivity('CHIP Balance Error: ' . $e->getMessage());
        }

        return BalanceCollection::factoryFromItems(...$balanceInfo);
    }

    public static function transaction_information(array $params = []): Information
    {
        $information = new Information();

        try {
            $chip = \ChipAPI::get_instance($params['secretKey'], $params['brandId']);
            $payment = $chip->get_payment($params['transactionId']);

            if (!is_array($payment) || array_key_exists('__all__', $payment)) {
                return $information;
            }

            $payment_fee = 0;
            foreach ($payment['transaction_data']['attempts'] as $attempt) {
                if (in_array($attempt['type'], ['execute', 'recurring_execute']) and $attempt['successful'] and empty($attempt['error'])) {
                    $payment_fee = $attempt['fee_amount'];

                    break;
                }
            }

            $currency = \WHMCS\Billing\Currency::where("code", $payment['payment']['currency'])->firstOrFail();

            return $information
                ->setTransactionId($payment['id'])
                ->setAmount($payment['payment']['amount'] / 100, $currency)
                ->setCurrency($currency)
                ->setFeeCurrency($currency)
                ->setMerchantCurrency($currency)
                ->setMerchantAmount(($payment['payment']['amount'] - $payment_fee) / 100, $currency)
                ->setType($payment['type'])
                ->setAdditionalDatum('chip_paid_on', Carbon::createFromTimestampUTC($payment['payment']['paid_on'])->setTimezone('Asia/Kuala_Lumpur')->format('d/m/Y H:i'))
                ->setCreated(Carbon::createFromTimestampUTC($payment['created_on'])->setTimezone('Asia/Kuala_Lumpur'))
                ->setDescription($payment['payment']['description'])
                ->setFee($payment_fee / 100)
                ->setStatus($payment['status']);
        } catch (Exception $e) {
            \logActivity('CHIP Transaction Info Error: ' . $e->getMessage());

            return $information;
        }
    }

    public static function capture($params, $gateway_name)
    {
        $capture_amount = $params['amount'];
        $currency_code = $params['currency'];

        if (isset($params['convertto'])) {
            $convertto_currency = Capsule::table('tblcurrencies')->where('id', $params['convertto'])->first();
            if ($convertto_currency) {
                $from_currency = Capsule::table('tblcurrencies')->where('code', $params['currency'])->first();
                if ($from_currency) {
                    $capture_amount = convertCurrency((float)$capture_amount, (int)$from_currency->id, (int)$params['convertto']);
                    $currency_code = $convertto_currency->code;
                }
            }
        }

        if (($params['disableRecurring'] ?? '') === 'on' && !empty($params['gatewayid'])) {
            \logActivity('CHIP Capture Rejected (disableRecurring=on): gateway ' . $gateway_name);

            return [
                'status' => 'declined',
                'declinereason' => 'Recurring payments are disabled for this gateway.',
            ];
        }

        try {
            $chip = \ChipAPI::get_instance($params['secretKey'], $params['brandId']);

            // Refuse to charge an invoice the gateway has already collected money for. capture()
            // creates a new purchase per attempt, so without this check a capture that WHMCS runs
            // while the first payment's callback is still in flight (or timed out) charges the card
            // again - the merchant-visible "two successful payments, one invoice" case.
            //
            // Check every remembered attempt, not just the latest: a retry or a fresh checkout can
            // add a newer pending purchase while an earlier one has already been paid.
            $existing_payment_ids = ChipHelpers::invoice_purchases((int) $params['invoiceid']);

            foreach ($existing_payment_ids as $existing_payment_id) {
                try {
                    $existing_payment = $chip->get_payment($existing_payment_id);
                    $existing_status = (string) ($existing_payment['status'] ?? '');

                    if ($existing_status === 'paid') {
                        // Paid at the gateway AND already in WHMCS's ledger: the payment was used,
                        // so it must not block. Drop it from the marker and keep looking at the
                        // rest - a voided/reopened invoice would otherwise be refused for the whole
                        // marker TTL even though nothing is collected for it any more.
                        if (ChipHelpers::invoice_has_account_for_transid((int) $params['invoiceid'], $existing_payment_id)) {
                            ChipHelpers::forget_invoice_purchase_id((int) $params['invoiceid'], $existing_payment_id);

                            continue;
                        }

                        \logActivity(sprintf(
                            'CHIP Capture Blocked: Invoice #%d already has a paid payment (%s) at the gateway. No second charge was made; credit the invoice from that payment.',
                            $params['invoiceid'],
                            $existing_payment_id
                        ));

                        return [
                            'status' => 'declined',
                            'declinereason' => 'A payment for this invoice is already paid at the gateway. No second charge was made.',
                        ];
                    }

                    // Still in flight at the gateway (issuer 3DS/SCA, or a charge_payment() that
                    // timed out after the money was taken). Charging again here is exactly the
                    // second charge this guard exists to prevent, so answer "pending" and let the
                    // existing attempt settle. Only while the attempt is recent: an abandoned
                    // pending purchase must not lock the invoice out.
                    if (in_array($existing_status, ['pending_charge', 'pending_execute'], true)
                        && ChipHelpers::invoice_purchase_seen_within((int) $params['invoiceid'], self::PENDING_CAPTURE_GUARD_WINDOW)) {
                        \logActivity(sprintf(
                            'CHIP Capture Blocked: Invoice #%d has a payment in progress (%s, status %s) at the gateway. No second charge was made; the existing attempt has to settle first.',
                            $params['invoiceid'],
                            $existing_payment_id,
                            $existing_status
                        ));

                        return [
                            'status' => 'pending',
                            'transid' => $existing_payment_id,
                            'rawdata' => $existing_payment,
                        ];
                    }
                } catch (Exception $e) {
                    // Fail open: if the lookup fails, refusing would leave a genuinely unpaid
                    // invoice uncollected, which is worse than the guard not running.
                    \logActivity('CHIP Capture Guard Warning: could not read payment ' . $existing_payment_id . ' for Invoice #' . $params['invoiceid'] . ': ' . $e->getMessage());
                }
            }

            $system_url = $params['systemurl'];

            if ($params['systemUrlHttps'] == 'https') {
                $system_url = preg_replace("/^http:/i", "https:", $system_url);
            }

            $purchase_params = [
                'success_callback' => $system_url . 'modules/gateways/callback/' . $gateway_name . '.php?capturecallback=true&invoiceid=' . $params['invoiceid'],
                'creator_agent' => 'WHMCS: ' . CHIP_MODULE_VERSION,
                'reference' => $params['invoiceid'],
                'platform' => 'whmcs',
                'due' => time() + (abs((int)$params['dueStrictTiming']) * 60),
                'brand_id' => $params['brandId'],
                'client' => self::buildChipClient($params),
                'purchase' => [
                    'timezone' => $params['purchaseTimeZone'],
                    'currency' => $currency_code,
                    'due_strict' => $params['dueStrict'] == 'on',
                    'products' => [
                        [
                            'name' => substr($params['description'], 0, 256),
                            'price' => round($capture_amount * 100),
                        ],
                    ],
                ],
            ];

            $create_payment = $chip->create_payment($purchase_params);

            if (!is_array($create_payment) || empty($create_payment['id'])) {
                \logActivity("CHIP Capture Error for Invoice #{$params['invoiceid']}: gateway did not return a purchase id");

                return ["status" => "declined", "declinereason" => "Gateway did not return a payment id."];
            }

            $payment_id = (string) $create_payment['id'];

            // Remember the purchase BEFORE charging it. If charge_payment() times out after the
            // gateway took the money, the next capture attempt must still see this purchase and
            // ask the gateway whether it is paid; writing the marker only after charge_payment()
            // returned is what left the guard blind in exactly that case.
            ChipHelpers::remember_invoice_purchase((int) $params['invoiceid'], $payment_id);

            $charge_payment = $chip->charge_payment($payment_id, ['recurring_token' => $params["gatewayid"]]);

            // The lock only has to stop two requests from recording the same payment at once. It
            // used to be taken here and never released, so a capture callback arriving while this
            // request was still running could block on it (15 s in complete_payment()) and time
            // out. Take it with a short bounded wait and always release it, including on the early
            // returns below. If it cannot be taken, carry on: the charge has already happened at
            // the gateway, so refusing here would hide a real payment.
            $lock_name = "chip_payment_$payment_id";
            $locked = (int)Capsule::select('SELECT GET_LOCK(?, 3) as `lock`', [$lock_name])[0]->lock === 1;

            if (!$locked) {
                \logActivity("CHIP Capture Warning: payment {$payment_id} is locked by another request.");
            }

            try {
                $account = Capsule::table('tblaccounts')
                    ->where('transid', $payment_id)
                    ->take(1)
                    ->first();

                if ($account) {
                    return 'success';
                }

                if ($charge_payment['status'] == 'paid') {
                    $fee = $charge_payment['transaction_data']['attempts'][0]['fee_amount'] / 100;
                    if (isset($params['convertto'])) {
                        $from_currency = Capsule::table('tblcurrencies')->where('code', $currency_code)->first();
                        $to_currency_id = (int)$params['clientdetails']['currency'];

                        if ($from_currency) {
                            $fee = convertCurrency((float)$fee, (int)$from_currency->id, $to_currency_id);
                        }
                    }

                    // WHMCS credits a successful capture itself: ccProcessing() -> captureCCPayment()
                    // calls Invoice::addPayment() with the transid returned below. Record that before
                    // returning, so the capture callback the gateway is about to send does not credit
                    // the same payment a second time. A pending or declined charge gets no marker -
                    // there WHMCS does not credit and the callback is the only credit path.
                    ChipHelpers::mark_capture_acknowledged($payment_id);

                    return ["status" => "success", "transid" => $payment_id, "rawdata" => $charge_payment, 'fee' => $fee];
                } elseif ($charge_payment['status'] == 'pending_charge') {
                    return ["status" => "pending", "transid" => $payment_id, "rawdata" => $charge_payment];
                }

                return ["status" => "declined", "transid" => $payment_id, "rawdata" => $charge_payment];
            } finally {
                if ($locked) {
                    Capsule::select('SELECT RELEASE_LOCK(?)', [$lock_name]);
                }
            }
        } catch (Exception $e) {
            \logActivity('CHIP Capture Error: ' . $e->getMessage());

            return ["status" => "declined", "declinereason" => $e->getMessage()];
        }
    }

    public static function store_remote($params)
    {
        $action = $params['action'];
        $token = $params['gatewayid'];

        switch ($action) {
            case 'delete':
                try {
                    $chip = \ChipAPI::get_instance($params['secretKey'], '');
                    $chip->delete_token($token);
                } catch (Exception $e) {
                    \logActivity('CHIP Delete Token Error: ' . $e->getMessage());
                }

                break;
        }

        return [
            'status' => 'success',
        ];
    }

    /**
     * Read the raw callback body up to a safe bound before signature verification.
     *
     * The endpoint is public; without a limit an unauthenticated caller can make PHP load an
     * arbitrarily large body into memory and hash it with openssl_verify.
     *
     * @return string
     */
    private static function read_callback_body()
    {
        $max_bytes = self::MAX_CALLBACK_BODY_BYTES;
        $length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;

        if ($length > $max_bytes) {
            \http_response_code(413);
            die('Callback body is too large');
        }

        $handle = \fopen('php://input', 'rb');

        if ($handle === false) {
            return '';
        }

        $body = \stream_get_contents($handle, $max_bytes + 1);
        \fclose($handle);

        if ($body === false || \strlen($body) > $max_bytes) {
            \http_response_code(413);
            die('Callback body is too large');
        }

        return $body;
    }

    /**
     * Refuse a callback whose signature is not verified yet. Every failure before the signature
     * check gets the same response and a generic body: distinct messages ("Module Not Activated",
     * a 500 on a missing secretKey) would tell an unauthenticated caller which gateway modules are
     * active and which invoice ids exist.
     *
     * The endpoint is public, so a rejected request writes an activity-log row only when the caller
     * passes $log = true, which the caller does at most once per invoice per hour (see
     * ChipHelpers::claim_callback_reject_log()); otherwise one cheap request per row could fill
     * tblactivitylog.
     */
    private static function reject_callback(string $reason = '', bool $log = false): void
    {
        if ($log && $reason !== '') {
            \logActivity('CHIP Callback Rejected: ' . self::sanitize_log_value($reason, 200));
        }

        \http_response_code(403);
        die('Forbidden');
    }

    /**
     * The CHIP public key used to verify a callback signature. Any failure (missing credentials, a
     * throwing lookup, an unusable key) answers an empty string, which fails the signature check.
     */
    public static function callback_public_key(array $params): string
    {
        try {
            $key = \ChipAction::retrieve_public_key($params);

            return is_string($key) ? $key : '';
        } catch (\Exception $e) {
            return '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Decide whether an X-Signature header is a valid signature of $content by $public_key.
     * A missing/unusable key, a signature that is not strict base64, and a verification error all
     * answer false.
     */
    public static function signature_is_valid($content, $signature_header, $public_key): bool
    {
        if (!is_string($public_key) || $public_key === '') {
            return false;
        }

        $key = @\openssl_pkey_get_public($public_key);

        if ($key === false) {
            return false;
        }

        $signature = \base64_decode((string) $signature_header, true);
        $valid = false;

        if ($signature !== false && $signature !== '') {
            try {
                $valid = \openssl_verify((string) $content, $signature, $key, 'sha256WithRSAEncryption') === 1;
            } catch (\Throwable $e) {
                $valid = false;
            }
        }

        if (PHP_VERSION_ID < 80000) {
            \openssl_free_key($key);
        }

        return $valid;
    }

    public static function callback($gateway_name)
    {
        require_once __DIR__ . '/api.php';
        require_once __DIR__ . '/action.php';
        require_once __DIR__ . '/helpers.php';
        require_once __DIR__ . '/../../../init.php';

        \App::load_function('gateway');
        \App::load_function('invoice');

        if (!isset($_GET['invoiceid'])) {
            self::reject_callback();
        }

        $content = self::read_callback_body();
        if ($content === '') {
            self::reject_callback();
        }

        if (!isset($_SERVER['HTTP_X_SIGNATURE'])) {
            self::reject_callback();
        }

        $get_invoice_id = filter_var($_GET['invoiceid'], FILTER_VALIDATE_INT);
        if (!$get_invoice_id || $get_invoice_id <= 0) {
            self::reject_callback();
        }

        $gatewayParams = getGatewayVariables($gateway_name);

        if (empty($gatewayParams['type'])) {
            self::reject_callback();
        }

        try {
            $invoice = new \WHMCS\Invoice($get_invoice_id);
            $params = $invoice->getGatewayInvoiceParams();
        } catch (\Throwable $e) {
            self::reject_callback();
        }

        if (empty($params['secretKey']) || empty($params['brandId'])) {
            self::reject_callback();
        }

        if (!self::signature_is_valid($content, $_SERVER['HTTP_X_SIGNATURE'], self::callback_public_key($params))) {
            self::reject_callback(
                'invalid X Signature for invoice #' . $get_invoice_id,
                \ChipHelpers::claim_callback_reject_log()
            );
        }

        $payment = \json_decode($content, true);

        if (!\is_array($payment) || !isset($payment['status'])) {
            \http_response_code(400);
            die('Invalid payload');
        }

        if (!\ChipAction::payment_matches_invoice($params, $payment)) {
            \logActivity(sprintf(
                'CHIP Callback Rejected: payment %s (reference %s, brand %s) does not match invoice #%d',
                isset($payment['id']) && \is_scalar($payment['id']) ? (string) $payment['id'] : '?',
                isset($payment['reference']) && \is_scalar($payment['reference']) ? (string) $payment['reference'] : '(none)',
                isset($payment['brand_id']) && \is_scalar($payment['brand_id']) ? (string) $payment['brand_id'] : '(none)',
                $get_invoice_id
            ));
            \http_response_code(400);
            die('Payment does not match invoice');
        }

        if ($payment['status'] != 'paid') {
            die('Status is not paid');
        }

        if (!\ChipAction::complete_payment($params, $payment)) {
            // Not processed. Either another request is still working on this payment (the lock is
            // non-blocking now) or WHMCS refused it. Answer with a retryable status: replying
            // "Done" here would stop the gateway's retries while the payment is still uncredited.
            \header('Retry-After: 60', true, 503);
            die('Payment not completed, retry later');
        }

        echo 'Done';

        // The credit is committed; the confirmation email is the only slow work left. Send it once
        // the response is flushed, so a slow mail server cannot push this callback past the
        // gateway's delivery timeout.
        \ChipAction::send_pending_emails_after_response();
    }

    /**
     * Who is asking redirect.php? Kept pure so tests/unit.php can pin the rule that an anonymous
     * caller is refused BEFORE the invoice is loaded (and without a log row).
     *
     * @return string 'admin' | 'client' | 'anonymous'
     */
    public static function redirect_caller_kind(bool $admin, bool $user): string
    {
        if ($admin) {
            return 'admin';
        }

        if ($user) {
            return 'client';
        }

        return 'anonymous';
    }

    /** May the logged-in client see this invoice? Plain id comparison, no side effects. */
    public static function redirect_client_matches($user_client_id, $invoice_client_id): bool
    {
        if ($user_client_id === null || $invoice_client_id === null) {
            return false;
        }

        return (string) $user_client_id === (string) $invoice_client_id;
    }

    public static function redirect()
    {
        require_once __DIR__ . '/api.php';
        require_once __DIR__ . '/action.php';
        require_once __DIR__ . '/helpers.php';
        require_once __DIR__ . '/../../../init.php';

        \App::load_function('gateway');
        \App::load_function('invoice');

        // No invoice, no gateway: send the browser to the client area. An anonymous probe gets the
        // same redirect as a bad id and writes no activity-log row - the endpoint is public.
        if (!isset($_GET['invoiceid'])) {
            header('Location: ' . $GLOBALS['CONFIG']['SystemURL']);
            exit;
        }

        $gateway_module = isset($_GET['gateway']) ? $_GET['gateway'] : 'chip';

        $get_invoice_id = filter_var($_GET['invoiceid'], FILTER_VALIDATE_INT);
        if (!$get_invoice_id || $get_invoice_id <= 0) {
            header('Location: ' . $GLOBALS['CONFIG']['SystemURL']);
            exit;
        }

        // Authenticate BEFORE the invoice is loaded: loading it first answers differently for an
        // existing and a nonexistent id (an uncaught exception for the latter), which is an
        // invoice-existence oracle for an anonymous caller.
        $currentUser = new \WHMCS\Authentication\CurrentUser();
        $caller_kind = self::redirect_caller_kind(
            (bool) $currentUser->isAuthenticatedAdmin(),
            $currentUser->user() !== null
        );

        if ($caller_kind === 'anonymous') {
            header('Location: ' . $GLOBALS['CONFIG']['SystemURL']);
            exit;
        }

        try {
            $invoice = new \WHMCS\Invoice($get_invoice_id);
            $params = $invoice->getGatewayInvoiceParams();
        } catch (\Throwable $e) {
            // The caller is authenticated here, so this row is attributable.
            \logActivity('CHIP Redirect: Invoice #' . $get_invoice_id . ' lookup failed: ' . self::sanitize_log_value($e->getMessage(), 200));
            header('Location: ' . $GLOBALS['CONFIG']['SystemURL']);
            exit;
        }

        if ($caller_kind === 'client') {
            $client = $currentUser->client();
            $current_user_client_id = $client === null ? null : $client->id;

            if (!self::redirect_client_matches($current_user_client_id, $params['clientdetails']['client_id'] ?? null)) {
                \logActivity('CHIP Redirect: Attempt to access other client invoice with number #' . $get_invoice_id, (int) $current_user_client_id);
                header('Location: ' . $GLOBALS['CONFIG']['SystemURL']);
                exit;
            }
        }

        // Checked only after authentication: the mismatch answer (redirect to returnurl instead of
        // SystemURL) would otherwise tell an unauthenticated caller that the invoice exists and
        // uses another gateway.
        if ($params['paymentmethod'] != $gateway_module) {
            logActivity('CHIP Redirect: Gateway mismatch. Expected ' . self::sanitize_log_value($gateway_module) . ', got ' . $params['paymentmethod']);
            header('Location: ' . $params['returnurl']);
            exit;
        }

        // The link rendered by link() carries a token stored in this session. A third-party page
        // cannot read it, so it cannot make a logged-in client start a purchase on a plain GET.
        if (!self::redirect_token_matches($get_invoice_id, $_GET['token'] ?? null)) {
            \logActivity('CHIP Redirect: Refused invoice #' . $get_invoice_id . ' - missing or wrong session token');
            header('Location: ' . $GLOBALS['CONFIG']['SystemURL']);
            exit;
        }

        $system_url = $params['systemurl'];

        if ($params['systemUrlHttps'] == 'https') {
            $system_url = preg_replace("/^http:/i", "https:", $system_url);
        }

        $purchase_amount = $params['amount'];
        $currency_code = $params['currency'];

        if (isset($params['convertto'])) {
            $convertto_currency = Capsule::table('tblcurrencies')->where('id', $params['convertto'])->first();
            if ($convertto_currency) {
                $from_currency = Capsule::table('tblcurrencies')->where('code', $params['currency'])->first();
                if ($from_currency) {
                    $purchase_amount = convertCurrency((float)$purchase_amount, (int)$from_currency->id, (int)$params['convertto']);
                    $currency_code = $convertto_currency->code;
                }
            }
        }

        $send_params = [
            'success_callback' => $system_url . 'modules/gateways/callback/' . $gateway_module . '.php?invoiceid=' . $get_invoice_id,
            'success_redirect' => $params['returnurl'] . '&success=true',
            'failure_redirect' => $params['returnurl'],
            'cancel_redirect' => $params['returnurl'],
            'creator_agent' => 'WHMCS: ' . CHIP_MODULE_VERSION,
            'reference' => $params['invoiceid'],
            'platform' => 'whmcs',
            'due' => time() + (abs((int)$params['dueStrictTiming']) * 60),
            'brand_id' => $params['brandId'],
            'client' => self::buildChipClient($params),
            'purchase' => [
                'timezone' => $params['purchaseTimeZone'],
                'currency' => $currency_code,
                'due_strict' => $params['dueStrict'] == 'on',
                'products' => [
                    [
                        'name' => substr($params['description'], 0, 256),
                        'price' => round($purchase_amount * 100),
                        'quantity' => '1',
                    ],
                ],
            ],
        ];

        if (isset($params['paymentWhitelist']) and $params['paymentWhitelist'] == 'on') {
            $ticked = \ChipHelpers::collect_whitelist_keys($params);

            // Resolve against the ORDER's amount (in sen) so a method whose minimum
            // exceeds this invoice is resolved out, and so a method that only
            // becomes available at this amount is resolved in.
            $amount_sen = (int) round(((float) $purchase_amount) * 100);

            $availableKnown = false;
            $merchantAvailable = \ChipHelpers::fetch_merchant_available_methods(
                (string) ($params['secretKey'] ?? ''),
                (string) ($params['brandId'] ?? ''),
                $currency_code,
                $amount_sen,
                $availableKnown
            );

            $whitelist = \ChipHelpers::expand_whitelist_aliases($ticked, $merchantAvailable, $availableKnown);

            // link() already shows a configuration error for an empty whitelist; redirect() must
            // refuse it too instead of sending an empty list that the gateway could read as
            // "no restriction".
            if (empty($whitelist)) {
                \logActivity("CHIP Redirect: Payment method whitelisting error for Invoice #$get_invoice_id - refusing to create a payment");
                echo '<p>Payment method whitelisting error. Please disable payment method whitelisting</p>';
                exit;
            }

            $send_params['payment_method_whitelist'] = $whitelist;
        }

        if (isset($params['forceTokenization']) and $params['forceTokenization'] == 'on') {
            $send_params['force_recurring'] = true;
        }

        \logActivity("CHIP Redirect: Creating payment for Invoice #$get_invoice_id via $gateway_module");

        try {
            $chip = \ChipAPI::get_instance($params['secretKey'], $params['brandId']);

            // Pass the client details directly to create_payment; CHIP will
            // create or match the customer on the purchase itself. Avoids the
            // separate /clients/ round-trip, which fails with
            // `clients_unique_email` when the PATCH body re-sends an unchanged
            // email address.
            $payment = $chip->create_payment($send_params);

            if (!is_array($payment) || !array_key_exists('checkout_url', $payment)) {
                \logActivity("CHIP Redirect: Failed to create payment for Invoice #$get_invoice_id. Response: " . json_encode($payment));
                echo "Failed to create payment. Please contact administrator.";
                exit;
            }

            // Remember the purchase this invoice is paying through, so a later capture() can tell
            // that the gateway already collected money for it (see the guard in capture()).
            ChipHelpers::remember_invoice_purchase((int) $get_invoice_id, (string) $payment['id']);

            \WHMCS\Session::set('chip_' . $get_invoice_id, $payment['id']);
            \WHMCS\Session::set($gateway_module . '_' . $get_invoice_id, $payment['id']);

            header('Location: ' . $payment['checkout_url']);
        } catch (Exception $e) {
            \logActivity("CHIP Redirect Error for Invoice #$get_invoice_id: " . $e->getMessage());
            echo "An error occurred while initiating payment. Please try again later.";
            exit;
        }
    }
}
