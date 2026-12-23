<?php
// OxyFit - Comprehensive Payment Gateways Service (BillDesk, Razorpay, Stripe, Cashfree, UPI)

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/ledger.php';

// ==========================================================================
// BILLDESK JWS & API HELPERS (HS256 Protocol)
// ==========================================================================

function oxyfitBase64UrlEncode($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function oxyfitBase64UrlDecode($data) {
    $remainder = strlen($data) % 4;
    if ($remainder) {
        $data .= str_repeat('=', 4 - $remainder);
    }
    return base64_decode(strtr($data, '-_', '+/'), true);
}

function billdeskSignJws(array $payload, string $clientId, string $hmacKey) {
    $header = [
        'alg' => 'HS256',
        'clientid' => $clientId
    ];
    $h = oxyfitBase64UrlEncode(json_encode($header, JSON_UNESCAPED_SLASHES));
    $p = oxyfitBase64UrlEncode(json_encode($payload, JSON_UNESCAPED_SLASHES));
    $sig = oxyfitBase64UrlEncode(hash_hmac('sha256', "$h.$p", $hmacKey, true));
    return "$h.$p.$sig";
}

function billdeskVerifyJws(string $token, string $hmacKey) {
    if (trim($hmacKey) === '') {
        throw new Exception('BillDesk HMAC key not configured; refusing to verify unsigned JWS.');
    }
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        throw new Exception('Invalid JWS token format.');
    }
    [$h, $p, $s] = $parts;
    $calcSig = oxyfitBase64UrlEncode(hash_hmac('sha256', "$h.$p", $hmacKey, true));
    if (!hash_equals($calcSig, $s)) {
        throw new Exception('BillDesk JWS signature verification failed.');
    }
    $payloadJson = oxyfitBase64UrlDecode($p);
    $data = json_decode($payloadJson, true);
    if (!is_array($data)) {
        throw new Exception('Invalid JSON payload in BillDesk JWS response.');
    }
    return $data;
}

function billdeskApiCall(string $endpointUrl, array $requestBody, array $gatewayConfig) {
    $clientId = $gatewayConfig['clientId'] ?? '';
    $hmacKey = $gatewayConfig['hmacKey'] ?? '';
    if ($clientId === '' || $hmacKey === '') {
        throw new Exception('BillDesk client ID or HMAC key not configured.');
    }

    $signedToken = billdeskSignJws($requestBody, $clientId, $hmacKey);
    $traceId = 'OXY-' . uniqid();
    $timestamp = gmdate('YmdHis');

    $headers = [
        'Content-Type: application/jose',
        'Accept: application/jose',
        'BD-Traceid: ' . $traceId,
        'BD-Timestamp: ' . $timestamp
    ];

    $ch = curl_init($endpointUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $signedToken,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $rawResponse = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);

    if ($rawResponse === false) {
        throw new Exception('BillDesk API network error: ' . $curlError);
    }

    $responseObj = [];
    if (strpos($rawResponse, '.') !== false) {
        try {
            $responseObj = billdeskVerifyJws(trim($rawResponse), $hmacKey);
        } catch (Throwable $e) {
            $dec = json_decode($rawResponse, true);
            if (is_array($dec)) {
                $responseObj = $dec;
            } else {
                throw new Exception('Failed to decode BillDesk response: ' . $e->getMessage());
            }
        }
    } else {
        $dec = json_decode($rawResponse, true);
        if (is_array($dec)) {
            $responseObj = $dec;
        } else {
            $responseObj = ['message' => $rawResponse];
        }
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        $msg = $responseObj['message'] ?? $responseObj['error_description'] ?? 'BillDesk request failed with HTTP ' . $httpCode;
        throw new Exception($msg);
    }

    return $responseObj;
}

function billdeskCreateOrder(array $opts, array $config) {
    $isLive = ($config['mode'] ?? 'test') === 'live';
    $baseUrl = $isLive ? 'https://api.billdesk.com' : 'https://pguat.billdesk.io';
    $url = $baseUrl . '/payments/ve1_2/orders/create';

    $mercid = trim($config['merchantId'] ?? '');
    $rawOrderId = trim($opts['orderId'] ?? '');
    // In UAT, BillDesk often requires the merchant-configured order id prefix (e.g. "OXYFIT").
    $uatPrefix = trim((string)($config['uatPrefix'] ?? ''));
    if (!$isLive && $uatPrefix !== '' && strpos($rawOrderId, $uatPrefix) !== 0) {
        $orderId = $uatPrefix . $rawOrderId;
    } else {
        $orderId = $rawOrderId;
    }
    $amount = round((float)($opts['amount'] ?? 0), 2);
    $ru = trim($opts['returnUrl'] ?? '');
    $currencyCode = ($config['currency'] ?? 'INR') === 'INR' ? '356' : (string)($config['currency'] ?? '356');

    $req = [
        'mercid' => $mercid,
        'orderid' => $orderId,
        'order_date' => date('c'),
        'amount' => number_format($amount, 2, '.', ''),
        'currency' => $currencyCode,
        'ru' => $ru,
        'additional_info' => [
            'additional_info1' => $opts['studentId'] ?? 'student',
            'additional_info2' => $opts['institutionId'] ?? 'inst_default',
            'additional_info3' => $opts['localOrderId'] ?? $rawOrderId
        ],
        'itemcode' => trim($config['itemCode'] ?? 'DIRECT'),
        'debit_day' => '6',
        'mandate_required' => 'N',
        'mandate' => null,
        'customer' => [
            'first_name' => $opts['customerName'] ?? 'Member',
            'email' => $opts['customerEmail'] ?? 'member@oxyfit.app',
            'mobile' => $opts['customerPhone'] ?? '9999999999'
        ],
        'device' => [
            'init_channel' => 'internet',
            'ip' => getClientIp(),
            'user_agent' => getClientUserAgent()
        ],
        'invoice' => null
    ];

    $res = billdeskApiCall($url, $req, $config);
    $bdOrderId = $res['bdorderid'] ?? ($res['orderid'] ?? '');
    $authToken = '';
    $redirectUrl = '';

    if (!empty($res['links']) && is_array($res['links'])) {
        foreach ($res['links'] as $link) {
            $rel = strtolower($link['rel'] ?? '');
            $method = strtoupper($link['http_method'] ?? $link['method'] ?? 'GET');
            if ($rel === 'order' || $method === 'POST') {
                $authToken = $link['headers']['authorization'] ?? ($link['headers']['Authorization'] ?? '');
            }
            if ($method === 'GET' && !empty($link['href'])) {
                $redirectUrl = $link['href'];
            }
        }
    }

    return [
        'orderid' => $res['orderid'] ?? $orderId,
        'providerOrderId' => $res['orderid'] ?? $orderId,
        'bdOrderId' => $bdOrderId,
        'authToken' => $authToken,
        'redirectUrl' => $redirectUrl,
        'amount' => number_format($amount, 2, '.', ''),
        'currency' => $currencyCode,
        'raw' => $res
    ];
}

function billdeskVerifyTransactionStatus(string $orderId, array $config) {
    $isLive = ($config['mode'] ?? 'test') === 'live';
    $baseUrl = $isLive ? 'https://api.billdesk.com' : 'https://pguat.billdesk.io';
    $url = $baseUrl . '/payments/ve1_2/transactions/get';
    $mercid = trim($config['merchantId'] ?? '');

    $req = [
        'mercid' => $mercid,
        'orderid' => $orderId
    ];

    $res = billdeskApiCall($url, $req, $config);
    $authStatus = $res['auth_status'] ?? '';
    $txnId = $res['transactionid'] ?? '';
    $desc = $res['transaction_error_desc'] ?? '';

    $statusMap = [
        '0300' => 'succeeded',
        '0002' => 'pending',
        '0399' => 'failed',
        'NA' => 'failed'
    ];
    $status = $statusMap[$authStatus] ?? 'failed';
    return [
        'status' => $status,
        'authStatus' => $authStatus,
        'transactionId' => $txnId,
        'description' => $desc,
        'raw' => $res
    ];
}

// ==========================================================================
// PAYMENT GATEWAY & ORDER MANAGEMENT HELPERS
// ==========================================================================

function getPaymentGatewaySettings(PDO $db) {
    $cfg = [];
    foreach ($db->query("SELECT `key`, `value` FROM config WHERE `key` LIKE 'paymentGateway%'")->fetchAll() as $r) {
        $cfg[$r['key']] = $r['value'];
    }
    $enabled = ($cfg['paymentGatewayEnabled'] ?? 'false') === 'true';
    $provider = $cfg['paymentGatewayProvider'] ?? 'razorpay';
    $mode = $cfg['paymentGatewayMode'] ?? 'test';
    $keyId = $cfg['paymentGatewayKeyId'] ?? '';
    $secretEnc = $cfg['paymentGatewayKeySecret'] ?? '';
    $keySecret = oxyfitDecryptSecret($secretEnc);
    $clientIdEnc = $cfg['paymentGatewayClientId'] ?? '';
    $hmacKeyEnc = $cfg['paymentGatewayHmacKey'] ?? '';
    $merchantIdEnc = $cfg['paymentGatewayMerchantId'] ?? '';
    $webhookSecretEnc = $cfg['paymentGatewayWebhookSecret'] ?? '';
    $isLive = $mode === 'live';

    $sdkBaseDefault = $isLive
        ? 'https://pay.billdesk.com/jssdk/v1/dist/'
        : 'https://uat.billdesk.com/jssdk/v1/dist/';

    return [
        'enabled' => $enabled && !empty($keyId),
        'provider' => $provider,
        'mode' => $mode,
        'keyId' => $keyId,
        'keySecret' => $keySecret,
        'clientId' => $clientIdEnc === '' ? $keyId : oxyfitDecryptSecret($clientIdEnc),
        'hmacKey' => $hmacKeyEnc === '' ? $keySecret : oxyfitDecryptSecret($hmacKeyEnc),
        'merchantId' => $merchantIdEnc === '' ? $keyId : oxyfitDecryptSecret($merchantIdEnc),
        'itemCode' => $cfg['paymentGatewayItemCode'] ?? 'DIRECT',
        'webhookSecret' => $webhookSecretEnc === '' ? $keySecret : oxyfitDecryptSecret($webhookSecretEnc),
        'uatPrefix' => $cfg['paymentGatewayUatPrefix'] ?? '',
        'merchantLogo' => $cfg['paymentGatewayMerchantLogo'] ?? '',
        'sdkBase' => $cfg['paymentGatewaySdkBase'] ?? $sdkBaseDefault,
        'childWindow' => ($cfg['paymentGatewayChildWindow'] ?? 'false') === 'true',
        'retryCount' => $cfg['paymentGatewayRetryCount'] ?? '3',
        'currency' => $cfg['paymentGatewayCurrency'] ?? 'INR',
        'providerReady' => providerCredentialReady($provider, [
            'keyId' => $keyId,
            'keySecret' => $keySecret,
            'clientId' => $cfg['paymentGatewayClientId'] ?? '',
            'hmacKey' => $cfg['paymentGatewayHmacKey'] ?? '',
            'merchantId' => $cfg['paymentGatewayMerchantId'] ?? ''
        ])
    ];
}

function paymentProviderPublicInfo(string $siteUrl) {
    $siteUrl = rtrim($siteUrl, '/');
    return [
        'razorpay' => [
            'webhookUrl' => $siteUrl . '/api/public/payment-webhook/razorpay',
            'returnUrl' => $siteUrl . '/api/public/payment-return/razorpay'
        ],
        'stripe' => [
            'webhookUrl' => $siteUrl . '/api/public/payment-webhook/stripe',
            'returnUrl' => $siteUrl . '/api/public/payment-return/stripe'
        ],
        'cashfree' => [
            'webhookUrl' => $siteUrl . '/api/public/payment-webhook/cashfree',
            'returnUrl' => $siteUrl . '/api/public/payment-return/cashfree'
        ],
        'billdesk' => [
            'webhookUrl' => $siteUrl . '/api/public/payment-webhook/billdesk',
            'returnUrl' => $siteUrl . '/api/public/payment-return/billdesk'
        ]
    ];
}

// ==========================================================================
// EXTENDED PAYMENT GATEWAY SETTINGS
// ==========================================================================

function providerCredentialReady(string $provider, array $creds): bool {
    $keyId = trim((string)($creds['keyId'] ?? ''));
    if ($keyId === '') {
        return false;
    }
    switch ($provider) {
        case 'razorpay':
            return $keyId !== '' && trim((string)($creds['keySecret'] ?? '')) !== '';
        case 'stripe':
            return $keyId !== '';
        case 'cashfree':
            return $keyId !== '' && trim((string)($creds['keySecret'] ?? '')) !== '';
        case 'billdesk':
            return $keyId !== '' && trim((string)($creds['clientId'] ?? '')) !== '' && trim((string)($creds['hmacKey'] ?? '')) !== '' && trim((string)($creds['merchantId'] ?? '')) !== '';
        default:
            return $keyId !== '';
    }
}

// ==========================================================================
// RAZORPAY
// ==========================================================================

function razorpayApiCall(string $path, array $params = [], array $config = [], $method = 'POST') {
    $keyId = trim((string)($config['keyId'] ?? ''));
    $keySecret = trim((string)($config['keySecret'] ?? ''));
    if ($keyId === '' || $keySecret === '') {
        throw new Exception('Razorpay key id or secret not configured.');
    }
    $url = 'https://api.razorpay.com/v1' . ltrim($path, '/');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Basic ' . base64_encode("$keyId:$keySecret"),
            'Content-Type: application/json'
        ],
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($params));
    } else {
        if (!empty($params)) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params);
            curl_setopt($ch, CURLOPT_URL, $url);
        }
    }
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    if ($raw === false) {
        throw new Exception('Razorpay API network error: ' . $curlError);
    }
    $dec = json_decode($raw, true);
    if ($httpCode < 200 || $httpCode >= 300) {
        $msg = is_array($dec) ? ($dec['error']['description'] ?? $dec['error'] ?? 'Razorpay request failed') : 'Razorpay request failed';
        throw new Exception(is_string($msg) ? $msg : 'Razorpay request failed with HTTP ' . $httpCode);
    }
    return is_array($dec) ? $dec : ['raw' => $raw];
}

function razorpayCreateOrder(array $opts, array $config): array {
    $amount = round((float)($opts['amount'] ?? 0), 2);
    $receipt = trim((string)($opts['orderId'] ?? 'order_' . bin2hex(random_bytes(6))));
    $res = razorpayApiCall('/orders', [
        'amount' => (int)($amount * 100),
        'currency' => $opts['currency'] ?? 'INR',
        'receipt' => $receipt,
        'notes' => [
            'student_id' => $opts['studentId'] ?? '',
            'institution_id' => $opts['institutionId'] ?? '',
            'branch_id' => $opts['branchId'] ?? '',
            'customer_name' => $opts['customerName'] ?? '',
            'customer_email' => $opts['customerEmail'] ?? ''
        ]
    ], $config);
    return [
        'orderId' => $res['id'] ?? '',
        'providerOrderId' => $res['id'] ?? '',
        'amount' => (int)($res['amount'] ?? 0),
        'currency' => $res['currency'] ?? 'INR',
        'keyId' => $config['keyId'] ?? '',
        'raw' => $res
    ];
}

function razorpayVerifyWebhookSignature(string $rawBody, string $signature, string $webhookSecret): bool {
    if ($signature === '' || $webhookSecret === '') {
        return false;
    }
    $calc = hash_hmac('sha256', $rawBody, $webhookSecret);
    return hash_equals($calc, $signature);
}

function razorpayVerifyPayment(string $paymentId, array $config): array {
    $res = razorpayApiCall('/payments/' . $paymentId, [], $config, 'GET');
    $status = strtolower($res['status'] ?? '');
    $mapped = in_array($status, ['captured', 'authorized'], true) ? 'succeeded' : (in_array($status, ['failed'], true) ? 'failed' : 'pending');
    return [
        'status' => $mapped,
        'transactionId' => $res['id'] ?? $paymentId,
        'orderId' => $res['order_id'] ?? '',
        'amount' => round(((int)($res['amount'] ?? 0)) / 100, 2),
        'amountMinor' => (int)($res['amount'] ?? 0),
        'currency' => $res['currency'] ?? 'INR',
        'raw' => $res
    ];
}

function razorpayVerifyOrderPayments(string $orderId, array $config): array {
    $res = razorpayApiCall('/orders/' . $orderId . '/payments', [], $config, 'GET');
    $items = $res['items'] ?? [];
    $latest = null;
    foreach ($items as $it) {
        if ($latest === null || ($it['created_at'] ?? 0) > ($latest['created_at'] ?? 0)) {
            $latest = $it;
        }
    }
    if ($latest === null) {
        return ['status' => 'pending', 'transactionId' => '', 'amount' => 0, 'raw' => $res];
    }
    $status = strtolower($latest['status'] ?? '');
    $mapped = in_array($status, ['captured', 'authorized'], true) ? 'succeeded' : (in_array($status, ['failed'], true) ? 'failed' : 'pending');
    return [
        'status' => $mapped,
        'transactionId' => $latest['id'] ?? '',
        'orderId' => $latest['order_id'] ?? $orderId,
        'amount' => round(((int)($latest['amount'] ?? 0)) / 100, 2),
        'amountMinor' => (int)($latest['amount'] ?? 0),
        'currency' => $latest['currency'] ?? 'INR',
        'raw' => $latest
    ];
}

// ==========================================================================
// STRIPE
// ==========================================================================

function stripeCreateCheckoutSession(array $opts, array $config): array {
    $secretKey = trim((string)($config['keySecret'] ?? $config['keyId'] ?? ''));
    if ($secretKey === '') {
        throw new Exception('Stripe secret key not configured.');
    }
    $amount = (int)round(((float)($opts['amount'] ?? 0)) * 100);
    $post = [];
    $post[] = 'success_url=' . rawurlencode(trim((string)($opts['successUrl'] ?? '')) . '?session_id={CHECKOUT_SESSION_ID}');
    $post[] = 'cancel_url=' . rawurlencode(trim((string)($opts['cancelUrl'] ?? '')));
    $post[] = 'line_items[0][price_data][currency]=' . rawurlencode($opts['currency'] ?? 'inr');
    $post[] = 'line_items[0][price_data][product_data][name]=' . rawurlencode($opts['customerName'] ?? 'OxyFit Fee Payment');
    $post[] = 'line_items[0][price_data][unit_amount]=' . (int)$amount;
    $post[] = 'line_items[0][quantity]=1';
    $post[] = 'mode=payment';
    if ($opts['orderId'] !== '') {
        $post[] = 'client_reference_id=' . rawurlencode($opts['orderId']);
    }
    $metadata = [
        'student_id' => $opts['studentId'] ?? '',
        'institution_id' => $opts['institutionId'] ?? '',
        'order_id' => $opts['orderId'] ?? ''
    ];
    foreach ($metadata as $mk => $mv) {
        if ($mv !== '') {
            $post[] = 'metadata[' . rawurlencode($mk) . ']=' . rawurlencode((string)$mv);
        }
    }
    $url = 'https://api.stripe.com/v1/checkout/sessions';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => implode('&', $post),
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $secretKey,
            'Content-Type: application/x-www-form-urlencoded'
        ],
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    if ($raw === false) {
        throw new Exception('Stripe API network error: ' . $curlError);
    }
    $dec = json_decode($raw, true);
    if ($httpCode < 200 || $httpCode >= 300) {
        $msg = is_array($dec) ? ($dec['error']['message'] ?? 'Stripe request failed') : 'Stripe request failed';
        throw new Exception(is_string($msg) ? $msg : 'Stripe request failed with HTTP ' . $httpCode);
    }
    return [
        'sessionId' => $dec['id'] ?? '',
        'providerOrderId' => $dec['id'] ?? '',
        'redirectUrl' => $dec['url'] ?? '',
        'amount' => (int)($dec['amount_total'] ?? $amount),
        'currency' => $dec['currency'] ?? 'inr',
        'raw' => $dec
    ];
}

function stripeVerifyWebhookSignature(string $rawBody, string $signatureHeader, string $webhookSecret): array {
    if ($signatureHeader === '' || $webhookSecret === '') {
        throw new Exception('Missing Stripe signature or webhook secret.');
    }
    $t = null;
    $v1List = [];
    foreach (explode(',', $signatureHeader) as $part) {
        $part = trim($part);
        if (strpos($part, 't=') === 0) {
            $t = substr($part, 2);
        } elseif (strpos($part, 'v1=') === 0) {
            $v1List[] = substr($part, 3);
        }
    }
    if ($t === null || empty($v1List) || !ctype_digit((string)$t)) {
        throw new Exception('Invalid Stripe signature header.');
    }
    $expected = hash_hmac('sha256', "$t.$rawBody", $webhookSecret);
    $matched = false;
    foreach ($v1List as $candidate) {
        if (hash_equals($expected, $candidate)) { $matched = true; break; }
    }
    if (!$matched) {
        throw new Exception('Stripe webhook signature verification failed.');
    }
    $tolerance = 300;
    if (abs(time() - (int)$t) > $tolerance) {
        throw new Exception('Stripe webhook timestamp outside tolerance.');
    }
    return ['verified' => true];
}

function stripeRetrieveSession(string $sessionId, array $config): array {
    $secretKey = trim((string)($config['keySecret'] ?? $config['keyId'] ?? ''));
    $url = 'https://api.stripe.com/v1/checkout/sessions/' . rawurlencode($sessionId);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $secretKey],
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    if ($raw === false) {
        throw new Exception('Stripe API network error: ' . $curlError);
    }
    $dec = json_decode($raw, true);
    if ($httpCode < 200 || $httpCode >= 300) {
        $msg = is_array($dec) ? ($dec['error']['message'] ?? 'Stripe request failed') : 'Stripe request failed';
        throw new Exception(is_string($msg) ? $msg : 'Stripe request failed with HTTP ' . $httpCode);
    }
    $paymentStatus = strtolower($dec['payment_status'] ?? '');
    $mapped = $paymentStatus === 'paid' ? 'succeeded' : (($paymentStatus === 'unpaid' || $paymentStatus === 'no_payment') ? 'failed' : 'pending');
    return [
        'status' => $mapped,
        'transactionId' => $dec['payment_intent'] ?? '',
        'amount' => round(((int)($dec['amount_total'] ?? 0)) / 100, 2),
        'amountMinor' => (int)($dec['amount_total'] ?? 0),
        'currency' => $dec['currency'] ?? 'inr',
        'raw' => $dec
    ];
}

// ==========================================================================
// CASHFREE
// ==========================================================================

function cashfreeApiBase(array $config): string {
    return (($config['mode'] ?? 'test') === 'live') ? 'https://api.cashfree.com' : 'https://api-sandbox.cashfree.com';
}

function cashfreeApiCall(string $path, array $params = [], array $config = [], string $method = 'POST'): array {
    $clientId = trim((string)($config['clientId'] ?? $config['keyId'] ?? ''));
    $clientSecret = trim((string)($config['clientSecret'] ?? $config['keySecret'] ?? ''));
    if ($clientId === '' || $clientSecret === '') {
        throw new Exception('Cashfree client id or secret not configured.');
    }
    $url = cashfreeApiBase($config) . '/pg/orders' . $path;
    $headers = [
        'x-client-id: ' . $clientId,
        'x-client-secret: ' . $clientSecret,
        'x-api-version: 2023-08-01',
        'Content-Type: application/json'
    ];
    if ($method === 'GET' && !empty($params)) {
        $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    if ($method === 'GET') {
        curl_setopt($ch, CURLOPT_HTTPGET, true);
    } else {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($params));
    }
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    if ($raw === false) {
        throw new Exception('Cashfree API network error: ' . $curlError);
    }
    $dec = json_decode($raw, true);
    if ($httpCode < 200 || $httpCode >= 300) {
        $msg = is_array($dec) ? ($dec['message'] ?? $dec['error'] ?? 'Cashfree request failed') : 'Cashfree request failed';
        throw new Exception(is_string($msg) ? $msg : 'Cashfree request failed with HTTP ' . $httpCode);
    }
    return is_array($dec) ? $dec : ['raw' => $raw];
}

function cashfreeCreateOrder(array $opts, array $config): array {
    $amount = round((float)($opts['amount'] ?? 0), 2);
    $orderId = trim((string)($opts['orderId'] ?? 'cf_' . bin2hex(random_bytes(6))));
    $res = cashfreeApiCall('', [
        'order_amount' => number_format($amount, 2, '.', ''),
        'order_currency' => $opts['currency'] ?? 'INR',
        'order_id' => $orderId,
        'customer_details' => [
            'customer_id' => $opts['studentId'] ?? $opts['customerName'] ?? 'member',
            'customer_name' => $opts['customerName'] ?? 'Member',
            'customer_email' => $opts['customerEmail'] ?? 'member@oxyfit.app',
            'customer_phone' => $opts['customerPhone'] ?? '9999999999'
        ],
        'order_meta' => [
            'return_url' => $opts['returnUrl'] ?? '',
            'payment_modes' => ['upi', 'netbanking', 'card', 'wallet']
        ]
    ], $config, 'POST');
    return [
        'orderId' => $res['order_id'] ?? $orderId,
        'providerOrderId' => $res['order_id'] ?? $orderId,
        'paymentSessionId' => $res['payment_session_id'] ?? '',
        'redirectUrl' => $res['order_meta']['redirect_url'] ?? ($res['order_meta']['return_url'] ?? ''),
        'amount' => number_format($amount, 2, '.', ''),
        'currency' => $res['order_currency'] ?? 'INR',
        'raw' => $res
    ];
}

function cashfreeVerifyWebhookSignature(string $rawBody, string $signature, string $timestamp, string $webhookSecret): bool {
    if ($signature === '' || $timestamp === '' || $webhookSecret === '') {
        return false;
    }
    // Cashfree sends x-webhook-timestamp as Unix epoch seconds.
    if (!ctype_digit((string)$timestamp)) {
        return false;
    }
    $tolerance = 300;
    if (abs(time() - (int)$timestamp) > $tolerance) {
        return false;
    }
    $calc = base64_encode(hash_hmac('sha256', $timestamp . $rawBody, $webhookSecret, true));
    return hash_equals($calc, $signature);
}

function cashfreeGetOrder(string $orderId, array $config): array {
    $res = cashfreeApiCall('/' . rawurlencode($orderId), [], $config, 'GET');
    $status = strtoupper((string)($res['order_status'] ?? ''));
    $mapped = $status === 'PAID' ? 'succeeded' : (in_array($status, ['FAILED', 'CANCELLED', 'EXPIRED', 'TERMINATED'], true) ? 'failed' : 'pending');
    return [
        'status' => $mapped,
        'transactionId' => $res['payment_id'] ?? ($res['txn_id'] ?? ($res['cf_payment_id'] ?? '')),
        'orderId' => $res['order_id'] ?? $orderId,
        'amount' => (float)($res['order_amount'] ?? 0),
        'currency' => $res['order_currency'] ?? 'INR',
        'raw' => $res
    ];
}

// ==========================================================================
// UPI PAYLOAD URL
// ==========================================================================

function oxyfitUpiPayloadUrl(array $bank, float $amount, string $customerUpi = ''): string {
    $payee = trim((string)($bank['upiPayeeName'] ?? ''));
    if ($payee === '') $payee = trim((string)($bank['upiBrandName'] ?? ''));
    if ($payee === '') $payee = trim((string)($bank['bankAccountName'] ?? ''));
    if ($payee === '') $payee = trim((string)($bank['bankName'] ?? ''));
    if ($payee === '') $payee = 'OxyFit';
    $params = [
        'pa' => trim((string)($bank['upiId'] ?? '')),
        'pn' => $payee,
        'cu' => 'INR'
    ];
    if ($amount > 0) {
        $params['am'] = number_format($amount, 2, '.', '');
    }
    $note = trim((string)($bank['upiBranchLabel'] ?? ''));
    if ($note === '') {
        $note = trim((string)($bank['upiBrandName'] ?? ''));
    }
    if ($note !== '') {
        $params['tn'] = $note;
    }
    return 'upi://pay?' . http_build_query($params, '', '&');
}

// ==========================================================================
// PAYMENT ORDERS CRUD & IDEMPOTENT COMPLETION
// ==========================================================================

function oxyfitCreatePaymentOrder(PDO $db, array $opts): array {
    $orderId = trim((string)($opts['id'] ?? 'ord_' . bin2hex(random_bytes(8))));
    $referenceKey = trim((string)($opts['referenceKey'] ?? ("order:{$orderId}")));
    if ($referenceKey === '') {
        $referenceKey = "order:{$orderId}";
    }
    $providerOrderId = $opts['providerOrderId'] ?? null;
    $providerTransactionId = $opts['providerTransactionId'] ?? null;
    if ($providerOrderId === '') { $providerOrderId = null; }
    if ($providerTransactionId === '') { $providerTransactionId = null; }
    $stmt = $db->prepare("INSERT INTO payment_orders (
        id, institutionId, branchId, userId, studentId, studentName, invoiceId,
        provider, providerMode, orderMode, orderAmount, discount, finalPaid,
        paymentMethod, paymentInstructions, upiId, upiPayloadUrl, referenceKey,
        providerOrderId, providerTransactionId, providerAuthToken, providerRedirectUrl,
        providerPayload, status, currency, transactionRef, customerUpi, failureReason,
        expiresAt, recordedInvoiceId, createdBy, createdAt, updatedAt
    ) VALUES (
        :id, :institutionId, :branchId, :userId, :studentId, :studentName, :invoiceId,
        :provider, :providerMode, :orderMode, :orderAmount, :discount, :finalPaid,
        :paymentMethod, :paymentInstructions, :upiId, :upiPayloadUrl, :referenceKey,
        :providerOrderId, :providerTransactionId, :providerAuthToken, :providerRedirectUrl,
        :providerPayload, :status, :currency, :transactionRef, :customerUpi, :failureReason,
        :expiresAt, :recordedInvoiceId, :createdBy, :createdAt, :updatedAt
    )");
    $now = date('c');
    $expiresAt = $opts['expiresAt'] ?? date('c', strtotime('+30 minutes'));
    $stmt->execute([
        ':id' => $orderId,
        ':institutionId' => $opts['institutionId'] ?? 'inst_default',
        ':branchId' => $opts['branchId'] ?? 'HQ',
        ':userId' => $opts['userId'] ?? null,
        ':studentId' => $opts['studentId'] ?? null,
        ':studentName' => $opts['studentName'] ?? '',
        ':invoiceId' => $opts['invoiceId'] ?? null,
        ':provider' => $opts['provider'],
        ':providerMode' => $opts['providerMode'] ?? 'test',
        ':orderMode' => $opts['orderMode'] ?? 'upi',
        ':orderAmount' => (float)($opts['orderAmount'] ?? 0),
        ':discount' => (float)($opts['discount'] ?? 0),
        ':finalPaid' => (float)($opts['finalPaid'] ?? 0),
        ':paymentMethod' => $opts['paymentMethod'] ?? null,
        ':paymentInstructions' => $opts['paymentInstructions'] ?? null,
        ':upiId' => $opts['upiId'] ?? null,
        ':upiPayloadUrl' => $opts['upiPayloadUrl'] ?? null,
        ':referenceKey' => $referenceKey,
        ':providerOrderId' => $providerOrderId,
        ':providerTransactionId' => $providerTransactionId,
        ':providerAuthToken' => $opts['providerAuthToken'] ?? null,
        ':providerRedirectUrl' => $opts['providerRedirectUrl'] ?? null,
        ':providerPayload' => $opts['providerPayload'] ?? null,
        ':status' => 'pending',
        ':currency' => $opts['currency'] ?? 'INR',
        ':transactionRef' => $opts['transactionRef'] ?? null,
        ':customerUpi' => $opts['customerUpi'] ?? null,
        ':failureReason' => null,
        ':expiresAt' => $expiresAt,
        ':recordedInvoiceId' => null,
        ':createdBy' => $opts['createdBy'] ?? 'system',
        ':createdAt' => $now,
        ':updatedAt' => $now
    ]);
    return oxyfitGetPaymentOrder($db, $orderId);
}

function oxyfitGetPaymentOrder(PDO $db, string $orderId): ?array {
    $stmt = $db->prepare("SELECT * FROM payment_orders WHERE id = ?");
    $stmt->execute([$orderId]);
    return $stmt->fetch() ?: null;
}

function oxyfitFindPaymentOrderByReference(PDO $db, string $referenceKey): ?array {
    $stmt = $db->prepare("SELECT * FROM payment_orders WHERE referenceKey = ? ORDER BY createdAt DESC LIMIT 1");
    $stmt->execute([$referenceKey]);
    return $stmt->fetch() ?: null;
}

function oxyfitCompletePaymentOrder(PDO $db, array $order, array $verified, ?array $actor = null): array {
    if (($order['status'] ?? '') === 'paid') {
        return [
            'alreadyRecorded' => true,
            'orderId' => $order['id'],
            'invoiceId' => $order['recordedInvoiceId'] ?? $order['invoiceId'] ?? '',
            'status' => 'paid'
        ];
    }
    if (!in_array(($order['status'] ?? 'pending'), ['pending'], true)) {
        throw new RuntimeException('Payment order is no longer pending (status: ' . ($order['status'] ?? 'unknown') . ').');
    }

    // Verify gateway-confirmed amount & currency against the stored order when supplied.
    $expectedPaid = (float)($order['finalPaid'] ?? 0);
    if ($expectedPaid <= 0) { $expectedPaid = (float)($order['orderAmount'] ?? 0); }
    // Gateways report amounts either in major units (rupees) or minor units (paise/cents).
    // Prefer amountMinor when supplied and normalize to major units before comparing.
    $verifiedMinor = $verified['amountMinor'] ?? null;
    if ($verifiedMinor !== null && $verifiedMinor !== '' && (float)$verifiedMinor > 0) {
        $verifiedAmount = ((float)$verifiedMinor) / 100;
    } else {
        $verifiedAmount = $verified['amount'] ?? null;
    }
    if ($verifiedAmount !== null && $verifiedAmount !== '' && (float)$verifiedAmount > 0 && $expectedPaid > 0) {
        if (abs((float)$verifiedAmount - $expectedPaid) > 0.01) {
            throw new RuntimeException('Gateway-confirmed amount does not match the payment order.');
        }
    }
    $expectedCurrency = strtoupper((string)($order['currency'] ?? 'INR'));
    $verifiedCurrency = strtoupper((string)($verified['currency'] ?? ''));
    if ($verifiedCurrency !== '' && $verifiedCurrency !== $expectedCurrency) {
        throw new RuntimeException('Gateway-confirmed currency does not match the payment order.');
    }

    $instId = $order['institutionId'] ?? 'inst_default';
    $branchId = $order['branchId'] ?? 'HQ';
    $studentId = $order['studentId'] ?? '';
    $studentName = $order['studentName'] ?? '';
    $txnId = $verified['transactionId'] ?? ($order['providerOrderId'] ?? '');
    if ($txnId === '' || $txnId === null) {
        $txnId = (string)$order['id'];
    }
    $referenceKey = "pg:{$instId}:{$order['provider']}:{$txnId}";
    $invoiceId = $order['invoiceId'] ?? null;
    if ($invoiceId === null || $invoiceId === '') {
        $invoiceId = generateInvoiceNo($studentId, $branchId, $instId);
    }
    $paymentMethod = ucfirst($order['provider']) . ' Gateway';

    $startedTx = false;
    if (!$db->inTransaction()) {
        $db->beginTransaction();
        $startedTx = true;
    }
    try {
        // Atomically claim the order first so concurrent callbacks cannot double-record.
        $claim = $db->prepare("UPDATE payment_orders SET status = 'paid', verifiedAt = :va, updatedAt = :ua WHERE id = :oid AND status = 'pending'");
        $claim->execute([
            ':va' => date('c'),
            ':ua' => date('c'),
            ':oid' => $order['id']
        ]);
        if ($claim->rowCount() === 0) {
            $fresh = oxyfitGetPaymentOrder($db, (string)$order['id']);
            if ($startedTx && $db->inTransaction()) { $db->commit(); }
            if (($fresh['status'] ?? '') === 'paid') {
                return [
                    'alreadyRecorded' => true,
                    'orderId' => $order['id'],
                    'invoiceId' => $fresh['recordedInvoiceId'] ?? $fresh['invoiceId'] ?? '',
                    'status' => 'paid'
                ];
            }
            throw new RuntimeException('Payment order is no longer pending (status: ' . ($fresh['status'] ?? 'unknown') . ').');
        }
        $res = recordFeePaymentTransaction([
            'institutionId' => $instId,
            'branchId' => $branchId,
            'studentId' => $studentId,
            'studentName' => $studentName,
            'feeType' => 'tuition',
            'category' => 'Online Gateway Payment (' . ucfirst($order['provider']) . ')',
            'origAmount' => $order['orderAmount'],
            'discount' => $order['discount'],
            'finalPaid' => $order['finalPaid'],
            'paymentMethod' => $paymentMethod,
            'transactionRef' => $referenceKey,
            'date' => date('Y-m-d'),
            'invoiceId' => $invoiceId,
            'referenceKey' => $referenceKey,
            'notes' => 'Verified via ' . ucfirst($order['provider']) . ' payment gateway (order ' . $order['id'] . ').',
            'status' => 'Paid',
            'createdBy' => $actor['username'] ?? 'system'
        ], $actor);
        $db->prepare("UPDATE payment_orders SET recordedInvoiceId = :ri, providerTransactionId = :pt, updatedAt = :ua WHERE id = :oid")
            ->execute([
                ':ri' => $res['invoiceId'] ?? $invoiceId,
                ':pt' => ($verified['transactionId'] ?? $order['providerTransactionId'] ?? null),
                ':ua' => date('c'),
                ':oid' => $order['id']
            ]);
        logAudit('financials', 'payment_recorded', 'financials', $res['invoiceId'] ?? $invoiceId,
            "Online payment verified via {$order['provider']} for order {$order['id']}.", [], $actor, $instId);
        if ($startedTx && $db->inTransaction()) { $db->commit(); }
        return [
            'alreadyRecorded' => false,
            'orderId' => $order['id'],
            'invoiceId' => $res['invoiceId'] ?? $invoiceId,
            'status' => 'paid'
        ];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

function oxyfitFailPaymentOrder(PDO $db, array $order, string $reason = '', string $finalStatus = 'failed'): array {
    if (in_array(($order['status'] ?? ''), ['paid', 'failed', 'expired'], true)) {
        return ['orderId' => $order['id'], 'status' => $order['status']];
    }
    $finalStatus = $finalStatus === 'expired' ? 'expired' : 'failed';
    $db->prepare("UPDATE payment_orders SET status = :st, failureReason = :fr, updatedAt = :ua WHERE id = :oid AND status = 'pending'")
        ->execute([
            ':st' => $finalStatus,
            ':fr' => $reason,
            ':ua' => date('c'),
            ':oid' => $order['id']
        ]);
    return ['orderId' => $order['id'], 'status' => $finalStatus];
}

function oxyfitExpirePaymentOrder(PDO $db, string $orderId): array {
    $order = oxyfitGetPaymentOrder($db, $orderId);
    if (!$order) {
        return ['orderId' => $orderId, 'status' => 'not_found'];
    }
    return oxyfitFailPaymentOrder($db, $order, 'Payment order expired.', 'expired');
}
